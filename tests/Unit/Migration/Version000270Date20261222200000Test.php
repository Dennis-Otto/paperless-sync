<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Migration;

use OCA\PaperlessSync\Migration\Version000270Date20261222200000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

final class Version000270Date20261222200000Test extends TestCase {
	/** @var array<string, array<string, array{string, array<string, mixed>}>> the new columns of each table */
	private array $added = [];

	public function testAddsTheChecksumsToTheUploads(): void {
		$schema = $this->schema();

		self::assertSame($schema, $this->migrate($schema));

		$column = static fn (int $length): array => ['string', ['notnull' => true, 'length' => $length, 'default' => '']];
		self::assertSame(['paperless_sync_import' => ['sha256' => $column(64)], 'paperless_sync_send' => ['sha256' => $column(64), 'md5' => $column(32)]], $this->added);
		self::assertNull($this->migrate($schema), 'Once the columns are there, nothing changes.');
	}

	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version000270Date20261222200000())->changeSchema($this->createStub(IOutput::class), static fn (): ISchemaWrapper => $schema, []);
	}

	private function schema(): ISchemaWrapper {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('getTable')->willReturnCallback(function (string $name): object {
			$this->added[$name] ??= [];

			return new class($this->added[$name]) {
				/** @param array<string, array{string, array<string, mixed>}> $added */
				public function __construct(
					private array &$added,
				) {
				}

				public function hasColumn(string $name): bool {
					return isset($this->added[$name]);
				}

				/** @param array<string, mixed> $options */
				public function addColumn(string $name, string $type, array $options = []): void {
					$this->added[$name] = [$type, $options];
				}
			};
		});

		return $schema;
	}
}
