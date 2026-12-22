<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\PerUserScope;

/**
 * The records of the uploads of per-user ownership. Paperless makes the account of the app the
 * owner of every upload, and nothing in Paperless ties a task to the client that uploaded its
 * file, so the app keeps a record of each upload, from right before it until its document has its
 * owner: also after the file has left the inbox, after an answer that never came, after a send
 * that gave up, and when Paperless finishes the task more than a day late. A user has a record for
 * each task of an upload of a content, so that a further upload of the content, such as a file
 * moved back from the error folder or sent again, never replaces a task that Paperless may still
 * work on, and at most one record of the content without a task, which a further upload takes
 * over. Each record of a content keeps the highest ID of a document with the content from the
 * search before its first upload, and the start of that upload.
 *
 * A record holds the documents of the account, as WaitingUploads explains, while it is open:
 *
 * - while its task may still create the document, up to FOLLOW after its start;
 * - without a task, after an answer that never came, for LOST_ANSWER after its last attempt.
 *
 * After that, each run still looks for its document until FOLLOW after its start, without holding
 * any other, and UploadSettlement gives the document that it finds its owner. A record ends when
 * its document has its owner, when its task ended without one, or after FOLLOW; the other records
 * of its content go on until their own end.
 *
 * Only the uploads of a user whose user of Paperless is another than the account get a record, and
 * in single ownership those whose documents are to have no owner, which OwnerlessUploads settles:
 * uploads whose documents stay with the account anyway save none.
 */
final class UploadRecords {
	/** The sources of an upload: the inbox, and Send to Paperless with the rules of Flow. */
	public const INBOX = 'inbox';
	public const SEND = 'send';
	/** The source of every upload whose document is to have no owner, wherever its file comes from, by which OwnerlessUploads knows it. */
	public const NO_OWNER = 'no-owner';
	/**
	 * How long the app follows an upload after its start, in seconds: 30 days. Paperless keeps a
	 * task that its worker has not started as long as its queue lasts, so a worker that stopped
	 * over the holidays, or a queue that many large uploads filled, still gives the document its
	 * owner. After that the record ends, so that no record holds the documents of the account for
	 * good; a document of the account that a note catches waits by its own row (WaitingDocuments).
	 */
	public const FOLLOW = 30 * 86400;
	/**
	 * How long a record without a task holds the documents of the account after its last attempt,
	 * in seconds: the day that the app gives Paperless to finish a task, ImportPlanner::TASK_TIMEOUT.
	 * The document of an upload whose answer never came has appeared by then, unless its task waits
	 * in a long queue, which the look of each run until FOLLOW still finds.
	 */
	public const LOST_ANSWER = ImportPlanner::TASK_TIMEOUT;

	/**
	 * The user of Paperless whose upload of a file of this scope gets a record: the user of
	 * Paperless of the scope's user, unless it is the account, whose documents stay with it anyway,
	 * or null in single ownership and for a user without one. While Paperless doesn't name its
	 * account, every upload of a user of Paperless gets one.
	 */
	public static function owner(?PerUserScope $scope, PaperlessClientInterface $paperless): ?int {
		$owner = $scope !== null ? $scope->owners->paperlessUserOf($scope->user) : null;

		return $owner !== null && $owner !== $paperless->accountId() ? $owner : null;
	}

	/**
	 * Saves the record of an upload right before it, without a task until started() names one. The
	 * first upload of a content keeps $knownId, the highest ID of a document with the content from
	 * the search before it; a further one takes the first ID and the start of the earlier records
	 * of the content, and the record without a task, when there is one, after an answer that never
	 * came. The answer is whether the record is new, so that a refusal of Paperless, after which it
	 * has nothing of the upload, ends it again, while the records of the earlier uploads go on.
	 */
	public static function begin(SyncStateRepositoryInterface $state, string $user, string $source, string $path, DocumentFingerprint $content, int $knownId, int $now): bool {
		$records = $state->findUploads($user, $content->sha256);
		$new = self::withoutTask($records) === null;
		$first = $records[0] ?? ['known_id' => $knownId, 'created_at' => $now];
		$state->saveUpload($user, $content->sha256, '', [
			'source' => $source,
			'path' => $path,
			'md5' => $content->md5,
			'last_attempt_at' => $now,
		] + ($new ? ['known_id' => (int)($first['known_id'] ?? 0), 'created_at' => (int)($first['created_at'] ?? 0)] : []));

		return $new;
	}

	/**
	 * Whether the user's records of this content have one without a task, after an answer that
	 * never came or a task that Paperless no longer lists. While such a record holds, the content
	 * waits, as LostAnswerException explains. After that, the upload that goes again leaves that
	 * record to its content: started() isn't called, so that a document that the earlier upload
	 * still creates gets its owner, also when Paperless refuses the new upload as a duplicate of it.
	 * The records of the content with a task follow their tasks either way. Without $wait, the
	 * content goes again at once: the document of an upload that is to have no owner is nobody
	 * else's, so there is no need to know whose it is before the next upload.
	 *
	 * @param list<array<string, int|string|null>> $records
	 * @throws LostAnswerException while the record holds
	 */
	public static function lostAnswer(array $records, int $now, bool $wait = true): bool {
		$record = self::withoutTask($records);
		if ($record === null) {
			return false;
		}
		if ($wait && self::holds($record, $now)) {
			throw new LostAnswerException();
		}

		return true;
	}

	/** Paperless named the task of the upload, which its record follows from now on, beside the tasks of the earlier uploads. */
	public static function started(SyncStateRepositoryInterface $state, string $user, DocumentFingerprint $content, string $taskId): void {
		$state->saveUpload($user, $content->sha256, '', ['task_id' => $taskId]);
	}

	/**
	 * The record without a task among these, or null for none.
	 *
	 * @param list<array<string, int|string|null>> $records
	 * @return array<string, int|string|null>|null
	 */
	public static function withoutTask(array $records): ?array {
		foreach ($records as $record) {
			if (($record['task_id'] ?? '') === '') {
				return $record;
			}
		}

		return null;
	}

	/**
	 * Whether a record holds the documents of the account: while its task may still create its
	 * document, up to FOLLOW after its start, or, without a task, for LOST_ANSWER after its last
	 * attempt.
	 *
	 * @param array<string, int|string|null> $record
	 */
	public static function holds(array $record, int $now): bool {
		if (self::ended($record, $now)) {
			return false;
		}

		return ($record['task_id'] ?? '') !== '' || $now < (int)($record['last_attempt_at'] ?? 0) + self::LOST_ANSWER;
	}

	/**
	 * Whether the app has followed the upload of a record for FOLLOW since its start.
	 *
	 * @param array<string, int|string|null> $record
	 */
	public static function ended(array $record, int $now): bool {
		return $now >= (int)($record['created_at'] ?? 0) + self::FOLLOW;
	}

	/**
	 * The checksums of the content of a record.
	 *
	 * @param array<string, int|string|null> $record
	 */
	public static function content(array $record): DocumentFingerprint {
		return new DocumentFingerprint((string)($record['sha256'] ?? ''), (string)($record['md5'] ?? ''));
	}
}
