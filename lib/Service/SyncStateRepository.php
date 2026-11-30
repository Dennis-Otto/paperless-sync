<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class SyncStateRepository implements SyncStateRepositoryInterface {
	private const EXPORT_TABLE = 'paperless_sync_export';
	private const IMPORT_TABLE = 'paperless_sync_import';
	private const SEND_TABLE = 'paperless_sync_send';
	private const UPLOAD_TABLE = 'paperless_sync_upload';
	private const NOTE_TABLE = 'paperless_sync_upload_note';
	private const HELD_TABLE = 'paperless_sync_held';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IDBConnection $connection,
		private ITimeFactory $timeFactory,
	) {
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function findExport(string $ownerUid, int $documentId): ?array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::EXPORT_TABLE)
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($ownerUid)))
			->andWhere($query->expr()->eq('document_id', $query->createNamedParameter($documentId)));
		$result = $query->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();

		return is_array($row) ? $this->normalizeRow($row) : null;
	}

	public function allExports(string $ownerUid): array {
		return $this->allByOwner(self::EXPORT_TABLE, $ownerUid);
	}

	public function saveExport(string $ownerUid, int $documentId, array $values, ?bool $exists = null): void {
		$exists ??= $this->findExport($ownerUid, $documentId) !== null;
		$now = $this->timeFactory->getTime();
		$values = array_intersect_key($values, array_flip([
			'path', 'fingerprint', 'source_revision', 'state', 'missing_runs', 'last_seen', 'trash_date', 'last_error',
			'remote_checksum', 'remote_revision',
		]));
		$values['updated_at'] = $now;

		if (!$exists) {
			$values = array_merge(
				['owner_uid' => $ownerUid, 'document_id' => $documentId, 'last_seen' => $now, 'created_at' => $now],
				self::EXPORT_DEFAULTS,
				$values,
			);
			$this->insert(self::EXPORT_TABLE, $values);
			return;
		}

		$this->update(
			self::EXPORT_TABLE,
			$values,
			['owner_uid' => $ownerUid, 'document_id' => $documentId],
		);
	}

	public function deleteExport(string $ownerUid, int $documentId): void {
		$this->delete(self::EXPORT_TABLE, ['owner_uid' => $ownerUid, 'document_id' => $documentId]);
	}

	public function exportOwners(): array {
		$query = $this->connection->getQueryBuilder();
		$query->selectDistinct('owner_uid')
			->from(self::EXPORT_TABLE)
			->orderBy('owner_uid');
		$result = $query->executeQuery();
		$owners = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$owners[] = is_scalar($row['owner_uid'] ?? null) ? (string)$row['owner_uid'] : '';
		}
		$result->closeCursor();

		return $owners;
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function findImport(string $ownerUid, string $path): ?array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::IMPORT_TABLE)
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($ownerUid)))
			->andWhere($query->expr()->eq('path_hash', $query->createNamedParameter(hash('sha256', $path))));
		$result = $query->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		if (!is_array($row) || ($row['path'] ?? null) !== $path) {
			return null;
		}

		return $this->normalizeRow($row);
	}

	public function allImports(string $ownerUid): array {
		return $this->allByOwner(self::IMPORT_TABLE, $ownerUid);
	}

	public function saveImport(string $ownerUid, string $path, array $values): void {
		$existing = $this->findImport($ownerUid, $path);
		$now = $this->timeFactory->getTime();
		$values = array_intersect_key($values, array_flip([
			'etag', 'file_id', 'task_id', 'status', 'submitted_at', 'attempts', 'retry_at', 'last_error',
		]));
		$values['updated_at'] = $now;
		if ($existing === null) {
			$values = array_merge([
				'owner_uid' => $ownerUid,
				'path_hash' => hash('sha256', $path),
				'path' => $path,
				'etag' => '',
				'file_id' => 0,
				'task_id' => '',
				'status' => 'pending',
				'submitted_at' => $now,
				'attempts' => 0,
				'retry_at' => 0,
				'last_error' => null,
				'created_at' => $now,
			], $values);
			$this->insert(self::IMPORT_TABLE, $values);
			return;
		}

		$this->update(
			self::IMPORT_TABLE,
			$values,
			['owner_uid' => $ownerUid, 'path_hash' => hash('sha256', $path)],
		);
	}

	public function deleteImport(string $ownerUid, string $path): void {
		$this->delete(self::IMPORT_TABLE, ['owner_uid' => $ownerUid, 'path_hash' => hash('sha256', $path)]);
	}

	public function moveImport(string $ownerUid, string $from, string $to): void {
		$this->update(
			self::IMPORT_TABLE,
			['path' => $to, 'path_hash' => hash('sha256', $to), 'updated_at' => $this->timeFactory->getTime()],
			['owner_uid' => $ownerUid, 'path_hash' => hash('sha256', $from)],
		);
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function allSends(): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::SEND_TABLE)
			->orderBy('id');
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$rows[] = $this->normalizeRow($row);
		}
		$result->closeCursor();

		return $rows;
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function findSend(string $userId, int $fileId): ?array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::SEND_TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('file_id', $query->createNamedParameter($fileId)));
		$result = $query->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();

		return is_array($row) ? $this->normalizeRow($row) : null;
	}

	public function saveSend(string $userId, int $fileId, array $values): void {
		$existing = $this->findSend($userId, $fileId);
		$now = $this->timeFactory->getTime();
		$values = array_intersect_key($values, array_flip([
			'path', 'folder', 'tags', 'rule_id', 'task_id', 'status', 'submitted_at', 'attempts', 'retry_at', 'last_error',
		]));
		$values['updated_at'] = $now;
		if ($existing === null) {
			$row = array_merge([
				'user_id' => $userId,
				'file_id' => $fileId,
				'path' => '',
				'folder' => '',
				'tags' => null,
				'rule_id' => 0,
				'task_id' => '',
				'status' => 'queued',
				'submitted_at' => 0,
				'attempts' => 0,
				'retry_at' => 0,
				'last_error' => null,
				'created_at' => $now,
			], $values);
			try {
				$this->insert(self::SEND_TABLE, $row);
				return;
			} catch (Exception $exception) {
				// Another request, such as a second click at the same time, inserted the row since
				// it was looked up: it is there now, and takes the values.
				if ($exception->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $exception;
				}
			}
		}

		$this->update(self::SEND_TABLE, $values, ['user_id' => $userId, 'file_id' => $fileId]);
	}

	public function deleteSend(string $userId, int $fileId): void {
		$this->delete(self::SEND_TABLE, ['user_id' => $userId, 'file_id' => $fileId]);
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function allUploads(): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::UPLOAD_TABLE)
			->orderBy('id');
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$rows[] = $this->normalizeRow($row);
		}
		$result->closeCursor();

		return $rows;
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function findUploads(string $userId, string $sha256): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::UPLOAD_TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('sha256', $query->createNamedParameter($sha256)))
			->orderBy('id');
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$rows[] = $this->normalizeRow($row);
		}
		$result->closeCursor();

		return $rows;
	}

	public function saveUpload(string $userId, string $sha256, string $taskId, array $values): void {
		$now = $this->timeFactory->getTime();
		$values = array_intersect_key($values, array_flip(['source', 'path', 'md5', 'known_id', 'task_id', 'last_attempt_at', 'held_at', 'split_name', 'part_name', 'created_at']));
		$values['updated_at'] = $now;
		$id = $this->uploadId($userId, $sha256, $taskId);
		if ($id === null) {
			$this->insert(self::UPLOAD_TABLE, array_merge([
				'user_id' => $userId,
				'sha256' => $sha256,
				'source' => 'inbox',
				'path' => '',
				'md5' => '',
				'known_id' => 0,
				'task_id' => $taskId,
				'last_attempt_at' => 0,
				'held_at' => 0,
				'split_name' => '',
				'part_name' => '',
				'created_at' => $now,
			], $values));
			return;
		}
		// The start of a record stays.
		unset($values['created_at']);

		$this->update(self::UPLOAD_TABLE, $values, ['id' => $id]);
	}

	public function deleteUpload(string $userId, string $sha256, string $taskId): void {
		$id = $this->uploadId($userId, $sha256, $taskId);
		if ($id !== null) {
			$this->delete(self::UPLOAD_TABLE, ['id' => $id]);
		}
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function allUploadNotes(): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::NOTE_TABLE)
			->orderBy('id');
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$rows[] = $this->normalizeRow($row);
		}
		$result->closeCursor();

		return $rows;
	}

	public function addUploadNote(string $userId, string $name, int $createdAt): void {
		$this->insert(self::NOTE_TABLE, ['user_id' => $userId, 'name' => $name, 'task_id' => '', 'created_at' => $createdAt]);
	}

	public function nameUploadNoteTask(string $userId, string $name, string $taskId): void {
		$id = $this->noteId($userId, $name);
		if ($id !== null) {
			$this->update(self::NOTE_TABLE, ['task_id' => $taskId], ['id' => $id]);
		}
	}

	public function deleteUploadNote(string $userId, string $name): void {
		$id = $this->noteId($userId, $name);
		if ($id !== null) {
			$this->delete(self::NOTE_TABLE, ['id' => $id]);
		}
	}

	public function deleteUploadNotesUntil(int $time): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete(self::NOTE_TABLE)
			->where($query->expr()->lte('created_at', $query->createNamedParameter($time, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	/** @psalm-suppress MixedReturnTypeCoercion */
	public function allHeldDocuments(): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::HELD_TABLE)
			->orderBy('id');
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$rows[] = $this->normalizeRow($row);
		}
		$result->closeCursor();

		return $rows;
	}

	public function holdDocument(int $documentId, string $userId, int $createdAt): void {
		foreach ($this->allHeldDocuments() as $row) {
			if ($row['document_id'] === $documentId && $row['user_id'] === $userId) {
				return;
			}
		}
		$this->insert(self::HELD_TABLE, ['document_id' => $documentId, 'user_id' => $userId, 'created_at' => $createdAt]);
	}

	public function releaseDocument(int $documentId): void {
		$this->delete(self::HELD_TABLE, ['document_id' => $documentId]);
	}

	public function deleteOwner(string $userId): int {
		return $this->delete(self::EXPORT_TABLE, ['owner_uid' => $userId])
			+ $this->delete(self::IMPORT_TABLE, ['owner_uid' => $userId])
			+ $this->delete(self::SEND_TABLE, ['user_id' => $userId])
			+ $this->delete(self::UPLOAD_TABLE, ['user_id' => $userId])
			+ $this->delete(self::NOTE_TABLE, ['user_id' => $userId]);
	}

	/**
	 * @return list<array<string, int|string|null>>
	 * @psalm-suppress MixedReturnTypeCoercion
	 */
	private function allByOwner(string $table, string $ownerUid): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from($table)
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($ownerUid)));
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$rows[] = $this->normalizeRow($row);
		}
		$result->closeCursor();

		return $rows;
	}

	/** @param array<string, int|string|null> $values */
	private function insert(string $table, array $values): void {
		$query = $this->connection->getQueryBuilder();
		$query->insert($table);
		foreach ($values as $column => $value) {
			$query->setValue(self::column($column), $query->createNamedParameter($value));
		}
		$query->executeStatement();
	}

	/**
	 * The name of a column as a statement takes it: its letters, digits and underscores, which are
	 * all that the names of the columns of the app hold, so a name can carry no SQL.
	 *
	 * Psalm's taint analysis ends here the paths from a request to the names of the columns: each
	 * caller names its columns by the literal keys of its own list, but Psalm follows the values of
	 * a row through array_intersect_key() and array_merge() into its keys, so a column looks
	 * tainted by whatever a value holds, such as a path below the folder of a setting; the escape
	 * is here, where each statement takes its columns.
	 *
	 * @psalm-taint-escape sql
	 */
	private static function column(string $column): string {
		return (string)preg_replace('/[^a-z0-9_]/', '', $column);
	}

	/**
	 * @param array<string, int|string|null> $values
	 * @param array<string, int|string> $where
	 */
	private function update(string $table, array $values, array $where): void {
		$query = $this->connection->getQueryBuilder();
		$query->update($table);
		foreach ($values as $column => $value) {
			$query->set(self::column($column), $query->createNamedParameter($value));
		}
		foreach ($where as $column => $value) {
			$query->andWhere($query->expr()->eq($column, $query->createNamedParameter($value)));
		}
		$query->executeStatement();
	}

	/**
	 * @param array<string, int|string> $where
	 * @return int the rows that it deleted
	 */
	private function delete(string $table, array $where): int {
		$query = $this->connection->getQueryBuilder();
		$query->delete($table);
		foreach ($where as $column => $value) {
			$query->andWhere($query->expr()->eq($column, $query->createNamedParameter($value)));
		}

		return $query->executeStatement();
	}

	/**
	 * The ID of the row of the record of the upload of this content with this task, or null for
	 * none. The task decides in PHP: a database such as Oracle stores '' as NULL, which no
	 * comparison with '' finds.
	 */
	private function uploadId(string $userId, string $sha256, string $taskId): ?int {
		foreach ($this->findUploads($userId, $sha256) as $record) {
			if ((string)($record['task_id'] ?? '') === $taskId) {
				return (int)($record['id'] ?? 0);
			}
		}

		return null;
	}

	/**
	 * The ID of the row of the newest note of this user and name without a task, or null for none.
	 * The task decides in PHP, as for the records of the uploads.
	 */
	private function noteId(string $userId, string $name): ?int {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from(self::NOTE_TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('name', $query->createNamedParameter($name)))
			->orderBy('id');
		$result = $query->executeQuery();
		$id = null;
		while (($row = $result->fetchAssociative()) !== false) {
			$note = $this->normalizeRow($row);
			if ((string)($note['task_id'] ?? '') === '') {
				$id = (int)($note['id'] ?? 0);
			}
		}
		$result->closeCursor();

		return $id;
	}

	/** @param array<string, mixed> $row @return array<string, int|string|null> */
	private function normalizeRow(array $row): array {
		/** @var array<string, int|string|null> $result */
		$result = [];
		$integerColumns = ['id', 'document_id', 'file_id', 'missing_runs', 'last_seen', 'trash_date', 'submitted_at', 'attempts', 'retry_at', 'rule_id', 'known_id', 'last_attempt_at', 'held_at', 'created_at', 'updated_at'];
		/** @psalm-suppress MixedAssignment */
		foreach ($row as $key => $value) {
			if ($value === null) {
				$result[$key] = null;
			} elseif (in_array($key, $integerColumns, true)) {
				$result[$key] = (int)$value;
			} elseif (is_scalar($value)) {
				$result[$key] = (string)$value;
			}
		}

		return $result;
	}
}
