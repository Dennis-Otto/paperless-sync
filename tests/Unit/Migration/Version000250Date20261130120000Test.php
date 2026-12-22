<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Migration;

use OCA\PaperlessSync\Migration\Version000250Date20261130120000;
use OCA\PaperlessSync\Service\SyncStateRepositoryInterface;
use OCA\PaperlessSync\Tests\Doubles\TestClock;
use OCA\PaperlessSync\Tests\Doubles\TestStateRepository;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The table of the documents that wait for their owner, and the end of the records of the parts
 * of split uploads that 1.10.6 to 1.10.11 made, as the app gives no part an owner any more.
 * tests/Unit/Service/SyncStateRepositoryTest.php runs the step against the repository's database,
 * and tests/Unit/Service/PerUserOwnershipTest.php the runs after it.
 */
final class Version000250Date20261130120000Test extends TestCase {
	/** @var array<string, object> the tables that the migration created, by name */
	private array $created = [];
	private TestStateRepository $state;

	protected function setUp(): void {
		$this->state = new TestStateRepository();
	}

	/**
	 * Nextcloud runs a migration once, so an installed database keeps the columns of this one, and
	 * a change here would reach new installations only. Every option of every column is pinned.
	 */
	public function testCreatesTheTableOfTheDocumentsThatWaitForTheirOwner(): void {
		$schema = $this->schema(false);

		self::assertSame($schema, $this->migrate($schema));

		self::assertSame(['paperless_sync_held'], array_keys($this->created));
		$held = $this->created['paperless_sync_held'];
		self::assertSame([
			'id' => ['bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]],
			'document_id' => ['bigint', ['notnull' => true]],
			'user_id' => ['string', ['notnull' => true, 'length' => 64]],
			'created_at' => ['bigint', ['notnull' => true, 'default' => 0]],
		], $held->columns);
		self::assertSame(['id'], $held->primaryKey);
		self::assertSame(['psync_held_doc_user' => ['document_id', 'user_id']], $held->uniqueIndexes);
		self::assertSame([], $held->indexes);
	}

	public function testAnExistingTableIsKept(): void {
		self::assertNull($this->migrate($this->schema(true)), 'Nothing changes, so the schema stays as it is.');
		self::assertSame([], $this->created);
	}

	public function testNamesFitTheLimitsOfEveryDatabaseOfNextcloud(): void {
		$this->migrate($this->schema(false));

		foreach ($this->created as $name => $table) {
			self::assertLessThanOrEqual(30, strlen('oc_' . $name), $name);
			foreach ([...array_keys($table->columns), ...array_keys($table->uniqueIndexes), ...array_keys($table->indexes)] as $identifier) {
				self::assertLessThanOrEqual(30, strlen($identifier), $identifier);
			}
		}
	}

	/**
	 * Every open record with a task that no note names goes: a record of a part with the names of
	 * 1.10.10 and 1.10.11, one of 1.10.6 to 1.10.9 without them whose user has a note at its start,
	 * one of a part of an upload of 1.10.5 without any note, and the record of an upload of 1.10.5,
	 * whose task no note names. Each leaves a note of the name of its file and its start, once for
	 * a user and a name. A record without a task stays and gets a note, and a record whose task a
	 * note names, such as a split that a run held, stays as it is.
	 */
	public function testTheRecordsWhoseTaskNoNoteNamesEndAndLeaveANoteOfTheirName(): void {
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->state->nameUploadNoteTask('alice', 'scan.pdf', 'task-1');
		$this->record('alice', 'task-1', 'Eingang/scan.pdf', ['held_at' => TestClock::START + 60]);
		$this->record('alice', 'part-1', 'Eingang/scan.pdf', ['split_name' => 'scan.pdf', 'part_name' => 'scan_document_1.pdf']);
		$this->record('alice', 'part-2', 'Eingang/scan.pdf');
		$this->record('bob', 'part-3', 'Eingang/Brief?.pdf', ['created_at' => TestClock::START - 600]);
		$this->record('bob', 'part-4', 'Eingang/Brief?.pdf', ['created_at' => TestClock::START - 600]);
		$this->record('carol', 'task-7', 'Scans/receipt.pdf', ['created_at' => TestClock::START - 900]);
		$this->record('dave', '', 'Eingang/lost.pdf', ['created_at' => TestClock::START - 300]);

		self::assertSame([5, 3], Version000250Date20261130120000::endTheRecordsOfParts($this->state));

		self::assertSame([['alice', 'task-1'], ['dave', '']], array_map(static fn (array $record): array => [$record['user_id'], $record['task_id']], $this->state->allUploads()));
		self::assertSame([
			['alice', 'scan.pdf', 'task-1', TestClock::START],
			['bob', 'Brief.pdf', '', TestClock::START - 600],
			['carol', 'receipt.pdf', '', TestClock::START - 900],
			['dave', 'lost.pdf', '', TestClock::START - 300],
		], array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id'], $note['created_at']], $this->state->notes));
	}

	/** A second run of the step finds nothing more to end, and a new installation has nothing at all. */
	public function testNothingIsLeftToEndAfterwards(): void {
		self::assertSame([0, 0], Version000250Date20261130120000::endTheRecordsOfParts($this->state));
		$this->record('alice', 'part-1', 'Eingang/scan.pdf');
		Version000250Date20261130120000::endTheRecordsOfParts($this->state);

		self::assertSame([0, 0], Version000250Date20261130120000::endTheRecordsOfParts($this->state));
	}

	/** An update that stops at the note of a record keeps the record, so that the step finds it when it runs again. */
	public function testARecordGoesOnlyAfterItsNote(): void {
		$state = $this->createMock(SyncStateRepositoryInterface::class);
		$state->method('allUploadNotes')->willReturn([]);
		$state->method('allUploads')->willReturn([['user_id' => 'alice', 'sha256' => 'sha-1', 'task_id' => 'part-1', 'path' => 'Eingang/scan.pdf', 'created_at' => TestClock::START]]);
		$state->expects(self::once())->method('addUploadNote')->with('alice', 'scan.pdf', TestClock::START)->willThrowException(new RuntimeException('The database is gone.'));
		$state->expects(self::never())->method('deleteUpload');

		$this->expectExceptionMessage('The database is gone.');
		Version000250Date20261130120000::endTheRecordsOfParts($state);
	}

	/** @param array<string, int|string> $values */
	private function record(string $user, string $task, string $path, array $values = []): void {
		$this->state->saveUpload($user, hash('sha256', $user . $path), $task, $values + ['path' => $path, 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
	}

	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		$step = (new \ReflectionClass(Version000250Date20261130120000::class))->newInstanceWithoutConstructor();

		return $step->changeSchema($this->createStub(IOutput::class), static fn (): ISchemaWrapper => $schema, []);
	}

	private function schema(bool $exists): ISchemaWrapper {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(static fn (string $name): bool => $exists && $name === 'paperless_sync_held');
		$schema->method('createTable')->willReturnCallback(function (string $name): object {
			$this->created[$name] = new class() {
				/** @var array<string, array{string, array<string, mixed>}> */
				public array $columns = [];
				/** @var list<string> */
				public array $primaryKey = [];
				/** @var array<string, list<string>> */
				public array $uniqueIndexes = [];
				/** @var array<string, list<string>> */
				public array $indexes = [];

				/** @param array<string, mixed> $options */
				public function addColumn(string $name, string $type, array $options = []): void {
					$this->columns[$name] = [$type, $options];
				}

				/** @param list<string> $columns */
				public function setPrimaryKey(array $columns): void {
					$this->primaryKey = $columns;
				}

				/** @param list<string> $columns */
				public function addIndex(array $columns, string $name): void {
					$this->indexes[$name] = $columns;
				}

				/** @param list<string> $columns */
				public function addUniqueIndex(array $columns, string $name): void {
					$this->uniqueIndexes[$name] = $columns;
				}
			};

			return $this->created[$name];
		});

		return $schema;
	}
}
