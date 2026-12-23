<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use LogicException;
use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\PerUserScope;
use OCA\PaperlessSync\Model\Plan\ForgetImport;
use OCA\PaperlessSync\Model\Plan\ImportAction;
use OCA\PaperlessSync\Model\Plan\ImportCheckFailed;
use OCA\PaperlessSync\Model\Plan\ImportContext;
use OCA\PaperlessSync\Model\Plan\ImportFailed;
use OCA\PaperlessSync\Model\Plan\ImportSucceeded;
use OCA\PaperlessSync\Model\Plan\MoveImport;
use OCA\PaperlessSync\Model\Plan\RetryUnfinished;
use OCA\PaperlessSync\Model\Plan\SetAside;
use OCA\PaperlessSync\Model\Plan\Skipped;
use OCA\PaperlessSync\Model\Plan\Unchanged;
use OCA\PaperlessSync\Model\Plan\Upload;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Applies the plan of the inbox, action by action: it uploads the files to Paperless, with the tags
 * of their folders, ends the uploads whose tasks ended, and saves the states of the uploads. A
 * dry-run reports the same uploads, in the same batch, and changes nothing: it creates no tag,
 * uploads no file and moves none.
 *
 * In per-user ownership, the inbox of a user of Nextcloud with a user of Paperless gives each
 * document that its uploads created that user as the owner, once Paperless imported it, and a file
 * ends on a document that Paperless has already only when that document is the user's, as
 * KnownContent decides. Each upload of such a user starts with its record, which follows it until
 * its document has its owner, as UploadRecords explains.
 *
 * With "No owner" as the owner of imported documents, the document of an upload loses its owner
 * once Paperless imported it, as OwnerlessUploads explains.
 *
 * @psalm-import-type FileTags from InboxTags
 */
final class ImportExecutor {
	/** The wait after the first failed upload of a file whose failure may pass, in seconds; it doubles with each further one. */
	public const RETRY_DELAY = 900;
	/** The longest wait between two uploads of a file that keep failing, in seconds. */
	public const MAX_RETRY_DELAY = 86400;
	/** The most files that the notice of the files set aside names; the lines of the report name the others. */
	public const SET_ASIDE_NAMES = 5;
	/** The most documents that the notice of the hidden ones names, as each needs a permission by hand. */
	private const HIDDEN_DOCUMENTS = 50;

	private bool $dryRun;
	private InboxTags $tags;
	private KnownContent $knownContent;
	/** The user of Paperless who owns the documents of the files of this inbox, in per-user ownership, or null to leave them to the account of the app. */
	private ?int $owner;
	/** What takes the owner from the documents of the uploads, or null to leave it as Paperless or $scope gives it. */
	private ?OwnerlessUploads $ownerless;
	/** @var array<string, true>|null the SHA-256 of the content of each file that is on its way into Paperless, of this run and of earlier uploads, once the run has a file to upload */
	private ?array $onTheirWay = null;
	/** @var list<string> the names of the first files that the run set aside */
	private array $setAsideNames = [];
	/** @var list<int> the imported documents that the account of the app no longer sees */
	private array $hidden = [];

	public function __construct(
		private SyncConfig $config,
		private SyncReport $report,
		private SyncStateRepositoryInterface $state,
		private SyncBatch $batch,
		private NextcloudStorageInterface $storage,
		private PaperlessClientInterface $paperless,
		private LoggerInterface $logger,
		private ITimeFactory $clock,
		private string $inboxRoot,
		/** Whose inbox it is in per-user ownership, or null in single ownership, in which every document is the account's. */
		private ?PerUserScope $scope = null,
		/** The lists of Paperless for the uploads of the run, which the inboxes of its users share. */
		?UploadLists $uploadLists = null,
	) {
		$this->dryRun = $report->dryRun;
		$this->tags = new InboxTags($paperless, $config, $report, $uploadLists);
		$this->knownContent = new KnownContent($paperless, $state);
		$this->owner = $scope !== null ? $scope->owners->paperlessUserOf($scope->user) : null;
		$this->ownerless = OwnerlessUploads::of($config, $paperless, $state, $logger, $report->dryRun);
	}

	/** @throws LogicException for an action that this executor doesn't know, or that doesn't fit the batch */
	public function apply(ImportAction $action): void {
		if ($action instanceof Upload) {
			$this->upload($action);
		} elseif ($action instanceof Unchanged) {
			++$this->report->unchanged;
		} elseif ($action instanceof Skipped) {
			$this->report->skipped($action->postponed);
		} elseif ($action instanceof SetAside) {
			$this->setAside($action);
		} elseif ($action instanceof MoveImport) {
			if (!$this->dryRun) {
				$this->state->moveImport($this->config->targetUser, $action->from, $action->to);
			}
		} elseif ($action instanceof ForgetImport) {
			if (!$this->dryRun) {
				$this->state->deleteImport($this->config->targetUser, $action->path);
			}
		} elseif ($action instanceof ImportSucceeded) {
			$this->checked($action->context, fn () => $this->succeeded($action));
		} elseif ($action instanceof ImportFailed) {
			$this->checked($action->context, fn () => $this->failed($action));
		} elseif ($action instanceof RetryUnfinished) {
			$this->checked($action->context, fn () => $this->retryUnfinished($action));
		} elseif ($action instanceof ImportCheckFailed) {
			$this->checkFailed($action->context, $action->exception);
		} else {
			throw new LogicException('The inbox has no action ' . $action::class . '.');
		}
	}

	/** What the run has to say about the inbox as a whole, once for the run. */
	public function finish(): void {
		$this->noticeOfFilesSetAside();
		$this->noticeOfUnknownTags();
		$this->noticeOfUnknownFields();
		$this->noticeOfHiddenDocuments();
		foreach ($this->tags->renamed() as $tag) {
			$this->report->tagRenamed('inbox_folder_tags', $tag['from'], $tag['to'], "which the folders named {$tag['from']} go on giving their files.");
		}
	}

	/**
	 * A file of a type that never goes to Paperless: the report names it in every run for as long as
	 * it stays, so the log has it only in the counts of the run.
	 */
	private function setAside(SetAside $action): void {
		$this->report->fileSetAside($action->path, $action->kind);
		if (count($this->setAsideNames) < self::SET_ASIDE_NAMES) {
			$this->setAsideNames[] = $action->name;
		}
	}

	/** The files set aside, in a notice that stays past the limit of the lines of the report, so that a long run still says so. */
	private function noticeOfFilesSetAside(): void {
		$count = $this->report->setAside;
		if ($count === 0) {
			return;
		}
		$names = implode(', ', $this->setAsideNames) . ($count > count($this->setAsideNames) ? ', …' : '');
		$files = $count === 1
			? "1 file of the inbox is a video, a program or an archive, which Paperless can't use as a document, so it stays in the inbox and doesn't go to Paperless: {$names}. Move it out of the inbox or delete it."
			: "{$count} files of the inbox are videos, programs or archives, which Paperless can't use as documents, so they stay in the inbox and don't go to Paperless: {$names}. Move them out of the inbox or delete them.";
		$this->report->notice(SyncReport::TYPE_INBOX_SET_ASIDE, "SET ASIDE: {$files}", [
			'names' => $names,
			'count' => $count,
		]);
	}

	/**
	 * The names of tags that Paperless lacks, once for the run: the files went to Paperless
	 * without them, as "Create missing tags" is off.
	 */
	private function noticeOfUnknownTags(): void {
		$names = $this->tags->unknown();
		if ($names === []) {
			return;
		}
		$list = implode(', ', $names);
		$missing = count($names) === 1 ? "no tag named {$list}, so the files of the inbox go to Paperless without it" : "no tags named {$list}, so the files of the inbox go to Paperless without them";
		$this->report->notice(SyncReport::TYPE_TAGS_UNKNOWN, "TAGS UNKNOWN: Paperless shows the account {$missing}. Create the tags in Paperless or share them with the account, or turn on \"Create missing tags\".", [
			'names' => $list,
			'count' => count($names),
		]);
		if (!$this->dryRun) {
			$this->logger->warning('Paperless shows the account of Paperless Sync no tags named {names}, so files of the inbox went to Paperless without them. Create the tags in Paperless or share them with the account, or turn on "Create missing tags" in the settings of Paperless Sync.', [
				'names' => $list,
			]);
		}
	}

	/** The folders that name a correspondent, a document type or a value of a custom field that Paperless doesn't have, once for the run: their files went without it. */
	private function noticeOfUnknownFields(): void {
		$folders = $this->tags->unknownFields();
		if ($folders === []) {
			return;
		}
		$list = implode(', ', $folders);
		$this->report->notice(SyncReport::TYPE_FIELDS_UNKNOWN, "FOLDERS UNKNOWN: Paperless shows the account no document type, correspondent or value of a custom field for {$list}, so the files of the inbox go to Paperless without it. Correct the folder, create it in Paperless, or share it with the account.", [
			'names' => $list,
			'count' => count($folders),
		]);
		if (!$this->dryRun) {
			$this->logger->warning('Paperless shows the account of Paperless Sync no document type, correspondent or value of a custom field for the folders {names} of the inbox, so their files went to Paperless without it. Correct the folder, create it in Paperless, or share it with the account.', ['names' => $list]);
		}
	}

	/**
	 * Uploads a file of the inbox, unless Paperless has its content already: a file whose upload
	 * Paperless received although its answer never came, or one that came back to the inbox, or
	 * whose state an earlier version couldn't follow to a new path, ends as imported instead of
	 * becoming a second document. A document that the MD5 alone found counts only once the
	 * SHA-256 of its original is the file's; in per-user ownership only a document of the inbox's
	 * user counts, whose owner is read before, so that any other document costs no download. A
	 * second file with the content of one that Paperless still imports, which this run, an earlier
	 * one or Send to Paperless sent, waits, and a later run finds the document of the first.
	 */
	private function upload(Upload $action): void {
		if ($this->tags->unavailableFor($action->folder)) {
			// The report names the failure with the first file that met it, and the others wait for the next run.
			++$this->report->skipped;
			return;
		}
		$this->batch->take(SyncBatch::WRITE);
		$path = $action->path;
		try {
			$content = $this->fingerprint($path);
			$known = $this->knownDocument($path, $content);
		} catch (\Throwable $exception) {
			// Without the answer, the upload might create the document a second time, so the file
			// waits, as for a failed upload.
			$this->uploadWaits($action, $exception);
			return;
		}
		if ($known !== null) {
			$this->imported($action, $known);
			return;
		}
		$this->onTheirWay ??= array_fill_keys($this->state->contentsOnTheirWay($this->now() - ImportPlanner::TASK_TIMEOUT, $this->scope !== null ? $this->config->targetUser : null), true);
		if (isset($this->onTheirWay[$content->sha256])) {
			++$this->report->skipped;
			return;
		}
		$tags = ['ids' => [], 'names' => [], 'missing' => [], 'correspondent' => null, 'documentType' => null, 'customFields' => []];
		if ($this->tags->enabled()) {
			try {
				$tags = $this->tags->forFolder($action->folder);
			} catch (\Throwable $exception) {
				// The file waits for its tags, as for a failed upload.
				$this->uploadWaits($action, $exception);
				return;
			}
		}
		if ($this->dryRun) {
			$this->onTheirWay[$content->sha256] = true;
			$this->reportUpload($path, $tags);
			++$this->report->importsSubmitted;
			return;
		}
		$stream = null;
		// The SHA-256 of the record that this upload started, which a refusal ends again.
		$newRecord = null;
		try {
			$stream = $this->storage->openRead($this->config->targetUser, $path);
			// The record comes first: also an upload whose answer never comes may create the document.
			$recorded = $this->ownerless !== null || UploadRecords::owner($this->scope, $this->paperless) !== null;
			// After an answer that never came, the file of a user waits for a day, and then the record follows its content.
			$lost = $recorded && UploadRecords::lostAnswer($this->state->findUploads($this->config->targetUser, $content->sha256), $this->now(), $this->ownerless === null);
			if ($recorded) {
				$newRecord = UploadRecords::begin($this->state, $this->config->targetUser, $this->ownerless !== null ? UploadRecords::NO_OWNER : UploadRecords::INBOX, $path, $content, $this->knownContent->found, $this->now()) ? $content->sha256 : null;
			}
			// The note comes first as well, so that it catches a document of the account of this upload's name, whatever comes of the upload.
			UploadNotes::begin($this->state, $this->config->targetUser, $action->name, $this->now());
			$taskId = $this->paperless->uploadDocument($stream, $action->name, $tags['ids'], $content, $tags['correspondent']['id'] ?? null, $tags['documentType']['id'] ?? null, array_map(static fn (array $field): bool|int|float|string => $field['value'], $tags['customFields']));
			$this->onTheirWay[$content->sha256] = true;
			UploadNotes::started($this->state, $this->config->targetUser, $action->name, $taskId);
			if ($recorded && !$lost) {
				UploadRecords::started($this->state, $this->config->targetUser, $content, $taskId);
			}
			$this->state->saveImport($this->config->targetUser, $path, [
				'etag' => $action->etag,
				'file_id' => $action->fileId,
				'task_id' => $taskId,
				'status' => 'pending',
				'submitted_at' => $this->now(),
				'attempts' => 0,
				'retry_at' => 0,
				'last_error' => null,
				'sha256' => $content->sha256,
			]);
			$this->reportUpload($path, $tags);
			++$this->report->importsSubmitted;
		} catch (PaperlessUploadException|ChangedFileException $exception) {
			if ($exception instanceof ChangedFileException || $exception->createdNothing()) {
				// No answer is missing, so the next attempt needn't wait for a document of this one.
				if ($newRecord !== null) {
					$this->state->deleteUpload($this->config->targetUser, $newRecord, '');
				}
				UploadNotes::refused($this->state, $this->config->targetUser, $action->name);
			}
			if ($exception instanceof ChangedFileException) {
				$this->retryUploadLater($action, $exception);
			} elseif ($exception->permanent) {
				$this->reject($action, $exception);
			} else {
				$this->retryUploadLater($action, $exception);
				$this->batch->stop();
			}
		} catch (\Throwable $exception) {
			$this->retryUploadLater($action, $exception);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}

	/** @param FileTags $tags */
	private function reportUpload(string $path, array $tags): void {
		$customFields = array_map(static fn (array $field): string => "{$field['name']}={$field['text']}", $tags['customFields']);
		$this->report->upload($path, $tags['names'], $this->ownerless !== null, $tags['correspondent']['name'] ?? '', $tags['documentType']['name'] ?? '', implode(', ', $customFields));
	}

	/** The checksums of the content of a file of the inbox, by which Paperless finds a document that has it. */
	private function fingerprint(string $path): DocumentFingerprint {
		$stream = $this->storage->openRead($this->config->targetUser, $path);
		try {
			return DocumentFingerprint::of($stream);
		} finally {
			fclose($stream);
		}
	}

	/**
	 * The file waits for its next attempt, as after a failed upload; a dry-run reports why. Without
	 * Paperless, every other file would fail the same way, so the run uploads no more; without the
	 * list of the tags alone, only the files that need no tag still go (upload()).
	 */
	private function uploadWaits(Upload $action, \Throwable $exception): void {
		if ($this->dryRun) {
			$this->report->error(new RunError('Import %1$s: %2$s', [$action->path, RunError::of($exception)]));
		} else {
			$this->retryUploadLater($action, $exception);
		}
		if ($exception instanceof PaperlessRequestException) {
			$this->batch->stop();
		}
	}

	/**
	 * The document of Paperless that counts as that of a file of the inbox, or null when the file
	 * goes up. In per-user ownership, only a document of the inbox's user counts, and one that is
	 * provably the user's own upload whose answer never came, which the account of the app still
	 * owns, gets that user as its owner here, once its content is confirmed; a dry-run gives none.
	 * One that Paperless refuses to give its owner for good counts all the same, as the document of
	 * a task does (giveOwner()).
	 */
	private function knownDocument(string $path, DocumentFingerprint $content): ?int {
		$known = $this->knownContent->own($content, $this->scope);
		if ($known === null) {
			return null;
		}
		if ($known->lostUpload && $this->owner !== null && !$this->dryRun) {
			try {
				$this->paperless->setOwner($known->id, $this->owner);
			} catch (PaperlessOwnerException $refusal) {
				if (!$refusal->permanent()) {
					throw $refusal;
				}
				$this->keepsItsOwner($path, $known->id, $refusal);
			}
		}

		return $known->id;
	}

	/**
	 * Whether the file at the path got another content since the plan listed the inbox, by its
	 * ETag. A run lists the inbox once, at its start, and then waits for Paperless with every file,
	 * while a scanner that names every scan the same, or a client that syncs the folder, may save a
	 * new content at the path. Paperless doesn't have that one, so a run asks right before it
	 * deletes the file or moves it away. A file that is gone has no other content.
	 */
	private function changedSince(string $path, string $etag): bool {
		$current = $this->storage->etag($this->config->targetUser, $path);

		return $current !== null && $current !== $etag;
	}

	/**
	 * Paperless has a document with the content of a file of the inbox, so the file ends as one
	 * that it imported, without an upload: it leaves the inbox, or stays there as imported, as the
	 * settings say. The document stays as it is: in per-user ownership knownDocument() made sure
	 * that it is this inbox's, and gave a lost upload its owner, and otherwise every document is
	 * the account's.
	 */
	private function imported(Upload $action, int $document): void {
		$path = $action->path;
		if ($this->changedSince($path, $action->etag)) {
			// What Paperless has may no longer be the content of the file: the next run looks at it anew.
			++$this->report->skipped;
			return;
		}
		if (!$this->dryRun) {
			try {
				if ($this->config->deleteInboxAfterSuccess) {
					$this->storage->delete($this->config->targetUser, $path);
					$this->state->deleteImport($this->config->targetUser, $path);
					$this->prune($path);
				} else {
					$this->state->saveImport($this->config->targetUser, $path, [
						'etag' => $action->etag,
						'file_id' => $action->fileId,
						'task_id' => '',
						'status' => 'success',
						'submitted_at' => $this->now(),
						'attempts' => 0,
						'retry_at' => 0,
						'last_error' => null,
					]);
				}
			} catch (\Throwable $exception) {
				$this->retryUploadLater($action, $exception);
				return;
			}
			$this->logger->info('Paperless already has the content of the inbox file {path} as document {document}, so it was not uploaded again', [
				'path' => $path,
				'document' => $document,
			]);
		}
		$this->report->uploadSucceeded($path, $document);
		$this->report->importResult(SyncReport::IMPORTED, $path, $document);
		++$this->report->importsSucceeded;
	}

	/**
	 * Paperless would refuse the same file again, so it waits in the inbox until it changes. Only
	 * this run reports and logs the reason; the runs until then skip the file quietly.
	 */
	private function reject(Upload $action, PaperlessUploadException $exception): void {
		$path = $action->path;
		$reason = SyncErrors::message($exception);
		$this->state->saveImport($this->config->targetUser, $path, [
			'etag' => $action->etag,
			'file_id' => $action->fileId,
			'task_id' => '',
			'status' => 'rejected',
			'submitted_at' => $this->now(),
			'attempts' => 0,
			'retry_at' => 0,
			'last_error' => SyncErrors::stored($reason),
		]);
		$this->report->uploadRejected($path, $reason);
		$this->report->importResult(SyncReport::IMPORT_REJECTED, $path, null, $reason);
		++$this->report->importsFailed;
		$this->logger->warning('Paperless refused the inbox file {path}; it stays in the inbox until it changes: {reason}', [
			'path' => $path,
			'reason' => $reason,
			'status' => $exception->statusCode,
		]);
	}

	/** The upload failed for a reason that may pass, so the file waits longer after each failure. */
	private function retryUploadLater(Upload $action, \Throwable $exception): void {
		$error = SyncErrors::message($exception);
		$attempts = $action->attempts + 1;
		// The report translates the text that the app wrote, as in a dry-run; the state and the log keep it in English.
		$minutes = $this->retryLater($action->path, $action->etag, $attempts, $error, RunError::of($exception), $action->fileId);
		// The first failure of a file is a warning, the ones after it only information.
		$this->logger->log($attempts === 1 ? LogLevel::WARNING : LogLevel::INFO, 'The upload of the inbox file {path} failed; the next attempt follows in {minutes} minutes: {error}', [
			'path' => $action->path,
			'error' => $error,
			'attempts' => $attempts,
			'minutes' => $minutes,
		]);
	}

	/**
	 * Paperless has the content of a file of the inbox. A file that changed since its upload, whose
	 * new content Paperless doesn't have, goes up again in the next run.
	 */
	private function succeeded(ImportSucceeded $action): void {
		$path = $action->context->path;
		if ($this->owner !== null && !$this->dryRun) {
			$this->giveOwner($action);
		}
		$released = $this->ownerless !== null ? $this->takeOwner($this->ownerless, $action) : OwnerlessUploads::KEPT;
		if ($released === OwnerlessUploads::WAITS) {
			// The upload stays pending until Paperless has imported each of its parts.
			return;
		}
		if ($action->sameContent && !$this->changedSince($path, $action->etag)) {
			if (!$this->dryRun && $this->config->deleteInboxAfterSuccess) {
				$this->storage->delete($this->config->targetUser, $path);
				$this->state->deleteImport($this->config->targetUser, $path);
				$this->prune($path);
			} elseif (!$this->dryRun) {
				$this->state->saveImport($this->config->targetUser, $path, ['etag' => $action->etag, 'status' => 'success', 'last_error' => null]);
			}
			// The record of an upload that Paperless split reports the split, as UploadSettlement settles it.
			if (!$action->split || UploadRecords::owner($this->scope, $this->paperless) === null) {
				$this->report->uploadSucceeded($path, $action->document, $released === OwnerlessUploads::DONE);
			}
		} elseif (!$this->dryRun) {
			$this->state->deleteImport($this->config->targetUser, $path);
		}
		$this->report->importResult(SyncReport::IMPORTED, $path, $action->document);
		++$this->report->importsSucceeded;
	}

	/**
	 * Gives the document of an upload its owner, the user of Paperless of the user of Nextcloud whose
	 * inbox held the file, as Paperless makes the account that uploads a file its owner. Only the
	 * document that the task of the upload names is the upload's, and one that KnownContent showed
	 * to be the user's own upload whose answer never came: another document with the content of the
	 * file, which a search found, keeps its owner, and so does a document that Paperless didn't
	 * name, which the report names as an error. When Paperless
	 * refuses the owner for a reason that may pass, the upload stays pending, so that the next run
	 * asks again; a refusal that repeats for good, or one that lasts as long as a task may take,
	 * ends the import as imported, as the document is in Paperless, with its owner as Paperless has
	 * it, which the report names as an error of this run alone (#439). The parts of an upload that
	 * Paperless split by its barcodes get no owner from the app: they stay with the account of the
	 * app until someone in Paperless gives them their owner, as WaitingDocuments explains.
	 */
	private function giveOwner(ImportSucceeded $action): void {
		$path = $action->context->path;
		if ($action->split) {
			return;
		}
		if ($action->document === null || (!$action->uploaded && !$action->lostUpload)) {
			$this->report->error(new RunError('Import %s: Paperless did not name the document that the upload created, so its owner stays as Paperless has it', [$path]), null, $path);
			return;
		}
		try {
			$this->paperless->setOwner($action->document, (int)$this->owner);
			$this->noteWhenHidden($action->document);
		} catch (\Throwable $exception) {
			if (!PaperlessOwnerException::endsTheWait($exception, (int)($action->context->pending['submitted_at'] ?? 0), $this->now())) {
				throw $exception;
			}
			$this->keepsItsOwner($path, $action->document, $exception);
		}
	}

	/**
	 * Notes a document that the account of the app no longer sees since it gave it to its user, as
	 * without the permission View on new documents: the file leaves the inbox, and no run would
	 * ever bring its document back, without a word. A question that Paperless doesn't answer says
	 * nothing of that.
	 */
	private function noteWhenHidden(int $document): void {
		try {
			if ($this->paperless->document($document) === null) {
				$this->hidden[] = $document;
			}
		} catch (\Throwable $exception) {
			$this->logger->debug('Paperless did not say whether the account of the app still sees the document {document}: {error}', ['document' => $document, 'error' => SyncErrors::message($exception)]);
		}
	}

	/** The imported documents that no archive gets, as the account of the app no longer sees them, once for the run. */
	private function noticeOfHiddenDocuments(): void {
		if ($this->hidden === []) {
			return;
		}
		$documents = 'P' . implode(', P', array_slice($this->hidden, 0, self::HIDDEN_DOCUMENTS)) . (count($this->hidden) > self::HIDDEN_DOCUMENTS ? ', …' : '');
		$this->report->notice(SyncReport::TYPE_IMPORT_HIDDEN, "NO COPY COMES BACK: the account of the app may not view these imported documents, which belong to their user in Paperless now, so no archive gets a copy: {$documents}. Give the account the permission View on new documents, such as with a workflow of Paperless.", [
			'documents' => $documents,
			'count' => count($this->hidden),
		]);
	}

	/** The report and the log name the document of a file of the inbox that keeps the owner that Paperless gave it, and why. */
	private function keepsItsOwner(string $path, int $document, \Throwable $refusal): void {
		$this->report->error(new RunError('Import %1$s: Paperless refused to change the owner of the document %2$s, which keeps the owner that Paperless gave it: %3$s', [$path, (string)$document, RunError::of($refusal)]), null, $path);
		$this->logger->warning('The document {document} of the inbox file {path} keeps the owner that Paperless gave it, as Paperless did not make the user of Paperless of the inbox its owner: {error}', [
			'path' => $path,
			'document' => $document,
			'error' => SyncErrors::message($refusal),
		]);
	}

	/**
	 * Takes the owner from the documents of an upload, and says how that ended. A document that only
	 * a search found, a day after the upload, is left to the record of the upload, which proves
	 * whose it is (OwnerlessUploads::settle()). As for a user's document in giveOwner(), a refusal
	 * that may pass leaves the upload pending, and one that repeats for good, or that lasts as long
	 * as a task may take, ends the import with an error of this run. The parts of a split upload
	 * that take longer than that are left to the record as well.
	 *
	 * @return OwnerlessUploads::DONE|OwnerlessUploads::KEPT|OwnerlessUploads::WAITS|OwnerlessUploads::UNNAMED
	 */
	private function takeOwner(OwnerlessUploads $ownerless, ImportSucceeded $action): string {
		if (!$action->uploaded) {
			return OwnerlessUploads::KEPT;
		}
		$path = $action->context->path;
		$submittedAt = (int)($action->context->pending['submitted_at'] ?? 0);
		try {
			$outcome = $ownerless->release($this->config->targetUser, (string)($action->context->pending['task_id'] ?? ''), $action->document);
		} catch (\Throwable $exception) {
			if (!PaperlessOwnerException::endsTheWait($exception, $submittedAt, $this->now())) {
				throw $exception;
			}
			$this->report->error($action->document !== null
				? new RunError('Import %1$s: Paperless refused to change the owner of the document %2$s, which keeps the owner that Paperless gave it: %3$s', [$path, (string)$action->document, RunError::of($exception)])
				: new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), null, $path);
			$this->logger->warning('The documents of the inbox file {path} keep the owner that Paperless gave them, as Paperless did not take it away: {error}', [
				'path' => $path,
				'error' => SyncErrors::message($exception),
			]);

			return OwnerlessUploads::KEPT;
		}
		if ($outcome === OwnerlessUploads::UNNAMED) {
			$this->report->error(new RunError('Import %s: Paperless did not name the document that the upload created, so its owner stays as Paperless has it', [$path]), null, $path);
		}

		return $outcome === OwnerlessUploads::WAITS && $this->now() - $submittedAt >= ImportPlanner::TASK_TIMEOUT ? OwnerlessUploads::KEPT : $outcome;
	}

	/**
	 * The import of a file of the inbox created no document, so it moves to the error folder, next to
	 * a text that says why; its entry in the activity stream gives the reason alone. Neither the move
	 * nor the text ever replaces a file there, whatever the conflict policy: one that appeared at its
	 * free name since the plan is a conflict, and the next run finds another name. A file that
	 * changed since its upload stays where it is, without its state, so that the next run uploads
	 * its new content, and the report names the failure of its former content. Once the file has
	 * moved, its import has ended, also when Nextcloud refuses the text next to it: no later run
	 * would find the file in the inbox, so the report, the activity stream and the notification of
	 * this one give the reason.
	 */
	private function failed(ImportFailed $action): void {
		$path = $action->context->path;
		if ($action->changed || $this->changedSince($path, (string)($action->context->pending['etag'] ?? ''))) {
			if (!$this->dryRun) {
				$this->state->deleteImport($this->config->targetUser, $path);
			}
			$this->report->error(new RunError('Import %1$s: Paperless could not import its former content: %2$s; the file changed since its upload, so a run uploads its new content', [$path, RunError::plain($action->reason)]), null, $path);
			++$this->report->importsFailed;
			return;
		}
		if (!$this->dryRun) {
			$this->storage->move($this->config->targetUser, $path, $action->destination, 'skip');
			$this->writeReason($action);
			$this->state->deleteImport($this->config->targetUser, $path);
			$this->prune($path);
		}
		$this->report->uploadFailed($path, $action->destination, $action->reason);
		$this->report->importResult(SyncReport::IMPORT_FAILED, $action->destination, null, $action->reason);
		++$this->report->importsFailed;
		if ($action->unfinished !== '' && !$this->dryRun) {
			$this->logger->warning('Paperless has not finished the import of the inbox file {path} a day after its upload; it moves to the error folder, as Paperless may still import it: {error}', [
				'path' => $path,
				'error' => $action->unfinished,
				'task' => $action->taskId,
			]);
		}
	}

	/** Writes the text that says why the import of a file failed next to the file in the error folder. */
	private function writeReason(ImportFailed $action): void {
		$path = $action->destination . '.error.txt';
		try {
			$this->storage->writeText($this->config->targetUser, $path, $action->diagnostic, 'skip');
		} catch (\Throwable $exception) {
			$this->report->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), null, $path);
			$this->logger->warning('Paperless Sync could not write why the import of {file} failed into {path}: {error}', [
				'file' => $action->destination,
				'path' => $path,
				'error' => SyncErrors::message($exception),
			]);
		}
	}

	private function retryUnfinished(RetryUnfinished $action): void {
		$path = $action->context->path;
		if ($this->dryRun) {
			$this->report->error(new RunError('Import %1$s: %2$s; a run uploads it again', [$path, $action->error]), null, $path);
			return;
		}
		$minutes = $this->retryLater($path, $action->etag, $action->attempts, $action->error, RunError::plain($action->error));
		$this->logger->warning('Paperless has not finished the import of the inbox file {path} a day after its upload; it is uploaded again in {minutes} minutes: {error}', [
			'path' => $path,
			'error' => $action->error,
			'task' => $action->taskId,
			'minutes' => $minutes,
		]);
	}

	/**
	 * Saves that a file of the inbox waits for its next upload, twice as long after each failure up
	 * to a day, and reports why: the state keeps the English error, the report its record. The answer
	 * is the wait in minutes. The ID of the file, when it is known, lets the state follow the file
	 * to a new path; without one, the state keeps the ID that it has.
	 */
	private function retryLater(string $path, string $etag, int $attempts, string $error, RunError $record, int $fileId = 0): int {
		$delay = min(self::RETRY_DELAY << min($attempts - 1, 10), self::MAX_RETRY_DELAY);
		$minutes = intdiv($delay, 60);
		$now = $this->now();
		$this->state->saveImport($this->config->targetUser, $path, [
			'etag' => $etag,
			'task_id' => '',
			'status' => 'retry',
			'submitted_at' => $now,
			'attempts' => $attempts,
			'retry_at' => $now + $delay,
			'last_error' => SyncErrors::stored($error),
		] + ($fileId > 0 ? ['file_id' => $fileId] : []));
		$this->report->error(new RunError('Import %1$s: %2$s (attempt %3$s, the next in %4$s minutes)', [$path, $record, (string)$attempts, (string)$minutes]), null, $path);

		return $minutes;
	}

	/**
	 * Ends the upload of a file whose task ended; a failure of the end, such as of the move to the
	 * error folder, keeps the upload pending, as a failure of the check does.
	 *
	 * @param \Closure(): void $end
	 */
	private function checked(ImportContext $context, \Closure $end): void {
		try {
			$end();
		} catch (\Throwable $exception) {
			$this->checkFailed($context, $exception);
		}
	}

	/** The upload stays pending, with its error, so that a lasting failure is logged once. */
	private function checkFailed(ImportContext $context, \Throwable $exception): void {
		$path = $context->path;
		$error = SyncErrors::message($exception);
		$this->report->error(new RunError('Import task %1$s: %2$s', [$path, RunError::of($exception)]), null, $path);
		if (SyncErrors::changed($context->pending, $error)) {
			// Without the exception, as for the error of a document.
			$this->logger->warning('Paperless Sync could not check the import of the inbox file {path}: {error}', [
				'path' => $path,
				'error' => $error,
			]);
		}
		if (!$this->dryRun) {
			$this->state->saveImport($this->config->targetUser, $path, ['last_error' => SyncErrors::stored($error)]);
		}
	}

	/**
	 * Removes the folders of the inbox that a file left empty, when the settings say so. With
	 * "Subfolders become tags", people prepare the folders for the tags that they give, so each stays
	 * for the next file, whatever that switch says.
	 */
	private function prune(string $path): void {
		if ($this->config->pruneEmptyFolders && !$this->config->inboxFolderTags) {
			$this->report->foldersPruned += $this->storage->pruneEmptyParents($this->config->targetUser, $path, $this->inboxRoot);
		}
	}

	private function now(): int {
		return $this->clock->getTime();
	}
}
