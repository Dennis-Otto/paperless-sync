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
 * A record of an upload of per-user ownership for each task: a further upload of a content, such
 * as a file moved back from the error folder or sent again, gets a record of its own, so that the
 * task of the earlier upload, which Paperless may still work on, keeps its record. The unique
 * index of a user and a content becomes one of a user, a content and a task, so a user has at most
 * one record of a content without a task. The records keep their rows.
 *
 * Doctrine's schema classes are supplied by Nextcloud at runtime.
 *
 * @psalm-suppress UndefinedDocblockClass
 * @psalm-suppress UnnecessaryVarAnnotation
 */
final class Version000210Date20261128000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('paperless_sync_upload');
		if ($table->hasIndex('psync_upload_user_sha_task')) {
			return null;
		}
		if ($table->hasIndex('psync_upload_user_sha')) {
			$table->dropIndex('psync_upload_user_sha');
		}
		$table->addUniqueIndex(['user_id', 'sha256', 'task_id'], 'psync_upload_user_sha_task');

		return $schema;
	}
}
