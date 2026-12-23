<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Doubles;

use OCA\PaperlessSync\Model\ConnectionCheck;
use OCA\PaperlessSync\Model\DocumentFile;
use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\DocumentMatch;
use OCA\PaperlessSync\Model\PaperlessConnection;
use OCA\PaperlessSync\Model\PaperlessScan;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SplitUpload;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Service\ChangedFileException;
use OCA\PaperlessSync\Service\PaperlessClientFactoryInterface;
use OCA\PaperlessSync\Service\PaperlessClientInterface;
use OCA\PaperlessSync\Service\SavedViewQuery;

/**
 * Paperless-ngx in memory: documents, trash, metadata, uploads and their tasks. It is its own
 * factory as well: every connection reaches this one Paperless, which records the connections, so
 * that a test reads which connection a run took and what it asked of it.
 */
final class TestPaperlessClient implements PaperlessClientInterface, PaperlessClientFactoryInterface {
	/** @var list<array<string, mixed>> */
	public array $documents = [];
	/** @var list<array<string, mixed>> */
	public array $trash = [];
	/** The number of documents that Paperless lists, when the run receives fewer: an incomplete scan. */
	public ?int $documentsListed = null;
	/** The number of documents that Paperless lists in its trash, when the run receives fewer. */
	public ?int $trashListed = null;
	/**
	 * @var list<int> the IDs of documents that Paperless has but a complete scan leaves out, as pages
	 *                that shift while a run reads them can: one document deleted and another one added
	 */
	public array $leftOut = [];
	/** @var array<int, SavedView> the saved views that Paperless shows the account, by their IDs */
	public array $savedViews = [];
	/** @var array<int, list<int>> the IDs of the documents that each saved view shows, by its ID */
	public array $viewed = [];
	/** The number of documents that Paperless lists in a saved view, when the run receives fewer. */
	public ?int $viewedListed = null;
	/** @var list<int> the documents that the search index of Paperless doesn't hold, such as all of them while it builds the index anew */
	public array $unindexed = [];
	/** @var list<list<int>|null> the documents that each request for those of a saved view asked for, null for all of them */
	public array $viewsAsked = [];
	/** @var list<list<int>> the documents that each request asked the search index for */
	public array $searchesAsked = [];
	/** The failure of every request for the saved views, as for a token without the permission to view them. */
	public ?\Throwable $savedViewsException = null;
	/** The failure of every question which documents the search index holds. */
	public ?\Throwable $searchableException = null;
	/** @var array<string, string> */
	public array $correspondents = [];
	/** @var array<string, string> */
	public array $documentTypes = [];
	/** @var array{names: array<string, string>, templates: array<string, string>} */
	public array $storagePaths = ['names' => [], 'templates' => []];
	/** @var array<int, string> the archived version of each document, which Paperless serves by default */
	public array $contents = [];
	/** @var array<int, string> the original of each document whose original differs from $contents */
	public array $originalContents = [];
	/** @var array<string, string> the content of the last upload of each name of a file */
	public array $uploads = [];
	/** The number of the uploads that Paperless took, after which it names the task of the last one: task-1, task-2 … */
	public int $accepted = 0;
	/** @var array<string, array{status: string, message: string, documentId?: int|null, listed?: bool}> the tasks that Paperless lists, by default pending */
	public array $tasks = [];
	/** @var array<string, list<array{taskId: string, fileName: string, part: int}>> the tasks that Paperless lists for the parts of an upload that it split by its barcodes, by the task of the upload, as splitParts() picks them from its list of tasks */
	public array $parts = [];
	/** @var list<string> the tasks of the uploads whose parts a run looked for */
	public array $partsAsked = [];
	/** @var list<string> every task that a run asked for */
	public array $tasksAsked = [];
	/** @var array<string, \Throwable> the failure of the question for a task, by the task, ahead of $taskException */
	public array $taskFailures = [];
	public ?\Throwable $partsException = null;
	/** @var array<string, \Throwable> the failure of the list of the parts of the upload of a task, by the task, ahead of $partsException */
	public array $partsFailures = [];
	/**
	 * @var array<string, int|list<int>> the ID of a document by a checksum of its original,
	 *                                   SHA-256 or MD5, or the IDs of several documents with one
	 *                                   content, as Paperless-ngx 3.x keeps them, of which the
	 *                                   search finds the highest, as for ordering=-id; an entry under
	 *                                   the MD5 alone is a match by the MD5, as on Paperless-ngx 2.x,
	 *                                   whatever the content of the document
	 */
	public array $originals = [];
	/** @var list<string> the SHA-256 of every content that a run looked for */
	public array $searches = [];
	public ?\Throwable $findException = null;
	/** @var array{version: string, apiVersion: string} the Paperless that every test of the connection reaches */
	public array $server = ['version' => '2.20.15', 'apiVersion' => '9'];
	public int $downloads = 0;
	public int $checksumRequests = 0;
	/**
	 * @var array<int, array{name: string, type: string, archive: bool}> the newest version of each
	 *                                                                   document that lists one in its field versions, as its metadata names it: the name and the
	 *                                                                   type of its original and whether it has an archived version. Its content is that of
	 *                                                                   $contents, and of $originalContents for an original that differs from its archived version.
	 */
	public array $newestFiles = [];
	/** @var list<int> the ID of every document whose metadata a run read for the file of its newest version */
	public array $fileRequests = [];
	/** Paperless-ngx up to 2.x, whose checksums are MD5; 3.x reports SHA-256. */
	public bool $md5Checksums = false;
	/** @var list<array{int, bool}> the ID of every downloaded document and whether the run asked for its original */
	public array $downloadRequests = [];
	/** @var list<array{string, string, bool}> the URL, the token and whether a local address was allowed, of every test of the connection */
	public array $connections = [];
	/** @var list<PaperlessConnection> every connection that a client was made for, in their order */
	public array $connects = [];
	/** The connection of the client that connect() made last. */
	private ?PaperlessConnection $connection = null;
	/** @var array{names: array<string, string>, inbox: list<string>} */
	public array $tagInfo = ['names' => [], 'inbox' => []];
	/** The failure of every test of the connection, such as an address that Nextcloud refuses. */
	public ?\Throwable $connectionException = null;
	public ?\Throwable $downloadException = null;
	public ?\Throwable $uploadException = null;
	/** @var array<string, \Throwable> the failure of the upload of a file, by its name, ahead of $uploadException */
	public array $uploadFailures = [];
	/** @var list<string> the names of the files of every upload, also of the failed ones */
	public array $uploadAttempts = [];
	/** @var array<string, list<int>> the IDs of the tags of each upload, by the name of its file */
	public array $uploadTags = [];
	/** @var array<string, array{correspondent: int|null, documentType: int|null}> the correspondent and the document type of each upload, by the name of its file */
	public array $uploadFields = [];
	/** @var array<string, array<int, bool|int|float|string>> the values of the custom fields of each uploaded file, by its name */
	public array $uploadValues = [];
	/** The failure of the list of the document types, as for a token without the permission to view them. */
	public ?\Throwable $documentTypesException = null;
	/** @var list<string> the names of the tags that a run created, which $tagInfo lists from then on */
	public array $createdTags = [];
	/** The failure of the list of the tags, as for a token without the permission View for Tags. */
	public ?\Throwable $tagsException = null;
	/** The failure of the creation of a tag, as for a token without the permission Add for Tags. */
	public ?\Throwable $createTagException = null;
	/** How often a run read the list of the tags. */
	public int $tagReads = 0;
	/** How often a run asked Paperless to create a tag, also when it failed. */
	public int $tagCreations = 0;
	public ?\Throwable $taskException = null;
	/** @var array<string, string> the names of the users by their IDs */
	public array $users = [];
	/** @var array<int, list<int>> the users of each group by its ID */
	public array $groupMembers = [];
	/** The failure of the list of the groups, as for a token without the permission to view them. */
	public ?\Throwable $groupsException = null;
	/** @var list<bool> whether each read of documents asked for their permissions */
	public array $permissionsAsked = [];
	/** The failure of the scan of the documents. */
	public ?\Throwable $documentsException = null;
	/** @var array<string, array{name: string, type: string, options: array<string, string>}> the custom fields by their IDs */
	public array $customFields = [];
	/** The failure of the list of the users, as for a token without the permission to view them. */
	public ?\Throwable $usersException = null;
	/** The failure of the list of the custom fields. */
	public ?\Throwable $customFieldsException = null;
	/** @var list<string> the lists that a run read, in their order, of those that only some templates need */
	public array $listsRead = [];
	/** @var list<int> the ID of every document that a run read alone */
	public array $documentReads = [];
	/** The failure of the read of one document, such as a Paperless that can't be reached. */
	public ?\Throwable $documentException = null;
	/** @var list<bool> whether each read of the documents, or of one document, asked for their notes */
	public array $notesAsked = [];
	/** @var list<array{int, int}> every change of the owner of a document: its ID and the ID of its new owner */
	public array $ownerChanges = [];
	/** The failure of a change of the owner, as for an account that may not change the document. */
	public ?\Throwable $ownerException = null;
	/** The failure of the count of the documents of an owner. */
	public ?\Throwable $ownedException = null;
	/** The ID of the user of Paperless of the account of the token, or null when Paperless doesn't say. */
	public ?int $accountId = null;
	/** How often a run asked for the ID of the account. */
	public int $accountReads = 0;
	/**
	 * The accounts that a superuser manages, by their usernames, with their passwords and tokens.
	 *
	 * @var array<string, array{id: int, superuser: bool, password: string, permissions: list<string>, token: string}>
	 */
	public array $accounts = [];
	/** The failure of every request of the management of the users, such as a token of no superuser. */
	public ?\Throwable $accountsException = null;
	/** @var list<ConnectionCheck>|null the lines of the checklist of Paperless, by default one that passes */
	public ?array $preflightChecks = null;
	/** The failure of the checklist of Paperless itself. */
	public ?\Throwable $preflightException = null;

	/**
	 * The sign of life that the last connection passed, which the transfers of a run call.
	 *
	 * @var (\Closure(): void)|null
	 */
	public ?\Closure $signOfLife = null;

	public function connect(PaperlessConnection $connection, ?\Closure $signOfLife = null): PaperlessClientInterface {
		$this->connects[] = $connection;
		$this->connection = $connection;
		$this->signOfLife = $signOfLife;

		return $this;
	}

	public function testConnection(): array {
		$connection = $this->connection ?? throw new \LogicException('A client tests the connection that it was made for: connect() first.');
		$this->connections[] = [$connection->url, $connection->token(), $connection->localNetwork];
		if ($this->connectionException !== null) {
			throw $this->connectionException;
		}

		return $this->server;
	}

	public function preflight(SyncConfig $config): array {
		if ($this->preflightException !== null) {
			throw $this->preflightException;
		}

		return $this->preflightChecks ?? [ConnectionCheck::passed(ConnectionCheck::PAPERLESS, 'Paperless answers at this URL.')];
	}

	public function documents(bool $notes = false, bool $permissions = false): PaperlessScan {
		$this->notesAsked[] = $notes;
		$this->permissionsAsked[] = $permissions;
		if ($this->documentsException !== null) {
			throw $this->documentsException;
		}
		$listed = array_values(array_filter($this->documents, fn (array $document): bool => !in_array($document['id'] ?? null, $this->leftOut, true)));

		return self::scan(array_map(static fn (array $document): array => self::asked($document, $notes, $permissions), $listed), $this->documentsListed);
	}

	/**
	 * A document as Paperless answers: with its notes and its permissions only for a request that
	 * asks for them.
	 *
	 * @param array<string, mixed> $document
	 * @return array<string, mixed>
	 */
	private static function asked(array $document, bool $notes, bool $permissions): array {
		if (!$notes) {
			unset($document['notes']);
		}
		if (!$permissions) {
			unset($document['permissions']);
		}

		return $document;
	}

	public function trash(): PaperlessScan {
		return self::scan($this->trash, $this->trashListed);
	}

	public function savedViews(): array {
		if ($this->savedViewsException !== null) {
			throw $this->savedViewsException;
		}

		return array_map(static fn (SavedView $view): string => $view->name, $this->savedViews);
	}

	public function savedView(int $id): ?SavedView {
		if ($this->savedViewsException !== null) {
			throw $this->savedViewsException;
		}

		return $this->savedViews[$id] ?? null;
	}

	public function viewedDocuments(SavedView $view, ?array $documentIds = null): PaperlessScan {
		$this->viewsAsked[] = $documentIds;
		$shown = $this->viewed[$view->id] ?? [];
		if (SavedViewQuery::searches($view)) {
			$shown = array_diff($shown, $this->unindexed);
		}

		return self::scan(self::idsOf($documentIds === null ? $shown : array_intersect($shown, $documentIds)), $this->viewedListed);
	}

	public function searchableDocuments(array $documentIds): PaperlessScan {
		$this->searchesAsked[] = $documentIds;
		if ($this->searchableException !== null) {
			throw $this->searchableException;
		}

		return self::scan(self::idsOf(array_diff($documentIds, $this->unindexed)), null);
	}

	/**
	 * @param array<array-key, int> $ids
	 * @return list<array<string, mixed>>
	 */
	private static function idsOf(array $ids): array {
		return array_map(static fn (int $id): array => ['id' => $id], array_values($ids));
	}

	/** The active document with the ID, as Paperless answers for /api/documents/<id>/. */
	public function document(int $documentId, bool $notes = false, bool $permissions = false): ?array {
		$this->documentReads[] = $documentId;
		$this->notesAsked[] = $notes;
		$this->permissionsAsked[] = $permissions;
		if ($this->documentException !== null) {
			throw $this->documentException;
		}
		// Paperless may give the ID as a string of digits, which PaperlessApiService::document() takes as well.
		foreach ($this->documents as $document) {
			if (is_numeric($document['id'] ?? null) && (int)$document['id'] === $documentId) {
				return self::asked($document, $notes, $permissions);
			}
		}

		return null;
	}

	public function correspondents(): array {
		return $this->correspondents;
	}

	public function documentTypes(): array {
		if ($this->documentTypesException !== null) {
			throw $this->documentTypesException;
		}

		return $this->documentTypes;
	}

	public function storagePaths(): array {
		return $this->storagePaths;
	}

	public function tags(): array {
		++$this->tagReads;
		if ($this->tagsException !== null) {
			throw $this->tagsException;
		}
		return $this->tagInfo;
	}

	/** A new tag with the next free ID, from 100 on. */
	public function createTag(string $name): int {
		++$this->tagCreations;
		if ($this->createTagException !== null) {
			throw $this->createTagException;
		}
		if (in_array(mb_strtolower($name), array_map(mb_strtolower(...), $this->tagInfo['names']), true)) {
			throw new \RuntimeException("Paperless did not create the tag {$name}: HTTP 400");
		}
		$this->createdTags[] = $name;
		$id = max([99, ...array_map('intval', array_keys($this->tagInfo['names']))]) + 1;
		$this->tagInfo['names'][(string)$id] = $name;

		return $id;
	}

	public function users(): array {
		$this->listsRead[] = 'users';
		if ($this->usersException !== null) {
			throw $this->usersException;
		}
		return $this->users;
	}

	public function groupMembers(): array {
		$this->listsRead[] = 'groups';
		if ($this->groupsException !== null) {
			throw $this->groupsException;
		}

		return $this->groupMembers;
	}

	/** The active documents with the owner, as the filters owner__id and owner__isnull count them. */
	public function ownedDocuments(?int $owner): int {
		if ($this->ownedException !== null) {
			throw $this->ownedException;
		}

		return count(array_filter($this->documents, static fn (array $document): bool => ($document['owner'] ?? null) === $owner));
	}

	public function accountId(): ?int {
		++$this->accountReads;

		return $this->accountId;
	}

	/** Changes the owner of the document, as a PATCH of /api/documents/<id>/ does, and records it. */
	public function setOwner(int $documentId, ?int $owner): void {
		$this->ownerChanges[] = [$documentId, $owner];
		if ($this->ownerException !== null) {
			throw $this->ownerException;
		}
		foreach ($this->documents as $index => $document) {
			if (($document['id'] ?? null) === $documentId) {
				$this->documents[$index]['owner'] = $owner;
			}
		}
	}

	public function user(string $username): ?array {
		if ($this->accountsException !== null) {
			throw $this->accountsException;
		}
		$account = $this->accounts[$username] ?? null;

		return $account === null ? null : ['id' => $account['id'], 'superuser' => $account['superuser']];
	}

	/** Creates the user with the next ID and a token of its own, as Paperless gives it on the first request. */
	public function createUser(string $username, #[\SensitiveParameter] string $password, array $permissions): void {
		if ($this->accountsException !== null) {
			throw $this->accountsException;
		}
		$id = 10 + count($this->accounts);
		$this->accounts[$username] = ['id' => $id, 'superuser' => false, 'password' => $password, 'permissions' => $permissions, 'token' => "token-of-{$username}"];
	}

	public function updateUser(int $id, #[\SensitiveParameter] string $password, array $permissions): void {
		if ($this->accountsException !== null) {
			throw $this->accountsException;
		}
		foreach ($this->accounts as $username => $account) {
			if ($account['id'] === $id) {
				$this->accounts[$username] = ['password' => $password, 'permissions' => $permissions] + $account;
			}
		}
	}

	public function userToken(string $username, #[\SensitiveParameter] string $password): string {
		$account = $this->accounts[$username] ?? null;
		if ($account === null || $account['password'] !== $password) {
			throw new \RuntimeException("Paperless did not give the token of the user {$username}: HTTP 400: Unable to log in with provided credentials.");
		}

		return $account['token'];
	}

	public function customFields(): array {
		$this->listsRead[] = 'custom fields';
		if ($this->customFieldsException !== null) {
			throw $this->customFieldsException;
		}
		return $this->customFields;
	}

	public function uploadFields(): array {
		return $this->customFields();
	}

	/** The documents with the latest "added" first, as Paperless orders them for ordering=-added. */
	public function newestDocuments(int $count): array {
		$documents = $this->documents;
		usort($documents, static fn (array $first, array $second): int => strcmp((string)($second['added'] ?? ''), (string)($first['added'] ?? '')));

		return array_slice($documents, 0, $count);
	}

	public function downloadDocument(int $documentId, bool $original, callable $consume): DocumentFingerprint {
		$this->downloadRequests[] = [$documentId, $original];
		if ($this->downloadException !== null) {
			throw $this->downloadException;
		}
		++$this->downloads;
		$content = $this->content($documentId, $original);
		// Beyond 2 MB, php://temp keeps its content in a file, as the download of the app does.
		$download = fopen('php://temp', 'w+b');
		if (!is_resource($download)) {
			throw new \RuntimeException('Could not open the test download.');
		}
		fwrite($download, $content);
		rewind($download);
		try {
			$consume($download);
		} finally {
			/** @psalm-suppress RedundantCondition $consume may close the stream. */
			if (is_resource($download)) {
				fclose($download);
			}
		}

		return new DocumentFingerprint(hash('sha256', $content), hash('md5', $content));
	}

	public function documentChecksum(int $documentId, bool $original): string {
		++$this->checksumRequests;
		// The metadata of a document is that of its newest version, which may have no archived version.
		if (!$original && isset($this->newestFiles[$documentId]) && !$this->newestFiles[$documentId]['archive']) {
			throw new \UnexpectedValueException('Paperless did not return archive_checksum.');
		}
		return hash($this->md5Checksums ? 'md5' : 'sha256', $this->content($documentId, $original));
	}

	public function documentFile(int $documentId): DocumentFile {
		$this->fileRequests[] = $documentId;
		$file = $this->newestFiles[$documentId] ?? throw new \UnexpectedValueException('Paperless did not return has_archive_version.');
		$algorithm = $this->md5Checksums ? 'md5' : 'sha256';

		return new DocumentFile(
			$file['name'],
			$file['archive'] ? 'archive.pdf' : null,
			$file['type'],
			hash($algorithm, $this->content($documentId, true)),
			$file['archive'] ? hash($algorithm, $this->content($documentId, false)) : null,
		);
	}

	public function findDocument(DocumentFingerprint $content): ?DocumentMatch {
		$this->searches[] = $content->sha256;
		if ($this->findException !== null) {
			throw $this->findException;
		}
		foreach ([$content->sha256, $content->md5] as $checksum) {
			$ids = (array)($this->originals[$checksum] ?? []);
			if ($ids !== []) {
				return new DocumentMatch(max($ids), $checksum === $content->sha256);
			}
		}

		return null;
	}

	public function uploadDocument($source, string $filename, array $tags = [], ?DocumentFingerprint $content = null, ?int $correspondent = null, ?int $documentType = null, array $customFields = []): string {
		$this->uploadAttempts[] = $filename;
		$failure = $this->uploadFailures[$filename] ?? $this->uploadException;
		if ($failure !== null) {
			throw $failure;
		}
		$sent = (string)stream_get_contents($source);
		// As the client, which sends only the content that the app looked for.
		if ($content !== null && hash('sha256', $sent) !== $content->sha256) {
			throw new ChangedFileException();
		}
		$this->uploads[$filename] = $sent;
		$this->uploadTags[$filename] = $tags;
		$this->uploadFields[$filename] = ['correspondent' => $correspondent, 'documentType' => $documentType];
		$this->uploadValues[$filename] = $customFields;
		$taskId = 'task-' . ++$this->accepted;

		return $taskId;
	}

	public function taskStatus(string $taskId): array {
		$this->tasksAsked[] = $taskId;
		$failure = $this->taskFailures[$taskId] ?? $this->taskException;
		if ($failure !== null) {
			throw $failure;
		}
		return ($this->tasks[$taskId] ?? ['status' => 'PENDING', 'message' => '']) + ['documentId' => null, 'listed' => true];
	}

	public function splitParts(string $taskId): SplitUpload {
		$this->partsAsked[] = $taskId;
		$failure = $this->partsFailures[$taskId] ?? $this->partsException;
		if ($failure !== null) {
			throw $failure;
		}

		return new SplitUpload($this->parts[$taskId] ?? []);
	}

	/** The original of a document, when it has one of its own, or else its archived version. */
	private function content(int $documentId, bool $original): string {
		if ($original && isset($this->originalContents[$documentId])) {
			return $this->originalContents[$documentId];
		}

		return $this->contents[$documentId] ?? '';
	}

	/** @param list<array<string, mixed>> $documents */
	private static function scan(array $documents, ?int $listed): PaperlessScan {
		return new PaperlessScan($documents, $listed === null, $listed ?? count($documents));
	}
}
