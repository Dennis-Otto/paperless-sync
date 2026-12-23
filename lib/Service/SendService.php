<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\OwnDocument;
use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\PerUserScope;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Notification\NotificationPublisher;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Sends the files that people queued with "Send to Paperless" in Files, and those of the rules of
 * Flow, in the background, as a run sends the files of the inbox: with the tags for every import,
 * the tags of its subfolders below the sent folder when subfolders become tags, those of its rule,
 * and its name. It follows the task of each upload and tells the sender how the import ended; the
 * owner of a file of a rule hears of an import that Paperless refused or that failed alone, as a
 * rule may send many files.
 * The files stay where they are.
 *
 * - A file whose content Paperless has already isn't uploaded again, as Paperless-ngx 3.x would
 *   import it a second time: the sender learns the document that has it. In per-user ownership,
 *   only a document of the sender counts, as KnownContent decides; any other goes up as a
 *   document of its own, and Paperless decides.
 * - A file that Paperless refuses isn't uploaded again either; the sender learns why.
 * - A file or a user that is gone ends the import. A lookup of the file that fails otherwise, such
 *   as while the user backend of the sender can't answer, waits as a failed upload does.
 * - An upload that fails for a reason that may pass, such as Paperless being down, follows after
 *   a wait that doubles each time, up to MAX_ATTEMPTS uploads, and the other files wait for the
 *   next round.
 * - A file that changes while the round reads it, or that its storage gives only in part, follows
 *   after such a wait as well, and the other files go on.
 * - A file with the content of one that Paperless still imports waits for the end of that import.
 * - A task that Paperless has not finished a day after the upload, or that it doesn't show the
 *   account of the app, ends the import: as imported, when Paperless has a document with the content
 *   of the upload, and else as one that failed or that nobody can follow, as Paperless may still
 *   create the document; the file is not uploaded again. While Paperless can't answer, it waits;
 *   one that answers everything but the question for the task ends it after a week.
 * - After a question for a task that Paperless leaves without an answer, the rest waits for the
 *   next round, as each file would hold the job for up to a minute.
 * - In per-user ownership, a document whose owner Paperless refuses to change waits for it while
 *   the refusal may pass, up to a day after the upload; then, or at once for a refusal that
 *   repeats, such as 403, the import ends as imported, and the document keeps its owner.
 * - In per-user ownership, each upload of a sender with a user of Paperless starts with its
 *   record, which follows it also after the send has ended, as UploadRecords explains: a document
 *   that Paperless creates after a send that gave up, or a day late, still gets its owner.
 * - With "No owner" as the owner of imported documents, the document of an upload loses its owner
 *   instead, by the same waits, as OwnerlessUploads explains.
 *
 * A round uploads at most a batch of files; while the app is not connected to Paperless, the files
 * wait.
 */
final class SendService {
	/** The states of a sent file: waiting for its upload, for its next upload, and for the task of its upload. */
	public const QUEUED = 'queued';
	public const RETRY = 'retry';
	public const PENDING = 'pending';
	/** The uploads of a file at most, of which all but the last failed for a reason that may pass. */
	public const MAX_ATTEMPTS = 6;
	/**
	 * The seconds after which a failed question for a task means that Paperless hangs: the client
	 * waits for up to a minute, while an answer with an error comes at once.
	 */
	private const PATIENCE = 30;
	/**
	 * How long after its upload Paperless may answer each question for the task with an error, in
	 * seconds, a week: long enough for a Paperless that is down for days, after which its task answers.
	 */
	private const UNANSWERED_TIMEOUT = 604800;
	/** The ends of an import that the owner of a file of a rule of Flow doesn't hear of. */
	private const QUIET_FOR_RULES = [NotificationPublisher::SUBJECT_SEND_IMPORTED, NotificationPublisher::SUBJECT_SEND_KNOWN, NotificationPublisher::SUBJECT_SEND_GONE];

	/**
	 * The files of this round that went to Paperless without tags that Paperless lacks, by their
	 * sender: the sender, the names of the files, and the names of the tags by their names in lower
	 * case.
	 *
	 * @var array<string, array{user: string, files: list<string>, tags: array<string, string>}>
	 */
	private array $leftOut = [];
	/** @var array<string, array<string, true>> the SHA-256 of the content of each file that is on its way into Paperless, by the user whose files count in per-user ownership, or by '' for everyone, once a file of the round goes up */
	private array $onTheirWay = [];
	/** What takes the owner from the documents of this round, or null to leave it as Paperless or the sender's user of Paperless has it. */
	private ?OwnerlessUploads $ownerless = null;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private ConfigService $configService,
		private PaperlessClientFactoryInterface $clients,
		private SyncStateRepositoryInterface $state,
		private NextcloudStorageInterface $storage,
		private NotificationPublisher $notifications,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
		private OwnerMapping $ownerMapping,
	) {
	}

	/** One round over the sent files: the uploads that are due, and the tasks of the earlier ones. */
	public function process(): void {
		// The notes of the uploads that no record counts any more end here as well in single
		// ownership, as this job runs while scheduled synchronization is off. In per-user ownership,
		// a note ends only after a scheduled run that held what it catches (SyncService::syncUsers()),
		// so while that synchronization is off, the notes stay.
		if (!$this->configService->settings()->perUser()) {
			UploadNotes::end($this->state, $this->timeFactory->getTime());
		}
		$sends = $this->state->allSends();
		if ($sends === []) {
			return;
		}
		[$config, $connection] = $this->configService->snapshot();
		if (!$config->complete()) {
			return;
		}
		$paperless = $this->clients->connect($connection);
		$this->ownerless = OwnerlessUploads::of($config, $paperless, $this->state, $this->logger);
		// Here as well, as this job runs while scheduled synchronization is off, whose runs report what fails.
		$this->ownerless?->settle(new SyncReport(false), $this->timeFactory->getTime());
		$uploadLists = new UploadLists($paperless, $this->configService->uploadNames(), $this->configService->knownTags());
		$tags = new InboxTags($paperless, $config, new SyncReport(false), $uploadLists);
		$this->leftOut = [];
		$this->onTheirWay = [];
		$now = $this->timeFactory->getTime();
		$uploads = 0;
		$paperlessFailed = false;
		/** @var Owners|null $owners the owners of per-user ownership, once a document of the round needs them */
		$owners = null;
		/** @var array<int, true>|null $waiting the users of Paperless whose uploads wait for their owner, once a file of the round looks for its content */
		$waiting = null;
		foreach ($sends as $send) {
			$status = (string)($send['status'] ?? '');
			if ($status === self::PENDING) {
				$asked = $this->timeFactory->getTime();
				if (!$this->followTask($paperless, $config, $send, $now, $owners, $waiting) && $this->timeFactory->getTime() - $asked >= self::PATIENCE) {
					break;
				}
				continue;
			}
			if (($status === self::RETRY && (int)($send['retry_at'] ?? 0) > $now) || $paperlessFailed || $uploads >= $config->batchSize) {
				continue;
			}
			++$uploads;
			$paperlessFailed = !$this->upload($paperless, $tags, $config, $send, $now, $owners, $waiting);
		}
		$this->noticeOfUnknownTags();
		$this->configService->keepUploadNames($uploadLists);
		foreach ($tags->renamed() as $tag) {
			$this->logger->warning('Paperless renamed the tag {from} to {to}. The folder or the rule of Flow that names it {from} goes on giving it to the files that go to Paperless.', $tag);
		}
	}

	/**
	 * The tags that files of this round went to Paperless without, as "Create missing tags" is off
	 * and Paperless has no tag of their names, or none that the account sees, and the folders whose
	 * document type, correspondent or value of a custom field it doesn't have: the log names them
	 * once, and each sender hears of the files, also the owner of the files of a rule of Flow, so
	 * that no name is lost without a word, as for the inbox.
	 */
	private function noticeOfUnknownTags(): void {
		if ($this->leftOut === []) {
			return;
		}
		$names = [];
		foreach ($this->leftOut as $sent) {
			$names += $sent['tags'];
		}
		$this->logger->warning('Paperless shows the account of Paperless Sync nothing named {names}, so files sent to Paperless went without them. Create the tags, or the document type, correspondent or value of a custom field that a folder names, in Paperless or share them with the account, or turn on "Create missing tags" in the settings of Paperless Sync.', [
			'names' => implode(', ', $names),
		]);
		foreach ($this->leftOut as $sent) {
			$this->notifications->sendTagsUnknown($sent['user'], array_values($sent['tags']), $sent['files']);
		}
	}

	/**
	 * Uploads a file, unless Paperless has its content already. The answer is false after a
	 * failure that every other upload of the round would meet as well, such as Paperless being down.
	 *
	 * @param array<string, int|string|null> $send
	 * @param array<int, true>|null $waiting
	 */
	private function upload(PaperlessClientInterface $paperless, InboxTags $tags, SyncConfig $config, array $send, int $now, ?Owners &$owners, ?array &$waiting): bool {
		$userId = (string)$send['user_id'];
		$fileId = (int)$send['file_id'];
		$path = (string)$send['path'];
		// The SHA-256 of the record that this upload started, which a refusal ends again.
		$newRecord = null;
		// The name of the note that this upload started, which a refusal ends again.
		$noted = null;
		try {
			// A file or a user that is gone ends the import; a lookup that fails, such as while the
			// user backend of the sender can't answer, waits for the next attempt, as an upload does.
			$node = $this->storage->nodeById($userId, $fileId);
			if ($node === null || $node['folder'] || !$node['readable']) {
				$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_GONE);
				return true;
			}
			$path = $node['path'];
			$tagsOfFile = $tags->forFolder((string)$send['folder'], InboxTags::names((string)($send['tags'] ?? '')));
			// A document that the MD5 alone found counts only with the SHA-256 of the file, in every
			// ownership, and in per-user ownership only a document of the sender: otherwise the
			// file goes up, and Paperless decides.
			$scope = $config->perUser() ? $this->scope($paperless, $config, $userId, $owners, $waiting) : null;
			if ($scope !== null && in_array($userId, $scope->owners->waiting(), true)) {
				$this->waitForHold($send, $path, 'Paperless renamed the user of Paperless whose documents went to this user, and Nextcloud has another user with the new name, so the file waits until "Paperless users with another Nextcloud ID" names the user of Nextcloud.', $now);
				return true;
			}
			$own = $scope?->owners->paperlessUserOf($userId);
			$content = $this->fingerprint($userId, $path);
			$knownContent = new KnownContent($paperless, $this->state);
			$known = $knownContent->own($content, $scope);
			if ($known !== null) {
				$known->lostUpload
					? $this->endImported($paperless, $config, $send, $path, $known, $own)
					: $this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_KNOWN, $known->id);
				return true;
			}
			$sender = $config->perUser() ? $userId : '';
			$this->onTheirWay[$sender] ??= array_fill_keys($this->state->contentsOnTheirWay($now - ImportPlanner::TASK_TIMEOUT, $config->perUser() ? $userId : null), true);
			if (isset($this->onTheirWay[$sender][$content->sha256])) {
				$this->waitForHold($send, $path, 'Paperless still imports another file with the same content.', $now);
				return true;
			}
			$stream = null;
			try {
				$stream = $this->storage->openRead($userId, $path);
				// The record comes first: also an upload whose answer never comes may create the document.
				$recorded = $this->ownerless !== null || UploadRecords::owner($scope, $paperless) !== null;
				// After an answer that never came, the file of a user waits for a day, and then the record follows its content.
				$lost = $recorded && UploadRecords::lostAnswer($this->state->findUploads($userId, $content->sha256), $now, $this->ownerless === null);
				if ($recorded) {
					$newRecord = UploadRecords::begin($this->state, $userId, $this->ownerless !== null ? UploadRecords::NO_OWNER : UploadRecords::SEND, $path, $content, $knownContent->found, $now) ? $content->sha256 : null;
				}
				// The note comes first as well, so that it catches a document of the account of this upload's name, whatever comes of the upload.
				UploadNotes::begin($this->state, $userId, $node['name'], $now);
				$noted = $node['name'];
				$taskId = $paperless->uploadDocument($stream, $node['name'], $tagsOfFile['ids'], $content, $tagsOfFile['correspondent']['id'] ?? null, $tagsOfFile['documentType']['id'] ?? null, array_map(static fn (array $field): bool|int|float|string => $field['value'], $tagsOfFile['customFields']));
				UploadNotes::started($this->state, $userId, $node['name'], $taskId);
				if ($recorded && !$lost) {
					UploadRecords::started($this->state, $userId, $content, $taskId);
				}
			} finally {
				// The client of Paperless may have closed it.
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			$this->state->saveSend($userId, $fileId, [
				'path' => $path,
				'task_id' => $taskId,
				'status' => self::PENDING,
				'submitted_at' => $now,
				'last_error' => null,
				'sha256' => $content->sha256,
				'md5' => $content->md5,
			]);
			$this->onTheirWay[$sender][$content->sha256] = true;
			if ($own !== null) {
				// The upload holds the documents of the account for the other files of the round.
				$waiting[$own] = true;
			}
			if ($tagsOfFile['missing'] !== []) {
				$sent = $this->leftOut[$userId] ?? ['user' => $userId, 'files' => [], 'tags' => []];
				$sent['files'][] = $node['name'];
				foreach ($tagsOfFile['missing'] as $name) {
					$sent['tags'][mb_strtolower($name)] ??= $name;
				}
				$this->leftOut[$userId] = $sent;
			}

			return true;
		} catch (PaperlessUploadException|ChangedFileException $exception) {
			if ($exception instanceof ChangedFileException || $exception->createdNothing()) {
				// No answer is missing, so the next attempt needn't wait for a document of this one.
				if ($newRecord !== null) {
					$this->state->deleteUpload($userId, $newRecord, '');
				}
				if ($noted !== null) {
					UploadNotes::refused($this->state, $userId, $noted);
				}
			}
			if ($exception instanceof PaperlessUploadException && $exception->permanent) {
				$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_REFUSED, null, $exception->getMessage());
				return true;
			}
			$this->retryLater($config, $send, $path, $exception, $now);

			return $exception instanceof ChangedFileException;
		} catch (HeldDocumentException|LostAnswerException $exception) {
			$this->waitForHold($send, $path, $exception->getMessage(), $now);

			return true;
		} catch (\Throwable $exception) {
			$this->retryLater($config, $send, $path, $exception, $now);

			return !$tags->unavailable() && !$exception instanceof PaperlessRequestException;
		}
	}

	/**
	 * Whose a sent file is in per-user ownership: its sender, with the owners of the round and the
	 * documents that the uploads that wait for their owner hold, as WaitingUploads explains. The
	 * round reads both once.
	 *
	 * @param array<int, true>|null $waiting
	 */
	private function scope(PaperlessClientInterface $paperless, SyncConfig $config, string $userId, ?Owners &$owners, ?array &$waiting): PerUserScope {
		$owners ??= $this->ownerMapping->owners($config, $paperless->users(), known: $this->configService->knownUsers());
		$waiting ??= WaitingUploads::owners($this->state, $config, $owners, $this->timeFactory->getTime(), false);

		return new PerUserScope($owners, $userId, WaitingUploads::held($waiting, $paperless, $owners->paperlessUserOf($userId)));
	}

	/**
	 * The import of a sent file ended with a document that KnownContent found by its content: the
	 * sender's own upload whose answer never came gets its owner, as the document of the task of an
	 * upload does, and keeps the one that it has when Paperless refuses the owner for good.
	 *
	 * @param array<string, int|string|null> $send
	 * @throws PaperlessOwnerException for a refusal that may pass, so that the file waits
	 */
	private function endImported(PaperlessClientInterface $paperless, SyncConfig $config, array $send, string $path, OwnDocument $known, ?int $own): void {
		$reason = '';
		try {
			if ($known->lostUpload && $own !== null) {
				$paperless->setOwner($known->id, $own);
			}
		} catch (PaperlessOwnerException $refusal) {
			if (!$refusal->permanent()) {
				throw $refusal;
			}
			$reason = $this->keepsItsOwner($send, $known->id, $refusal);
		}
		$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_IMPORTED, $known->id, $reason);
	}

	/**
	 * Ends the import of a sent file by its content, a day after its upload, when its task tells
	 * nothing: as imported, when Paperless has a document with the content that the file had. The
	 * answer is whether it ended so, or null while Paperless can't say, so that the import waits. An
	 * upload that an earlier version started has no checksums.
	 *
	 * @param array<string, int|string|null> $send
	 * @param array<int, true>|null $waiting
	 */
	private function endByContent(PaperlessClientInterface $paperless, SyncConfig $config, array $send, ?Owners &$owners, ?array &$waiting): ?bool {
		$content = new DocumentFingerprint((string)($send['sha256'] ?? ''), (string)($send['md5'] ?? ''));
		if ($content->sha256 === '') {
			return false;
		}
		try {
			$userId = (string)$send['user_id'];
			$scope = $config->perUser() ? $this->scope($paperless, $config, $userId, $owners, $waiting) : null;
			$known = (new KnownContent($paperless, $this->state))->own($content, $scope);
			if ($known === null) {
				return false;
			}
			$this->endImported($paperless, $config, $send, (string)$send['path'], $known, $scope?->owners->paperlessUserOf($userId));

			return true;
		} catch (\Throwable $exception) {
			$this->logger->info('Paperless Sync could not look for {path}, which {user} sent to Paperless, by its content: {error}', [
				'path' => (string)$send['path'],
				'user' => (string)$send['user_id'],
				'error' => $exception->getMessage(),
			]);

			return null;
		}
	}

	/** The checksums of the content of a file, by which Paperless finds a document that has it. */
	private function fingerprint(string $userId, string $path): DocumentFingerprint {
		$stream = $this->storage->openRead($userId, $path);
		try {
			return DocumentFingerprint::of($stream);
		} finally {
			fclose($stream);
		}
	}

	/**
	 * Another user's upload holds the document that has the content of the file, an earlier upload
	 * of the content may still create its document after an answer that never came, or it isn't clear
	 * whose document the file would become, since a user of Paperless has a new name, so the file waits for the next round, as long as the hold lasts: nothing failed, so the wait uses up
	 * none of its attempts, and a hold that lasts longer than they would never ends the send as
	 * failed.
	 *
	 * @param array<string, int|string|null> $send
	 */
	private function waitForHold(array $send, string $path, string $reason, int $now): void {
		$this->state->saveSend((string)$send['user_id'], (int)$send['file_id'], [
			'path' => $path,
			'status' => self::RETRY,
			'retry_at' => $now + ImportExecutor::RETRY_DELAY,
			'last_error' => $reason,
		]);
		$this->logger->info('{path} of {user} waits before it goes to Paperless: {error}', [
			'path' => $path,
			'user' => (string)$send['user_id'],
			'error' => $reason,
		]);
	}

	/**
	 * The upload failed for a reason that may pass, so the file waits twice as long after each
	 * failure, up to a day, until its last attempt failed as well.
	 *
	 * @param array<string, int|string|null> $send
	 */
	private function retryLater(SyncConfig $config, array $send, string $path, \Throwable $exception, int $now): void {
		$error = $exception->getMessage();
		$attempts = (int)$send['attempts'] + 1;
		if ($attempts >= self::MAX_ATTEMPTS) {
			$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_FAILED, null, $error);
			$this->logger->warning('Paperless Sync gave up sending {path} of {user} to Paperless after {attempts} failed uploads: {error}', [
				'path' => $path,
				'user' => (string)$send['user_id'],
				'attempts' => $attempts,
				'error' => $error,
			]);
			return;
		}
		$delay = min(ImportExecutor::RETRY_DELAY << ($attempts - 1), ImportExecutor::MAX_RETRY_DELAY);
		$this->state->saveSend((string)$send['user_id'], (int)$send['file_id'], [
			'path' => $path,
			'status' => self::RETRY,
			'attempts' => $attempts,
			'retry_at' => $now + $delay,
			'last_error' => mb_substr($error, 0, 4000),
		]);
		// The first failure of a file is a warning, the ones after it only information.
		$this->logger->log($attempts === 1 ? LogLevel::WARNING : LogLevel::INFO, 'The upload of {path} of {user} to Paperless failed; the next attempt follows in {minutes} minutes: {error}', [
			'path' => $path,
			'user' => (string)$send['user_id'],
			'attempts' => $attempts,
			'minutes' => intdiv($delay, 60),
			'error' => $error,
		]);
	}

	/**
	 * Asks Paperless for the task of an upload, and ends the import once the task did, or a day
	 * after the upload, when the content of the file tells how it ended. While Paperless can't
	 * answer, the task waits, and the log says so once. A Paperless that refuses the account its
	 * tasks, with 403, never answers, so the import ends a day after the upload all the same, and
	 * after a week so does one whose question fails each time while Paperless answers the others.
	 *
	 * @param array<string, int|string|null> $send
	 * @param array<int, true>|null $waiting
	 * @return bool whether Paperless answered the question for the task
	 */
	private function followTask(PaperlessClientInterface $paperless, SyncConfig $config, array $send, int $now, ?Owners &$owners, ?array &$waiting): bool {
		$path = (string)$send['path'];
		$taskId = (string)$send['task_id'];
		$late = $now - (int)($send['submitted_at'] ?? 0) >= ImportPlanner::TASK_TIMEOUT;
		try {
			$task = $paperless->taskStatus($taskId);
		} catch (\Throwable $exception) {
			$error = $exception->getMessage();
			if (($send['last_error'] ?? null) !== $error) {
				$this->logger->warning('Paperless Sync could not check the import of {path}, which {user} sent to Paperless: {error}', [
					'path' => $path,
					'user' => (string)$send['user_id'],
					'error' => $error,
				]);
				$this->state->saveSend((string)$send['user_id'], (int)$send['file_id'], ['last_error' => mb_substr($error, 0, 4000)]);
			}
			if ($late && $this->endByContent($paperless, $config, $send, $owners, $waiting) === false) {
				if ($exception->getCode() === Http::STATUS_FORBIDDEN) {
					$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_UNFOLLOWED);
				} elseif ($now - (int)($send['submitted_at'] ?? 0) >= self::UNANSWERED_TIMEOUT) {
					$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_FAILED, null, "Paperless has not said for a week how the import ended ({$error}), so look for the document there before you send the file again.");
				}
			}
			return false;
		}
		if (in_array($task['status'], ImportPlanner::TASK_SUCCEEDED, true)) {
			$reason = '';
			if ($config->perUser() && $task['documentId'] !== null) {
				$refusal = $this->giveOwner($paperless, $config, $send, $task['documentId'], $owners);
				if ($refusal !== null) {
					if (!PaperlessOwnerException::endsTheWait($refusal, (int)($send['submitted_at'] ?? 0), $now)) {
						$this->waitForOwner($send, $task['documentId'], $refusal);
						return true;
					}
					$reason = $this->keepsItsOwner($send, $task['documentId'], $refusal);
				}
			}
			if ($this->ownerless !== null) {
				$reason = $this->takeOwner($this->ownerless, $send, $task['documentId'], $now);
				if ($reason === null) {
					return true;
				}
			}
			$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_IMPORTED, $task['documentId'], $reason);
		} elseif (in_array($task['status'], ImportPlanner::TASK_FAILED, true)) {
			$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_FAILED, null, ImportPlanner::failureReason($task, $config->perUser()));
		} elseif ($late && $this->endByContent($paperless, $config, $send, $owners, $waiting) === false) {
			$state = $task['status'] . ($task['message'] !== '' ? ": {$task['message']}" : '');
			$this->end($config, $send, $path, NotificationPublisher::SUBJECT_SEND_FAILED, null, "Paperless has not finished the import a day after the upload ({$state}), so it may still create the document.");
		}

		return true;
	}

	/**
	 * In per-user ownership, the document of a sent file becomes the document of the user of
	 * Paperless of the user of Nextcloud whose file it is, as Paperless makes the account that
	 * uploads a file the owner of its document, so that the next runs mirror it into that user's
	 * archive. A user without a user of Paperless leaves it to the account. Only the document that
	 * the task of the upload names changes, never one that Paperless had with the content of the
	 * file already.
	 *
	 * @param array<string, int|string|null> $send
	 * @return \Throwable|null why Paperless did not change the owner, or null when the import may end
	 */
	private function giveOwner(PaperlessClientInterface $paperless, SyncConfig $config, array $send, int $documentId, ?Owners &$owners): ?\Throwable {
		try {
			$owners ??= $this->ownerMapping->owners($config, $paperless->users(), known: $this->configService->knownUsers());
			$owner = $owners->paperlessUserOf((string)$send['user_id']);
			if ($owner !== null) {
				$paperless->setOwner($documentId, $owner);
			}

			return null;
		} catch (\Throwable $exception) {
			return $exception;
		}
	}

	/**
	 * Takes the owner from the documents of a sent file. The answer is why Paperless keeps it, ''
	 * when nothing keeps the import from its end, or null while it waits, up to a day after the
	 * upload: for a part of a split upload, or for the end of a refusal that may pass, which the log
	 * says once.
	 *
	 * @param array<string, int|string|null> $send
	 */
	private function takeOwner(OwnerlessUploads $ownerless, array $send, ?int $documentId, int $now): ?string {
		$submittedAt = (int)($send['submitted_at'] ?? 0);
		$file = ['path' => (string)$send['path'], 'user' => (string)$send['user_id']];
		try {
			$outcome = $ownerless->release((string)$send['user_id'], (string)$send['task_id'], $documentId);
		} catch (\Throwable $refusal) {
			$error = $refusal->getMessage();
			if (PaperlessOwnerException::endsTheWait($refusal, $submittedAt, $now)) {
				$this->logger->warning('The documents of {path}, which {user} sent to Paperless, keep the owner that Paperless gave them, as Paperless did not take it away: {error}', $file + ['error' => $error]);

				return $error;
			}
			if (($send['last_error'] ?? null) !== $error) {
				$this->logger->warning('Paperless Sync could not take the owner from the documents of {path}, which {user} sent to Paperless: {error}', $file + ['error' => $error]);
				$this->state->saveSend((string)$send['user_id'], (int)$send['file_id'], ['last_error' => mb_substr($error, 0, 4000)]);
			}

			return null;
		}
		if ($outcome === OwnerlessUploads::UNNAMED) {
			$this->logger->warning('Paperless did not name the document of {path}, which {user} sent to Paperless, so its owner stays as Paperless has it', $file);
		}

		return $outcome === OwnerlessUploads::WAITS && $now - $submittedAt < ImportPlanner::TASK_TIMEOUT ? null : '';
	}

	/**
	 * Paperless refused the owner for a reason that may pass, so the import stays pending, the log
	 * says so once, and the next round asks again.
	 *
	 * @param array<string, int|string|null> $send
	 */
	private function waitForOwner(array $send, int $documentId, \Throwable $refusal): void {
		$error = $refusal->getMessage();
		if (($send['last_error'] ?? null) === $error) {
			return;
		}
		$this->logger->warning('Paperless Sync could not give the document {document} of {path}, which {user} sent to Paperless, its owner: {error}', [
			'document' => $documentId,
			'path' => (string)$send['path'],
			'user' => (string)$send['user_id'],
			'error' => $error,
		]);
		$this->state->saveSend((string)$send['user_id'], (int)$send['file_id'], ['last_error' => mb_substr($error, 0, 4000)]);
	}

	/**
	 * Paperless keeps refusing the owner, for good or for as long as a task may take: the document
	 * is in Paperless, so the import ends as imported and the file may be sent again. The document
	 * keeps the owner that Paperless gave it, which the log and the sender learn with the reason of
	 * Paperless. The answer is that reason, which the notification puts in its own words.
	 *
	 * @param array<string, int|string|null> $send
	 */
	private function keepsItsOwner(array $send, int $documentId, \Throwable $refusal): string {
		$error = $refusal->getMessage();
		$this->logger->warning('The document {document} of {path}, which {user} sent to Paperless, keeps the owner that Paperless gave it, as Paperless did not make the user of Paperless of {user} its owner: {error}', [
			'document' => $documentId,
			'path' => (string)$send['path'],
			'user' => (string)$send['user_id'],
			'error' => $error,
		]);

		return $error;
	}

	/**
	 * The import of a sent file ended: the sender learns how, and the file is no longer sent. The
	 * owner of a file that a rule of Flow sent learns of an import that Paperless refused or that
	 * failed alone, which needs them; the log keeps the others, as a rule may send many files, and
	 * a file that its owner deleted before its upload is no news to them.
	 *
	 * @param array<string, int|string|null> $send
	 * @param NotificationPublisher::SUBJECT_SEND_* $subject
	 */
	private function end(SyncConfig $config, array $send, string $path, string $subject, ?int $documentId = null, string $reason = ''): void {
		$userId = (string)$send['user_id'];
		$fileId = (int)$send['file_id'];
		$this->state->deleteSend($userId, $fileId);
		$ruleId = (int)($send['rule_id'] ?? 0);
		if ($ruleId > 0 && in_array($subject, self::QUIET_FOR_RULES, true)) {
			$this->logger->info('The import of {path} of {user}, which the rule {rule} of Flow sent to Paperless, ended: {subject}, document {document}.', [
				'path' => $path,
				'user' => $userId,
				'rule' => $ruleId,
				'subject' => $subject,
				'document' => $documentId,
			]);
			return;
		}
		$this->notifications->sendEnded($userId, $fileId, $path, $subject, $documentId, $reason, $config->linkUrl());
	}
}
