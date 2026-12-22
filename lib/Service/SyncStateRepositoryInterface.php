<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

interface SyncStateRepositoryInterface {
	/** The columns that saveExport() saves, beside the owner, the document and the times; it leaves out every other name. */
	public const EXPORT_COLUMNS = [
		'path', 'fingerprint', 'source_revision', 'state', 'missing_runs', 'last_seen', 'trash_date', 'last_error',
		'remote_checksum', 'remote_revision',
	];
	/** The columns that saveImport() saves, beside the owner, the path and the times. */
	public const IMPORT_COLUMNS = ['etag', 'file_id', 'task_id', 'status', 'submitted_at', 'attempts', 'retry_at', 'last_error', 'sha256'];
	/** The columns that saveSend() saves, beside the user, the file and the times. */
	public const SEND_COLUMNS = ['path', 'folder', 'tags', 'rule_id', 'task_id', 'status', 'submitted_at', 'attempts', 'retry_at', 'last_error', 'sha256', 'md5'];
	/** The columns that saveUpload() saves, beside the user, the content and the time of the last save. */
	public const UPLOAD_COLUMNS = ['source', 'path', 'md5', 'known_id', 'task_id', 'last_attempt_at', 'held_at', 'split_name', 'part_name', 'created_at'];

	/**
	 * The values of a new export that its first save leaves out. The checksum of the document that
	 * Paperless reported last and the revision that it belongs to stay empty until a run asks for
	 * them.
	 */
	public const EXPORT_DEFAULTS = [
		'path' => '',
		'fingerprint' => '',
		'source_revision' => '',
		'state' => 'active',
		'missing_runs' => 0,
		'trash_date' => null,
		'last_error' => null,
		'remote_checksum' => null,
		'remote_revision' => null,
	];

	/** @return array<string, int|string|null>|null */
	public function findExport(string $ownerUid, int $documentId): ?array;

	/** @return list<array<string, int|string|null>> */
	public function allExports(string $ownerUid): array;

	/**
	 * Saves the values of an export, a new one with the defaults for the others. A caller that knows
	 * whether the export exists says so in $exists, which saves the query for it.
	 *
	 * @param array<string, int|string|null> $values
	 */
	public function saveExport(string $ownerUid, int $documentId, array $values, ?bool $exists = null): void;

	public function deleteExport(string $ownerUid, int $documentId): void;

	/**
	 * The users of Nextcloud whose archives have copies of documents, or other states of exports,
	 * such as those of per-user ownership, in the order of their IDs.
	 *
	 * @return list<string>
	 */
	public function exportOwners(): array;

	/** @return array<string, int|string|null>|null */
	public function findImport(string $ownerUid, string $path): ?array;

	/** @return list<array<string, int|string|null>> */
	public function allImports(string $ownerUid): array;

	/** @param array<string, int|string|null> $values */
	public function saveImport(string $ownerUid, string $path, array $values): void;

	public function deleteImport(string $ownerUid, string $path): void;

	/** Moves the state of an upload to the new path of its file, at which no other state may be. */
	public function moveImport(string $ownerUid, string $from, string $to): void;

	/**
	 * Every file that someone sent to Paperless from Files, or a rule of Flow, and whose import has
	 * not ended yet, the oldest first: its user, the ID of the file, its path when it was sent, the
	 * folder below the sent folder that holds it, the names of the tags of the rule, separated by
	 * commas, and the ID of the rule, 0 for a file sent from Files, and the state of its upload as
	 * for a file of the inbox.
	 *
	 * @return list<array<string, int|string|null>>
	 */
	public function allSends(): array;

	/** @return array<string, int|string|null>|null */
	public function findSend(string $userId, int $fileId): ?array;

	/**
	 * Saves the values of a sent file, a new one waiting for its upload.
	 *
	 * @param array<string, int|string|null> $values
	 */
	public function saveSend(string $userId, int $fileId, array $values): void;

	public function deleteSend(string $userId, int $fileId): void;

	/**
	 * The SHA-256 of the content of each file of the inbox and of Send to Paperless that Paperless
	 * took after $since and may still import, of the user or, for null, of everyone.
	 *
	 * @return list<string>
	 */
	public function contentsOnTheirWay(int $since, ?string $userId = null): array;

	/**
	 * Every record of an upload of per-user ownership that has not ended, the oldest first: its
	 * user, its source, inbox or send, the path of its file, the SHA-256 and the MD5 of its content,
	 * the highest ID of a document with that content before the first upload of the content, the
	 * ID of its task once Paperless names it, '' until then or after a lost answer, and the times of
	 * its last attempt and of the start of the first upload, created_at, as UploadRecords and
	 * UploadSettlement explain. The columns held_at, split_name and part_name of 1.10.9 to 1.10.11,
	 * which followed the parts of a split upload, keep their defaults since the app follows no part.
	 * A user has a record for each task of the uploads of a content, and at most one without a task.
	 *
	 * @return list<array<string, int|string|null>>
	 */
	public function allUploads(): array;

	/** @return list<array<string, int|string|null>> the records of the uploads of this content by this user, the oldest first */
	public function findUploads(string $userId, string $sha256): array;

	/**
	 * Saves the values of the record of the upload of this content with this task, '' for the
	 * record without one, a new one with the defaults for the others; a task_id among the values
	 * gives the record that task. The time of its start, created_at, is that of the first save: a
	 * later one keeps it.
	 *
	 * @param array<string, int|string|null> $values
	 */
	public function saveUpload(string $userId, string $sha256, string $taskId, array $values): void;

	/** Ends the record of the upload of this content with this task, '' for the record without one. */
	public function deleteUpload(string $userId, string $sha256, string $taskId): void;

	/**
	 * Every note of an upload of the app, the oldest first: its user, user_id, the name
	 * of its file as UploadNotes::cleaned() keeps it, name, which Paperless may clean further, the
	 * ID of its task once Paperless names it, task_id, '' until then or after a lost answer, and
	 * the time right before the upload, created_at, as UploadNotes explains: a noted task counts
	 * by the name that Paperless gave it, and a note without a task compares its name on the safe
	 * side.
	 *
	 * @return list<array<string, int|string|null>>
	 */
	public function allUploadNotes(): array;

	/** Saves the note of an upload of this user and name right before it, without a task. */
	public function addUploadNote(string $userId, string $name, int $createdAt): void;

	/** Gives the newest note of this user and name without a task this task. */
	public function nameUploadNoteTask(string $userId, string $name, string $taskId): void;

	/** Ends the newest note of this user and name without a task. */
	public function deleteUploadNote(string $userId, string $name): void;

	/** Ends every note of an upload saved at this time or before. */
	public function deleteUploadNotesUntil(int $time): void;

	/**
	 * Every document of the account of the app that waits for its owner in per-user ownership, a
	 * row for each user whose upload it may come from, the oldest first: the ID of the document,
	 * document_id, the user, user_id, and the time of the run that first held it, created_at, as
	 * WaitingDocuments explains.
	 *
	 * @return list<array<string, int|string|null>>
	 */
	public function allHeldDocuments(): array;

	/** Holds the document for the user from this time on; a document that the user holds already keeps its time. */
	public function holdDocument(int $documentId, string $userId, int $createdAt): void;

	/** Ends every hold of the document, which no longer waits. */
	public function releaseDocument(int $documentId): void;

	/**
	 * Deletes every state of a user whom Nextcloud deleted: the exports of their archive, the
	 * imports of their inbox, the files that they sent from Files and the records and the notes
	 * of their uploads, so that a new account with the same ID starts without them. Returns how
	 * many it deleted. The documents that wait for their owner stay held, and the report names
	 * them, as their user is gone but the documents aren't.
	 */
	public function deleteOwner(string $userId): int;
}
