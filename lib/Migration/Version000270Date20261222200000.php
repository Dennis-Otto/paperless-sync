<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The checksums of the content of each upload of the inbox and of Send to Paperless, so that a
 * second file with the content waits while Paperless still imports the first, and a sent file
 * whose task never ends is found by its content. An upload that an earlier version started has
 * none, '', and ends as before.
 *
 * Doctrine's schema classes are supplied by Nextcloud at runtime.
 *
 * @psalm-suppress UndefinedDocblockClass
 * @psalm-suppress UnnecessaryVarAnnotation
 */
final class Version000270Date20261222200000 extends SimpleMigrationStep {
	/** The tables of the uploads, each with its new columns and their lengths. */
	private const COLUMNS = [
		'paperless_sync_import' => ['sha256' => 64],
		'paperless_sync_send' => ['sha256' => 64, 'md5' => 32],
	];

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		foreach (self::COLUMNS as $name => $columns) {
			$table = $schema->getTable($name);
			foreach ($columns as $column => $length) {
				if (!$table->hasColumn($column)) {
					$table->addColumn($column, 'string', ['notnull' => true, 'length' => $length, 'default' => '']);
					$changed = true;
				}
			}
		}

		return $changed ? $schema : null;
	}
}
