<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\ConnectionCheck;
use OCA\PaperlessSync\Model\DocumentFile;
use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\DocumentMatch;
use OCA\PaperlessSync\Model\PaperlessScan;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SplitUpload;
use OCA\PaperlessSync\Model\SyncConfig;

/**
 * A client of one Paperless-ngx, which PaperlessClientFactoryInterface::connect() makes for a
 * connection: every request goes to the URL of that connection, with its token, and to an
 * address of the local network only when the connection allows it.
 */
interface PaperlessClientInterface {
	/**
	 * The first request of a run, which tests the connection.
	 *
	 * The answer names the version of Paperless-ngx as Paperless names itself, '' when it doesn't,
	 * and the version of its API that the app uses.
	 *
	 * @return array{version: string, apiVersion: string}
	 * @throws PaperlessLocalNetworkException when Nextcloud refuses the address as a local one
	 * @throws PaperlessVersionException when Paperless doesn't serve the version of its API that the app uses
	 */
	public function testConnection(): array;

	/**
	 * The checks of Paperless for the connection checklist: that Paperless answers at the URL of
	 * the connection and takes its token, and that its account may read every list that the
	 * modules of $config need, owns the documents that it sees, so that the trash shows them, and
	 * may add documents and view their tasks for the inbox. A check that fails is a line of the
	 * list, not an exception; after a failure of the connection itself, the list ends there.
	 *
	 * @return list<ConnectionCheck>
	 */
	public function preflight(SyncConfig $config): array;

	/**
	 * The active documents, and whether the run received all of them; with $notes, the notes of
	 * each, which only the metadata next to the archive holds; with $permissions, who may view each,
	 * in its field permissions, which Paperless reads for each document, so only a run that gives
	 * those users their copies asks for it.
	 */
	public function documents(bool $notes = false, bool $permissions = false): PaperlessScan;

	/** The documents in the trash of Paperless, and whether the run received all of them. */
	public function trash(): PaperlessScan;

	/**
	 * One active document, with the fields that documents() lists of each, for the run of one
	 * document that the webhook of a Paperless workflow asks for; null when Paperless doesn't show
	 * it to the account: in the trash, deleted, or of another owner who doesn't share it. With
	 * $notes, its notes as well, and with $permissions, who may view it, as documents() lists them.
	 *
	 * @return array<string, mixed>|null
	 */
	public function document(int $documentId, bool $notes = false, bool $permissions = false): ?array;

	/**
	 * The saved views that Paperless shows the account, their names by their IDs: on Paperless-ngx 2.x
	 * its own alone, on 3.x also those that someone shares with it. Paperless lists them for a token
	 * whose user may view saved views.
	 *
	 * @return array<string, string>
	 */
	public function savedViews(): array;

	/** One saved view with its rules; null when Paperless doesn't show it to the account. */
	public function savedView(int $id): ?SavedView;

	/**
	 * The documents that Paperless shows in a saved view, with their IDs alone, and whether the run
	 * received all of them; with $documentIds, only those of them that the view shows.
	 *
	 * @param list<int>|null $documentIds
	 * @throws InvalidSettingException for a rule of the view that the app can't follow
	 */
	public function viewedDocuments(SavedView $view, ?array $documentIds = null): PaperlessScan;

	/**
	 * Those of the documents that the search of Paperless finds at all, with their IDs alone: its
	 * index holds none while Paperless builds it anew, and a search then lists nothing.
	 *
	 * @param list<int> $documentIds
	 */
	public function searchableDocuments(array $documentIds): PaperlessScan;

	/** @return array<string, string> */
	public function correspondents(): array;

	/** @return array<string, string> */
	public function documentTypes(): array;

	/**
	 * The storage paths of Paperless by their IDs: the name of each, and the template of its path,
	 * its field path, which Paperless files their documents by.
	 *
	 * @return array{names: array<string, string>, templates: array<string, string>}
	 */
	public function storagePaths(): array;

	/** @return array{names: array<string, string>, inbox: list<string>} */
	public function tags(): array;

	/**
	 * The names of the users of Paperless by their IDs, for {{ owner_username }}; Paperless lists
	 * them only for a token whose user may view users.
	 *
	 * @return array<string, string>
	 */
	public function users(): array;

	/**
	 * The IDs of the users of each group of Paperless, by the ID of the group, a group without users
	 * too: who may view a document through its groups. Paperless lists the groups for a token whose
	 * user may view groups, and the groups of each user for one whose user may view users.
	 *
	 * @return array<int, list<int>>
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless doesn't list them, or names no groups for a user: without them, the copies of the users of a group would look as if the document was no longer shared
	 */
	public function groupMembers(): array;

	/**
	 * The number of documents that the account sees and that the user of Paperless with this ID
	 * owns, or that have no owner, for null: the preview of per-user ownership in the connection
	 * checklist.
	 *
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless doesn't list the documents
	 */
	public function ownedDocuments(?int $owner): int;

	/**
	 * The ID of the user of Paperless of the account of the token, which Paperless makes the owner
	 * of every document that the app uploads, or null when Paperless doesn't say, as for an
	 * account without the permission View for UI Settings.
	 */
	public function accountId(): ?int;

	/**
	 * Makes the user of Paperless with the ID $owner the owner of a document, as per-user ownership
	 * does with the document of a file that a user of Nextcloud sent: Paperless makes the account
	 * that uploads a file the owner of its document. Only the owner changes, not the permissions.
	 * Null takes the owner away, so that every user of Paperless who may view documents sees the
	 * document (OwnerlessUploads).
	 * A document that Paperless doesn't show the account after the change, such as one that it gave
	 * away without keeping the permission View, counts as changed.
	 *
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws PaperlessOwnerException when Paperless answers that it doesn't change the owner, such as for an account that may not change the document, with the status of its answer
	 */
	public function setOwner(int $documentId, ?int $owner): void;

	/**
	 * The user of Paperless with this username, as an account that may manage users, such as a
	 * superuser, sees it: its ID and whether it is a superuser; null when Paperless has none.
	 *
	 * @return array{id: int, superuser: bool}|null
	 * @throws InvalidSettingException when Paperless refuses the token, or doesn't let its account manage users
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless doesn't list its users
	 */
	public function user(string $username): ?array;

	/**
	 * Creates an active user of Paperless that is no superuser, with exactly these permissions,
	 * such as view_document, and this password.
	 *
	 * @param list<string> $permissions
	 * @throws InvalidSettingException when Paperless refuses the token, the account of the token or the user
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless doesn't create the user
	 */
	public function createUser(string $username, #[\SensitiveParameter] string $password, array $permissions): void;

	/**
	 * Makes the user of Paperless with this ID active and no staff, with exactly these permissions
	 * and this password. The permissions of its groups stay as they are.
	 *
	 * @param list<string> $permissions
	 * @throws InvalidSettingException when Paperless refuses the token, or doesn't let its account manage users
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless doesn't change the user
	 */
	public function updateUser(int $id, #[\SensitiveParameter] string $password, array $permissions): void;

	/**
	 * The API token of a user of Paperless, which Paperless gives for its username and password:
	 * the one that the user has already, or a new one.
	 *
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless gives no token
	 */
	public function userToken(string $username, #[\SensitiveParameter] string $password): string;

	/**
	 * The custom fields of Paperless by their IDs, for {{ custom_fields.<name> }}: the name, the
	 * data type, and the labels of the choices of a select field by their IDs.
	 *
	 * @return array<string, array{name: string, type: string, options: array<string, string>}>
	 */
	public function customFields(): array;

	/**
	 * Those of the custom fields whose values an upload may set, in the same shape: none while the
	 * account may not list them, and none on a Paperless-ngx before 2.19, which refuses the whole file
	 * for a value.
	 *
	 * @return array<string, array{name: string, type: string, options: array<string, string>}>
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless can't list them for another reason than the permission
	 */
	public function uploadFields(): array;

	/**
	 * The documents that were added to Paperless last, the newest first, for the preview of the
	 * path template.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function newestDocuments(int $count): array;

	/**
	 * Downloads the original or the archived version of a document to a temporary file, computes its
	 * checksums in one pass and hands the file to $consume as a readable stream at its start, which
	 * $consume may close; the temporary file is gone afterwards, also when $consume fails.
	 *
	 * @param callable(resource): void $consume
	 */
	public function downloadDocument(int $documentId, bool $original, callable $consume): DocumentFingerprint;

	/** The checksum that Paperless reports for a version of a document: MD5 up to Paperless-ngx 2.x, SHA-256 since 3.0. */
	public function documentChecksum(int $documentId, bool $original): string;

	/**
	 * The file that Paperless serves for a document, from its metadata: since Paperless-ngx 3.0 that
	 * of its newest version, whose original name, type and archived version the fields of the
	 * document don't name.
	 */
	public function documentFile(int $documentId): DocumentFile;

	/**
	 * The document with the highest ID whose original has one of these checksums, and which of them
	 * found it, or null when Paperless has none: Paperless-ngx keeps the SHA-256 of an original
	 * since 3.0 and its MD5 before, so both are asked for, the SHA-256 first. Paperless-ngx 3.x may
	 * keep several documents of one content, and the record of an upload keeps the highest ID
	 * before the upload, so that a document with a higher one is newer. KnownContent confirms a
	 * document that the MD5 alone found.
	 */
	public function findDocument(DocumentFingerprint $content): ?DocumentMatch;

	/**
	 * Creates a tag in Paperless that it assigns to no document on its own, and returns its ID.
	 *
	 * @throws PaperlessRequestException when Paperless can't be reached
	 * @throws \RuntimeException when Paperless doesn't create the tag, such as for an account without the permission Add for Tags
	 */
	public function createTag(string $name): int;

	/**
	 * Uploads a file as a new document, with the tags of $tags besides the inbox tags of Paperless
	 * and with a correspondent and a document type, which Paperless otherwise finds by itself, and with
	 * the values of custom fields, and returns the ID of the task of Paperless that imports it. With $content, the checksums that
	 * the file had when the app looked for it in Paperless, only that content goes to Paperless: the
	 * file leaves the inbox once Paperless has it, so neither a file that someone saves meanwhile
	 * nor the part of one that a failing storage gives may go in its place.
	 *
	 * @param resource $source
	 * @param list<int> $tags the IDs of tags of Paperless
	 * @param int|null $correspondent the ID of a correspondent of Paperless
	 * @param int|null $documentType the ID of a document type of Paperless
	 * @param array<int, bool|int|float|string> $customFields the values of custom fields by their IDs, those of uploadFields() alone
	 * @throws PaperlessUploadException when Paperless doesn't take the file, or can't be reached
	 * @throws ChangedFileException before anything goes to Paperless, when the source has another content than $content
	 */
	public function uploadDocument($source, string $filename, array $tags = [], ?DocumentFingerprint $content = null, ?int $correspondent = null, ?int $documentType = null, array $customFields = []): string;

	/**
	 * The state of the task of an upload: its status in upper case, as Paperless names it, such as
	 * PENDING, STARTED, SUCCESS, FAILURE or REVOKED, PENDING also while Paperless doesn't list the
	 * task or has marked it as failed without writing the reason yet; what Paperless says about its
	 * result, such as the reason of a failure; the ID of the document that it created, if it names
	 * one; and whether Paperless lists the task at all.
	 *
	 * @return array{status: string, message: string, documentId: int|null, listed: bool}
	 */
	public function taskStatus(string $taskId): array;

	/**
	 * The tasks that Paperless queued for the parts of an upload that it split by its barcodes,
	 * the first part first. Paperless-ngx 2.x and 3.x end the task of such an upload with "Barcode
	 * splitting complete!" and no document, after they queued a task for each part with the same
	 * owner, whose file is named after the stem of the upload's file as Paperless cleaned it:
	 * <stem>_document_<n>.pdf, from 0 on. These are the tasks of consumption of the owner of the
	 * upload's task with such a name that Paperless created after that task and before it ended;
	 * the task of the upload names the cleaned name. Beside the parts, the answer holds the name
	 * of the file of every task of consumption of that list, by the task, and the end of the task
	 * of the upload. Without parts and names when Paperless doesn't list the task of the upload or
	 * it hasn't ended.
	 *
	 * @throws \Throwable when Paperless can't list its tasks, or lists only some of them
	 */
	public function splitParts(string $taskId): SplitUpload;
}
