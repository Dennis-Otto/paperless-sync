<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Doubles;

use LogicException;
use OCA\PaperlessSync\Service\SyncStateRepositoryInterface;

/**
 * The synchronization state of exports and imports in memory, each owner's apart, as the tables
 * of the database keep it: a run that names another owner than the target user sees and changes
 * only that owner's state. A name that is no column of the table, which SyncStateRepository leaves
 * out without a word, fails the test that saves it.
 */
final class TestStateRepository implements SyncStateRepositoryInterface {
	/** The target user of the tests, whose state $exports and $imports hold. */
	public const OWNER = TestStorage::USER;

	/** @var array<int, array<string, int|string|null>> the exports of the target user, by document ID */
	public array $exports = [];
	/** @var array<string, array<string, int|string|null>> the imports of the target user, by path */
	public array $imports = [];
	/** @var array<string, array<int, array<string, int|string|null>>> the exports of every other owner */
	public array $exportsOfOthers = [];
	/** @var array<string, array<string, array<string, int|string|null>>> the imports of every other owner */
	public array $importsOfOthers = [];
	/** @var list<string> the owner of every call, in its order */
	public array $owners = [];
	/** @var list<string> the method of every call of the exports, in its order, for the count of reads and writes */
	public array $exportCalls = [];
	/**
	 * The files sent from Files, by "user/file ID", in the order of their first save, as the
	 * database keeps them, with the defaults of a new one as SyncStateRepository writes them.
	 *
	 * @var array<string, array<string, int|string|null>>
	 */
	public array $sends = [];
	/**
	 * The records of the uploads, by "user/SHA-256/task", in the order of their first save, with
	 * the defaults of a new one as SyncStateRepository writes them.
	 *
	 * @var array<string, array<string, int|string|null>>
	 */
	public array $uploads = [];
	/**
	 * The notes of the uploads, in the order of their saves, with an ID as SyncStateRepository
	 * gives each row.
	 *
	 * @var list<array<string, int|string|null>>
	 */
	public array $notes = [];
	/**
	 * The documents that wait for their owner, a row for each document and user, in the order of
	 * their holds, with an ID as SyncStateRepository gives each row.
	 *
	 * @var list<array{id: int, document_id: int, user_id: string, created_at: int}>
	 */
	public array $held = [];
	/**
	 * Called with the values of each save of an export before it, to fail it as a database that
	 * goes away, or a run that is killed, would.
	 *
	 * @var (\Closure(array<string, int|string|null>): void)|null
	 */
	public ?\Closure $exportSaveFailure = null;
	/** The ID of the last row of the notes and the held documents, which the database gives no second row. */
	private int $lastRowId = 0;

	public function findExport(string $ownerUid, int $documentId): ?array {
		$this->exportCalls[] = 'findExport';

		return $this->exportsOf($ownerUid)[$documentId] ?? null;
	}

	public function allExports(string $ownerUid): array {
		$this->exportCalls[] = 'allExports';

		return array_values($this->exportsOf($ownerUid));
	}

	public function saveExport(string $ownerUid, int $documentId, array $values, ?bool $exists = null): void {
		$this->exportCalls[] = 'saveExport';
		self::requireColumns($values, self::EXPORT_COLUMNS);
		if ($this->exportSaveFailure !== null) {
			($this->exportSaveFailure)($values);
		}
		$exports = &$this->exportsOf($ownerUid);
		// The database would insert a second row, or update none, after a wrong hint.
		if ($exists !== null && $exists !== isset($exports[$documentId])) {
			throw new LogicException("The export of document {$documentId} " . ($exists ? 'does not exist.' : 'exists already.'));
		}
		$exports[$documentId] = array_merge($exports[$documentId] ?? ['document_id' => $documentId], $values);
	}

	public function deleteExport(string $ownerUid, int $documentId): void {
		$this->exportCalls[] = 'deleteExport';
		$exports = &$this->exportsOf($ownerUid);
		unset($exports[$documentId]);
	}

	public function exportOwners(): array {
		$owners = array_map('strval', array_keys(array_filter($this->exportsOfOthers)));
		if ($this->exports !== []) {
			$owners[] = self::OWNER;
		}
		sort($owners, SORT_STRING);

		return $owners;
	}

	/** The writes of the exports since the calls were last cleared. */
	public function exportWrites(): int {
		return count(array_filter($this->exportCalls, static fn (string $call): bool => in_array($call, ['saveExport', 'deleteExport'], true)));
	}

	public function findImport(string $ownerUid, string $path): ?array {
		return $this->importsOf($ownerUid)[$path] ?? null;
	}

	public function allImports(string $ownerUid): array {
		return array_values($this->importsOf($ownerUid));
	}

	public function saveImport(string $ownerUid, string $path, array $values): void {
		self::requireColumns($values, self::IMPORT_COLUMNS);
		$imports = &$this->importsOf($ownerUid);
		$imports[$path] = array_merge($imports[$path] ?? ['path' => $path], $values);
	}

	public function deleteImport(string $ownerUid, string $path): void {
		$imports = &$this->importsOf($ownerUid);
		unset($imports[$path]);
	}

	public function moveImport(string $ownerUid, string $from, string $to): void {
		$imports = &$this->importsOf($ownerUid);
		if (isset($imports[$to])) {
			throw new LogicException("A state is at {$to} already.");
		}
		if (isset($imports[$from])) {
			$imports[$to] = ['path' => $to] + $imports[$from];
			unset($imports[$from]);
		}
	}

	public function allSends(): array {
		return array_values($this->sends);
	}

	public function findSend(string $userId, int $fileId): ?array {
		return $this->sends[$userId . '/' . $fileId] ?? null;
	}

	public function saveSend(string $userId, int $fileId, array $values): void {
		self::requireColumns($values, self::SEND_COLUMNS);
		$this->sends[$userId . '/' . $fileId] = array_merge($this->sends[$userId . '/' . $fileId] ?? [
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
			'sha256' => '',
			'md5' => '',
		], $values);
	}

	public function deleteSend(string $userId, int $fileId): void {
		unset($this->sends[$userId . '/' . $fileId]);
	}

	public function contentsOnTheirWay(int $since, ?string $userId = null): array {
		$imports = array_map(static fn (array $import): array => ['user_id' => self::OWNER] + $import, array_values($this->imports));
		foreach ($this->importsOfOthers as $owner => $others) {
			array_push($imports, ...array_map(static fn (array $import): array => ['user_id' => (string)$owner] + $import, array_values($others)));
		}
		$pending = array_filter([...$imports, ...array_values($this->sends)], static fn (array $upload): bool => ($upload['status'] ?? '') === 'pending'
			&& ($upload['sha256'] ?? '') !== '' && (int)($upload['submitted_at'] ?? 0) > $since && ($userId === null || $upload['user_id'] === $userId));

		return array_values(array_unique(array_column($pending, 'sha256')));
	}

	public function allUploads(): array {
		return array_values($this->uploads);
	}

	public function findUploads(string $userId, string $sha256): array {
		return array_values(array_filter($this->uploads, static fn (array $upload): bool => $upload['user_id'] === $userId && $upload['sha256'] === $sha256));
	}

	public function saveUpload(string $userId, string $sha256, string $taskId, array $values): void {
		self::requireColumns($values, self::UPLOAD_COLUMNS);
		$key = $userId . '/' . $sha256 . '/' . $taskId;
		$existing = $this->uploads[$key] ?? null;
		if ($existing !== null) {
			// The start of a record stays.
			unset($values['created_at']);
		}
		$record = array_merge($existing ?? [
			'user_id' => $userId,
			'sha256' => $sha256,
			'source' => 'inbox',
			'path' => '',
			'md5' => '',
			'known_id' => 0,
			'task_id' => $taskId,
			'last_attempt_at' => 0,
			'created_at' => 0,
		], $values);
		// A record that gets another task keeps its place among the others, as its row does.
		$renamed = [];
		foreach ($existing !== null ? $this->uploads : $this->uploads + [$key => $record] as $at => $upload) {
			$renamed[$at === $key ? $userId . '/' . $sha256 . '/' . (string)$record['task_id'] : $at] = $at === $key ? $record : $upload;
		}
		$this->uploads = $renamed;
	}

	public function deleteUpload(string $userId, string $sha256, string $taskId): void {
		unset($this->uploads[$userId . '/' . $sha256 . '/' . $taskId]);
	}

	public function allUploadNotes(): array {
		return $this->notes;
	}

	public function addUploadNote(string $userId, string $name, int $createdAt): void {
		$this->notes[] = ['id' => ++$this->lastRowId, 'user_id' => $userId, 'name' => $name, 'task_id' => '', 'created_at' => $createdAt];
	}

	public function nameUploadNoteTask(string $userId, string $name, string $taskId): void {
		$index = $this->noteIndex($userId, $name);
		if ($index !== null) {
			$this->notes[$index]['task_id'] = $taskId;
		}
	}

	public function deleteUploadNote(string $userId, string $name): void {
		$index = $this->noteIndex($userId, $name);
		if ($index !== null) {
			unset($this->notes[$index]);
			$this->notes = array_values($this->notes);
		}
	}

	public function deleteUploadNotesUntil(int $time): void {
		$this->notes = array_values(array_filter($this->notes, static fn (array $note): bool => (int)$note['created_at'] > $time));
	}

	public function allHeldDocuments(): array {
		return $this->held;
	}

	public function holdDocument(int $documentId, string $userId, int $createdAt): void {
		foreach ($this->held as $row) {
			if ($row['document_id'] === $documentId && $row['user_id'] === $userId) {
				return;
			}
		}
		$this->held[] = ['id' => ++$this->lastRowId, 'document_id' => $documentId, 'user_id' => $userId, 'created_at' => $createdAt];
	}

	public function releaseDocument(int $documentId): void {
		$this->held = array_values(array_filter($this->held, static fn (array $row): bool => $row['document_id'] !== $documentId));
	}

	public function deleteOwner(string $userId): int {
		$exports = &$this->exportsOf($userId);
		$imports = &$this->importsOf($userId);
		$sends = array_filter($this->sends, static fn (array $send): bool => $send['user_id'] === $userId);
		$uploads = array_filter($this->uploads, static fn (array $upload): bool => $upload['user_id'] === $userId);
		$notes = array_values(array_filter($this->notes, static fn (array $note): bool => $note['user_id'] !== $userId));
		$deleted = count($exports) + count($imports) + count($sends) + count($uploads) + count($this->notes) - count($notes);
		$this->notes = $notes;
		$exports = [];
		$imports = [];
		$this->sends = array_diff_key($this->sends, $sends);
		$this->uploads = array_diff_key($this->uploads, $uploads);

		return $deleted;
	}

	/**
	 * @param array<string, int|string|null> $values
	 * @param list<string> $columns
	 */
	private static function requireColumns(array $values, array $columns): void {
		$unknown = array_diff(array_keys($values), $columns);
		if ($unknown !== []) {
			throw new LogicException('The state has no column ' . implode(', ', $unknown) . '; the database would leave it out without a word.');
		}
	}

	/** The index of the newest note of this user and name without a task, or null for none. */
	private function noteIndex(string $userId, string $name): ?int {
		$found = null;
		foreach ($this->notes as $index => $note) {
			if ($note['user_id'] === $userId && $note['name'] === $name && $note['task_id'] === '') {
				$found = $index;
			}
		}

		return $found;
	}

	/** @return array<int, array<string, int|string|null>> */
	private function &exportsOf(string $ownerUid): array {
		$this->owners[] = $ownerUid;
		if ($ownerUid === self::OWNER) {
			return $this->exports;
		}
		$this->exportsOfOthers[$ownerUid] ??= [];

		return $this->exportsOfOthers[$ownerUid];
	}

	/** @return array<string, array<string, int|string|null>> */
	private function &importsOf(string $ownerUid): array {
		$this->owners[] = $ownerUid;
		if ($ownerUid === self::OWNER) {
			return $this->imports;
		}
		$this->importsOfOthers[$ownerUid] ??= [];

		return $this->importsOfOthers[$ownerUid];
	}
}
