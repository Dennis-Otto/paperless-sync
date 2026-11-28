<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Migration;

use OCA\PaperlessSync\Migration\Version000210Date20261128000000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Version000210Date20261128000000Test extends TestCase {
	/**
	 * The unique index of a user and a content becomes one of a user, a content and a task, also
	 * when the index of a user and a content is missing.
	 *
	 * @return array<string, array{array<string, list<string>>}>
	 */
	public static function indexesBefore(): array {
		return [
			'the index of Version000200Date20261124000000' => [['psync_upload_user_sha' => ['user_id', 'sha256']]],
			'no index' => [[]],
		];
	}

	/** @param array<string, list<string>> $before */
	#[DataProvider('indexesBefore')]
	public function testARecordOfAnUploadIsUniqueForItsUserContentAndTask(array $before): void {
		$table = $this->table($before);
		$schema = $this->schema($table);

		self::assertSame($schema, $this->migrate($schema));

		self::assertSame(['psync_upload_user_sha_task' => ['user_id', 'sha256', 'task_id']], $table->uniqueIndexes);
	}

	public function testAMigratedTableIsKept(): void {
		$table = $this->table(['psync_upload_user_sha_task' => ['user_id', 'sha256', 'task_id']]);

		self::assertNull($this->migrate($this->schema($table)), 'Nothing changes, so the schema stays as it is.');
		self::assertSame(['psync_upload_user_sha_task' => ['user_id', 'sha256', 'task_id']], $table->uniqueIndexes);
	}

	public function testTheNameOfTheIndexFitsTheLimitsOfEveryDatabaseOfNextcloud(): void {
		$table = $this->table([]);
		$this->migrate($this->schema($table));

		foreach (array_keys($table->uniqueIndexes) as $name) {
			self::assertLessThanOrEqual(30, strlen($name), $name);
		}
	}

	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version000210Date20261128000000())->changeSchema($this->createStub(IOutput::class), static fn (): ISchemaWrapper => $schema, []);
	}

	private function schema(object $table): ISchemaWrapper {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('getTable')->willReturnCallback(static fn (string $name): object => $name === 'paperless_sync_upload' ? $table : throw new \LogicException("No table {$name}"));

		return $schema;
	}

	/** @param array<string, list<string>> $indexes */
	private function table(array $indexes): object {
		return new class($indexes) {
			/** @param array<string, list<string>> $uniqueIndexes */
			public function __construct(
				public array $uniqueIndexes,
			) {
			}

			public function hasIndex(string $name): bool {
				return isset($this->uniqueIndexes[$name]);
			}

			public function dropIndex(string $name): void {
				unset($this->uniqueIndexes[$name]);
			}

			/** @param list<string> $columns */
			public function addUniqueIndex(array $columns, string $name): void {
				$this->uniqueIndexes[$name] = $columns;
			}
		};
	}
}
