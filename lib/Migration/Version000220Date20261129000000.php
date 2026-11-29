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
 * The notes of the uploads of per-user ownership, which tell the parts of an upload that Paperless
 * split by its barcodes apart from the other uploads of the app: whose upload it is, the name of
 * its file as Paperless cleans it, the task of the upload once Paperless names it, and the time
 * right before the upload, after which each note ends 30 days later. A note is kept for every
 * upload of per-user ownership, also of a user without a record, as UploadNotes explains.
 *
 * Doctrine's schema classes are supplied by Nextcloud at runtime.
 *
 * @psalm-suppress UndefinedDocblockClass
 * @psalm-suppress UnnecessaryVarAnnotation
 */
final class Version000220Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('paperless_sync_upload_note')) {
			return null;
		}
		$table = $schema->createTable('paperless_sync_upload_note');
		$table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('user_id', 'string', ['notnull' => true, 'length' => 64]);
		$table->addColumn('name', 'string', ['notnull' => true, 'length' => 255, 'default' => '']);
		$table->addColumn('task_id', 'string', ['notnull' => true, 'length' => 255, 'default' => '']);
		$table->addColumn('created_at', 'bigint', ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		// Every upload looks up its user's note by the name, and every scheduled run ends the old notes by their time.
		$table->addIndex(['user_id', 'name'], 'psync_note_user_name');
		$table->addIndex(['created_at'], 'psync_note_created');

		return $schema;
	}
}
