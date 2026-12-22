<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use Psr\Log\LoggerInterface;

/**
 * With "No owner" as the owner of imported documents, takes the owner from each document that the
 * app sent to Paperless, from the inbox, with Send to Paperless or by a rule of Flow, so that every
 * user of Paperless who may view documents sees it. Paperless makes the account that uploads a
 * file the owner of its document, so the owner goes once Paperless has made the document.
 *
 * Such a document is open to everyone afterwards, so this class takes no owner without two proofs:
 *
 * - An upload since the setting created the document. Each has a record (UploadRecords::NO_OWNER),
 *   whose task names the document, or the task of a part of an upload that Paperless split by its
 *   barcodes. A document that a search finds by its content counts only with an ID above every
 *   document that had the content before the upload, which the record keeps, as UploadRecords
 *   explains. An upload from before the setting has no such record, or one of per-user ownership,
 *   whose user expects the document to be theirs alone, and its document keeps its owner, as one
 *   that Paperless had already does.
 * - The account of the app owns the document. One that someone else owns by now, such as by a
 *   workflow of Paperless, keeps that owner.
 *
 * The inbox and Send to Paperless follow the task of an upload for a day (release()). settle()
 * looks after the uploads that they follow no more, up to UploadRecords::FOLLOW after their start:
 * one whose answer never came, and one whose task Paperless ends more than a day later.
 *
 * Per-user ownership, in which each document gets the user whose file it was, has no such uploads.
 */
final class OwnerlessUploads {
	/** Every document of the upload has no owner now. */
	public const DONE = 'done';
	/** A document of the upload keeps its owner, as the upload is from before the setting or another user of Paperless has it by now, or it is gone. */
	public const KEPT = 'kept';
	/** Paperless still imports a part of the upload, which it split by its barcodes. */
	public const WAITS = 'waits';
	/** Paperless names no document of the upload. */
	public const UNNAMED = 'unnamed';

	/** The ID of the account of the app, once Paperless named it. */
	private ?int $account = null;

	public function __construct(
		private PaperlessClientInterface $paperless,
		private SyncStateRepositoryInterface $state,
		private LoggerInterface $logger,
		private bool $dryRun = false,
	) {
	}

	/** The uploads of these settings, or null when their documents keep the owner that Paperless gives them, or get a user of theirs. */
	public static function of(SyncConfig $config, PaperlessClientInterface $paperless, SyncStateRepositoryInterface $state, LoggerInterface $logger, bool $dryRun = false): ?self {
		return $config->withoutOwner() ? new self($paperless, $state, $logger, $dryRun) : null;
	}

	/**
	 * Takes the owner from the document that the task of an upload named, or, when it named none,
	 * from those of its parts, and ends the record of the upload unless something is left to do. A
	 * dry-run reads the same and changes nothing.
	 *
	 * @return self::DONE|self::KEPT|self::WAITS|self::UNNAMED
	 * @throws \Throwable when Paperless can't name the owner or the parts, or doesn't take the owner away, so that the next run tries again
	 */
	public function release(string $user, string $taskId, ?int $document): string {
		$records = array_filter(
			$this->state->allUploads(),
			static fn (array $record): bool => ($record['source'] ?? '') === UploadRecords::NO_OWNER && ($record['user_id'] ?? '') === $user && ($record['task_id'] ?? '') === $taskId,
		);
		if ($records === []) {
			return self::KEPT;
		}
		$outcome = $document !== null ? $this->takeOwner($document) : $this->releaseParts($taskId);
		if ($outcome === self::DONE || $outcome === self::KEPT) {
			array_walk($records, fn (array $record) => $this->end($record));
		}

		return $outcome;
	}

	/**
	 * Takes the owner from the documents of the uploads that neither the inbox nor Send to Paperless
	 * follows any more. What fails is an error of the report and waits for the next run, except for
	 * a refusal that repeats for good, such as 403, which ends the record: the document keeps its
	 * owner. The log has every such end, also without a run that reports it. After a Paperless that
	 * can't be reached, the other records wait as well.
	 */
	public function settle(SyncReport $report, int $now): void {
		$knownContent = new KnownContent($this->paperless, $this->state);
		foreach ($this->state->allUploads() as $record) {
			if (($record['source'] ?? '') !== UploadRecords::NO_OWNER
				|| (($record['task_id'] ?? '') !== '' && $now - (int)($record['last_attempt_at'] ?? 0) < ImportPlanner::TASK_TIMEOUT)) {
				continue;
			}
			$path = (string)($record['path'] ?? '');
			if (UploadRecords::ended($record, $now)) {
				$this->giveUp($record, $report, new RunError('Import %s: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it', [$path]));
				continue;
			}
			try {
				$this->follow($record, $knownContent);
			} catch (\Throwable $exception) {
				$error = new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]);
				if ($exception instanceof PaperlessOwnerException && $exception->permanent()) {
					$this->giveUp($record, $report, $error);
					continue;
				}
				$report->error($error, null, $path);
				if ($exception instanceof PaperlessRequestException) {
					return;
				}
			}
		}
	}

	/**
	 * Settles the upload of a record: by its task when that has ended, and otherwise, also when
	 * Paperless no longer lists the task or names no document, by the document that has its content
	 * and is newer than the upload. A task that failed created none.
	 *
	 * @param array<string, int|string|null> $record
	 * @throws \Throwable as release()
	 */
	private function follow(array $record, KnownContent $knownContent): void {
		$taskId = (string)($record['task_id'] ?? '');
		if ($taskId !== '') {
			$task = $this->paperless->taskStatus($taskId);
			if (in_array($task['status'], ImportPlanner::TASK_FAILED, true)) {
				$this->end($record);
				return;
			}
			if (in_array($task['status'], ImportPlanner::TASK_SUCCEEDED, true) && $this->release((string)($record['user_id'] ?? ''), $taskId, $task['documentId']) !== self::UNNAMED) {
				return;
			}
		}
		$document = $knownContent->newer(UploadRecords::content($record), (int)($record['known_id'] ?? 0));
		if ($document !== null) {
			$this->takeOwner($document);
			$this->end($record);
		}
	}

	/**
	 * Takes the owner from the document of each part of an upload that Paperless split by its
	 * barcodes: each part has a task of its own, which may end after that of the upload.
	 *
	 * @return self::DONE|self::KEPT|self::WAITS|self::UNNAMED
	 */
	private function releaseParts(string $taskId): string {
		$outcomes = [];
		foreach ($this->paperless->splitParts($taskId)->parts as $part) {
			$task = $this->paperless->taskStatus($part['taskId']);
			if ($task['documentId'] !== null) {
				$outcomes[] = $this->takeOwner($task['documentId']);
			} elseif (!in_array($task['status'], [...ImportPlanner::TASK_SUCCEEDED, ...ImportPlanner::TASK_FAILED], true)) {
				$outcomes[] = self::WAITS;
			}
		}

		return match (true) {
			$outcomes === [] => self::UNNAMED,
			in_array(self::WAITS, $outcomes, true) => self::WAITS,
			in_array(self::KEPT, $outcomes, true) => self::KEPT,
			default => self::DONE,
		};
	}

	/**
	 * Takes the owner from a document of the app, when the account of the app owns it. A document
	 * that Paperless doesn't show the account any more, such as one in its trash, needs nothing.
	 *
	 * @return self::DONE|self::KEPT
	 * @throws RunException when Paperless doesn't name its account, without which the app can't tell its own document from that of another user
	 */
	private function takeOwner(int $document): string {
		$read = $this->paperless->document($document);
		if ($read === null) {
			return self::KEPT;
		}
		/** @psalm-suppress MixedAssignment */
		$owner = $read['owner'] ?? null;
		if ($owner === null) {
			return self::DONE;
		}
		$this->account ??= $this->paperless->accountId();
		if ($this->account === null) {
			throw new RunException('Paperless did not name the account of the app, so the document %s keeps its owner: in Paperless, under Users & Groups, give the account the permission View for UI Settings.', [(string)$document]);
		}
		if (!is_numeric($owner) || (int)$owner !== $this->account) {
			$this->logger->info('The document {document} of an upload of Paperless Sync belongs to another user of Paperless than its account, who keeps it', ['document' => $document]);

			return self::KEPT;
		}
		if (!$this->dryRun) {
			$this->paperless->setOwner($document, null);
			$this->logger->info('The document {document} of an upload of Paperless Sync has no owner in Paperless now, as its settings say', ['document' => $document]);
		}

		return self::DONE;
	}

	/**
	 * Ends the record of an upload whose document keeps its owner, which the report and the log say.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private function giveUp(array $record, SyncReport $report, RunError $error): void {
		$path = (string)($record['path'] ?? '');
		$this->end($record);
		$report->error($error, null, $path);
		$this->logger->warning('Paperless Sync no longer follows the upload of {path} by {user}, whose document was to have no owner: {error}', [
			'path' => $path,
			'user' => (string)($record['user_id'] ?? ''),
			'error' => $error->message(),
		]);
	}

	/** @param array<string, int|string|null> $record */
	private function end(array $record): void {
		if (!$this->dryRun) {
			$this->state->deleteUpload((string)($record['user_id'] ?? ''), (string)($record['sha256'] ?? ''), (string)($record['task_id'] ?? ''));
		}
	}
}
