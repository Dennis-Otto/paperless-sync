<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Migration\Version000250Date20261130120000;
use OCA\PaperlessSync\Service\SyncStateRepository;
use OCA\PaperlessSync\Tests\Doubles\TestClock;
use OCP\DB\Exception;
use OCP\DB\IResult;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The repository against a database in memory that understands the queries it builds:
 * select, insert, update and delete with equality conditions.
 */
final class SyncStateRepositoryTest extends TestCase {
	private const EXPORTS = 'paperless_sync_export';
	private const IMPORTS = 'paperless_sync_import';
	private const SENDS = 'paperless_sync_send';
	private const UPLOADS = 'paperless_sync_upload';
	private const NOTES = 'paperless_sync_upload_note';
	private const HELD = 'paperless_sync_held';

	/** @var array<string, list<array<string, string|null>>> the rows of each table, as the database driver returns them */
	private array $tables = [self::EXPORTS => [], self::IMPORTS => [], self::SENDS => [], self::UPLOADS => [], self::NOTES => [], self::HELD => []];
	/** @var list<string> the kind of every statement that changed a table, in order */
	private array $statements = [];
	/** The queries that read a table. */
	private int $selects = 0;
	/** @var array<string, string|null>|null a row that another request inserts right before the next insert, which then violates the unique index */
	private ?array $racingRow = null;
	/** The reason of the database error that the racing insert causes. */
	private int $racingReason = Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
	private TestClock $clock;
	private SyncStateRepository $repository;

	protected function setUp(): void {
		$connection = $this->createStub(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturnCallback(fn (): IQueryBuilder => $this->queryBuilder());
		$this->clock = new TestClock();
		$this->repository = new SyncStateRepository($connection, $this->clock);
	}

	public function testNewExportStartsWithDefaults(): void {
		$this->repository->saveExport('paperless', 123, ['path' => 'Archiv/a.pdf', 'fingerprint' => 'abc', 'owner_uid' => 'intruder', 'unknown' => 'x']);

		self::assertSame(['insert'], $this->statements, 'A new export is one insert, and no update follows it.');
		$export = $this->repository->findExport('paperless', 123);
		self::assertNotNull($export);
		self::assertSame('paperless', $export['owner_uid']);
		self::assertSame(123, $export['document_id']);
		self::assertSame('Archiv/a.pdf', $export['path']);
		self::assertSame('abc', $export['fingerprint']);
		self::assertSame('', $export['source_revision']);
		self::assertSame('active', $export['state']);
		self::assertSame(0, $export['missing_runs']);
		self::assertNull($export['trash_date']);
		self::assertNull($export['last_error']);
		self::assertSame(TestClock::START, $export['last_seen']);
		self::assertSame(TestClock::START, $export['created_at']);
		self::assertSame(TestClock::START, $export['updated_at']);
		self::assertArrayNotHasKey('unknown', $export);
	}

	public function testSavingAnExistingExportChangesOnlyTheGivenColumns(): void {
		$this->repository->saveExport('paperless', 123, ['path' => 'Archiv/a.pdf', 'fingerprint' => 'abc']);

		$this->repository->saveExport('paperless', 123, ['state' => 'trash', 'trash_date' => 1788000000, 'document_id' => 999]);

		self::assertSame(['insert', 'update'], $this->statements);
		$export = $this->repository->findExport('paperless', 123);
		self::assertNotNull($export);
		self::assertSame('trash', $export['state']);
		self::assertSame(1788000000, $export['trash_date']);
		self::assertSame('Archiv/a.pdf', $export['path']);
		self::assertSame('abc', $export['fingerprint']);
		self::assertCount(1, $this->tables[self::EXPORTS]);
	}

	/** A caller that knows whether the export exists saves the query for it. */
	public function testAnExportThatIsKnownToExistOrNotIsSavedWithoutAQuery(): void {
		$this->repository->saveExport('paperless', 123, ['path' => 'Archiv/a.pdf'], false);
		$this->clock->advance(60);
		$this->repository->saveExport('paperless', 123, ['remote_checksum' => 'abc', 'remote_revision' => 'archive:2026-08-26T11:00:00+02:00'], true);

		self::assertSame(['insert', 'update'], $this->statements);
		self::assertSame(0, $this->selects);
		$export = $this->repository->findExport('paperless', 123);
		self::assertNotNull($export);
		self::assertSame(['Archiv/a.pdf', 'abc', 'archive:2026-08-26T11:00:00+02:00', TestClock::START, TestClock::START + 60], [$export['path'], $export['remote_checksum'], $export['remote_revision'], $export['created_at'], $export['updated_at']]);
	}

	public function testANewExportKnowsNoChecksumOfPaperless(): void {
		$this->repository->saveExport('paperless', 123, ['path' => 'Archiv/a.pdf']);

		$export = $this->repository->findExport('paperless', 123);
		self::assertNotNull($export);
		self::assertSame([null, null], [$export['remote_checksum'], $export['remote_revision']]);
		self::assertSame(2, $this->selects, 'Without a hint, the save asks whether the export exists.');
	}

	/** Per-user ownership reaches the archive of every user that has exports, also one that gets no documents now. */
	public function testTheOwnersOfExportsComeOnceEachInTheOrderOfTheirIds(): void {
		self::assertSame([], $this->repository->exportOwners());

		$this->repository->saveExport('paperless', 1, ['path' => 'a.pdf']);
		$this->repository->saveExport('alice', 1, ['path' => 'b.pdf']);
		$this->repository->saveExport('paperless', 2, ['path' => 'c.pdf']);
		$this->repository->saveImport('bob', 'Eingang/scan.pdf', ['etag' => 'e1']);

		self::assertSame(['alice', 'paperless'], $this->repository->exportOwners(), 'The inbox of a user has no copies of documents.');
	}

	public function testExportsBelongToTheirOwner(): void {
		$this->repository->saveExport('paperless', 1, ['path' => 'a.pdf']);
		$this->repository->saveExport('paperless', 2, ['path' => 'b.pdf']);
		$this->repository->saveExport('someone-else', 1, ['path' => 'c.pdf']);

		self::assertSame(['a.pdf', 'b.pdf'], array_column($this->repository->allExports('paperless'), 'path'));
		self::assertSame([], $this->repository->allExports('nobody'));
		self::assertNull($this->repository->findExport('paperless', 3));

		$this->repository->deleteExport('paperless', 1);

		self::assertSame(['b.pdf'], array_column($this->repository->allExports('paperless'), 'path'));
		self::assertSame(['c.pdf'], array_column($this->repository->allExports('someone-else'), 'path'));
	}

	public function testSavingAnExportOfOneOwnerLeavesTheSameDocumentOfAnotherAlone(): void {
		$this->repository->saveExport('paperless', 123, ['path' => 'a.pdf', 'state' => 'active']);
		$this->repository->saveExport('someone-else', 123, ['path' => 'b.pdf', 'state' => 'active']);
		$this->clock->advance(60);

		$this->repository->saveExport('paperless', 123, ['path' => 'c.pdf', 'state' => 'trash']);

		$other = $this->repository->findExport('someone-else', 123);
		self::assertNotNull($other);
		self::assertSame(['b.pdf', 'active', TestClock::START], [$other['path'], $other['state'], $other['updated_at']]);
		$own = $this->repository->findExport('paperless', 123);
		self::assertNotNull($own);
		self::assertSame(['c.pdf', 'trash', TestClock::START + 60], [$own['path'], $own['state'], $own['updated_at']]);
		self::assertSame(TestClock::START, $own['created_at'], 'An update keeps the time the export was created.');
	}

	public function testNewImportIsPendingAndFoundByItsPath(): void {
		$this->repository->saveImport('paperless', 'Eingang/police.pdf', ['etag' => 'e1', 'task_id' => 'task-1', 'path' => 'Eingang/other.pdf']);

		self::assertSame(['insert'], $this->statements, 'A new import is one insert, and no update follows it.');
		$import = $this->repository->findImport('paperless', 'Eingang/police.pdf');
		self::assertNotNull($import);
		self::assertSame('Eingang/police.pdf', $import['path']);
		self::assertSame(hash('sha256', 'Eingang/police.pdf'), $import['path_hash']);
		self::assertSame('pending', $import['status']);
		self::assertSame('task-1', $import['task_id']);
		self::assertSame('e1', $import['etag']);
		self::assertSame(TestClock::START, $import['submitted_at']);
		self::assertSame(TestClock::START, $import['created_at']);
		self::assertSame(0, $import['attempts']);
		self::assertSame(0, $import['retry_at']);
		self::assertSame(0, $import['file_id'], 'A file without an ID has none.');
		self::assertNull($import['last_error']);
		self::assertNull($this->repository->findImport('paperless', 'Eingang/other.pdf'));
	}

	/** The state of an upload follows its file to a new path, with the ID of the file, and the same file of another owner stays. */
	public function testAnImportMovesToTheNewPathOfItsFile(): void {
		$this->repository->saveImport('paperless', 'Eingang/police.pdf', ['etag' => 'e1', 'task_id' => 'task-1', 'file_id' => 42]);
		$this->repository->saveImport('someone-else', 'Eingang/police.pdf', ['task_id' => 'task-2']);
		$this->clock->advance(60);

		$this->repository->moveImport('paperless', 'Eingang/police.pdf', 'Eingang/Versicherung/police.pdf');

		self::assertNull($this->repository->findImport('paperless', 'Eingang/police.pdf'));
		$import = $this->repository->findImport('paperless', 'Eingang/Versicherung/police.pdf');
		self::assertNotNull($import);
		self::assertSame(['Eingang/Versicherung/police.pdf', hash('sha256', 'Eingang/Versicherung/police.pdf'), 'task-1', 42, TestClock::START + 60], [$import['path'], $import['path_hash'], $import['task_id'], $import['file_id'], $import['updated_at']]);
		$other = $this->repository->findImport('someone-else', 'Eingang/police.pdf');
		self::assertNotNull($other);
		self::assertSame('task-2', $other['task_id']);
	}

	public function testFailedUploadRecordsItsAttemptsAndTheTimeOfTheNext(): void {
		$this->repository->saveImport('paperless', 'Eingang/police.pdf', ['etag' => 'e1', 'status' => 'retry', 'attempts' => 3, 'retry_at' => 1791460800, 'last_error' => 'HTTP 502']);

		$import = $this->repository->findImport('paperless', 'Eingang/police.pdf');
		self::assertNotNull($import);
		self::assertSame('retry', $import['status']);
		self::assertSame(3, $import['attempts']);
		self::assertSame(1791460800, $import['retry_at']);

		$this->repository->saveImport('paperless', 'Eingang/police.pdf', ['status' => 'pending', 'attempts' => 0, 'retry_at' => 0]);

		$import = $this->repository->findImport('paperless', 'Eingang/police.pdf');
		self::assertNotNull($import);
		self::assertSame(0, $import['attempts']);
		self::assertSame(0, $import['retry_at']);
	}

	public function testSavingAnExistingImportChangesOnlyTheGivenColumns(): void {
		$this->repository->saveImport('paperless', 'Eingang/police.pdf', ['etag' => 'e1', 'task_id' => 'task-1']);

		$this->repository->saveImport('paperless', 'Eingang/police.pdf', ['status' => 'success', 'last_error' => null]);

		self::assertSame(['insert', 'update'], $this->statements);
		$import = $this->repository->findImport('paperless', 'Eingang/police.pdf');
		self::assertNotNull($import);
		self::assertSame('success', $import['status']);
		self::assertSame('task-1', $import['task_id']);
		self::assertCount(1, $this->tables[self::IMPORTS]);
	}

	public function testImportsBelongToTheirOwner(): void {
		$this->repository->saveImport('paperless', 'Eingang/a.pdf', ['task_id' => 'task-1']);
		$this->repository->saveImport('paperless', 'Eingang/b.pdf', ['task_id' => 'task-2']);
		$this->repository->saveImport('someone-else', 'Eingang/a.pdf', ['task_id' => 'task-3']);

		$this->repository->deleteImport('paperless', 'Eingang/a.pdf');

		self::assertSame(['task-2'], array_column($this->repository->allImports('paperless'), 'task_id'));
		self::assertSame(['task-3'], array_column($this->repository->allImports('someone-else'), 'task_id'));
	}

	public function testSavingAnImportOfOneOwnerLeavesTheSameFileOfAnotherAlone(): void {
		$this->repository->saveImport('paperless', 'Eingang/a.pdf', ['task_id' => 'task-1']);
		$this->repository->saveImport('someone-else', 'Eingang/a.pdf', ['task_id' => 'task-2']);

		$this->repository->saveImport('paperless', 'Eingang/a.pdf', ['status' => 'success']);

		self::assertSame(['pending'], array_column($this->repository->allImports('someone-else'), 'status'));
		self::assertSame(['success'], array_column($this->repository->allImports('paperless'), 'status'));
	}

	public function testImportWithTheSameHashButAnotherPathIsNotTheSame(): void {
		$this->tables[self::IMPORTS][] = [
			'id' => '1',
			'owner_uid' => 'paperless',
			'path_hash' => hash('sha256', 'Eingang/police.pdf'),
			'path' => 'Eingang/colliding.pdf',
			'status' => 'pending',
		];

		self::assertNull($this->repository->findImport('paperless', 'Eingang/police.pdf'));
	}

	public function testRowsAreNormalizedToTheirColumnTypes(): void {
		$this->tables[self::EXPORTS][] = [
			'id' => '7',
			'owner_uid' => 'paperless',
			'document_id' => '123',
			'path' => 'Archiv/a.pdf',
			'missing_runs' => '2',
			'trash_date' => null,
			'last_error' => 'Timeout',
		];
		$this->tables[self::EXPORTS][0]['fingerprint'] = 123;
		$this->tables[self::EXPORTS][0]['blob'] = [1];

		self::assertSame([
			'id' => 7,
			'owner_uid' => 'paperless',
			'document_id' => 123,
			'path' => 'Archiv/a.pdf',
			'missing_runs' => 2,
			'trash_date' => null,
			'last_error' => 'Timeout',
			'fingerprint' => '123',
		], $this->repository->findExport('paperless', 123));
	}

	/** A file sent from Files waits for its upload, and is there once for each user. */
	public function testANewSendIsQueuedAndFoundByItsUserAndFile(): void {
		$this->repository->saveSend('alice', 42, ['path' => 'Scans/receipt.pdf', 'folder' => '2026', 'not_a_column' => 'x']);

		self::assertSame([
			'id' => 1,
			'user_id' => 'alice',
			'file_id' => 42,
			'path' => 'Scans/receipt.pdf',
			'folder' => '2026',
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
			'created_at' => TestClock::START,
			'updated_at' => TestClock::START,
		], $this->repository->findSend('alice', 42));
		self::assertNull($this->repository->findSend('bob', 42));
		self::assertNull($this->repository->findSend('alice', 43));
	}

	/** A rule of Flow names itself and its tags, which a run reads as the list of the setting. */
	public function testASendOfARuleKeepsItsTagsAndTheIdOfTheRule(): void {
		$this->repository->saveSend('alice', 42, ['path' => 'Scans/receipt.pdf', 'tags' => 'Scans,Family', 'rule_id' => 7]);

		self::assertSame(['tags' => 'Scans,Family', 'rule_id' => 7], array_intersect_key($this->repository->findSend('alice', 42) ?? [], ['tags' => 0, 'rule_id' => 0]));
	}

	public function testSavingAnExistingSendChangesOnlyTheGivenColumns(): void {
		$this->repository->saveSend('alice', 42, ['path' => 'Scans/receipt.pdf']);
		$this->clock->advance(60);

		$this->repository->saveSend('alice', 42, ['status' => 'pending', 'task_id' => 'task-1', 'submitted_at' => TestClock::START + 60]);

		self::assertSame(['insert', 'update'], $this->statements);
		self::assertSame(
			['path' => 'Scans/receipt.pdf', 'task_id' => 'task-1', 'status' => 'pending', 'submitted_at' => TestClock::START + 60, 'created_at' => TestClock::START, 'updated_at' => TestClock::START + 60],
			array_intersect_key($this->repository->findSend('alice', 42) ?? [], array_flip(['path', 'task_id', 'status', 'submitted_at', 'created_at', 'updated_at'])),
		);
	}

	/** Two clicks at the same time both find no row; the second insert then updates the row of the first. */
	/** The contents on their way into Paperless are those of the uploads whose task may still end, of one user or of everyone, each once; an upload of an earlier version has none. */
	public function testTheContentsOnTheirWayAreThoseOfTheOpenUploads(): void {
		$this->repository->saveImport('alice', 'Inbox/a.pdf', ['status' => 'pending', 'submitted_at' => 100, 'sha256' => 'aa']);
		$this->repository->saveImport('alice', 'Inbox/b.pdf', ['status' => 'success', 'submitted_at' => 100, 'sha256' => 'bb']);
		$this->repository->saveImport('alice', 'Inbox/c.pdf', ['status' => 'pending', 'submitted_at' => 100]);
		$this->repository->saveSend('alice', 1, ['status' => 'pending', 'submitted_at' => 100, 'sha256' => 'aa', 'md5' => 'm']);
		$this->repository->saveSend('bob', 2, ['status' => 'pending', 'submitted_at' => 100, 'sha256' => '1234', 'md5' => 'm']);
		$this->repository->saveSend('bob', 3, ['status' => 'pending', 'submitted_at' => 50, 'sha256' => 'dd', 'md5' => 'm']);

		self::assertSame(['aa', '1234'], $this->repository->contentsOnTheirWay(50));
		self::assertSame(['aa'], $this->repository->contentsOnTheirWay(50, 'alice'));
	}

	public function testASendThatAnotherRequestInsertedMeanwhileIsUpdated(): void {
		$this->racingRow = ['user_id' => 'alice', 'file_id' => '42', 'path' => 'Scans/old.pdf', 'folder' => '', 'task_id' => '', 'status' => 'queued', 'submitted_at' => '0', 'attempts' => '0', 'retry_at' => '0', 'last_error' => null, 'created_at' => (string)TestClock::START, 'updated_at' => (string)TestClock::START];

		$this->repository->saveSend('alice', 42, ['path' => 'Scans/receipt.pdf', 'status' => 'queued']);

		self::assertSame(['insert', 'update'], $this->statements);
		self::assertCount(1, $this->repository->allSends());
		self::assertSame('Scans/receipt.pdf', $this->repository->findSend('alice', 42)['path'] ?? null);
	}

	/** Any other error of the database stays an error. */
	public function testAnotherErrorOfTheInsertOfASendIsThrown(): void {
		$this->racingRow = ['user_id' => 'bob', 'file_id' => '7'];
		$this->racingReason = Exception::REASON_LOCK_WAIT_TIMEOUT;

		$this->expectException(Exception::class);
		$this->repository->saveSend('alice', 42, ['path' => 'Scans/receipt.pdf']);
	}

	/** The job takes every sent file, the oldest first, and an ended import leaves the others alone. */
	public function testEverySendIsListedInTheOrderOfItsClickAndDeletedAlone(): void {
		$this->repository->saveSend('alice', 42, ['path' => 'a.pdf']);
		$this->repository->saveSend('bob', 42, ['path' => 'b.pdf']);
		$this->repository->saveSend('alice', 7, ['path' => 'c.pdf']);

		self::assertSame(['a.pdf', 'b.pdf', 'c.pdf'], array_column($this->repository->allSends(), 'path'));

		$this->repository->deleteSend('alice', 42);

		self::assertSame(['b.pdf', 'c.pdf'], array_column($this->repository->allSends(), 'path'));
	}

	/** A new record of an upload starts with the defaults, at the time that its caller gives, and only its own columns count. */
	public function testANewRecordOfAnUploadStartsWithItsDefaults(): void {
		$this->repository->saveUpload('alice', 'sha-a', '', ['path' => 'Eingang/scan.pdf', 'md5' => 'md5-a', 'known_id' => 12, 'created_at' => TestClock::START - 60, 'user_id' => 'intruder', 'not_a_column' => 'x']);

		self::assertSame(['insert'], $this->statements);
		self::assertSame([[
			'id' => 1,
			'user_id' => 'alice',
			'sha256' => 'sha-a',
			'source' => 'inbox',
			'path' => 'Eingang/scan.pdf',
			'md5' => 'md5-a',
			'known_id' => 12,
			'task_id' => '',
			'last_attempt_at' => 0,
			'held_at' => 0,
			'split_name' => '',
			'part_name' => '',
			'created_at' => TestClock::START - 60,
			'updated_at' => TestClock::START,
		]], $this->repository->findUploads('alice', 'sha-a'));
		self::assertSame([], $this->repository->findUploads('bob', 'sha-a'));
		self::assertSame([], $this->repository->findUploads('alice', 'sha-b'));
	}

	/** Without a time of its start, a record starts now. */
	public function testARecordWithoutATimeOfItsStartStartsNow(): void {
		$this->repository->saveUpload('alice', 'sha-a', '', []);

		self::assertSame(TestClock::START, $this->repository->findUploads('alice', 'sha-a')[0]['created_at'] ?? null);
	}

	/**
	 * A record keeps its start, and its task once Paperless names it; a further upload of the
	 * content gets a record of its own beside it. Records are listed in the order of their start,
	 * and each ends alone.
	 */
	public function testARecordOfAnUploadKeepsItsStartAndEndsAlone(): void {
		$this->repository->saveUpload('alice', 'sha-a', '', ['path' => 'Eingang/a.pdf', 'created_at' => TestClock::START]);
		$this->repository->saveUpload('bob', 'sha-a', '', ['path' => 'Eingang/b.pdf', 'created_at' => TestClock::START]);
		$this->clock->advance(60);

		$this->repository->saveUpload('alice', 'sha-a', '', ['source' => 'send', 'task_id' => 'task-1', 'last_attempt_at' => TestClock::START + 60, 'created_at' => TestClock::START + 60]);
		$this->repository->saveUpload('alice', 'sha-a', '', ['path' => 'Eingang/again.pdf', 'created_at' => TestClock::START]);
		$this->repository->saveUpload('alice', 'sha-a', 'task-1', ['last_attempt_at' => TestClock::START + 120]);

		self::assertSame(['insert', 'insert', 'update', 'insert', 'update'], $this->statements);
		self::assertSame(
			[
				['source' => 'send', 'path' => 'Eingang/a.pdf', 'task_id' => 'task-1', 'last_attempt_at' => TestClock::START + 120, 'created_at' => TestClock::START, 'updated_at' => TestClock::START + 60],
				['source' => 'inbox', 'path' => 'Eingang/again.pdf', 'task_id' => '', 'last_attempt_at' => 0, 'created_at' => TestClock::START, 'updated_at' => TestClock::START + 60],
			],
			array_map(static fn (array $record): array => array_intersect_key($record, array_flip(['source', 'path', 'task_id', 'last_attempt_at', 'created_at', 'updated_at'])), $this->repository->findUploads('alice', 'sha-a')),
		);
		self::assertSame(['Eingang/a.pdf', 'Eingang/b.pdf', 'Eingang/again.pdf'], array_column($this->repository->allUploads(), 'path'));

		$this->repository->deleteUpload('alice', 'sha-a', 'task-1');
		$this->repository->deleteUpload('alice', 'sha-a', 'task-9');

		self::assertSame(['bob', 'alice'], array_column($this->repository->allUploads(), 'user_id'));
		self::assertSame([''], array_column($this->repository->findUploads('alice', 'sha-a'), 'task_id'));
		self::assertSame(['insert', 'insert', 'update', 'insert', 'update', 'delete'], $this->statements, 'A record that is missing deletes nothing.');
	}

	/**
	 * A note of an upload starts without a task, gets the task that Paperless names for the newest
	 * note of its user and name without one, and a refusal ends that note alone.
	 */
	public function testANoteOfAnUploadGetsItsTaskAndARefusalEndsItAlone(): void {
		$this->repository->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->repository->nameUploadNoteTask('alice', 'scan.pdf', 'task-1');
		$this->repository->addUploadNote('alice', 'scan.pdf', TestClock::START + 60);
		$this->repository->addUploadNote('alice', 'scan.pdf', TestClock::START + 120);
		$this->repository->addUploadNote('bob', 'scan.pdf', TestClock::START + 120);
		$this->repository->addUploadNote('alice', 'other.pdf', TestClock::START + 120);

		$this->repository->nameUploadNoteTask('alice', 'scan.pdf', 'task-3');
		$this->repository->deleteUploadNote('alice', 'scan.pdf');
		$this->repository->nameUploadNoteTask('carol', 'scan.pdf', 'task-9');
		$this->repository->deleteUploadNote('carol', 'scan.pdf');

		self::assertSame([
			['id' => 1, 'user_id' => 'alice', 'name' => 'scan.pdf', 'task_id' => 'task-1', 'created_at' => TestClock::START],
			['id' => 3, 'user_id' => 'alice', 'name' => 'scan.pdf', 'task_id' => 'task-3', 'created_at' => TestClock::START + 120],
			['id' => 4, 'user_id' => 'bob', 'name' => 'scan.pdf', 'task_id' => '', 'created_at' => TestClock::START + 120],
			['id' => 5, 'user_id' => 'alice', 'name' => 'other.pdf', 'task_id' => '', 'created_at' => TestClock::START + 120],
		], $this->repository->allUploadNotes());
	}

	/** The notes of the uploads until a time end with one statement, which leaves the newer ones. */
	public function testTheNotesOfUploadsUntilATimeEnd(): void {
		$this->repository->addUploadNote('alice', 'a.pdf', TestClock::START);
		$this->repository->addUploadNote('alice', 'b.pdf', TestClock::START + 1);
		$this->repository->addUploadNote('bob', 'c.pdf', TestClock::START - 60);
		$this->statements = [];

		$this->repository->deleteUploadNotesUntil(TestClock::START);

		self::assertSame(['delete'], $this->statements);
		self::assertSame(['b.pdf'], array_column($this->repository->allUploadNotes(), 'name'));
	}

	/**
	 * A document waits once for each user, from the time of its first hold, and its release ends
	 * the holds of every user with one statement, which leaves the other documents held.
	 */
	public function testADocumentWaitsOnceForEachUserUntilItsRelease(): void {
		$this->repository->holdDocument(77, 'alice', TestClock::START);
		$this->repository->holdDocument(77, 'alice', TestClock::START + 60);
		$this->repository->holdDocument(77, 'bob', TestClock::START + 60);
		$this->repository->holdDocument(78, 'alice', TestClock::START + 120);

		self::assertSame(['insert', 'insert', 'insert'], $this->statements, 'A document that the user holds already keeps its row.');
		self::assertSame([
			['id' => 1, 'document_id' => 77, 'user_id' => 'alice', 'created_at' => TestClock::START],
			['id' => 2, 'document_id' => 77, 'user_id' => 'bob', 'created_at' => TestClock::START + 60],
			['id' => 3, 'document_id' => 78, 'user_id' => 'alice', 'created_at' => TestClock::START + 120],
		], $this->repository->allHeldDocuments());
		$this->statements = [];

		$this->repository->releaseDocument(77);

		self::assertSame(['delete'], $this->statements);
		self::assertSame([78], array_column($this->repository->allHeldDocuments(), 'document_id'));
	}

	/**
	 * The update ends the records of the parts in the database of Nextcloud, leaves a note of the
	 * name of each, and says so; a database without such records hears nothing.
	 */
	public function testTheUpdateEndsTheRecordsOfThePartsInTheDatabase(): void {
		$this->repository->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->repository->nameUploadNoteTask('alice', 'scan.pdf', 'task-1');
		$this->repository->saveUpload('alice', 'sha-a', 'task-1', ['path' => 'Eingang/scan.pdf', 'held_at' => TestClock::START]);
		$this->repository->saveUpload('alice', 'sha-a', 'part-1', ['path' => 'Eingang/scan.pdf', 'split_name' => 'scan.pdf', 'part_name' => 'scan_document_1.pdf']);
		$this->repository->saveUpload('bob', 'sha-b', 'task-0', ['path' => 'Scans/brief.pdf', 'created_at' => TestClock::START - 60]);
		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')->with('Paperless Sync gives the parts of a split upload no owner any more: it ended 2 records of uploads and left 1 notes, by whose names the documents of the account wait for their owner.');
		$step = new Version000250Date20261130120000($this->repository);

		$step->postSchemaChange($output, fn (): ISchemaWrapper => $this->createStub(ISchemaWrapper::class), []);

		self::assertSame(['task-1'], array_column($this->repository->allUploads(), 'task_id'));
		self::assertSame([['alice', 'scan.pdf', 'task-1'], ['bob', 'brief.pdf', '']], array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id']], $this->repository->allUploadNotes()));
		$quiet = $this->createMock(IOutput::class);
		$quiet->expects(self::never())->method('info');

		$step->postSchemaChange($quiet, fn (): ISchemaWrapper => $this->createStub(ISchemaWrapper::class), []);
	}

	/** A user whom Nextcloud deleted leaves no state behind for a new account with the same ID, and the others keep theirs. */
	public function testEveryStateOfADeletedUserGoesAndThatOfOthersStays(): void {
		$this->repository->saveExport('alice', 1, ['path' => 'Archiv/a.pdf']);
		$this->repository->saveExport('alice', 2, ['path' => 'Archiv/b.pdf']);
		$this->repository->saveExport('bob', 1, ['path' => 'Archiv/c.pdf']);
		$this->repository->saveImport('alice', 'Eingang/scan.pdf', ['etag' => 'e1']);
		$this->repository->saveImport('bob', 'Eingang/scan.pdf', ['etag' => 'e2']);
		$this->repository->saveSend('alice', 42, ['path' => 'Steuer/beleg.pdf']);
		$this->repository->saveSend('bob', 42, ['path' => 'Steuer/beleg.pdf']);
		$this->repository->saveUpload('alice', 'sha-a', '', ['path' => 'Eingang/scan.pdf']);
		$this->repository->saveUpload('bob', 'sha-a', '', ['path' => 'Eingang/scan.pdf']);
		$this->repository->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->repository->addUploadNote('bob', 'scan.pdf', TestClock::START);
		$this->repository->holdDocument(77, 'alice', TestClock::START);

		self::assertSame(6, $this->repository->deleteOwner('alice'));

		self::assertSame([], $this->repository->allExports('alice'));
		self::assertSame([], $this->repository->allImports('alice'));
		self::assertNull($this->repository->findSend('alice', 42));
		self::assertSame(['bob'], $this->repository->exportOwners());
		self::assertSame(['Archiv/c.pdf'], array_column($this->repository->allExports('bob'), 'path'));
		self::assertSame(['Eingang/scan.pdf'], array_column($this->repository->allImports('bob'), 'path'));
		self::assertSame(['bob'], array_column($this->repository->allSends(), 'user_id'));
		self::assertSame(['bob'], array_column($this->repository->allUploads(), 'user_id'), 'The records of the uploads of a deleted user go as well.');
		self::assertSame(['bob'], array_column($this->repository->allUploadNotes(), 'user_id'), 'So do the notes of their uploads.');
		self::assertSame([77], array_column($this->repository->allHeldDocuments(), 'document_id'), 'The documents that wait for their owner stay held.');
		self::assertSame(0, $this->repository->deleteOwner('alice'), 'A user without state deletes nothing.');
	}

	private function queryBuilder(): IQueryBuilder {
		$query = ['type' => '', 'table' => '', 'values' => [], 'where' => []];
		$parameters = [];
		$builder = $this->createStub(IQueryBuilder::class);
		$expression = $this->createStub(IExpressionBuilder::class);
		$expression->method('eq')->willReturnCallback(static fn (string $column, string $parameter): string => $column . ' = ' . $parameter);
		$expression->method('lte')->willReturnCallback(static fn (string $column, string $parameter): string => $column . ' <= ' . $parameter);
		$builder->method('expr')->willReturn($expression);
		$builder->method('createNamedParameter')->willReturnCallback(function (mixed $value) use (&$parameters): string {
			$name = ':parameter' . count($parameters);
			$parameters[$name] = $value;

			return $name;
		});
		$builder->method('select')->willReturnCallback(function (string $columns) use (&$query, $builder): IQueryBuilder {
			self::assertSame('*', $columns);
			$query['type'] = 'select';

			return $builder;
		});
		foreach (['insert', 'update', 'delete', 'from'] as $method) {
			$builder->method($method)->willReturnCallback(function (string $table) use (&$query, $builder, $method): IQueryBuilder {
				if ($method !== 'from') {
					$query['type'] = $method;
				}
				$query['table'] = $table;

				return $builder;
			});
		}
		foreach (['set', 'setValue'] as $method) {
			$builder->method($method)->willReturnCallback(function (string $column, string $parameter) use (&$query, $builder): IQueryBuilder {
				$query['values'][$column] = $parameter;

				return $builder;
			});
		}
		$builder->method('selectDistinct')->willReturnCallback(function (string $column) use (&$query, $builder): IQueryBuilder {
			$query['type'] = 'select';
			$query['distinct'] = $column;

			return $builder;
		});
		$builder->method('orderBy')->willReturnCallback(function (string $column) use (&$query, $builder): IQueryBuilder {
			// The rows of the database in memory are in the order of their IDs already; the distinct
			// owners come in the order of their IDs.
			self::assertContains($column, ['id', 'owner_uid']);
			$query['order'] = $column;

			return $builder;
		});
		foreach (['where', 'andWhere'] as $method) {
			$builder->method($method)->willReturnCallback(function (string $predicate) use (&$query, $builder): IQueryBuilder {
				$query['where'][] = $predicate;

				return $builder;
			});
		}
		$builder->method('executeQuery')->willReturnCallback(function () use (&$query, &$parameters): IResult {
			self::assertSame('select', $query['type']);
			++$this->selects;
			$rows = array_values(array_filter(
				$this->tables[$query['table']],
				fn (array $row): bool => $this->rowMatches($row, $query['where'], $parameters),
			));
			if (isset($query['distinct'])) {
				$values = array_values(array_unique(array_column($rows, $query['distinct'])));
				if (($query['order'] ?? null) === $query['distinct']) {
					sort($values, SORT_STRING);
				}
				$rows = array_map(static fn (?string $value): array => [$query['distinct'] => $value], $values);
			}

			return $this->queryResult($rows);
		});
		$builder->method('executeStatement')->willReturnCallback(function () use (&$query, &$parameters): int {
			return $this->execute($query, $parameters);
		});

		return $builder;
	}

	/**
	 * @param array{type: string, table: string, values: array<string, string>, where: list<string>} $query
	 * @param array<string, mixed> $parameters
	 */
	private function execute(array $query, array $parameters): int {
		$this->statements[] = $query['type'];
		self::assertTrue($query['type'] === 'insert' || $query['where'] !== [], 'Every change of the repository is limited by conditions.');
		$table = &$this->tables[$query['table']];
		$values = array_map(fn (string $parameter): ?string => $this->stored($parameters[$parameter]), $query['values']);
		if ($query['type'] === 'insert') {
			self::assertSame([], $query['where']);
			if ($this->racingRow !== null) {
				$table[] = ['id' => (string)(count($table) + 1)] + $this->racingRow;
				$this->racingRow = null;
				$reason = $this->racingReason;
				throw new class($reason) extends Exception {
					public function __construct(
						private int $reason,
					) {
						parent::__construct('Duplicate entry');
					}

					public function getReason(): ?int {
						return $this->reason;
					}
				};
			}
			$table[] = ['id' => (string)(count($table) + 1)] + $values;

			return 1;
		}

		$affected = 0;
		foreach ($table as $index => $row) {
			if (!$this->rowMatches($row, $query['where'], $parameters)) {
				continue;
			}
			++$affected;
			if ($query['type'] === 'delete') {
				unset($table[$index]);
			} else {
				self::assertSame('update', $query['type']);
				$table[$index] = array_merge($row, $values);
			}
		}
		$table = array_values($table);

		return $affected;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string> $where
	 * @param array<string, mixed> $parameters
	 */
	private function rowMatches(array $row, array $where, array $parameters): bool {
		foreach ($where as $predicate) {
			if (str_contains($predicate, ' <= ')) {
				[$column, $parameter] = explode(' <= ', $predicate);
				if ((int)($row[$column] ?? 0) > (int)$parameters[$parameter]) {
					return false;
				}
				continue;
			}
			[$column, $parameter] = explode(' = ', $predicate);
			if (($row[$column] ?? null) !== $this->stored($parameters[$parameter])) {
				return false;
			}
		}

		return true;
	}

	/** Database drivers return every value as text. */
	private function stored(mixed $value): ?string {
		return $value === null ? null : (string)$value;
	}

	/** @param list<array<string, mixed>> $rows */
	private function queryResult(array $rows): IResult {
		$result = $this->createMock(IResult::class);
		$result->method('fetchAssociative')->willReturnCallback(function () use (&$rows): array|false {
			return array_shift($rows) ?? false;
		});
		$result->method('fetchOne')->willReturnCallback(function () use (&$rows): mixed {
			$row = array_shift($rows);

			return $row === null ? false : reset($row);
		});
		$result->expects(self::once())->method('closeCursor')->willReturn(true);

		return $result;
	}
}
