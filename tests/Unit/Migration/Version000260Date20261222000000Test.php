<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Migration;

use OCA\PaperlessSync\Migration\Version000260Date20261222000000;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCP\DB\IResult;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A version before 1.10 kept the states of its runs under the target user as it was typed, such as
 * Dennis for the user dennis. The update to 1.10 stores dennis alone, and the runs after it knew
 * none of their copies any more.
 */
final class Version000260Date20261222000000Test extends TestCase {
	use InMemoryConfiguration;

	private const EXPORTS = 'paperless_sync_export';
	private const IMPORTS = 'paperless_sync_import';

	/** @var array<string, list<array<string, int|string>>> the rows of each table, as the database keeps them */
	private array $tables = [self::EXPORTS => [], self::IMPORTS => []];
	/** Whether the database compares texts whatever their case, unlike those that Nextcloud sets up. */
	private bool $ignoresCase = false;
	/** @var list<string> the kind of each statement that changed a table */
	private array $statements = [];
	/** The statement that fails, from 1, as the database goes away; 0 for none. */
	private int $failsAt = 0;

	protected function setUp(): void {
		$this->usersOfNextcloud = ['dennis', 'alice', 'admin'];
	}

	/** An update from before 1.10 runs this step after the one that spelled the target user, and before any run. */
	public function testTheStatesFollowTheIdAsNextcloudSpellsIt(): void {
		$this->settings = ['target_user' => 'dennis'];
		$this->export(1, 'Dennis', 7, 'Archiv/P7.pdf');
		$this->export(2, 'Dennis', 8, 'Archiv/P8.pdf');
		$this->export(3, 'alice', 7, 'Archiv/P7.pdf');
		$this->import(1, 'Dennis', 'Eingang/scan.pdf');

		$this->migrate('Gave 3 states of Paperless Sync to their user as Nextcloud spells the ID.');

		self::assertSame([[1, 'dennis', 7], [2, 'dennis', 8], [3, 'alice', 7]], $this->rows(self::EXPORTS));
		self::assertSame([[1, 'dennis', 'Eingang/scan.pdf']], $this->rows(self::IMPORTS));
		self::assertSame('Archiv/P7.pdf', $this->tables[self::EXPORTS][0]['path'], 'A state keeps everything else.');
	}

	/** occ stores the target user as it was typed also today: its setting and its states change together. */
	public function testATargetUserThatOccStoredIsSpelledWithItsStates(): void {
		$this->settings = ['target_user' => 'DENNIS'];
		$this->export(1, 'DENNIS', 7, 'Archiv/P7.pdf');

		$this->migrate('Gave 1 states of Paperless Sync to their user as Nextcloud spells the ID.');

		self::assertSame('dennis', $this->settings['target_user']);
		self::assertSame([[1, 'dennis', 7]], $this->rows(self::EXPORTS));
	}

	/**
	 * An installation that ran since the update to 1.10 has newer states beside the old ones: they
	 * stay, and a document that only the old states know, such as one that Paperless deleted since,
	 * comes back to the runs.
	 */
	public function testTheNewerStateOfADocumentStays(): void {
		$this->export(1, 'Dennis', 7, 'Archiv/old name [P7].pdf');
		$this->export(2, 'Dennis', 8, 'Archiv/P8.pdf');
		$this->export(3, 'dennis', 7, 'Archiv/new name [P7].pdf');
		$this->import(1, 'Dennis', 'Eingang/scan.pdf');
		$this->import(2, 'dennis', 'Eingang/scan.pdf');

		$this->migrate('Gave 1 states of Paperless Sync to their user as Nextcloud spells the ID.');

		self::assertSame([[2, 'dennis', 8], [3, 'dennis', 7]], $this->rows(self::EXPORTS));
		self::assertSame([[2, 'dennis', 'Eingang/scan.pdf']], $this->rows(self::IMPORTS));
	}

	/** With conflicts skipped, a run took each copy for a file of the user, and its state names only that error. */
	public function testANewerStateWithoutACopyGivesWay(): void {
		$this->export(1, 'Dennis', 7, 'Archiv/P7.pdf');
		$this->export(2, 'dennis', 7, '');

		$this->migrate('Gave 1 states of Paperless Sync to their user as Nextcloud spells the ID.');

		self::assertSame([[1, 'dennis', 7]], $this->rows(self::EXPORTS));
	}

	/** An update may stop at any statement, as when the server restarts, and starts the step again. */
	public function testAStepThatStoppedEndsAsOneThatDidNot(): void {
		$prepare = function (): void {
			$this->statements = [];
			$this->tables = [self::EXPORTS => [], self::IMPORTS => []];
			$this->export(1, 'Dennis', 7, 'Archiv/old.pdf');
			$this->export(2, 'Dennis', 8, 'Archiv/P8.pdf');
			$this->export(3, 'dennis', 7, 'Archiv/new.pdf');
			$this->import(1, 'Dennis', 'Eingang/scan.pdf');
		};
		$prepare();
		$this->migrate();
		$expected = $this->tables;
		self::assertSame(['delete', 'update', 'update'], $this->statements);

		for ($statement = 1; $statement <= 3; ++$statement) {
			$prepare();
			$this->failsAt = $statement;
			try {
				$this->migrate();
				self::fail("Statement {$statement} fails.");
			} catch (RuntimeException) {
				$this->failsAt = 0;
			}

			$this->migrate();

			self::assertSame($expected, $this->tables, "After a stop at statement {$statement}.");
		}
	}

	/** A run over a large archive left more pairs than one statement takes values. */
	public function testManyPairsGoInSeveralStatements(): void {
		foreach (range(1, 501) as $document) {
			$this->export($document, 'Dennis', $document, "Archiv/P{$document}.pdf");
			$this->export(1000 + $document, 'dennis', $document, "Archiv/P{$document}.pdf");
		}

		$this->migrate(null);

		self::assertSame(['delete', 'delete', 'update', 'update'], array_pad($this->statements, 4, 'update'));
		self::assertCount(501, $this->tables[self::EXPORTS]);
		self::assertSame([1001, 'dennis', 1], $this->rows(self::EXPORTS)[0]);
	}

	/** A database that ignores the case finds the rows of both spellings for each: no row is the pair of itself. */
	public function testNoStateGoesInADatabaseThatIgnoresTheCase(): void {
		$this->ignoresCase = true;
		$this->export(1, 'Dennis', 7, 'Archiv/P7.pdf');
		$this->export(2, 'Dennis', 8, 'Archiv/P8.pdf');

		$this->migrate();

		self::assertSame([[1, 'dennis', 7], [2, 'dennis', 8]], $this->rows(self::EXPORTS));
	}

	/** A user who is gone keeps their states, and so does one whom a backend of users knows by another name. */
	public function testOnlyAnotherCaseOfTheSameIdChanges(): void {
		$this->export(1, 'Gone', 7, 'Archiv/P7.pdf');
		$this->export(2, 'alice@example.test', 7, 'Archiv/P7.pdf');
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $id): ?IUser {
			return $id === 'alice@example.test' ? $this->createConfiguredStub(IUser::class, ['getUID' => 'alice']) : null;
		});

		$this->migrate(null, $users);

		self::assertSame([[1, 'Gone', 7], [2, 'alice@example.test', 7]], $this->rows(self::EXPORTS));
		self::assertSame([], $this->statements);
	}

	public function testANewInstallationNeedsNothing(): void {
		$this->migrate(null);

		self::assertSame([[], []], [$this->settings, $this->statements]);
	}

	/** Runs the step, which says $info, nothing for null, or anything for ''. */
	private function migrate(?string $info = '', ?IUserManager $users = null): void {
		$output = $info === '' ? $this->createStub(IOutput::class) : $this->createMock(IOutput::class);
		if ($info === null) {
			$output->expects(self::never())->method('info');
		} elseif ($info !== '') {
			$output->expects(self::once())->method('info')->with($info);
		}
		$step = new Version000260Date20261222000000($this->configService(), $this->connection(), $users ?? $this->usersOfNextcloud());

		$step->postSchemaChange($output, fn (): ISchemaWrapper => $this->createStub(ISchemaWrapper::class), []);
	}

	private function export(int $id, string $owner, int $document, string $path): void {
		$this->tables[self::EXPORTS][] = ['id' => $id, 'owner_uid' => $owner, 'document_id' => $document, 'path' => $path];
	}

	private function import(int $id, string $owner, string $path): void {
		$this->tables[self::IMPORTS][] = ['id' => $id, 'owner_uid' => $owner, 'path_hash' => hash('sha256', $path), 'path' => $path];
	}

	/** @return list<array{int|string, int|string, int|string}> the ID, the user and the document or the path of each row */
	private function rows(string $table): array {
		return array_map(static fn (array $row): array => [$row['id'], $row['owner_uid'], $row['document_id'] ?? $row['path']], $this->tables[$table]);
	}

	/**
	 * A database of $tables that understands the queries of the step: a select, also of distinct
	 * values, a delete and an update, each with at most one condition, and that keeps the pairs of an
	 * owner and a document or a file unique.
	 */
	private function connection(): IDBConnection {
		$connection = $this->createStub(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$columns = [];
			$distinct = false;
			$kind = '';
			$table = '';
			$set = [];
			$values = [];
			/** @var \Closure(array<string, int|string>): bool $condition */
			$condition = static fn (array $row): bool => true;
			$query = $this->createStub(IQueryBuilder::class);
			$expression = $this->createStub(IExpressionBuilder::class);
			$expression->method('eq')->willReturnCallback(static fn (string $column, string $name): string => "{$column} = {$name}");
			$expression->method('in')->willReturnCallback(static fn (string $column, string $name): string => "{$column} = {$name}");
			$query->method('expr')->willReturn($expression);
			$query->method('createNamedParameter')->willReturnCallback(static function (mixed $value) use (&$values): string {
				$values[] = $value;

				return ':' . (count($values) - 1);
			});
			$query->method('select')->willReturnCallback(static function (string ...$names) use (&$columns, $query): IQueryBuilder {
				$columns = $names;

				return $query;
			});
			$query->method('selectDistinct')->willReturnCallback(static function (string $name) use (&$columns, &$distinct, $query): IQueryBuilder {
				[$columns, $distinct] = [[$name], true];

				return $query;
			});
			foreach (['from' => 'select', 'delete' => 'delete', 'update' => 'update'] as $method => $of) {
				$query->method($method)->willReturnCallback(static function (string $name) use (&$table, &$kind, $of, $query): IQueryBuilder {
					[$table, $kind] = [$name, $of];

					return $query;
				});
			}
			$query->method('set')->willReturnCallback(static function (string $column, string $name) use (&$set, &$values, $query): IQueryBuilder {
				$set[$column] = $values[(int)substr($name, 1)];

				return $query;
			});
			$query->method('where')->willReturnCallback(function (string $text) use (&$condition, &$values, $query): IQueryBuilder {
				[$column, $name] = explode(' = :', $text);
				$wanted = (array)$values[(int)$name];
				$condition = fn (array $row): bool => $this->ignoresCase
					? in_array(mb_strtolower((string)$row[$column]), array_map(static fn (mixed $value): string => mb_strtolower((string)$value), $wanted), true)
					: in_array($row[$column], $wanted, true);

				return $query;
			});
			$query->method('executeQuery')->willReturnCallback(function () use (&$columns, &$distinct, &$table, &$condition): IResult {
				$rows = array_map(static fn (array $row): array => array_intersect_key($row, array_flip($columns)), array_values(array_filter($this->tables[$table], $condition)));
				if ($distinct) {
					$rows = array_values(array_unique($rows, SORT_REGULAR));
				}
				$result = $this->createStub(IResult::class);
				$result->method('fetchAssociative')->willReturnCallback(static function () use (&$rows): array|false {
					return array_shift($rows) ?? false;
				});

				return $result;
			});
			$query->method('executeStatement')->willReturnCallback(function () use (&$kind, &$table, &$condition, &$set): int {
				$this->statements[] = $kind;
				if (count($this->statements) === $this->failsAt) {
					throw new RuntimeException('The database is gone.');
				}
				$matching = array_filter($this->tables[$table], $condition);
				$rows = $kind === 'delete'
					? array_diff_key($this->tables[$table], $matching)
					: array_replace($this->tables[$table], array_map(static fn (array $row): array => $set + $row, $matching));
				$pairs = array_map(static fn (array $row): string => $row['owner_uid'] . '/' . ($row['document_id'] ?? $row['path_hash']), $rows);
				self::assertSame(array_unique($pairs), $pairs, 'The unique index of the table.');
				$this->tables[$table] = array_values(array_map(static function (array $row): array {
					ksort($row);

					return $row;
				}, $rows));

				return count($matching);
			});

			return $query;
		});

		return $connection;
	}
}
