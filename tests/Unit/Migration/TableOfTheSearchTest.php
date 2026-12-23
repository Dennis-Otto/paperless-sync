<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use PHPUnit\Framework\TestCase;

/**
 * Paperless Unified Search reads three columns of the table of the copies, to show a user with a
 * saved view the documents that a run gave them. It has no other way to learn them, and shows such
 * a user nothing once a column is missing, so no migration may take one away or name it anew.
 */
final class TableOfTheSearchTest extends TestCase {
	/** @var array<string, array<string, array{string, array<string, mixed>}>> the columns of each table, by name */
	private array $tables = [];

	public function testEveryMigrationTogetherKeepsTheColumnsThatTheSearchReads(): void {
		foreach (glob(__DIR__ . '/../../../lib/Migration/Version*.php') ?: [] as $file) {
			$step = (new \ReflectionClass('OCA\\PaperlessSync\\Migration\\' . basename($file, '.php')))->newInstanceWithoutConstructor();
			self::assertInstanceOf(SimpleMigrationStep::class, $step);
			$step->changeSchema($this->createStub(IOutput::class), fn (): ISchemaWrapper => $this->schema(), []);
		}

		self::assertArrayHasKey('sha256', $this->tables['paperless_sync_import'], 'The later migrations ran as well.');
		$columns = $this->tables['paperless_sync_export'];
		self::assertSame(
			['owner_uid' => 'string', 'document_id' => 'bigint', 'path' => 'string'],
			array_map(static fn (array $column): string => $column[0], array_intersect_key($columns, ['owner_uid' => 0, 'document_id' => 0, 'path' => 0])),
		);
		self::assertSame('', $columns['path'][1]['default'], 'A document without a copy has an empty path.');
	}

	private function schema(): ISchemaWrapper {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(fn (string $name): bool => isset($this->tables[$name]));
		$table = function (string $name): object {
			$this->tables[$name] ??= [];

			return new class($this->tables[$name]) {
				/** @param array<string, array{string, array<string, mixed>}> $columns */
				public function __construct(
					private array &$columns,
				) {
				}

				public function hasColumn(string $name): bool {
					return isset($this->columns[$name]);
				}

				/** @param array<string, mixed> $options */
				public function addColumn(string $name, string $type, array $options = []): void {
					$this->columns[$name] = [$type, $options];
				}

				public function dropColumn(string $name): void {
					unset($this->columns[$name]);
				}

				public function renameColumn(string $name, string $to): void {
					$this->columns[$to] = $this->columns[$name];
					unset($this->columns[$name]);
				}

				public function hasIndex(string $name): bool {
					return false;
				}

				/** @param list<mixed> $arguments what a migration does with its indexes, which the search doesn't need */
				public function __call(string $name, array $arguments): void {
				}
			};
		};
		$schema->method('createTable')->willReturnCallback($table);
		$schema->method('getTable')->willReturnCallback($table);

		return $schema;
	}
}
