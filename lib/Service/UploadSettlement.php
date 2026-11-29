<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SplitUpload;
use OCA\PaperlessSync\Model\SyncReport;
use Psr\Log\LoggerInterface;

/**
 * Settles the records of the uploads of per-user ownership in each scheduled run, before the run
 * routes the documents, so that a document that an upload created reaches its user in the same
 * run, and nobody else:
 *
 * - A task that ended with a document gives that document its owner, as the inbox and Send to
 *   Paperless do; while Paperless refuses the owner for a reason that may pass, the record waits.
 * - A task that ended without a document ends its record.
 * - A task that ended with the split of its upload by barcodes hands its record over to the tasks
 *   that Paperless queued for the parts, a record for each with the start of the upload, so that
 *   each part's document gets its owner, and the report says that Paperless split the upload.
 *   A task of another upload of the app, which UploadNotes keeps, is no part. Parts that the app
 *   can't tie to this upload alone, as when another task of the account that Paperless named
 *   alike ran at the same time and Paperless split it, or it ended otherwise than with a document,
 *   or an upload of the time of the split whose answer never came may have the name of one or may
 *   have been split, get no owner: the record holds the documents of the account, and the report
 *   names the parts, until someone in Paperless gives each of them its owner, or until
 *   UploadRecords::FOLLOW. No later run ties them, whatever it knows then.
 * - Paperless gives the document of each part the name of the upload's file as its original
 *   name, and names the task of the upload after that name as it writes the file
 *   (UploadNotes::fileName()), so the record of a part keeps the name of that task, split_name,
 *   and a part's document gets its owner only when its original name gives that name. A task
 *   among the parts whose document has another original name, or none, such as a single file of
 *   the account named like a part, is no part of the upload: its record ends, the report names
 *   the part's file, and the document stays with the account, whoever uploaded it.
 * - A part that Paperless splits again, as when the page that starts it carries a separator and
 *   an ASN barcode, hands its record over to the tasks of its own parts in the same way, and their
 *   records keep the name of the task of the user's upload, however often Paperless splits them:
 *   Paperless queues each part with the metadata of the file that it splits, so their documents
 *   have the original name of the upload and get its user. The parts of a file named like a part
 *   that Paperless split in turn have that file's original name, so they are no parts either.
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
 * Paperless can't answer keeps the record, and the run holds every document of the account. A
 * dry-run reads the same and changes nothing in Paperless or in the records; it routes the
 * documents as the run would.
 */
final class UploadSettlement {
	/**
	 * What Paperless-ngx 2.x and 3.x name as the result of the task of an upload that they split by
	 * its barcodes, in src/documents/barcodes.py, which names no document.
	 */
	public const SPLIT = 'Barcode splitting complete!';

	/**
	 * What Paperless answered in this run for the task of a note, and the tasks of its parts once
	 * it split the upload, by the task, so that the run asks for each once.
	 *
	 * @var array<string, array{task: array{status: string, message: string, documentId: int|null, listed: bool}, parts?: list<array{taskId: string, fileName: string, part: int}>}>
	 */
	private array $noteTasks = [];

	/**
	 * The margin around the time of a split upload within which an upload of another user whose
	 * answer never came may be one of its parts, or may have been split while it ran, in seconds: a
	 * day, the time that the app gives Paperless for an answer (UploadRecords::LOST_ANSWER). It
	 * covers an upload that goes on for up to an hour before Paperless queues its task, and a
	 * Paperless that takes the file after the app stopped waiting for its answer. Both ends of the
	 * window are times of the clock of Nextcloud, which the times of the notes are too, so the clock
	 * of Paperless, which may differ, moves neither (endOfSplit()).
	 */
	private const CLAIM_MARGIN = UploadRecords::LOST_ANSWER;

	public function __construct(
		private PaperlessClientInterface $paperless,
		private SyncStateRepositoryInterface $state,
		private Owners $owners,
		private LoggerInterface $logger,
		private int $now,
		private bool $dryRun,
	) {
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
		$this->noteTasks = [];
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
		/** @var array<string, string> $followedTasks the tasks that a record follows, with its content, to which no split upload of another content can tie its parts */
		$followedTasks = [];
		foreach ($records as $record) {
			if (($record['task_id'] ?? '') !== '') {
				$followedTasks[(string)$record['task_id']] = self::contentOf($record);
			}
		}
		// The records of the parts of a split upload are settled in the same run, after the records that found them.
		$queue = $records;
		while ($queue !== []) {
			/** @var list<array{array<string, int|string|null>, SplitUpload}> $splits the records whose upload Paperless split by its barcodes, with what the list of tasks says about it */
			$splits = [];
			foreach ($queue as $record) {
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
				// The user has no user of Paperless any more, or the account is theirs: their documents stay with the account.
				if ($owner === null || $owner === $account) {
					$this->end($record);
					continue;
				}
				try {
					$found = $this->documentOf($record, $knownContent, $withoutTask);
					if ($found === false) {
						$splits[] = [$record, $this->paperless->splitParts((string)($record['task_id'] ?? ''))];
						continue;
					}
				} catch (\Throwable $exception) {
					$hold = true;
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
			$queue = $this->followParts($splits, $followedTasks, $reports, $report, $documents, $account, $hold);
		}
		foreach ($candidates as [$record, $owner, $document, $byTask]) {
			$user = (string)($record['user_id'] ?? '');
			$path = (string)($record['path'] ?? '');
			// The document of a task is never the upload of the user's record of that content without a
			// task, also when that record didn't find it in this run, as after a search that failed.
			if ($byTask && isset($withoutTask[self::contentOf($record)])) {
				$this->lookOnBeyond($record, $document);
			}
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
				($reports[$user] ?? $report)->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), $document, $path);
			}
		}
		$this->noticeOfWaitingUploads($report, $account);

		return $hold;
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
	 * answer false hands the record over to the tasks of the parts.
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
	 * Hands the records of the uploads that Paperless split by their barcodes over to the tasks of
	 * their parts: a record for each part, with the start and the content of the upload, the name
	 * of the task of the upload and that of the part, which the run settles next, while the record
	 * of the upload ends. The task of an upload of the app,
	 * which a note names, is no part. The other parts are the upload's for sure when Paperless
	 * numbered them from 0 on, each once, no split upload of another user may have queued one of
	 * them, as Paperless gave both files the same stem, whether a record or a note follows that
	 * upload, no upload of another user whose answer never came may have the name of one of them
	 * or may have been split into parts of that stem, as claimsOfNotes() compares it, and no record
	 * already follows one of them for another
	 * content, as the part of an earlier upload of that name. While a noted upload of another user
	 * that Paperless named alike still runs, the record waits.
	 * Otherwise the record of the upload stays and holds the documents of the account, and the
	 * report names the parts, until the documents of all of them have an owner other than the
	 * account, which someone in Paperless gave them, or until the record ends. The record keeps
	 * that it holds them (held_at), so that no later run ties them once a note that held them has
	 * ended, or its user is gone.
	 *
	 * @param list<array{array<string, int|string|null>, SplitUpload}> $splits
	 * @param array<string, string> $followedTasks the tasks that a record follows, with its content, to which the run adds those of the parts
	 * @param array<array-key, SyncReport> $reports
	 * @param list<array<string, mixed>> $documents
	 * @return list<array<string, int|string|null>> the records of the parts
	 */
	private function followParts(array $splits, array &$followedTasks, array $reports, SyncReport $report, array $documents, ?int $account, bool &$hold): array {
		if ($splits === []) {
			return [];
		}
		$notes = $this->state->allUploadNotes();
		/** @var array<string, true> $notedTasks the tasks of the uploads of the app, none of which is a part */
		$notedTasks = [];
		foreach ($notes as $note) {
			if ((string)($note['task_id'] ?? '') !== '') {
				$notedTasks[(string)$note['task_id']] = true;
			}
		}
		// A task that a note or a record names is no upload of a note without a task.
		$known = $notedTasks + array_fill_keys(array_keys($followedTasks), true);
		/** @var array<string, true> $splitTasks the tasks of the split uploads of this round */
		$splitTasks = [];
		/** @var array<string, array<string, true>> $claims the users whose split uploads may have queued each task of a part, each as "u" and its ID */
		$claims = [];
		/** @var list<array{array<string, int|string|null>, list<array{taskId: string, fileName: string, part: int}>, SplitUpload}> $rounds the records with the tasks of their parts, none of which a note names */
		$rounds = [];
		foreach ($splits as [$record, $split]) {
			$splitTasks[(string)($record['task_id'] ?? '')] = true;
			$parts = array_values(array_filter($split->parts, static fn (array $part): bool => !isset($notedTasks[$part['taskId']])));
			$rounds[] = [$record, $parts, $split];
			foreach ($parts as $part) {
				$claims[$part['taskId']]['u' . (string)($record['user_id'] ?? '')] = true;
			}
		}
		$followed = [];
		foreach ($rounds as [$record, $parts, $split]) {
			$user = (string)($record['user_id'] ?? '');
			$path = (string)($record['path'] ?? '');
			// Once a run found that the parts can't be told apart, no later run ties them: what the app
			// knew of the other uploads then, such as a note that ends first or a user who is deleted
			// since, may be gone by now.
			$held = (int)($record['held_at'] ?? 0) > 0;
			if (!$held) {
				try {
					$noted = $this->claimsOfNotes($record, $parts, $split, $notes, $splitTasks, $known + $splitTasks, $user);
				} catch (\Throwable $exception) {
					$hold = true;
					($reports[$user] ?? $report)->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), null, $path);
					continue;
				}
				// A noted upload of the same name still runs, and its parts may be among these: the record waits for its end.
				if ($noted === null) {
					$hold = true;
					continue;
				}
				foreach ($noted as $taskId => $users) {
					$noted[$taskId] = ($claims[$taskId] ?? []) + $users;
				}
				if (self::tied($parts, $noted + $claims, $followedTasks, self::contentOf($record))) {
					// A part that Paperless splits again keeps the name of the user's upload, which the
					// documents of its parts carry, however often Paperless splits it; only the record of
					// an upload itself, and a record of a part from before the names, takes the name of its task.
					$name = (string)($record['split_name'] ?? '');
					foreach ($parts as $part) {
						$followedTasks[$part['taskId']] = self::contentOf($record);
						$values = array_intersect_key($record, array_flip(['source', 'path', 'md5', 'known_id', 'last_attempt_at', 'created_at']));
						$values['split_name'] = $name !== '' ? $name : $split->fileName;
						$values['part_name'] = $part['fileName'];
						$followed[] = ['task_id' => $part['taskId']] + $values + $record;
						if (!$this->dryRun) {
							$this->state->saveUpload($user, (string)($record['sha256'] ?? ''), $part['taskId'], $values);
						}
					}
					$this->end($record);
					($reports[$user] ?? $report)->uploadSplit($path, count($parts));
					continue;
				}
			}
			// The parts stay held until the record ends, also when Paperless can't answer next; a split
			// that lists no part yet holds only until it lists them.
			if (!$held && $parts !== [] && !$this->dryRun) {
				$this->state->saveUpload($user, (string)($record['sha256'] ?? ''), (string)($record['task_id'] ?? ''), ['held_at' => $this->now]);
			}
			try {
				if ($this->partsHaveTheirOwners($parts, $account, $documents)) {
					$this->end($record);
					continue;
				}
			} catch (\Throwable $exception) {
				$hold = true;
				($reports[$user] ?? $report)->error(new RunError('Import %1$s: %2$s', [$path, RunError::of($exception)]), null, $path);
				continue;
			}
			$hold = true;
			($reports[$user] ?? $report)->error($parts === []
				? new RunError('Import %s: Paperless split the upload by its barcodes, but lists no task of its parts, so the documents of the account of the app stay where they are until it does, up to 30 days after the upload', [$path])
				: new RunError('Import %1$s: Paperless split the upload by its barcodes, and its parts %2$s can\'t be told apart from those of another upload of the same name, so they stay with the account of the app until someone in Paperless gives them their owner', [$path, implode(', ', array_map(static fn (array $part): string => $part['fileName'], $parts))]), null, $path);
		}

		return $followed;
	}

	/**
	 * The other users whose uploads of the app, by their notes, may have queued a task of a part of
	 * a split upload of $user, by the task, each as "u" and the ID:
	 *
	 * - The user of a noted upload whose name of the file has the stem of the parts, as when a
	 *   shared scanner names each scan the same. The name counts as Paperless gave it, in the list
	 *   of tasks that named the parts, so that no character that Paperless cleans otherwise than the
	 *   app can hide it. When Paperless split that upload, its parts are that user's; when its task
	 *   ended otherwise, every part is, unless the task created a document or didn't run while the
	 *   task of the split upload ran (claimsOfTask()). Null while such an upload still runs, as
	 *   Paperless may have queued its parts already but not yet named them.
	 * - The user of an upload whose answer never came, which may be the task of a part when
	 *   UploadNotes::mayName() says that Paperless may have named its file so, and which Paperless
	 *   may have split as well, when UploadNotes::mayStem() says that it may have given its file the
	 *   stem of the parts. Paperless's name of such an upload can't be read, so the comparisons are
	 *   on the safe side: a part that it may be counts as claimed, which holds the parts and never
	 *   ties them. Its task, when Paperless lists one that may be it and created it within
	 *   CLAIM_MARGIN of the note (lostTasks()), counts as the task of a noted upload, also when the
	 *   upload went up long before the split, as its task may have waited in the queue of Paperless;
	 *   when it lists none, the upload claims every part.
	 * - The user of a noted upload whose task Paperless no longer lists, as after someone deleted
	 *   it in Paperless or an upgrade of Paperless dropped its tasks, which counts as an upload whose
	 *   answer never came that Paperless lists no task of: it claims every part when Paperless may
	 *   have given its file the stem of the parts.
	 * - Every other task of the account whose name of the file has the stem of the parts, which no
	 *   note or record names, as "t" and the task: it counts as the task of a noted upload, by its
	 *   own times in the list, as the task of an upload whose note ended or went with its deleted
	 *   user, of single ownership before every upload had a note, or of another client of the
	 *   account. A task whose times Paperless doesn't name counts as one that ran beside the split.
	 *
	 * Otherwise a note without a task, or whose task Paperless no longer lists, counts only when its
	 * upload is of the time of the split, from CLAIM_MARGIN before the start of the record of $user up to
	 * CLAIM_MARGIN after the end of its task by the clock of Nextcloud (endOfSplit()), so that such a claim
	 * holds no split for the 30 days of its note.
	 *
	 * The uploads of $user count for nothing: whichever of them a part is, its document is theirs.
	 * The answer holds only for this run: a record whose parts the app couldn't tell apart once
	 * keeps them held until it ends (followParts()).
	 *
	 * @param array<string, int|string|null> $record the record of the split upload of $user
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts
	 * @param list<array<string, int|string|null>> $notes
	 * @param array<string, true> $splitTasks the tasks of the split uploads of the round, whose parts count already
	 * @param array<string, true> $known the tasks that a note or a record names
	 * @return array<string, array<string, true>>|null
	 * @throws \Throwable when Paperless can't answer for a task or list its tasks
	 */
	private function claimsOfNotes(array $record, array $parts, SplitUpload $split, array $notes, array $splitTasks, array $known, string $user): ?array {
		if ($parts === []) {
			return [];
		}
		$stem = ltrim((string)preg_replace('/_document_\d+\.pdf$/D', '', $parts[0]['fileName']), ' ');
		$from = (int)($record['created_at'] ?? 0) - self::CLAIM_MARGIN;
		$end = self::endOfSplit($record, $split);
		// How far the clock of Paperless is ahead of that of Nextcloud, by the start of the task of the split upload.
		$ahead = $split->created !== null ? $split->created - self::lastAttempt($record) : null;
		$claims = [];
		foreach ($notes as $note) {
			$other = 'u' . ($note['user_id'] ?? '');
			$name = (string)($note['name'] ?? '');
			$taskId = (string)($note['task_id'] ?? '');
			$created = (int)($note['created_at'] ?? 0);
			if ($other === 'u' . $user || isset($splitTasks[$taskId])) {
				continue;
			}
			if ($taskId !== '' && isset($split->names[$taskId])) {
				if (UploadNotes::stem(ltrim($split->names[$taskId], ' ')) === $stem && !$this->claimsOfTask($taskId, $split, $parts, $other, $claims)) {
					return null;
				}
				continue;
			}
			// Without the end of the task of the split, the note may be of its time until now.
			$ofItsTime = $created >= $from && ($end === null || $created <= $end + self::CLAIM_MARGIN);
			if ($taskId === '' && $ofItsTime) {
				foreach ($parts as $part) {
					if (UploadNotes::mayName($name, $part['fileName'])) {
						$claims[$part['taskId']][$other] = true;
					}
				}
			}
			if (!UploadNotes::mayStem($name, $stem)) {
				continue;
			}
			// A task that Paperless lists shows by its own times whether it ran while the split ran, also after a long queue.
			$lost = $taskId === '' ? self::lostTasks($name, $stem, $split, $known, $ahead === null ? null : $created + $ahead) : [];
			if ($lost === [] && $ofItsTime) {
				self::claimEvery($parts, $other, $claims);
			}
			foreach ($lost as $lostTask) {
				if (!$this->claimsOfTask($lostTask, $split, $parts, $other, $claims)) {
					return null;
				}
			}
		}
		// Every other task of the account with the stem of the parts counts by its own times as well,
		// as the task of an upload whose note ended or went with its user, of single ownership before
		// the note of every upload, or of another client. One that Paperless created more than
		// UploadRecords::FOLLOW before the split started, by its clock, is of no upload whose record
		// is still open, as one that a stopped worker of Paperless left behind as running.
		foreach ($split->times as $taskId => [$created]) {
			$old = $created !== null && $split->created !== null && $created < $split->created - UploadRecords::FOLLOW;
			if (!$old && !isset($known[$taskId]) && UploadNotes::stem(ltrim($split->names[$taskId] ?? '', ' ')) === $stem && !$this->claimsOfTask($taskId, $split, $parts, 't' . $taskId, $claims)) {
				return null;
			}
		}

		return $claims;
	}

	/**
	 * Adds the claims of the task of an upload of $other, a user as "u" and the ID or a task that
	 * no note names as "t" and the task, whose name of the file has the stem of the parts, to
	 * $claims: none when the task ended before the task of
	 * the split upload started, or Paperless created it after that one ended, by the times of the
	 * list, which are times of the clock of Paperless, as it queued none of the parts then, and the
	 * app asks nothing; else the parts of that upload, when Paperless split it; none, when the task
	 * created a document, or is still in the queue of Paperless; and every part when it ended
	 * otherwise, as with a failure after it queued parts, or when Paperless no longer lists it,
	 * or when it had run for longer than ImportPlanner::TASK_TIMEOUT when the split started.
	 * The answer false says that the task still runs.
	 *
	 * Paperless-ngx 2.x and 3.x queue the parts of a split in BarcodePlugin.run(), which then ends
	 * the task with SPLIT or fails, so a task that created a document queued none: ConsumerPlugin,
	 * which creates the document, runs only after BarcodePlugin found no separator (read in
	 * src/documents/barcodes.py and tasks.py of v2.20.15 and v3.5.1). A failure may come after
	 * BarcodePlugin queued parts, as when the disk is full while it copies the next one, and the
	 * message of a failure doesn't say where it came from, so every failure claims every part.
	 *
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts
	 * @param array<string, array<string, true>> $claims
	 * @throws \Throwable when Paperless can't answer for the task or list the tasks of its parts
	 */
	private function claimsOfTask(string $taskId, SplitUpload $split, array $parts, string $other, array &$claims): bool {
		[$started, $ended] = $split->times[$taskId] ?? [null, null];
		if (($started !== null && $split->done !== null && $started > $split->done) || ($ended !== null && $split->created !== null && $ended < $split->created)) {
			return true;
		}
		$this->noteTasks[$taskId] ??= ['task' => $this->paperless->taskStatus($taskId)];
		$task = $this->noteTasks[$taskId]['task'];
		$succeeded = in_array($task['status'], ImportPlanner::TASK_SUCCEEDED, true);
		if ($succeeded && str_contains($task['message'], self::SPLIT)) {
			$this->noteTasks[$taskId]['parts'] ??= $this->paperless->splitParts($taskId)->parts;
			foreach ($this->noteTasks[$taskId]['parts'] as $part) {
				$claims[$part['taskId']][$other] = true;
			}
			return true;
		}
		// Paperless-ngx 2.x lists a failed task as ended a moment before it writes the reason, which taskStatus() reads as pending.
		// Without the times of the task in the list, as for a task of another owner, a pending task may be such a failure as well.
		$pending = $task['status'] === 'PENDING';
		// A task that has run for longer than ImportPlanner::TASK_TIMEOUT when the split started was
		// left behind, as by a stopped worker of Paperless, and counts as one that ended otherwise.
		$stale = !$pending && $started !== null && $split->created !== null && $split->created - $started > ImportPlanner::TASK_TIMEOUT;
		if ($task['listed'] && !$succeeded && !in_array($task['status'], ImportPlanner::TASK_FAILED, true) && $ended === null && !$stale && (!$pending || isset($split->times[$taskId]))) {
			// A task in the queue of Paperless starts after the end of the split, so none of its parts can be among these.
			return $pending;
		}
		if (!$succeeded || $task['documentId'] === null) {
			self::claimEvery($parts, $other, $claims);
		}

		return true;
	}

	/**
	 * The tasks that Paperless lists of an upload whose answer never came, with the name that the
	 * note keeps: the tasks of the account, the owner of the task of the split upload, that no note
	 * or record names, whose name of the file has the stem of the parts, which Paperless may have
	 * made of that name (UploadNotes::mayName()), and which Paperless created within CLAIM_MARGIN of
	 * the note, whose time $noted is by the clock of Paperless, or null when Paperless doesn't name
	 * the start of the split upload's task. A task without its start counts as one of the note's
	 * time, and so does every task while $noted is null.
	 *
	 * @param array<string, true> $known the tasks that a note or a record names
	 * @return list<string>
	 */
	private static function lostTasks(string $name, string $stem, SplitUpload $split, array $known, ?int $noted): array {
		$tasks = [];
		foreach ($split->times as $taskId => [$created]) {
			$named = $split->names[$taskId] ?? '';
			$ofTheNote = $noted === null || $created === null || abs($created - $noted) <= self::CLAIM_MARGIN;
			if (!isset($known[$taskId]) && $ofTheNote && UploadNotes::stem(ltrim($named, ' ')) === $stem && UploadNotes::mayName($name, $named)) {
				$tasks[] = $taskId;
			}
		}

		return $tasks;
	}

	/**
	 * The last attempt of the upload of a record by the clock of Nextcloud, at which its task
	 * started: the record's start for a record that keeps no last attempt.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private static function lastAttempt(array $record): int {
		return max((int)($record['last_attempt_at'] ?? 0), (int)($record['created_at'] ?? 0));
	}

	/**
	 * The end of the task of a split upload by the clock of Nextcloud, or null when Paperless names
	 * neither its start nor its end: the start of the upload whose task it is, the last attempt of
	 * the record, plus the time that the task took by the clock of Paperless, so that the window of
	 * the notes compares times of one clock, whatever the clock of Paperless says. Paperless creates
	 * the task once the upload has reached it, up to an hour later, which CLAIM_MARGIN covers.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private static function endOfSplit(array $record, SplitUpload $split): ?int {
		if ($split->created === null || $split->done === null) {
			return null;
		}

		return self::lastAttempt($record) + $split->done - $split->created;
	}

	/**
	 * Every part counts as claimed by the user $other, as "u" and the ID.
	 *
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts
	 * @param array<string, array<string, true>> $claims
	 */
	private static function claimEvery(array $parts, string $other, array &$claims): void {
		foreach ($parts as $part) {
			$claims[$part['taskId']][$other] = true;
		}
	}

	/**
	 * Whether the parts of a split upload are the upload's for sure: Paperless numbered them from 0
	 * on, each once, no other user's split upload may have queued one of them, and no record of
	 * another content already follows one of them.
	 *
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts
	 * @param array<string, array<string, true>> $claims
	 * @param array<string, string> $followedTasks the tasks that a record follows, with its content
	 * @param string $content the content of the split upload, as "user/SHA-256"
	 */
	private static function tied(array $parts, array $claims, array $followedTasks, string $content): bool {
		foreach ($parts as $index => $part) {
			if ($part['part'] !== $index || count($claims[$part['taskId']] ?? []) !== 1 || ($followedTasks[$part['taskId']] ?? $content) !== $content) {
				return false;
			}
		}

		return $parts !== [];
	}

	/**
	 * Whether every part of a split upload that the app can't tie to it has ended, and someone in
	 * Paperless gave the document of each its owner: none is the account's any more.
	 *
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts
	 * @param list<array<string, mixed>> $documents
	 * @throws \Throwable when Paperless can't answer for a task or a document
	 */
	private function partsHaveTheirOwners(array $parts, ?int $account, array $documents): bool {
		foreach ($parts as $part) {
			$task = $this->paperless->taskStatus($part['taskId']);
			if (in_array($task['status'], ImportPlanner::TASK_FAILED, true)) {
				continue;
			}
			if (!in_array($task['status'], ImportPlanner::TASK_SUCCEEDED, true) || $task['documentId'] === null || $this->ownerOf($task['documentId'], $documents) === $account) {
				return false;
			}
		}

		return $parts !== [];
	}

	/**
	 * Gives the document of an upload its owner, the user of Paperless of the record's user, when
	 * the account of the app still owns it, and names it in the user's report. A document that has
	 * its owner already ends the record, as after the inbox gave it; one of another owner ends it
	 * only when the task named it, as someone in Paperless then gave it its owner, and else isn't
	 * the upload's. The document of a part gets the owner only when its original name gives the
	 * name of the task of the split upload, as UploadNotes::fileName() makes it; otherwise the
	 * record ends, the report names the part's file, and the document keeps the account as its
	 * owner. While Paperless refuses the owner for a reason that may pass, the record waits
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
		$split = (string)($record['split_name'] ?? '');
		/** @psalm-suppress MixedAssignment */
		$original = $read['original_file_name'] ?? null;
		// A task among the parts whose document Paperless names otherwise than the split upload is
		// no part of it, such as a single file of the account named like a part: its document stays
		// with the account, and the report names the part's file alone.
		if ($split !== '' && (!is_string($original) || UploadNotes::fileName($original) !== $split)) {
			$this->end($record);
			$report->error(new RunError('Import %1$s: Paperless split the upload by its barcodes, but the document of %2$s has another original name, so it is no part of the upload and goes where the documents of the account of the app go', [$path, (string)($record['part_name'] ?? '')]), null, $path);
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
