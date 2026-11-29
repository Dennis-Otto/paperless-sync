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
 * The names that make a record the record of a part of a split upload: split_name, the name of
 * the file of the task of the split upload as Paperless lists it, which the original name of the
 * document of each part gives once Paperless cleans it, and part_name, the name of the file of the
 * part's own task, which the report names when its document has another original name, as
 * UploadSettlement explains. A record of an earlier version has neither, '', and settles as
 * before.
 *
 * Doctrine's schema classes are supplied by Nextcloud at runtime.
 *
 * @psalm-suppress UndefinedDocblockClass
 * @psalm-suppress UnnecessaryVarAnnotation
 */
final class Version000240Date20261130000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('paperless_sync_upload');
		if ($table->hasColumn('split_name')) {
			return null;
		}
		$table->addColumn('split_name', 'string', ['notnull' => true, 'length' => 255, 'default' => '']);
		$table->addColumn('part_name', 'string', ['notnull' => true, 'length' => 255, 'default' => '']);

		return $schema;
	}
}
