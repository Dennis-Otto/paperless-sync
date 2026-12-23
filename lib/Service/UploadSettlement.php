<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncReport;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Settles the records of the uploads of per-user ownership in each scheduled run, before the run
 * routes the documents, so that a document that an upload created reaches its user in the same
 * run, and nobody else:
 *
 * - A task that ended with a document gives that document its owner, as the inbox and Send to
 *   Paperless do; while Paperless refuses the owner for a reason that may pass, the record waits.
 * - A task that ended without a document ends its record.
 * - A task that ended with the split of its upload by barcodes ends its record, and the report of
 *   its user says that Paperless split the upload, with the number of its parts once Paperless
 *   lists them. No part gets an owner from the app: the parts stay with the account of the app,
 *   and WaitingDocuments holds them until someone in Paperless gives them their owner, as Paperless
 *   gives the document of each part the original name of the split file, which a note of the
 *   upload catches. The records of parts that 1.10.6 to 1.10.11 made are gone since the update
 *   (Version000250Date20261130120000).
 * - A document that a task of a user names is never the upload of the user's record of that
 *   content without a task, which takes its ID as its own. Such a record also takes the ID of a
 *   document that it finds while another record of its content still follows a task, and looks
 *   on for a newer one, as its own upload may still create one on Paperless-ngx 3.x.
 * - A record without a task, after an answer that never came or a task that Paperless no longer
 *   lists, looks for its content: a document of the account with that content and a higher ID
 *   than the record's is the upload's, as Paperless numbers its documents in ascending order.
 * - Each task of the further uploads of a content has a record of its own, which is settled on
 *   its own, so that every document that one of them creates gets its owner. A task that
 *   Paperless no longer lists leaves its content to the user's record of that content without a
 *   task, when there is one, and its record ends.
 * - A document that a task of the user names is that task's: the user's record without a task
 *   takes its ID as its own and looks on for a newer one, as Paperless-ngx 3.x imports a
 *   further upload as a second document.
 * - A document that no task names, which the records of two users find, or which one user's
 *   record finds by its content and another user's task names, gets neither owner, and both
 *   reports name it, until someone in Paperless gives it its owner, which ends both records.
 * - A record ends when its document has its owner, and after UploadRecords::FOLLOW, which the
 *   report names when no document appeared.
 *
 * Nothing is deleted, and a file in the error folder stays there. A search or a task that
 * Paperless can't answer keeps the record, and the run holds every document of the account. So
 * does a record whose document may be that of another user's record of its content, which Paperless
 * didn't answer for. A Paperless that hangs would keep the run for a minute with each record, so
 * after the first question that it leaves without an answer the other records wait for the next
 * run. A dry-run reads the same and changes nothing in Paperless or in the records; it routes the
 * documents as the run would.
 */
final class UploadSettlement {
	/**
	 * What Paperless-ngx 2.x and 3.x name as the result of the task of an upload that they split by
	 * its barcodes, in src/documents/barcodes.py, which names no document.
	 */
	public const SPLIT = 'Barcode splitting complete!';
	/**
	 * The seconds after which a failed request means that Paperless hangs: the client waits for up
	 * to a minute, while an answer with an error comes at once.
	 */
	private const PATIENCE = 30;

	private int $now;

	/** @param \Closure(): void $heartbeat the sign of life of the run, for each record */
	public function __construct(
		private PaperlessClientInterface $paperless,
		private SyncStateRepositoryInterface $state,
		private Owners $owners,
		private LoggerInterface $logger,
		private ITimeFactory $clock,
		private \Closure $heartbeat,
		private bool $dryRun,
	) {
		$this->now = $clock->getTime();
	}

	/**
	 * Settles every record, with $documents, the documents that the run read for its export,
	 * whose owners it changes as it changes them in Paperless; without them, as when the export is
	 * off, it reads the owner of each document that it finds from Paperless. The
	 * errors of a record go to the report of its user, when the run has one, or to $report. The
	 * answer is whether the run holds every document of the account, as after a failure or when
	 * two records find one document.
	 *
	 * @param array<array-key, SyncReport> $reports the reports of the users of the run
	 * @param list<array<string, mixed>> $documents
	 */
	public function settle(SyncReport $report, array $reports, array &$documents = []): bool {
		$records = $this->state->allUploads();
		if ($records === []) {
			return false;
		}
		$account = $this->paperless->accountId();
		$knownContent = new KnownContent($this->paperless, $this->state);
		/** @var array<string, true> $withoutTask the contents of each user that a record without a task follows, by "user/SHA-256" */
		$withoutTask = [];
		foreach ($records as $record) {
			if (($record['task_id'] ?? '') === '') {
				$withoutTask[self::contentOf($record)] = true;
			}
		}
		/** @var array<string, true> $expired the contents whose records ended after FOLLOW, so that the report names each once */
		$expired = [];
		$hold = false;
		/** @var list<array{array<string, int|string|null>, int, int, bool}> $candidates the record, its user of Paperless, its document and whether its task named it */
		$candidates = [];
		/** @var array<int, int> $finders how many records found each document by its content */
		$finders = [];
		/** @var array<int, string> $named the documents that a task names, with the user of that task */
		$named = [];
		/** @var array<string, array<array-key, true>> $unanswered the users of the records that Paperless didn't answer for, by the SHA-256 of their contents */
		$unanswered = [];
		$hangs = false;
		foreach ($records as $record) {
			($this->heartbeat)();
			$user = (string)($record['user_id'] ?? '');
			$path = (string)($record['path'] ?? '');
			$owner = $this->owners->paperlessUserOf($user);
			if (UploadRecords::ended($record, $this->now)) {
				$this->end($record);
				// The records of a content share their start, so they end in the same run, which the report names once.
				if (!isset($expired[self::contentOf($record)])) {
					$expired[self::contentOf($record)] = true;
					($reports[$user] ?? $report)->error(new RunError('Import %s: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it', [$path]), null, $path);
				}
				continue;
			}
			// It isn't clear whose the user of Paperless is since they have a new name there, so the document waits as well.
			if ($owner === null && $this->owners->uploaderOf($user) !== null) {
				$hold = true;
				continue;
			}
			// The user has no user of Paperless any more, or the account is theirs: their documents stay with the account.
			if ($owner === null || $owner === $account) {
				$this->end($record);
				continue;
			}
			if ($hangs) {
				$unanswered[(string)($record['sha256'] ?? '')][$user] = true;
				continue;
			}
			$asked = $this->clock->getTime();
			try {
				$found = $this->documentOf($record, $knownContent, $withoutTask);
				if ($found === false) {
					// The parts of a split upload get no owner from the app: the record ends, and the
					// report names the split, with the number of the parts that Paperless lists.
					$parts = count($this->paperless->splitParts((string)($record['task_id'] ?? ''))->parts);
					$this->end($record);
					($reports[$user] ?? $report)->uploadSplit($path, $parts);
					continue;
				}
			} catch (\Throwable $exception) {
				$hold = true;
				$hangs = $this->hung($asked);
				$unanswered[(string)($record['sha256'] ?? '')][$user] = true;
				($reports[$user] ?? $report)->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), null, $path);
				continue;
			}
			if ($found === null) {
				continue;
			}
			[$document, $byTask] = $found;
			$candidates[] = [$record, $owner, $document, $byTask];
			if ($byTask) {
				$named[$document] = $user;
			} else {
				$finders[$document] = ($finders[$document] ?? 0) + 1;
			}
		}
		// Paperless answered for each of these records, so they have a patience of their own.
		$hangs = false;
		foreach ($candidates as [$record, $owner, $document, $byTask]) {
			($this->heartbeat)();
			$user = (string)($record['user_id'] ?? '');
			$path = (string)($record['path'] ?? '');
			// The document of a task is never the upload of the user's record of that content without a
			// task, also when that record didn't find it in this run, as after a search that failed.
			if ($byTask && isset($withoutTask[self::contentOf($record)])) {
				$this->lookOnBeyond($record, $document);
			}
			// A document that only its content names may be that of another user's upload that Paperless didn't answer for.
			if ($hangs || (!$byTask && array_diff_key($unanswered[(string)($record['sha256'] ?? '')] ?? [], [$user => true]) !== [])) {
				$hold = true;
				continue;
			}
			$asked = $this->clock->getTime();
			// A document that a task of the same user names is that task's, which gives it its owner. The
			// record without a task looks on for a newer document of its content, as its own upload may
			// still create one: Paperless-ngx 3.x imports a duplicate as a second document.
			if (!$byTask && ($named[$document] ?? null) === $user) {
				$finders[$document]--;
				if (!$this->dryRun) {
					$this->state->saveUpload($user, (string)($record['sha256'] ?? ''), '', ['known_id' => $document]);
				}
				continue;
			}
			if (!$byTask && (isset($named[$document]) || $finders[$document] > 1)) {
				try {
					$current = $this->ownerOf($document, $documents);
				} catch (\Throwable $exception) {
					$hold = true;
					$hangs = $this->hung($asked);
					($reports[$user] ?? $report)->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), $document, $path);
					continue;
				}
				// The account no longer owns the document, as someone in Paperless gave it its owner: it holds
				// nothing more. The records that found it end, unless a task named it, which makes it that
				// task's document, and the record looks on for its own.
				if ($account !== null && $current !== $account) {
					if ($finders[$document] > 1 || $current === $owner) {
						$this->endOrLookOn($record, $document);
					}
					continue;
				}
				$hold = true;
				($reports[$user] ?? $report)->error(new RunError('Import %1$s: Paperless created the document %2$s with its content after the uploads of more than one user, so it stays with the account of the app until someone in Paperless gives it its owner', [$path, (string)$document]), $document, $path);
				continue;
			}
			try {
				$this->giveOwner($record, $owner, $account, $document, $byTask, $reports[$user] ?? $report, $documents);
			} catch (\Throwable $exception) {
				$hold = true;
				$hangs = $this->hung($asked);
				($reports[$user] ?? $report)->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), $document, $path);
			}
		}
		$this->noticeOfWaitingUploads($report, $account);

		return $hold;
	}

	/** Whether a request that failed, asked at $asked, waited so long that Paperless hangs. */
	private function hung(int $asked): bool {
		return $this->clock->getTime() - $asked >= self::PATIENCE;
	}

	/**
	 * The document that the upload of a record created, as far as Paperless shows it, and whether
	 * its task named it: the task's document, or, for a record without a task, the newer document
	 * with its content. A task that ended without a document ends the record, and one that Paperless
	 * still lists unfinished keeps it waiting. A task that Paperless no longer lists, or that
	 * ended without naming its document, leaves the record to its content, as after an answer that
	 * never came; when another record of the user already follows that content, that one looks for
	 * it, and this one ends.
	 *
	 * A task that ended with the split of its upload by barcodes names no document either: the
	 * answer false ends the record, as no part gets an owner from the app.
	 *
	 * @param array<string, int|string|null> $record which then has no task when its content takes the task's place
	 * @param array<string, true> $withoutTask the contents of each user that a record without a task follows
	 * @return array{int, bool}|false|null the document and whether its task named it, false for a split upload, or null for none
	 * @throws \Throwable when Paperless can't answer for the task or the search
	 */
	private function documentOf(array &$record, KnownContent $knownContent, array &$withoutTask): array|false|null {
		$taskId = (string)($record['task_id'] ?? '');
		if ($taskId !== '') {
			$task = $this->paperless->taskStatus($taskId);
			$succeeded = in_array($task['status'], ImportPlanner::TASK_SUCCEEDED, true);
			if ($succeeded && $task['documentId'] !== null) {
				return [$task['documentId'], true];
			}
			if ($succeeded && str_contains($task['message'], self::SPLIT)) {
				return false;
			}
			if (in_array($task['status'], ImportPlanner::TASK_FAILED, true)) {
				$this->end($record);
				return null;
			}
			if (!$succeeded && $task['listed']) {
				return null;
			}
			if (isset($withoutTask[self::contentOf($record)])) {
				$this->end($record);
				return null;
			}
			$withoutTask[self::contentOf($record)] = true;
			if (!$this->dryRun) {
				$this->state->saveUpload((string)($record['user_id'] ?? ''), (string)($record['sha256'] ?? ''), $taskId, ['task_id' => '']);
			}
			$record['task_id'] = '';
		}

		$document = $knownContent->newer(UploadRecords::content($record), (int)($record['known_id'] ?? 0));

		return $document !== null ? [$document, false] : null;
	}

	/**
	 * Gives the document of an upload its owner, the user of Paperless of the record's user, when
	 * the account of the app still owns it, and names it in the user's report. A document that has
	 * its owner already ends the record, as after the inbox gave it; one of another owner ends it
	 * only when the task named it, as someone in Paperless then gave it its owner, and else isn't
	 * the upload's. While Paperless refuses the owner for a reason that may pass, the record waits
	 * for it, and the run holds the documents of the account; a refusal for good, such as 403 for an
	 * account that may not change the document, ends the record, and the document keeps the owner
	 * that Paperless gave it, as for the inbox, which the report says.
	 *
	 * @param array<string, int|string|null> $record
	 * @param list<array<string, mixed>> $documents
	 * @throws \Throwable when Paperless can't name the owner, or refuses the new one for a reason that may pass, so that the record waits for it
	 */
	private function giveOwner(array $record, int $owner, ?int $account, int $document, bool $byTask, SyncReport $report, array &$documents): void {
		$path = (string)($record['path'] ?? '');
		$read = $this->read($document, $documents);
		$current = self::owner($read);
		if ($current === $owner) {
			$this->settled($record, $byTask, $document);
			return;
		}
		if ($current === null || $current !== $account) {
			if ($byTask) {
				$this->end($record);
			}
			return;
		}
		if (!$this->dryRun) {
			try {
				$this->paperless->setOwner($document, $owner);
			} catch (\Throwable $exception) {
				// Only a refusal that repeats for good ends the wait: the document may appear long after
				// the upload, so the time since the upload says nothing, and the record ends anyway.
				if (!$exception instanceof PaperlessOwnerException || !$exception->permanent()) {
					throw $exception;
				}
				$this->end($record);
				$report->error(new RunError('Import %1$s: Paperless refused to change the owner of the document %2$s, which keeps the owner that Paperless gave it: %3$s', [$path, (string)$document, RunError::of($exception)]), $document, $path);
				return;
			}
			$this->settled($record, $byTask, $document);
			$this->logger->info('The document {document} of the upload of {path} by {user} got the user of Paperless of {user} as its owner', [
				'document' => $document,
				'path' => $path,
				'user' => (string)($record['user_id'] ?? ''),
			]);
		}
		$documents = array_map(
			/**
			 * @param array<string, mixed> $read
			 * @return array<string, mixed>
			 */
			static fn (array $read): array => is_numeric($read['id'] ?? null) && (int)$read['id'] === $document ? array_replace($read, ['owner' => $owner]) : $read,
			$documents,
		);
		$report->uploadSucceeded($path, $document);
		$report->importResult(SyncReport::IMPORTED, $path, $document);
	}

	/**
	 * The owner of a document, from the documents that the run read, or from Paperless, or null for
	 * a document without one or that Paperless doesn't show.
	 *
	 * @param list<array<string, mixed>> $documents
	 */
	private function ownerOf(int $document, array $documents): ?int {
		return self::owner($this->read($document, $documents));
	}

	/**
	 * A document as the run read it, or as Paperless shows it, with its owner and its original
	 * name, or null for one that Paperless doesn't show.
	 *
	 * @param list<array<string, mixed>> $documents
	 * @return array<string, mixed>|null
	 */
	private function read(int $document, array $documents): ?array {
		$read = null;
		foreach ($documents as $candidate) {
			if (is_numeric($candidate['id'] ?? null) && (int)$candidate['id'] === $document) {
				$read = $candidate;
			}
		}

		return $read ?? $this->paperless->document($document);
	}

	/**
	 * The owner of a document as the run read it, or null for one without one or that Paperless
	 * doesn't show.
	 *
	 * @param array<string, mixed>|null $read
	 */
	private static function owner(?array $read): ?int {
		/** @psalm-suppress MixedAssignment */
		$owner = $read['owner'] ?? null;

		return is_numeric($owner) ? (int)$owner : null;
	}

	/**
	 * The records that hold the documents of the account after the settling, in one notice of the
	 * report: whose uploads, and since when. The notice names no document.
	 */
	private function noticeOfWaitingUploads(SyncReport $report, ?int $account): void {
		$since = [];
		foreach ($this->state->allUploads() as $record) {
			$user = (string)($record['user_id'] ?? '');
			$owner = $this->owners->paperlessUserOf($user);
			if ($owner !== null && $owner !== $account && UploadRecords::holds($record, $this->now)) {
				$since[$user] = min($since[$user] ?? PHP_INT_MAX, (int)($record['created_at'] ?? 0));
			}
		}
		if ($since === []) {
			return;
		}
		$uploads = implode(', ', array_map(static fn (int|string $user, int $time): string => $user . ' (' . gmdate('Y-m-d H:i', $time) . ' UTC)', array_keys($since), $since));
		$report->notice(SyncReport::TYPE_UPLOADS_WAITING, "UPLOADS WAITING: the documents of the account of the app stay where they are while an upload may still create its document, of {$uploads}.", [
			'uploads' => $uploads,
			'count' => count($since),
		]);
	}

	/**
	 * Ends the record of a document that has its owner now: a record whose task named it, and a
	 * record without a task as endOrLookOn() says.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private function settled(array $record, bool $byTask, int $document): void {
		if ($byTask) {
			$this->end($record);
			return;
		}
		$this->endOrLookOn($record, $document);
	}

	/**
	 * Ends a record without a task on a document of its content that has its owner, unless another
	 * record of the same user and content still follows a task: that task may have created the
	 * document, so the record takes its ID as its own and looks on for a newer one, as its own
	 * upload may still create one on Paperless-ngx 3.x. Without such a record it ends, and after
	 * UploadRecords::FOLLOW in any case.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private function endOrLookOn(array $record, int $document): void {
		foreach ($this->state->findUploads((string)($record['user_id'] ?? ''), (string)($record['sha256'] ?? '')) as $other) {
			if ((string)($other['task_id'] ?? '') !== '') {
				$this->lookOnBeyond($record, $document);
				return;
			}
		}
		$this->end($record);
	}

	/**
	 * The user's record of the content of this record without a task takes the ID of a document
	 * of the content as its own, when it is higher, and looks on for a newer document.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private function lookOnBeyond(array $record, int $document): void {
		$user = (string)($record['user_id'] ?? '');
		$sha256 = (string)($record['sha256'] ?? '');
		$withoutTask = UploadRecords::withoutTask($this->state->findUploads($user, $sha256));
		if (!$this->dryRun && $withoutTask !== null && (int)($withoutTask['known_id'] ?? 0) < $document) {
			$this->state->saveUpload($user, $sha256, '', ['known_id' => $document]);
		}
	}

	/** @param array<string, int|string|null> $record */
	private function end(array $record): void {
		if (!$this->dryRun) {
			$this->state->deleteUpload((string)($record['user_id'] ?? ''), (string)($record['sha256'] ?? ''), (string)($record['task_id'] ?? ''));
		}
	}

	/**
	 * The user and the content of a record, which the user's other records of the content share.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private static function contentOf(array $record): string {
		return (string)($record['user_id'] ?? '') . '/' . (string)($record['sha256'] ?? '');
	}
}
