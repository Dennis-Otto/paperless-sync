<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Migration;

use OCA\PaperlessSync\Migration\Version000240Date20261130000000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

final class Version000240Date20261130000000Test extends TestCase {
	/** The records of the parts of a split upload keep the name of the split upload and of the part; a record of an earlier version has neither, ''. */
	public function testAddsTheNamesOfASplitUploadAndOfItsPartToTheRecordsOfTheUploads(): void {
		$table = $this->table([]);

		$schema = $this->schema($table);
		self::assertSame($schema, $this->migrate($schema));

		self::assertSame([
			'split_name' => ['string', ['notnull' => true, 'length' => 255, 'default' => '']],
			'part_name' => ['string', ['notnull' => true, 'length' => 255, 'default' => '']],
		], $table->added);
	}

	public function testAnExistingColumnIsKept(): void {
		$table = $this->table(['split_name', 'part_name']);

		self::assertNull($this->migrate($this->schema($table)), 'Nothing changes, so the schema stays as it is.');
		self::assertSame([], $table->added);
	}

	public function testTheNameFitsTheLimitsOfEveryDatabaseOfNextcloud(): void {
		$table = $this->table([]);

		$this->migrate($this->schema($table));

		foreach (array_keys($table->added) as $column) {
			self::assertLessThanOrEqual(30, strlen($column), $column);
		}
	}

	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version000240Date20261130000000())->changeSchema($this->createStub(IOutput::class), static fn (): ISchemaWrapper => $schema, []);
	}

	private function schema(object $table): ISchemaWrapper {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('getTable')->willReturnCallback(static function (string $name) use ($table): object {
			self::assertSame('paperless_sync_upload', $name);

			return $table;
		});

		return $schema;
	}

	/**
	 * The table of the records, with the columns it has already.
	 *
	 * @param list<string> $existing
	 */
	private function table(array $existing): object {
		return new class($existing) {
			/** @var array<string, array{string, array<string, mixed>}> */
			public array $added = [];

			/** @param list<string> $existing */
			public function __construct(
				private array $existing,
			) {
			}

			public function hasColumn(string $name): bool {
				return in_array($name, $this->existing, true) || isset($this->added[$name]);
			}

			/** @param array<string, mixed> $options */
			public function addColumn(string $name, string $type, array $options = []): void {
				$this->added[$name] = [$type, $options];
			}
		};
	}
}
