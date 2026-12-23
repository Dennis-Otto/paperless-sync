<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use InvalidArgumentException;
use OCA\PaperlessSync\Activity\ActivityPublisher;
use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\DocumentPermissions;
use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\PaperlessScan;
use OCA\PaperlessSync\Model\PerUserScope;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Notification\NotificationPublisher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @psalm-type ExportRead = array{documents: list<array<string, mixed>>, trash: list<array<string, mixed>>|null, complete: bool, held: array<int, array<string, mixed>>, pathOf: \Closure(array<string, mixed>): string, filter: ExportFilter, versions: FileVersions, sidecars: (\Closure(SyncConfig, SyncReport, string): ?MetadataSidecars)|null, tagNames: array<string, string>, followed: FollowedTags, userTags: UserTags, userViews: UserViews, unknownTags: array<array-key, list<string>>}
 */
final class SyncService {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private ConfigService $configService,
		private PaperlessClientFactoryInterface $clients,
		private NextcloudStorageInterface $storage,
		private SyncStateRepositoryInterface $state,
		private PathTemplateService $pathTemplate,
		private StatusService $status,
		private ILockingProvider $lockingProvider,
		private LoggerInterface $logger,
		private ITimeFactory $timeFactory,
		private ActivityPublisher $activity,
		private UserTimeZones $timeZones,
		private NotificationPublisher $notifications,
		private SystemTagService $systemTags,
		private OwnerMapping $ownerMapping,
	) {
	}

	/**
	 * A run with the saved settings, or a dry-run with $settings, such as those of the settings page
	 * before they are saved, which ConfigService::validate() checked: a dry-run changes nothing, so
	 * it may show what settings would do before anything uses them.
	 *
	 * A run makes at most as many changes as the batch size of the settings, or as $batchSize, such
	 * as a run on the command line that imports a large archive at once. $author is the user who
	 * started a run by hand in a background job, whom its entries in the Activity stream name.
	 *
	 * A run reaches Paperless through one connection, which it takes with its settings at its
	 * start: settings that an administrator saves during the run reach the next run, not the rest
	 * of this one, so that no run records the IDs of one Paperless as those of another.
	 *
	 * @throws InvalidArgumentException when a run that is no dry-run comes with settings, or for a batch size below 1
	 * @throws LockedException while another run is active
	 */
	public function run(bool $dryRun = false, ?SyncConfig $settings = null, ?int $batchSize = null, string $author = ''): SyncReport {
		if ($settings !== null && !$dryRun) {
			throw new InvalidArgumentException('Only a dry-run can use settings that are not saved.');
		}
		if ($batchSize !== null && $batchSize < 1) {
			throw new InvalidArgumentException('The batch size must be at least 1.');
		}
		$this->start($dryRun);
		$report = new SyncReport($dryRun, $this->now(), unsavedSettings: $settings !== null);
		$this->status->follow($report->changes(...));
		$config = null;
		$separate = false;
		try {
			if (!$dryRun) {
				$this->configService->spellTargetUser();
			}
			[$config, $connection] = $settings === null
				? $this->configService->snapshot()
				: [$settings, $this->configService->connection($settings)];
			$separate = $this->separateArchives($config);
			if (!$config->complete()) {
				throw new InvalidSettingException('Paperless Sync is not completely configured.');
			}
			if ($batchSize !== null) {
				$config = $config->withBatchSize($batchSize);
			}
			// A download or an upload may outlast the grace of the signs of life: it gives its own.
			$paperless = $this->clients->connect($connection, $this->status->heartbeat(...));
			$this->status->connected($paperless->testConnection());
			$this->storage->test($config->targetUser, $config->basePath);
			if (!$dryRun) {
				$this->configService->keepDefaultNames();
				$this->storage->prepare($config);
				// The notes of the uploads that no record counts any more end here in single ownership;
				// per-user ownership ends them after the export that held what they catch (syncUsers()).
				if (!$config->perUser()) {
					UploadNotes::end($this->state, $this->now());
				}
				// The uploads whose documents are to have no owner, once neither the inbox nor Send to Paperless follows them.
				OwnerlessUploads::of($config, $paperless, $this->state, $this->logger)?->settle($report, $this->now());
			}
			if ($separate) {
				$this->syncUsers($paperless, $config, $report, $author);
			} else {
				if ($config->inboxEnabled) {
					$lists = $this->uploadLists($paperless);
					$this->syncInbox($paperless, $config, $report, $lists);
					$this->keepUploadLists($lists, $config, $report);
				}
				if ($config->exportEnabled) {
					$this->syncExports($paperless, $config, $report);
				}
			}
			$report->completedAt = $this->now();
			$this->status->completed($report);
			$this->logger->info('Paperless synchronization completed', $report->summary());

			return $report;
		} catch (\Throwable $exception) {
			$this->status->failed($exception, $report);
			$this->logger->error('Paperless synchronization failed', ['exception' => $exception]);
			throw $exception;
		} finally {
			// The activity stream of the target user shows what the run changed, also when it failed
			// after its first changes; with the archive of each user, each user's shows what changed for them.
			if ($config !== null && !$separate) {
				$this->activity->publish($config, $report, $author);
			}
			// The administrators hear of a mirror that keeps failing, and the target user of the
			// imports that failed, once the status has kept how the run ended.
			$this->notifications->publish($config, $report);
			$this->lockingProvider->releaseLock(AppConstants::LOCK_PATH, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * The run of one document, which the webhook of a Paperless workflow asks for when the document
	 * was added or changed: it exports, moves or removes the copy of that document by the rules of
	 * a run, with a batch of one, so that the change reaches Nextcloud within seconds instead of
	 * with the next scheduled run. It reads that document alone, and leaves the trash, the missing
	 * documents and the inbox to the scheduled runs, which see the whole of Paperless.
	 *
	 * It holds the lock of the runs but is no run of the status: the settings page keeps the last
	 * run, and the schedule counts from it, so that calls of the webhook never hold back the
	 * scheduled run that finds the trashed and deleted documents. Nor does it write signs of life,
	 * which would make an interrupted run look active. The Activity stream of the target user shows
	 * its changes, as it does those of a run, and it keeps its connection to Paperless from its
	 * start to its end, as a run does.
	 *
	 * @throws LockedException while another run is active
	 * @throws RunsOffException while the app is not completely configured, or scheduled synchronization or the export is off
	 */
	public function syncDocument(int $documentId): SyncReport {
		// Runs that are off are no failure: a document that was queued before an administrator
		// turned them off ends without an error in the log, and without taking the lock.
		$this->configService->spellTargetUser();
		[$config, $connection] = $this->configService->snapshot();
		$this->requireDocumentRuns($config);
		$separate = $this->separateArchives($config);
		$this->lock();
		$report = new SyncReport(false, $this->now());
		try {
			$this->storage->test($config->targetUser, $config->basePath);
			$this->configService->keepDefaultNames();
			$this->storage->prepare($config);
			// Paperless shows no document in its trash, deleted or of another owner: the scheduled
			// runs move or delete its copy, after the missing scans that the settings require, and
			// the report without a change says so (WebhookService::result()).
			$paperless = $this->clients->connect($connection);
			$document = $paperless->document($documentId, $config->writeMetadata, $config->sharedDocuments());
			if ($document !== null && $separate) {
				$this->syncUsers($paperless, $config->withBatchSize(1), $report, '', $document);
			} elseif ($document !== null) {
				$this->syncExports($paperless, $config->withBatchSize(1), $report, $document);
			}
			$report->completedAt = $this->now();
			$this->logger->info('Paperless synchronization of document {document} completed', ['document' => $documentId] + $report->summary());

			return $report;
		} catch (\Throwable $exception) {
			$this->logger->error('Paperless synchronization of document {document} failed', ['document' => $documentId, 'exception' => $exception]);
			throw $exception;
		} finally {
			if (!$separate) {
				$this->activity->publish($config, $report);
			}
			$this->lockingProvider->releaseLock(AppConstants::LOCK_PATH, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * A dry-run of one document, which tells what the next run does with it, for DocumentLookup. It
	 * reads what a run reads, changes nothing and leaves the status and the lock of the runs alone.
	 *
	 * @param array<string, mixed> $document as Paperless gives it
	 */
	public function tryDocument(SyncConfig $config, PaperlessClientInterface $paperless, array $document): SyncReport {
		$report = new SyncReport(true, $this->now());
		$config = $config->withBatchSize(1);
		if ($this->separateArchives($config)) {
			$this->syncUsers($paperless, $config, $report, '', $document);
		} else {
			$this->syncExports($paperless, $config, $report, $document);
		}

		return $report;
	}

	/**
	 * The runs of one document need what a scheduled run needs, and they follow its switches: while
	 * an administrator keeps scheduled synchronization off, such as before the first dry-run was
	 * reviewed or while Paperless is down, or turns the export off, a call of the webhook changes
	 * nothing either.
	 *
	 * @throws RunsOffException with the setting that stops the runs of one document
	 */
	public function requireDocumentRuns(SyncConfig $config): void {
		if (!$config->complete()) {
			throw new RunsOffException('Paperless Sync is not completely configured.');
		}
		if (!$config->enabled) {
			throw new RunsOffException('Scheduled synchronization is off, so changes from Paperless wait until it is on again.', [], 'enabled');
		}
		if (!$config->exportEnabled) {
			throw new RunsOffException('The archive export is off, so changes from Paperless reach no copy.', [], 'export_enabled');
		}
	}

	/**
	 * Forgets the content of the copies of documents, of all or of those with the IDs, so that the
	 * next runs download them again and write each in place of its copy. The copies keep their
	 * paths and stay the app's own: none is left behind, none counts as a file of the user, and the
	 * versions of Nextcloud keep their content before. Only the copy of a document that Paperless
	 * has, not in its trash and not missing, is forgotten: the copies in the deleted folder keep
	 * the fingerprint that tells whether someone changed them before the app deletes them. It waits
	 * for no run, but holds the lock, so that no run saves what it forgets at the same time.
	 *
	 * @param list<int>|null $documentIds null for every document
	 * @return list<int> the IDs of the documents whose copies the next runs write again
	 * @throws LockedException while a run is active
	 * @throws InvalidSettingException without a target user
	 */
	public function forget(?array $documentIds = null): array {
		$this->lock();
		try {
			$config = $this->configService->get();
			if ($config->targetUser === '') {
				throw new InvalidSettingException('Paperless Sync is not completely configured.');
			}
			// With the archive of each user, the copies of every user whose archive has any.
			$users = $this->separateArchives($config) ? array_values(array_unique([$config->targetUser, ...$this->state->exportOwners()])) : [$config->targetUser];
			$forgotten = [];
			foreach ($users as $user) {
				$entries = $documentIds === null
					? $this->state->allExports($user)
					: array_values(array_filter(array_map(fn (int $documentId): ?array => $this->state->findExport($user, $documentId), $documentIds)));
				foreach ($entries as $entry) {
					$documentId = (int)($entry['document_id'] ?? 0);
					// A document without a copy, such as one that was never exported, has nothing to forget.
					if ((string)($entry['path'] ?? '') === '' || ($entry['state'] ?? 'active') !== 'active') {
						continue;
					}
					// A pending fingerprint is that of a copy that the app was writing: the next run takes the
					// copy as its own and writes it again, see isOwnCopy().
					$this->state->saveExport($user, $documentId, ['fingerprint' => DocumentFingerprint::PENDING], true);
					$forgotten[$documentId] = $documentId;
				}
			}

			return array_values($forgotten);
		} finally {
			$this->lockingProvider->releaseLock(AppConstants::LOCK_PATH, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Takes the lock of the runs. Nextcloud lets a lock expire after filelocking.ttl, an hour by
	 * default, also while its run is still active, such as the first import of a large archive:
	 * the signs of life of that run keep another from starting beside it.
	 *
	 * @throws LockedException while another run is active
	 */
	private function lock(): void {
		$this->lockingProvider->acquireLock(AppConstants::LOCK_PATH, ILockingProvider::LOCK_EXCLUSIVE, AppConstants::APP_NAME);
		if ($this->status->alive()) {
			$this->lockingProvider->releaseLock(AppConstants::LOCK_PATH, ILockingProvider::LOCK_EXCLUSIVE);
			throw new LockedException(AppConstants::LOCK_PATH);
		}
	}

	/**
	 * Takes the lock for a run, which the status then follows. A status that can't be saved, as when
	 * the database fails, frees the lock again, which a worker that keeps running would hold on to.
	 *
	 * @throws LockedException while another run is active
	 */
	private function start(bool $dryRun): void {
		$this->lock();
		try {
			$this->status->started($dryRun);
		} catch (\Throwable $exception) {
			$this->lockingProvider->releaseLock(AppConstants::LOCK_PATH, ILockingProvider::LOCK_EXCLUSIVE);
			throw $exception;
		}
	}

	/**
	 * The export of a run, from the Paperless of the run: the active documents, then the trash, then
	 * the documents that Paperless no longer lists. With $document, the run of that document alone
	 * takes its way through the export, and only that.
	 *
	 * ExportPlanner plans what the run does with each document, and ExportExecutor applies it, or
	 * reports it in a dry-run, so that a dry-run shows the changes of a run with the same settings.
	 *
	 * @param array<string, mixed>|null $document
	 */
	private function syncExports(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report, ?array $document = null): void {
		$read = $this->readForExport($paperless, $config, $report, $document);
		$documents = array_values(array_filter(
			$read['documents'],
			/** @param array<string, mixed> $document */
			static fn (array $document): bool => !isset($read['held'][self::idOf($document)]),
		));
		$missing = $this->exportArchive($paperless, $config, $report, $read, $documents, array_fill_keys(array_keys($read['held']), false));
		if ($read['trash'] !== null) {
			$this->checkInvisibleTrash($config, $report, $missing, count($read['trash']));
		}
	}

	/**
	 * What the export of a run reads from Paperless, once for the archives of all users: the
	 * documents, the trash unless it is the run of one document, whether both lists are complete,
	 * the path of each document, which documents the settings leave out, the names of the tags,
	 * and the metadata next to the archive, if the run writes it. A tag to mirror that Paperless
	 * doesn't have fails the run here, before a copy moves, and so does a saved view that the run
	 * can't follow.
	 *
	 * @param array<string, mixed>|null $document
	 * @param array<string, string>|null $users the users of Paperless, when the run has them already
	 * @return ExportRead
	 */
	private function readForExport(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report, ?array $document, ?array $users = null): array {
		$single = $document !== null;
		// The metadata next to the archive, which a dry-run leaves as it is, holds the notes and names the custom fields.
		$writesMetadata = $config->writeMetadata && !$report->dryRun;
		$documentScan = $single ? new PaperlessScan([$document], true, 1) : $paperless->documents($writesMetadata, $config->sharedDocuments());
		$trashScan = $single ? new PaperlessScan([], true, 0) : $paperless->trash();
		$documentsComplete = $this->checkScan($report, 'documents', $documentScan);
		$trashComplete = $this->checkScan($report, 'trashed documents', $trashScan);
		$correspondents = $paperless->correspondents();
		$documentTypes = $paperless->documentTypes();
		$storagePathList = $paperless->storagePaths();
		$tags = $paperless->tags();
		[$users, $customFields, $writesMetadata, $followedFields] = $this->templateLists($paperless, $config, $writesMetadata ? $report : null, $users, $storagePathList['templates']);
		$config = $config->withPathTemplate($followedFields->template);
		$storagePaths = $this->pathTemplate->storagePaths($config, $storagePathList['names'], $storagePathList['templates'], $customFields);
		$followed = FollowedTags::of($config, $this->configService->knownTags(), $tags['names']);
		$listed = ['tags' => $tags['names'], 'correspondents' => $correspondents, 'document types' => $documentTypes, 'storage paths' => $storagePathList['names']];
		$only = $single ? array_map(self::idOf(...), $documentScan->documents) : null;
		$view = MirroredView::read($config, $paperless, $this->configService->knownView(), $listed, $only);
		$filter = self::filter($followed, $tags['inbox'], $view);
		$held = [];
		if ($followed->gone[FollowedTags::EXCLUDED] !== []) {
			$withoutCopy = array_diff_key(self::byId($documentScan->documents), $this->copied($config));
			$held = array_filter($withoutCopy, /** @param array<string, mixed> $document */ static fn (array $document): bool => !$filter->excludes($document));
			// When every document has a copy, the tag kept none out, so nothing has to wait.
			if ($withoutCopy === [] && !$single && $documentsComplete) {
				$followed = $followed->withoutGoneExcludedTags();
			}
		}
		$this->followRenamedFields($followedFields, $report);
		$this->followTags($followed, $report, $single, count($held));
		if ($view !== null) {
			$held += $this->followView($view, $config, $filter, $documentScan->documents, $report);
		}
		$userTags = UserTags::of($followed->config);
		$userViews = UserViews::read($userTags, $paperless, $this->configService->knownUserViews(), $listed, $only);
		if (!$report->dryRun) {
			$this->configService->keepUserViews($userViews->followed());
		}
		$report->activeDocuments = count($documentScan->documents);
		$report->trashedDocuments = count($trashScan->documents);
		$this->noticeOfUnsupportedStoragePaths($report, $storagePaths->unsupported(array_values(array_filter(
			$documentScan->documents,
			/** @param array<string, mixed> $document */
			static fn (array $document): bool => !$filter->excludes($document),
		))));
		$pathOf = /** @param array<string, mixed> $document */ fn (array $document): string => $this->pathTemplate->render($storagePaths->configOf($config, $document), $document, $correspondents, $documentTypes, $storagePaths->names, $tags['names'], $users, $customFields);

		return [
			'documents' => $documentScan->documents,
			'trash' => $single ? null : $trashScan->documents,
			'complete' => $documentsComplete && $trashComplete,
			'held' => $held,
			'pathOf' => $pathOf,
			'filter' => $filter,
			// The files of the newest versions, which a run reads once for the archives of all users.
			'versions' => new FileVersions($paperless),
			'sidecars' => $writesMetadata
				? fn (SyncConfig $archive, SyncReport $archiveReport, string $archiveRoot): ?MetadataSidecars => $this->sidecars($archive, $archiveReport, $archiveRoot, $correspondents, $documentTypes, $storagePaths->names, $tags['names'], $customFields)
				: null,
			'tagNames' => $tags['names'],
			'followed' => $followed,
			'userTags' => $userTags,
			'userViews' => $userViews,
			'unknownTags' => $userTags->unknown($followed->names, $followed->gone[FollowedTags::USERS]),
		];
	}

	/**
	 * The export into the archive of the target user of $config, with what readForExport() read: the
	 * plan of $documents, of the documents of other users in $others, of the trash and of the
	 * documents that Paperless no longer lists, which ExportExecutor applies. The answer is the
	 * number of exported documents that the plan counted as missing without seeing them in the
	 * trash.
	 *
	 * @param ExportRead $read
	 * @param list<array<string, mixed>> $documents
	 * @param array<int, bool> $others as ExportPlanner::plan() takes them
	 */
	private function exportArchive(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report, array $read, array $documents, array $others = []): int {
		$single = $read['trash'] === null;
		$archiveRoot = Paths::join($config->basePath, $config->archiveFolder);
		// The run reads the state of every export once, and writes only the values that change.
		$states = new ExportStates($this->state, $config->targetUser);
		$batch = new SyncBatch($config->batchSize);
		$sidecars = $read['sidecars'] !== null ? ($read['sidecars'])($config, $report, $archiveRoot) : null;
		// The run of one document gives no sign of life, which would make an interrupted run look active.
		$heartbeat = $single ? static function (): void {
		} : $this->status->heartbeat(...);
		$planner = new ExportPlanner(
			$config,
			$states,
			$batch,
			new TargetFiles($this->storage, $config->targetUser),
			$paperless,
			$read['versions'],
			$read['pathOf'],
			$read['filter'],
			$this->timeZones,
			$this->timeFactory,
			$archiveRoot,
			$heartbeat,
		);
		$archiveTags = $config->nextcloudTags ? $this->systemTags->forRun($config, $report, $read['tagNames'], $heartbeat) : null;
		$executor = new ExportExecutor($config, $report, $states, $batch, $this->storage, $paperless, $this->logger, $this->timeFactory, $archiveRoot, $sidecars, $archiveTags);
		foreach ($planner->plan($documents, $read['trash'], $read['complete'], $others) as $action) {
			$executor->apply($action);
		}
		// The metadata of a run of one document ends as well: the state of the export knows every document.
		$sidecars?->finish($states);
		// The tags of Nextcloud follow those of Paperless; only a run of the whole archive sees every tag
		// that a file of the app still has.
		$archiveTags?->finish(!$single);
		$leaving = $planner->leavingOverSeveralRuns();
		if ($leaving > 0) {
			$report->notice(SyncReport::TYPE_COPIES_GO, "COPIES GO ({$leaving}): the settings or Paperless no longer give the archive their documents. They go to the trash bin of their user in Nextcloud, at most {$config->batchSize} in each run.", ['count' => $leaving, 'limit' => $config->batchSize]);
		}

		return $planner->missingActive();
	}

	/**
	 * Per-user ownership: the inbox and the archive of every user of Nextcloud who gets documents,
	 * below the same base folder of each, each with a batch, a report and entries in the activity
	 * stream and the notifications of their own; the report of the run takes in the report of
	 * each user. A document goes to the archive of the user whose user of Paperless owns it, or
	 * else to that of the target user, with the documents that Paperless shares also to the archive
	 * of every user whose user of Paperless may view it, and its copy leaves every other archive,
	 * also one of a user who gets no documents now, such as after they left the group of the
	 * setting. The run reads Paperless once for all of them.
	 *
	 * An archive that Nextcloud can't reach, such as that of a user without a writable base
	 * folder, is an error of the run, and the documents that it would get stay where their copies
	 * are until a run reaches it. So does a document whose owner Paperless didn't list.
	 *
	 * A user with tags gets every document with one of their tags, also in single ownership, in
	 * which the target user gets every document: an archive without an inbox, unless they get the
	 * documents of their user of Paperless too. The run also reaches the archives that the tags
	 * filled before, so that the copies of a user leave once their line has gone.
	 *
	 * @param array<string, mixed>|null $document the document of a run of one document, which reaches only the archives that get it or have a copy of it
	 */
	private function syncUsers(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report, string $author, ?array $document = null): void {
		[$owners, $users] = $config->perUser() ? $this->owners($paperless, $config, $report) : [new Owners($config->targetUser, [], single: true), null];
		$getting = $owners->users();
		$tagged = UserTags::of($config)->users();
		$receiving = array_values(array_unique([...$getting, ...$tagged]));
		// Per-user ownership reaches every archive with copies, single ownership those that the tags filled.
		$former = $config->perUser() ? $this->state->exportOwners() : array_intersect($this->state->exportOwners(), $this->configService->tagArchives());
		$documentId = $document !== null ? self::idOf($document) : 0;
		// The tags of the document decide whether a user with tags gets it, which the run reads later.
		$readers = $document !== null ? [...self::archivesOf($owners, $config, $document)['users'], ...$tagged] : [];
		// PHP turns the ID of a user into a number as a key when it is digits, as Nextcloud allows,
		// so a key of $archives and $reports is a string again before the run passes it on.
		/** @var array<array-key, SyncConfig> $archives the archives that the run reaches, by the IDs of their users */
		$archives = [];
		/** @var array<array-key, SyncReport> $reports */
		$reports = [];
		if ($document === null) {
			// The report of the run takes over those of the users at its end only.
			$this->status->follow(static function () use (&$reports): int {
				$changes = 0;
				foreach ($reports as $userReport) {
					$changes += $userReport->changes();
				}

				return $changes;
			});
		}
		try {
			foreach ([...$receiving, ...array_diff($former, $receiving)] as $user) {
				$gets = in_array($user, $receiving, true);
				// A user who is gone took their files along, and a run of one document reaches only
				// the archives that get it or have a copy of it.
				if ((!$gets && !$this->ownerMapping->exists($user))
					|| ($document !== null && !in_array($user, $readers, true) && $this->state->findExport($user, $documentId) === null)) {
					continue;
				}
				$reports[$user] = new SyncReport($report->dryRun, $report->startedAt);
				$archive = $config->withTargetUser($user, in_array($user, $getting, true));
				try {
					// The run tested and prepared the folders of the target user already.
					if ($user !== $config->targetUser) {
						$this->storage->test($user, $config->basePath);
						if ($gets && !$report->dryRun) {
							$this->storage->prepare($archive);
						}
					}
					$archives[$user] = $archive;
				} catch (\Throwable $exception) {
					$reports[$user]->error(new RunError('Archive of %1$s: %2$s Its documents wait until Nextcloud can store them.', [$user, RunError::of($exception)]));
				}
			}
			if ($document === null && $config->inboxEnabled) {
				// The uploads that wait hold the documents of the account for the files of every other
				// user, also those that an inbox of this run sent before.
				$waiting = $config->perUser() ? WaitingUploads::owners($this->state, $config, $owners, $this->now(), false) : [];
				$lists = $this->uploadLists($paperless);
				foreach (array_intersect_key($archives, array_flip($getting)) as $user => $archive) {
					$own = $owners->paperlessUserOf((string)$user);
					$scope = $config->perUser() ? new PerUserScope($owners, (string)$user, WaitingUploads::held($waiting, $paperless, $own)) : null;
					$this->syncInbox($paperless, $archive, $reports[$user], $lists, $scope);
					if ($own !== null && $reports[$user]->importsSubmitted > 0) {
						$waiting[$own] = true;
					}
				}
				$this->keepUploadLists($lists, $config, $report);
			}
			// The scheduled runs settle the records of the uploads before they route the documents,
			// so that a document that an upload created reaches its user in the same run; the run of
			// one document leaves that to them.
			$settlement = $config->perUser() && $document === null ? new UploadSettlement($paperless, $this->state, $owners, $this->logger, $this->timeFactory, $this->status->heartbeat(...), $report->dryRun) : null;
			// The documents of the account that a user's upload may have made wait for their owner, in
			// every run of per-user ownership.
			$waitingDocuments = $config->perUser() ? new WaitingDocuments($this->state, $owners, $this->now()) : null;
			if ($config->exportEnabled) {
				// The run of one document holds the documents of the account while any upload may have created one.
				$held = $this->heldOwner($paperless, $config, $owners, $waitingDocuments, $document !== null);
				if ($held !== false) {
					// The archives that the tags fill are kept before a copy moves, also by a run of one
					// document or one that fails later, so that a later run reaches them once their line is gone.
					if (!$report->dryRun) {
						$this->addTagArchives($tagged);
					}
					$read = $this->readForExport($paperless, $config, $report, $document, $users);
					if ($settlement !== null) {
						$held = $settlement->settle($report, $reports, $read['documents']) ? $paperless->accountId() ?? false : $this->heldOwner($paperless, $config, $owners, $waitingDocuments);
					}
					if ($held !== false) {
						$this->exportArchives($paperless, $config, $report, $read, $owners, $archives, $reports, $held, $waitingDocuments, $document === null);
						if ($document === null && !$report->dryRun) {
							$this->keepTagArchives($config, $tagged);
							// In per-user ownership, the notes end only after a scheduled run that held
							// with a row every document of the account that they catch: one whose lists
							// are complete, while no upload holds the documents of the account, and
							// that listed none without its owner whose name a note may give.
							if ($waitingDocuments !== null && $held === null && $read['complete'] && $waitingDocuments->sure()) {
								UploadNotes::end($this->state, $this->now());
							}
						}
					}
				} elseif ($settlement !== null) {
					// The records still end, and give a document its owner that is the upload's for sure.
					$settlement->settle($report, $reports);
				}
				if ($held === false) {
					$report->error(new RunError('Paperless did not name its account, which per-user ownership needs while an upload or a document of the account waits for its owner, so the export waits until it has it: in Paperless, under Users & Groups, give the account the permission View for UI Settings.'));
				}
			} elseif ($settlement !== null) {
				$settlement->settle($report, $reports);
			}
		} finally {
			foreach ($reports as $key => $userReport) {
				$user = (string)$key;
				$archive = $config->withTargetUser($user);
				$this->activity->publish($archive, $userReport, $author);
				$this->notifications->publishImports($archive, $userReport);
				$report->absorb($userReport, $user);
			}
		}
	}

	/**
	 * The export of per-user ownership into each archive that the run reaches: the documents that
	 * the user gets, and the others, of which those that another archive takes leave it.
	 *
	 * The documents of the user of Paperless $held, the account of the app while an upload waits
	 * for its owner, stay where their copies are, as WaitingUploads explains, and so do the
	 * documents of the account that $waiting holds, as WaitingDocuments explains, before the tags
	 * could give them to a user. Those whose permissions the run can't read go to their owner and
	 * stay in every archive that has them, and the report says how many there are.
	 *
	 * @param ExportRead $read
	 * @param array<array-key, SyncConfig> $archives the archives that the run reaches, by the IDs of their users, which PHP turns into numbers when they are digits
	 * @param array<array-key, SyncReport> $reports
	 * @param bool $scheduled whether it is a scheduled run, which reads every document, or the run of one document
	 */
	private function exportArchives(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report, array $read, Owners $owners, array $archives, array $reports, ?int $held, ?WaitingDocuments $waiting, bool $scheduled): void {
		// A user whose line names a tag that Paperless doesn't have keeps the copies that they have,
		// as an archive that Nextcloud can't reach does, rather than lose those of a deleted tag, and
		// so does one with a saved view that the run can't follow.
		$unsure = array_fill_keys(array_keys($read['unknownTags']), true);
		foreach ($read['userTags']->users() as $user) {
			$failure = $read['userViews']->failure($read['userTags']->viewsOf($user));
			if ($failure !== null) {
				$unsure[$user] = true;
				unset($archives[$user]);
				($reports[$user] ?? $report)->error(new RunError('Archive of %1$s: %2$s', [$user, $failure], FollowedTags::USERS));
			}
		}
		foreach ($read['unknownTags'] as $user => $names) {
			unset($archives[$user]);
			$gone = array_uintersect($names, $read['followed']->gone[FollowedTags::USERS], static fn (string $left, string $right): int => mb_strtolower($left) <=> mb_strtolower($right));
			($reports[$user] ?? $report)->error($gone !== []
				? new RunError('Archive of %1$s: Paperless no longer shows the tag %2$s, which "Tags that a user may see" names for them, so their copies stay as they are. If the tag was deleted, remove it from their row and save; a new tag of the same name can be added after that.', [(string)$user, self::quoted($gone)])
				: new RunError('Archive of %1$s: Paperless has no tag named %2$s, which "Tags that a user may see" names for them, so their copies stay as they are until the line or Paperless names the tag.', [(string)$user, self::quoted($names)]));
		}
		/** @var array<int, array{users: list<string>, leaves: bool, taken: bool, keeps: list<string>}> $routes the users of each document, none for one that the run holds, whether its copy leaves every other archive, whether an archive that the run reaches takes it, and the archives that it doesn't leave */
		$routes = [];
		$mine = array_fill_keys(array_keys($archives), []);
		$reached = array_keys($archives);
		$unknown = 0;
		// The account of the app is the held owner while an upload waits; otherwise the run asks for
		// it only while a note or a row may hold one of its documents.
		$account = $held ?? ($waiting?->catches() === true ? $waiting->account($paperless) : null);
		$waits = $waiting !== null && $account !== null ? $waiting->hold($read['documents'], $read['trash'], $account, $held, $scheduled, $read['complete'], $report, $reports) : [];
		foreach ($read['documents'] as $document) {
			$documentId = self::idOf($document);
			// A document without a valid ID fails the export of the target user, as in single ownership.
			// Without a held owner ($held null), no owner equals it.
			$route = match (true) {
				$documentId <= 0 => ['users' => [$config->targetUser], 'known' => true],
				isset($waits[$documentId]) || isset($read['held'][$documentId]) => ['users' => [], 'known' => false],
				is_numeric($document['owner'] ?? null) && (int)$document['owner'] === $held => ['users' => [], 'known' => false],
				default => self::withTags(self::archivesOf($owners, $config, $document), $read['userTags'], $read['userViews'], $config->targetUser, $document, $read['followed']->names, $unsure),
			};
			if ($route['users'] === []) {
				$report->documentHeld();
			} elseif (!$route['known']) {
				++$unknown;
			}
			if ($documentId > 0) {
				// A copy leaves an archive only once an archive that the run reaches takes the document.
				$taken = array_intersect($route['users'], $reached) !== [];
				$routes[$documentId] = ['users' => $route['users'], 'leaves' => $route['known'] && $taken && !($route['waits'] ?? false), 'taken' => $taken, 'keeps' => $route['keeps'] ?? []];
			}
			foreach ($route['users'] as $user) {
				if (isset($archives[$user])) {
					$mine[$user][] = $document;
				}
			}
		}
		if ($unknown > 0) {
			$report->error(new RunError('Paperless did not say who may view %s documents, so only their owners get them, and their copies stay in every archive that has them. Check that no proxy changes the answers of Paperless.', [(string)$unknown]));
		}
		$missing = 0;
		foreach ($archives as $key => $archive) {
			$user = (string)$key;
			$others = [];
			// Only the tags decide for a user with tags, also for a document whose viewers Paperless didn't name.
			$restricted = $read['userTags']->restricts($user);
			$staying = $this->stayingForViews($user, $read, $mine[$user], $reports[$user]);
			foreach ($routes as $documentId => $route) {
				if (!in_array($user, $route['users'], true)) {
					$others[$documentId] = $restricted ? $route['taken'] && !isset($staying[$documentId]) : $route['leaves'] && !in_array($user, $route['keeps'], true);
				}
			}
			$missing += $this->exportArchive($paperless, $archive, $reports[$user], $read, $mine[$user], $others);
		}
		if ($read['trash'] !== null) {
			$this->checkInvisibleTrash($config, $report, $missing, count($read['trash']));
		}
	}

	/**
	 * The documents whose copies stay with a user although no tag and no saved view of theirs gives them
	 * to the user any more, by their IDs, as a view may not have shown all of its documents
	 * (MirroredView::staying()). A document that the settings keep out of every archive goes all the
	 * same, and when Paperless fails to say which are sure, all of them stay.
	 *
	 * @param ExportRead $read
	 * @param list<array<string, mixed>> $mine the documents that the user gets
	 * @return array<int, mixed>
	 */
	private function stayingForViews(string $user, array $read, array $mine, SyncReport $report): array {
		$views = $read['userViews']->following($read['userTags']->viewsOf($user));
		if ($views === []) {
			return [];
		}
		$copied = array_fill_keys($this->copiesOf($user), true);
		$leftOut = array_filter(
			array_diff_key(array_intersect_key(self::byId($read['documents']), $copied), self::byId($mine)),
			/** @param array<string, mixed> $document */
			static fn (array $document): bool => !$read['filter']->excludes($document),
		);
		$ids = [];
		foreach ($views as $view) {
			try {
				$staying = $view->staying(array_keys($leftOut));
			} catch (\Throwable $exception) {
				$report->error(new RunError('Archive of %1$s: %2$s', [$user, RunError::of($exception)], FollowedTags::USERS));

				return $leftOut;
			}
			self::noticeOfStayingCopies($view, $staying, $report);
			$ids += $staying['ids'];
		}

		return $ids;
	}

	/**
	 * The user of Paperless whose documents the export of a run of per-user ownership holds, while
	 * an upload of the inbox or of Send to Paperless waits for its owner, as WaitingUploads explains:
	 * their copies stay where they are. Null holds nothing; false holds every document, when
	 * Paperless doesn't name its account, also while a note or a row of $waiting may hold a
	 * document of the account (WaitingDocuments), which the run can't tell without it. $watched holds
	 * them also for a record that only the look of the scheduled runs follows.
	 */
	private function heldOwner(PaperlessClientInterface $paperless, SyncConfig $config, Owners $owners, ?WaitingDocuments $waiting, bool $watched = false): int|false|null {
		$held = WaitingUploads::held(WaitingUploads::owners($this->state, $config, $owners, $this->now(), $watched), $paperless);

		return $held === null && $waiting?->catches() === true && $waiting->account($paperless) === null ? false : $held;
	}

	/**
	 * The owners of per-user ownership, from the users of Paperless, which a run without them would
	 * give to the wrong users, so it fails, with the permission that its token may lack; with the
	 * documents that Paperless shares, so it does without the groups and the ID of the account.
	 *
	 * A user with a new name in Paperless keeps their archive, which the report says, and one whose
	 * user of Nextcloud isn't clear any more is an error of the run, whose documents wait.
	 *
	 * @return array{Owners, array<string, string>} the owners and the names of the users of Paperless by their IDs
	 */
	private function owners(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report): array {
		try {
			$users = $paperless->users();
		} catch (RuntimeException $exception) {
			throw new RunException('Paperless did not list its users, which per-user ownership needs to give each document to the user who owns it; the user of the API token needs the permission to view users: %s', [RunError::of($exception)], $exception);
		}
		try {
			$groups = $config->sharedDocuments() ? $paperless->groupMembers() : [];
		} catch (RuntimeException $exception) {
			throw new RunException('Paperless did not list its groups, which the documents that it shares need to find who may view each through a group; the user of the API token needs the permission to view groups: %s', [RunError::of($exception)], $exception);
		}

		// The account may view the documents so that a run can read them, which is no reason to give
		// the user of Nextcloud of the same name a copy of each.
		$account = $config->sharedDocuments() ? $paperless->accountId() : null;
		if ($config->sharedDocuments() && $account === null) {
			throw new RunException('Paperless did not name its account, which the documents that it shares need, as the account gets no copy of what it may view: in Paperless, under Users & Groups, give the account the permission View for UI Settings.');
		}

		$owners = $this->ownerMapping->owners($config, $users, $groups, $account, $this->configService->knownUsers());
		foreach ($owners->renamed as $rename) {
			$report->notice(SyncReport::TYPE_USER_RENAMED, "USER RENAMED: Paperless renamed the user {$rename['from']} to {$rename['to']}, whose documents go to {$rename['user']} as before. \"Paperless users with another Nextcloud ID\" names them by the new name.", $rename);
		}
		foreach ($owners->unclear() as $id => $route) {
			$user = $owners->known[$id]['user'] ?? '';
			$report->error(new RunError('Paperless renamed its user %1$s to %2$s. Their documents went to %3$s so far, and Nextcloud has another user %2$s, so a run can\'t tell whose they are now. They stay where their copies are until a line of "Paperless users with another Nextcloud ID" says it, such as %4$s.', [$route['detail'], $route['name'], $user, "{$route['name']} = {$user}"]));
		}
		if (!$report->dryRun) {
			$this->configService->keepUsers($config->userMap, $owners);
		}

		return [$owners, $users];
	}

	/**
	 * The user of Nextcloud whose archive gets a document, as Owners::userOf() says, or null when
	 * Paperless named no owner field at all, so that the run holds the document rather than give it
	 * to the target user; in single ownership, the target user, whoever owns it.
	 *
	 * @param array<string, mixed> $document
	 */
	private static function ownerOf(Owners $owners, array $document): ?string {
		return $owners->single || array_key_exists('owner', $document) ? $owners->userOf($document['owner'] ?? null) : null;
	}

	/**
	 * The archives of a document with the tags of the users: a user with tags gets it when it has
	 * one of their tags, or one of their saved views shows it, whoever owns it or may view it, and else not, also when they own it, so
	 * that the target user, who has no tags, takes it then, as one whose owner has no user of
	 * Nextcloud. A document that the run holds stays where its copies are.
	 *
	 * While Paperless lacks a tag or a view of the owner's line, the run can't tell whether a document without
	 * the other tags belongs to it: the document waits where its copies are, as one of an archive
	 * that Nextcloud can't reach, and only the other users who get it anyway get a copy.
	 *
	 * @param array{users: list<string>, known: bool, keeps?: list<string>} $route
	 * @param array<string, mixed> $document
	 * @param array<string, string> $tagNames the names of the tags of Paperless, by their IDs
	 * @param array<array-key, true> $unsure the users of whose tags or saved views Paperless lacks one
	 * @return array{users: list<string>, known: bool, waits?: bool, keeps?: list<string>}
	 */
	private static function withTags(array $route, UserTags $tags, UserViews $views, string $targetUser, array $document, array $tagNames, array $unsure): array {
		if ($route['users'] === []) {
			return $route;
		}
		$users = array_filter($route['users'], static fn (string $user): bool => !$tags->restricts($user));
		$owner = $route['users'][0];
		$waits = false;
		if (!$tags->allows($owner, $document, $tagNames, $views)) {
			$waits = isset($unsure[$owner]);
			if (!$waits) {
				$users[] = $targetUser;
			}
		}
		foreach ($tags->users() as $user) {
			if ($tags->allows($user, $document, $tagNames, $views)) {
				$users[] = $user;
			}
		}

		return ['users' => array_values(array_unique($users)), 'waits' => $waits] + $route;
	}

	/**
	 * Keeps the users whose archives the tags filled, after a run that reached every archive: those
	 * with tags now, and in single ownership also those whose copies are still there, such as when
	 * Nextcloud couldn't reach their archive, so that a later run takes them. Per-user ownership
	 * reaches every archive with copies anyway.
	 *
	 * @param list<string> $tagged the users with tags
	 */
	private function keepTagArchives(SyncConfig $config, array $tagged): void {
		$before = $this->configService->tagArchives();
		$kept = array_values(array_unique($config->perUser() ? $tagged : [...$tagged, ...array_intersect($before, $this->state->exportOwners())]));
		if ($kept !== $before) {
			$this->configService->keepTagArchives($kept);
		}
	}

	/**
	 * Adds the users with tags to the archives that the tags filled, before a copy moves into one.
	 *
	 * @param list<string> $tagged the users with tags
	 */
	private function addTagArchives(array $tagged): void {
		$before = $this->configService->tagArchives();
		$kept = array_values(array_unique([...$before, ...$tagged]));
		if ($kept !== $before) {
			$this->configService->keepTagArchives($kept);
		}
	}

	/**
	 * Whether a run goes through the archive of each user: in per-user ownership, and with users
	 * who get the documents with their tags, or got them, until their copies are gone.
	 */
	private function separateArchives(SyncConfig $config): bool {
		return $config->perUser() || UserTags::of($config)->users() !== [] || $this->configService->tagArchives() !== [];
	}

	/**
	 * The users of Nextcloud whose archives get a document, none for one that the run holds, and
	 * whether the run knows them all: its owner's, as ownerOf() says, and with the documents that
	 * Paperless shares, that of every user of Nextcloud whose user of Paperless may view it. When
	 * its permissions don't say who may view it, the run knows only its owner. A viewer whose user of
	 * Nextcloud isn't clear since a new name in Paperless keeps the copy that they have, in keeps.
	 *
	 * @param array<string, mixed> $document
	 * @return array{users: list<string>, known: bool, keeps?: list<string>}
	 */
	private static function archivesOf(Owners $owners, SyncConfig $config, array $document): array {
		$owner = self::ownerOf($owners, $document);
		if ($owner === null) {
			return ['users' => [], 'known' => false];
		}
		if (!$config->sharedDocuments()) {
			return ['users' => [$owner], 'known' => true];
		}
		$permissions = DocumentPermissions::of($document);
		$viewers = $permissions !== null ? $owners->viewersOf($permissions) : null;
		if ($viewers === null) {
			return ['users' => [$owner], 'known' => false];
		}

		$users = array_filter(array_column($viewers, 'user'), static fn (?string $user): bool => $user !== null);

		return ['users' => array_values(array_unique([$owner, ...$users])), 'known' => true, 'keeps' => $owners->waiting(array_column($viewers, 'id'))];
	}

	/**
	 * The metadata next to the archive for a run. An index that Nextcloud can't read is an error of
	 * the run, which then leaves the metadata as it is: the next run tries again.
	 *
	 * @param array<string, string> $correspondents
	 * @param array<string, string> $documentTypes
	 * @param array<string, string> $storagePaths
	 * @param array<string, string> $tagNames
	 * @param array<string, array{name: string, type: string, options: array<string, string>}> $customFields
	 */
	private function sidecars(SyncConfig $config, SyncReport $report, string $archiveRoot, array $correspondents, array $documentTypes, array $storagePaths, array $tagNames, array $customFields): ?MetadataSidecars {
		try {
			return new MetadataSidecars(
				$this->storage, $config, $report, $archiveRoot, $correspondents, $documentTypes, $storagePaths, $tagNames, $customFields,
				fn (\Throwable $exception): bool => SyncErrors::archiveFailed($exception, $this->storage, $config->targetUser, $archiveRoot),
			);
		} catch (\Throwable $exception) {
			$report->error(new RunError('Metadata index: %s', [RunError::of($exception)]), null, Paths::join($archiveRoot, MetadataSidecars::FOLDER, MetadataSidecars::INDEX));

			return null;
		}
	}

	/**
	 * Paperless lists in its trash only the documents that the account of the app owns and those
	 * without an owner, unless it is a superuser. So documents of other owners that someone moved
	 * to the trash look gone without the trash: they reach the deleted folder only after the
	 * missing scans, or, with permanent and direct deletion both on, are deleted then, although
	 * they can still be restored in Paperless. A dry-run, which an administrator reads before
	 * turning the schedule on, says so when documents go missing while the trash lists none.
	 */
	private function checkInvisibleTrash(SyncConfig $config, SyncReport $report, int $missing, int $trashed): void {
		if (!$report->dryRun || $missing === 0 || $trashed > 0 || $config->trashMode !== 'move') {
			return;
		}
		$deletes = $config->permanentDelete && $config->allowDirectDelete;
		$fate = $deletes
			? "their copies are deleted after the required missing scans ({$config->missingGraceRuns} in a row), although the documents can still be restored in Paperless"
			: "their copies move to the deleted folder only after the required missing scans ({$config->missingGraceRuns} in a row), as those of documents deleted without the trash do";
		$report->notice(SyncReport::TYPE_TRASH_EMPTY, "TRASH EMPTY: documents of the archive are gone from Paperless ({$missing}), and its trash lists none. Paperless shows in its trash only the documents that the account of the app owns and those without an owner. Documents in the trash of other owners count as missing: {$fate}. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.", [
			'missing' => $missing,
			'scans' => $config->missingGraceRuns,
			'deletes' => $deletes ? 1 : 0,
		]);
	}

	/**
	 * Names the storage paths of Paperless whose templates the archive can't follow, once in a
	 * run: the documents of each go where the path template puts them.
	 *
	 * @param list<string> $names
	 */
	private function noticeOfUnsupportedStoragePaths(SyncReport $report, array $names): void {
		if ($names === []) {
			return;
		}
		$list = implode(', ', $names);
		$paths = count($names) === 1
			? "The archive can't follow the storage path {$list} of Paperless, which uses logic of Jinja, a filter or a variable that the path template doesn't know, or a custom field that Paperless doesn't have, or which the account of the app can't see, so its documents go where the archive path template puts them."
			: "The archive can't follow the storage paths {$list} of Paperless, which use logic of Jinja, a filter or a variable that the path template doesn't know, or a custom field that Paperless doesn't have, or which the account of the app can't see, so their documents go where the archive path template puts them.";
		$report->notice(SyncReport::TYPE_STORAGE_PATHS_UNSUPPORTED, "STORAGE PATHS NOT FOLLOWED: {$paths}", [
			'names' => $list,
			'count' => count($names),
		]);
	}

	/**
	 * The paths that the newest documents of Paperless would have in the archive with $config, such
	 * as the settings of the page before they are saved, relative to the archive folder, for the
	 * preview of the path template; skipped is whether a run leaves the document out, as one of
	 * the inbox, with an excluded tag, without a tag to mirror or outside the saved view. The storage paths of the other
	 * documents whose templates the archive can't follow come with them, as a run names them. It
	 * reads Paperless, through the connection of $config, and nothing else, and changes nothing.
	 *
	 * @return array{paths: list<array{id: int, title: string, path: string, skipped: bool}>, unsupportedStoragePaths: list<string>}
	 * @throws InvalidArgumentException when Paperless lacks a custom field of the template or a tag to mirror
	 */
	public function previewPaths(SyncConfig $config, int $count): array {
		$paperless = $this->clients->connect($this->configService->connection($config));
		$documents = $paperless->newestDocuments($count);
		$correspondents = $paperless->correspondents();
		$documentTypes = $paperless->documentTypes();
		$storagePathList = $paperless->storagePaths();
		$tags = $paperless->tags();
		[$users, $customFields, , $followedFields] = $this->templateLists($paperless, $config, null, null, $storagePathList['templates']);
		$config = $config->withPathTemplate($followedFields->template);
		$storagePaths = $this->pathTemplate->storagePaths($config, $storagePathList['names'], $storagePathList['templates'], $customFields);
		$filter = self::filter(FollowedTags::of($config, $this->configService->knownTags(), $tags['names']), $tags['inbox'], MirroredView::read($config, $paperless, $this->configService->knownView(), [
			'tags' => $tags['names'],
			'correspondents' => $correspondents,
			'document types' => $documentTypes,
			'storage paths' => $storagePathList['names'],
		], array_map(self::idOf(...), $documents)));
		// The path of a document that has versions takes the extension of the newest one, as in a run.
		$versions = new FileVersions($paperless);
		$paths = [];
		$mirrored = [];
		foreach ($documents as $document) {
			// A document without a valid ID has no path; a run reports it as an error.
			$documentId = self::idOf($document);
			if ($documentId < 1) {
				continue;
			}
			$skipped = $filter->excludes($document);
			$paths[] = [
				'id' => $documentId,
				'title' => is_string($document['title'] ?? null) ? $document['title'] : '',
				'path' => $this->pathTemplate->render($storagePaths->configOf($config, $document), $versions->document($documentId, $document), $correspondents, $documentTypes, $storagePaths->names, $tags['names'], $users, $customFields),
				'skipped' => $skipped,
			];
			if (!$skipped) {
				$mirrored[] = $document;
			}
		}

		return ['paths' => $paths, 'unsupportedStoragePaths' => $storagePaths->unsupported($mirrored)];
	}

	/**
	 * The lists of Paperless that only some templates need, so that a run reads them only then: the
	 * users for {{ owner_username }} and the custom fields for {{ custom_fields.<name> }}, which the
	 * metadata next to the archive names as well, when the run writes it (with the report of the
	 * run in $metadata). A list that the template needs and Paperless refuses fails the run, with
	 * the permission that its token may lack, as does a custom field that Paperless doesn't have,
	 * before a path changes: the paths of every document would change without them. The metadata
	 * alone doesn't fail the run: it is an error of the run, which exports its documents and
	 * leaves the metadata to a run with the permission. The third value says whether the run
	 * writes the metadata, and the last one has the path template with the names that its custom
	 * fields have now, which a rename in Paperless changes. A run of per-user ownership has read the
	 * users already, in $users.
	 *
	 * With "Use the storage path of a document in Paperless", the templates of the storage paths
	 * that the archive may follow, of $storagePathTemplates, need these lists as the path template
	 * does.
	 *
	 * @param array<string, string>|null $users
	 * @param array<string, string> $storagePathTemplates the templates of the storage paths of Paperless, by their IDs
	 * @return array{array<string, string>, array<string, array{name: string, type: string, options: array<string, string>}>, bool, FollowedFields}
	 */
	private function templateLists(PaperlessClientInterface $paperless, SyncConfig $config, ?SyncReport $metadata = null, ?array $users = null, array $storagePathTemplates = []): array {
		$customFields = [];
		$followed = $this->pathTemplate->storagePathTemplates($config, $storagePathTemplates);
		$owner = $this->pathTemplate->usesOwner($config->pathTemplate);
		try {
			if ($users === null) {
				$users = $owner || array_filter($followed, $this->pathTemplate->usesOwner(...)) !== [] ? $paperless->users() : [];
			}
		} catch (RuntimeException $exception) {
			throw $owner
				? new RunException('Paperless did not list its users, which the archive path template needs for {{ owner_username }}; the user of the API token needs the permission to view users: %s', [RunError::of($exception)], $exception)
				: new RunException('Paperless did not list its users, which a storage path that the archive follows needs for {{ owner_username }}; the user of the API token needs the permission to view users: %s', [RunError::of($exception)], $exception);
		}
		$template = $this->pathTemplate->customFieldNames($config->pathTemplate) !== [];
		$storagePath = array_filter($followed, fn (string $followedTemplate): bool => $this->pathTemplate->customFieldNames($followedTemplate) !== []) !== [];
		$writesMetadata = $metadata !== null;
		try {
			if ($template || $storagePath || $writesMetadata) {
				$customFields = $paperless->customFields();
			}
		} catch (RuntimeException $exception) {
			if ($storagePath && !$template) {
				throw new RunException('Paperless did not list its custom fields, which a storage path that the archive follows uses; the user of the API token needs the permission to view custom fields: %s', [RunError::of($exception)], $exception);
			}
			if ($template || $metadata === null) {
				throw new RunException('Paperless did not list its custom fields, which the archive path template uses; the user of the API token needs the permission to view custom fields: %s', [RunError::of($exception)], $exception);
			}
			$metadata->error(new RunError('Metadata: Paperless did not list its custom fields, which the metadata next to the archive names, so the run writes no metadata; the user of the API token needs the permission to view custom fields: %s', [RunError::of($exception)]));
			$writesMetadata = false;
		}
		$followedFields = FollowedFields::of($this->pathTemplate, $config->pathTemplate, $this->configService->knownFields(), array_map(static fn (array $field): string => $field['name'], $customFields));
		$this->pathTemplate->requireCustomFields($followedFields->template, $customFields);

		return [$users, $customFields, $writesMetadata, $followedFields];
	}

	/**
	 * The documents that the settings leave out, with the tags that they name as Paperless has them
	 * now. A document that names an excluded tag which is gone by its ID alone, as only the account
	 * can't see the tag, stays out as well.
	 *
	 * @param list<string> $inbox the IDs of the inbox tags of Paperless
	 * @param MirroredView|null $view the saved view that the archive mirrors
	 * @throws InvalidSettingException when Paperless lacks a tag to mirror, or one is gone from it
	 */
	public static function filter(FollowedTags $followed, array $inbox, ?MirroredView $view = null): ExportFilter {
		$gone = $followed->gone[FollowedTags::INCLUDED];
		if ($gone !== []) {
			throw new InvalidSettingException('Paperless no longer shows the tag %s, which "Only mirror documents with these tags" names; a run would remove the copies of the documents that had it. If the tag was deleted, remove it from the list and save; a new tag of the same name can be added after that.', [self::quoted($gone)], FollowedTags::INCLUDED);
		}

		return new ExportFilter($followed->config, ['names' => $followed->names + $followed->hidden, 'inbox' => $inbox], $view);
	}

	/**
	 * Keeps the saved view as Paperless has it now, says its new name, and gives the documents that
	 * the view doesn't show but whose copies stay all the same, by their IDs: Paperless may have left
	 * them out of its answer, which MirroredView::staying() tells, and a notice says so.
	 *
	 * @param list<array<string, mixed>> $documents
	 * @return array<int, array<string, mixed>>
	 */
	private function followView(MirroredView $view, SyncConfig $config, ExportFilter $filter, array $documents, SyncReport $report): array {
		$name = $view->view->name;
		$known = $this->configService->knownView();
		if ($known !== null && $known['id'] === $view->view->id && !in_array($known['name'], ['', $name], true)) {
			$report->notice(SyncReport::TYPE_VIEW_RENAMED, "SAVED VIEW RENAMED: Paperless renamed the saved view {$known['name']} to {$name}, whose documents the archive mirrors as before.", ['from' => $known['name'], 'to' => $name]);
		}
		if (!$report->dryRun) {
			$this->configService->keepView($view->view);
		}
		$leftOut = array_filter(array_intersect_key(self::byId($documents), $this->copied($config)), /** @param array<string, mixed> $document */ static fn (array $document): bool => ($filter->reason($document)[0] ?? '') === ExportFilter::NOT_IN_VIEW);
		$staying = $view->staying(array_keys($leftOut));
		self::noticeOfStayingCopies($view, $staying, $report);

		return array_intersect_key($leftOut, $staying['ids']);
	}

	/**
	 * Says that copies stay although a saved view doesn't show their documents, and why.
	 *
	 * @param array{ids: array<int, true>, reason: string} $staying
	 */
	private static function noticeOfStayingCopies(MirroredView $view, array $staying, SyncReport $report): void {
		$name = $view->view->name;
		$count = count($staying['ids']);
		if ($count > 0) {
			$report->skipped += $count;
			$report->notice(SyncReport::TYPE_VIEW_COPIES_STAY, "COPIES STAY ({$count}): " . match ($staying['reason']) {
				MirroredView::EMPTY => "the saved view {$name} shows no document at all, and an empty view never empties the archive.",
				MirroredView::SEARCH => "the saved view {$name} doesn't show their documents, but the search of Paperless doesn't find them at all, as while Paperless builds its search index anew. If this lasts, run document_index reindex in Paperless.",
				default => "the list of the saved view {$name} came back incomplete or changed while the run read it.",
			}, ['name' => $name, 'count' => $count, 'reason' => $staying['reason']]);
		}
	}

	/**
	 * The documents that an archive has a copy of. While an excluded tag is gone, the run can't tell
	 * which of the others it kept out, so they wait; a document with a copy wasn't kept out and
	 * goes on as in every run.
	 *
	 * @return array<int, true>
	 */
	private function copied(SyncConfig $config): array {
		$copied = [];
		foreach ($this->separateArchives($config) ? $this->state->exportOwners() : [$config->targetUser] as $user) {
			$copied += array_fill_keys($this->copiesOf($user), true);
		}

		return $copied;
	}

	/** @return list<int> the documents that the archive of a user has a copy of */
	private function copiesOf(string $user): array {
		$ids = [];
		foreach ($this->state->allExports($user) as $entry) {
			if ((string)($entry['path'] ?? '') !== '') {
				$ids[] = (int)($entry['document_id'] ?? 0);
			}
		}

		return $ids;
	}

	/**
	 * The documents by their IDs; one without a valid ID, which fails the export in every run, stays out.
	 *
	 * @param list<array<string, mixed>> $documents
	 * @return array<int, array<string, mixed>>
	 */
	private static function byId(array $documents): array {
		$byId = [];
		foreach ($documents as $document) {
			$documentId = self::idOf($document);
			if ($documentId > 0) {
				$byId[$documentId] = $document;
			}
		}

		return $byId;
	}

	/**
	 * Keeps the tags of the settings as Paperless has them now, and says what became of them: a
	 * renamed tag in a notice, an excluded tag that is gone in an error with the number of the
	 * documents that wait, which stays until an administrator decides, and one that Paperless never
	 * had in a notice. A dry-run says the same and keeps nothing. The run of one document speaks of
	 * a tag that is gone only when its document waits.
	 */
	private function followTags(FollowedTags $followed, SyncReport $report, bool $single, int $waiting): void {
		$this->followRenamedTags($followed, $report);
		$gone = $followed->gone[FollowedTags::EXCLUDED];
		if ($gone !== [] && (!$single || $waiting > 0)) {
			$report->skipped += $waiting;
			$report->error(new RunError('Paperless no longer shows the tag %1$s, which "Additional excluded Paperless tags" names, so a run can\'t tell which documents it kept out of the archive. The documents without a copy wait (%2$s), and the copies stay up to date. If the tag was deleted, remove it from the list and save, and the documents follow; a new tag of the same name can be added after that.', [self::quoted($gone), (string)$waiting]));
		}
		if ($followed->missing !== [] && !$single) {
			$names = implode(', ', $followed->missing);
			$report->notice(SyncReport::TYPE_EXCLUDED_TAGS_MISSING, "EXCLUDED TAGS NOT FOUND: Paperless has no tag of these names, which \"Additional excluded Paperless tags\" names, so they keep no document out of the archive: {$names}. Correct the name, or create the tag in Paperless.", [
				'names' => $names,
				'count' => count($followed->missing),
			]);
		}
	}

	/** Keeps the custom fields of the path template by their IDs, and gives it the new names of the renamed ones, which the report says. A dry-run says it and keeps nothing. */
	private function followRenamedFields(FollowedFields $followed, SyncReport $report): void {
		foreach ($followed->renamed as $from => $to) {
			$report->notice(SyncReport::TYPE_FIELD_RENAMED, "FIELD RENAMED: Paperless renamed the custom field {$from} to {$to}, the archive path template takes the new name, and the files stay where they are.", ['from' => (string)$from, 'to' => $to]);
		}
		if (!$report->dryRun) {
			$this->configService->keepFields($followed);
		}
	}

	/** Keeps the tags of the settings by their IDs, and gives the settings the new names of the renamed ones, which the report says. A dry-run says it and keeps nothing. */
	private function followRenamedTags(FollowedTags $followed, SyncReport $report): void {
		foreach ($followed->renamed as $rename) {
			$label = match ($rename['setting']) {
				FollowedTags::EXCLUDED => 'Additional excluded Paperless tags',
				FollowedTags::INCLUDED => 'Only mirror documents with these tags',
				FollowedTags::INBOX => 'Tags for every import',
				default => 'Tags that a user may see',
			};
			$report->tagRenamed($rename['setting'], $rename['from'], $rename['to'], "which works as before in \"{$label}\"" . ($rename['named'] ? '.' : ', although a comma in its name keeps the setting from naming it. Give it a name without a comma.'), $rename['named']);
		}
		if (!$report->dryRun) {
			$this->configService->keepTags($followed);
		}
	}

	/** The lists of Paperless for the uploads of a run, with what an earlier upload and the settings know by its ID. */
	private function uploadLists(PaperlessClientInterface $paperless): UploadLists {
		return new UploadLists($paperless, $this->configService->uploadNames(), $this->configService->knownTags());
	}

	/**
	 * Keeps what the uploads of the run found. The export follows the tags of the settings
	 * through a rename, so with the export off, the inbox does it, once an upload read the tags.
	 */
	private function keepUploadLists(UploadLists $lists, SyncConfig $config, SyncReport $report): void {
		if (!$report->dryRun) {
			$this->configService->keepUploadNames($lists);
		}
		$listed = $lists->names[UploadLists::TAGS]->listed;
		if (!$config->exportEnabled && $listed !== null) {
			$this->followRenamedTags(FollowedTags::of($config, $this->configService->knownTags(), $listed), $report);
		}
	}

	/** @param array<array-key, string> $names */
	private static function quoted(array $names): string {
		return '"' . implode('", "', $names) . '"';
	}

	/**
	 * The ID of a document as Paperless listed it, or 0 for one without a valid ID.
	 *
	 * @param array<string, mixed> $document
	 */
	private static function idOf(array $document): int {
		return is_numeric($document['id'] ?? null) ? (int)$document['id'] : 0;
	}

	/** Reports and logs a scan that may have left documents out; returns whether the scan was complete. */
	private function checkScan(SyncReport $report, string $list, PaperlessScan $scan): bool {
		if ($scan->complete) {
			return true;
		}
		$received = count($scan->documents);
		$report->notice(SyncReport::TYPE_SCAN_INCOMPLETE, "SCAN INCOMPLETE: Paperless's list of {$list} came back incomplete or changed while the run read it ({$received} of {$scan->listed} received); no document counts as missing in this run.", [
			'list' => $list,
			'received' => $received,
			'listed' => $scan->listed,
		]);
		$this->logger->warning("Paperless's list of {list} came back incomplete or changed while the run read it ({received} of {listed} received), so no document counts as missing in this run.", [
			'list' => $list,
			'received' => $received,
			'listed' => $scan->listed,
		]);

		return false;
	}

	/**
	 * The inbox of a run: how the uploads of earlier runs ended, then the uploads of its new and
	 * changed files. ImportPlanner plans them, and ImportExecutor applies them, or reports them in
	 * a dry-run. In per-user ownership, $scope names the user of Nextcloud whose inbox it is, whose
	 * user of Paperless gets the documents of its uploads, and for whom alone a document that
	 * Paperless has with the content of a file counts.
	 *
	 * An inbox that Nextcloud can't read, such as one with an external storage in it that is off, is
	 * an error of the run, which goes on with the other inboxes and the archives.
	 */
	private function syncInbox(PaperlessClientInterface $paperless, SyncConfig $config, SyncReport $report, UploadLists $lists, ?PerUserScope $scope = null): void {
		$inboxRoot = Paths::join($config->basePath, $config->inboxFolder);
		$batch = new SyncBatch($config->batchSize);
		$planner = new ImportPlanner(
			$config,
			$this->state,
			$batch,
			new TargetFiles($this->storage, $config->targetUser),
			$paperless,
			$this->timeFactory,
			$inboxRoot,
			Paths::join($config->basePath, $config->errorFolder),
			$this->status->heartbeat(...),
			$scope,
		);
		$executor = new ImportExecutor($config, $report, $this->state, $batch, $this->storage, $paperless, $this->logger, $this->timeFactory, $inboxRoot, $scope, $lists);
		try {
			foreach ($planner->plan() as $action) {
				$executor->apply($action);
			}
		} catch (\Throwable $exception) {
			$report->error(new RunError('Import %1$s: %2$s', [$inboxRoot, RunError::of($exception)]), null, $inboxRoot);
			$this->logger->warning('Paperless Sync could not go through the inbox {path} of {user}, so its files wait for the next run: {error}', [
				'path' => $inboxRoot,
				'user' => $config->targetUser,
				'error' => SyncErrors::message($exception),
				'exception' => $exception,
			]);
		}
		$executor->finish();
	}

	/** The current time, from the clock of Nextcloud, which the tests set. */
	private function now(): int {
		return $this->timeFactory->getTime();
	}
}
