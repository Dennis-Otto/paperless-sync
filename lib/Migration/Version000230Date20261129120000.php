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
 * The time at which a run first couldn't tell the parts of a split upload apart from those of
 * another upload, on the record of that upload: no later run ties those parts, which stay held
 * until the record ends, as UploadSettlement explains. A record of an earlier version has none, 0,
 * so its next run decides as before, and keeps what it finds.
 *
 * Doctrine's schema classes are supplied by Nextcloud at runtime.
 *
 * @psalm-suppress UndefinedDocblockClass
 * @psalm-suppress UnnecessaryVarAnnotation
 */
final class Version000230Date20261129120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('paperless_sync_upload');
		if ($table->hasColumn('held_at')) {
			return null;
		}
		$table->addColumn('held_at', 'bigint', ['notnull' => true, 'default' => 0]);

		return $schema;
	}
}
