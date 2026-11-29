<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\PerUserScope;

/**
 * The notes of the uploads of per-user ownership. Paperless names the parts of an upload that it
 * split by its barcodes by their name and their time alone: tasks of the account named
 * <stem>_document_<n>.pdf that it created while the task of the upload ran. A task of another
 * upload of the account with such a name would pass as a part, so the app keeps a note of every
 * upload that it makes in per-user ownership, also of a user who gets no record, as the target
 * user, a user without a user of Paperless and the user of the account: the user of Nextcloud,
 * the name of the file as Paperless cleans it, the time right before the upload, and its task once
 * Paperless names it. A note without a task is an upload whose answer never came, or one whose
 * answer the app has not saved yet.
 *
 * UploadSettlement takes no task of a note as a part, counts the parts of a noted upload that
 * Paperless split as that upload's own, and leaves the parts of a split upload untold when a note
 * without a task has the name of one of them. A note holds no document of the account: the holds
 * stay with the records of UploadRecords. Each note ends UploadRecords::FOLLOW after its upload,
 * when no split upload can list its task any more, as the record of a split upload ends then too.
 *
 * An upload of the account by another client has no note, so such a file, named like a part and
 * uploaded while Paperless works on the split upload, still counts as a part.
 */
final class UploadNotes {
	/**
	 * Saves the note of an upload of per-user ownership right before it, without a task, so that
	 * an answer that never comes, and the moment between the task that Paperless creates and the
	 * answer, are noted as well. Single ownership notes nothing.
	 */
	public static function begin(SyncStateRepositoryInterface $state, ?PerUserScope $scope, string $name, int $now): void {
		if ($scope !== null) {
			$state->addUploadNote($scope->user, self::cleaned($name), $now);
		}
	}

	/** Paperless named the task of the upload, which the note keeps from now on. */
	public static function started(SyncStateRepositoryInterface $state, ?PerUserScope $scope, string $name, string $taskId): void {
		if ($scope !== null) {
			$state->nameUploadNoteTask($scope->user, self::cleaned($name), $taskId);
		}
	}

	/** Paperless refused the file, so the upload created no task, and its note ends. */
	public static function refused(SyncStateRepositoryInterface $state, ?PerUserScope $scope, string $name): void {
		if ($scope !== null) {
			$state->deleteUploadNote($scope->user, self::cleaned($name));
		}
	}

	/**
	 * The name of a file as Paperless-ngx keeps it for the file of an upload, which names its task
	 * and its parts: PostDocumentView cleans it with pathvalidate.sanitize_filename for every
	 * platform, which removes the characters that a name may not have on Windows or POSIX, the
	 * control characters among them, and spaces and dots at the end, and with them spaces at the
	 * start. Spaces at the start go here in any case, and UploadSettlement compares the names of
	 * the parts without them as well, so that a name counts the same either way.
	 */
	public static function cleaned(string $name): string {
		$name = (string)preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/', '', $name);

		return rtrim(ltrim($name, ' '), ' .');
	}

	/**
	 * The stem of the name of a file as Python's pathlib names it, which Paperless names the parts
	 * of a split upload after: the name without its last suffix, unless the name starts with its
	 * only dot or ends with one.
	 */
	public static function stem(string $name): string {
		$dot = strrpos($name, '.');

		return $dot !== false && $dot > 0 && $dot < strlen($name) - 1 ? substr($name, 0, $dot) : $name;
	}
}
