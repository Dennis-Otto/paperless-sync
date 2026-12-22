<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Migration;

use Closure;
use OCA\PaperlessSync\Service\SyncStateRepository;
use OCA\PaperlessSync\Service\SyncStateRepositoryInterface;
use OCA\PaperlessSync\Service\UploadNotes;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The documents of the account of the app that wait for their owner in per-user ownership, a row
 * for each document and each user whose upload it may come from, with the time of the run that
 * first held it, as WaitingDocuments explains; and the end of the records of the parts of split
 * uploads, as the app gives no part an owner any more.
 *
 * Versions 1.10.6 to 1.10.11 followed the parts of an upload that Paperless split by its barcodes
 * with a record for each part. After the update, nothing gives a part an owner: every open record
 * with a task that no note names by its task goes. That is every record of a part, of any of
 * those versions, as no note names the task of a part, also those that 1.10.6 to 1.10.9 wrote
 * without the names of the split and the part, with the times of the upload; and the record of an
 * upload of 1.10.5, which has no note, as the notes came with 1.10.6. Each record that goes, and
 * each open record without a task, leaves a note of its user with the name of its file and its
 * start, unless the user has a note of that name, so that the next run holds their documents by
 * the name. A record whose task a note names, such as a split upload that a run held, stays, and
 * its next run ends it with the line of the split. An unsplit upload of 1.10.5 whose task
 * Paperless still queued at the update gets its owner from the pending import of the inbox or the
 * pending send, as before.
 *
 * Doctrine's schema classes are supplied by Nextcloud at runtime.
 *
 * @psalm-suppress UndefinedDocblockClass
 * @psalm-suppress UnnecessaryVarAnnotation
 */
final class Version000250Date20261130120000 extends SimpleMigrationStep {
	/**
	 * The repository itself rather than its interface: Nextcloud creates the step before it
	 * registers the services of a new app, which name the repository for its interface.
	 *
	 * @psalm-suppress PossiblyUnusedMethod Nextcloud creates the step through its container.
	 */
	public function __construct(
		private SyncStateRepository $state,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('paperless_sync_held')) {
			return null;
		}
		$table = $schema->createTable('paperless_sync_held');
		$table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('document_id', 'bigint', ['notnull' => true]);
		$table->addColumn('user_id', 'string', ['notnull' => true, 'length' => 64]);
		$table->addColumn('created_at', 'bigint', ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		// A document waits once for each user, and a run ends the holds of a document by its ID.
		$table->addUniqueIndex(['document_id', 'user_id'], 'psync_held_doc_user');

		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		[$ended, $noted] = self::endTheRecordsOfParts($this->state);
		if ($ended > 0 || $noted > 0) {
			$output->info("Paperless Sync gives the parts of a split upload no owner any more: it ended {$ended} records of uploads and left {$noted} notes, by whose names the documents of the account wait for their owner.");
		}
	}

	/**
	 * Ends every open record with a task that no note names by its task, and gives each record that
	 * it ends, and each open record without a task, a note of its user with the name of its file
	 * and its start, unless the user has a note of that name.
	 *
	 * @return array{int, int} how many records it ended and how many notes it left
	 */
	public static function endTheRecordsOfParts(SyncStateRepositoryInterface $state): array {
		/** @var array<string, true> $notedTasks */
		$notedTasks = [];
		/** @var array<string, true> $names the notes, by their user and name */
		$names = [];
		foreach ($state->allUploadNotes() as $note) {
			$taskId = (string)($note['task_id'] ?? '');
			if ($taskId !== '') {
				$notedTasks[$taskId] = true;
			}
			$names[(string)($note['user_id'] ?? '') . '/' . (string)($note['name'] ?? '')] = true;
		}
		$ended = 0;
		$noted = 0;
		foreach ($state->allUploads() as $record) {
			$user = (string)($record['user_id'] ?? '');
			$taskId = (string)($record['task_id'] ?? '');
			if (isset($notedTasks[$taskId])) {
				continue;
			}
			// The note first: an update that stops between the two finds the record again, and the note.
			$name = UploadNotes::cleaned(basename((string)($record['path'] ?? '')));
			if (!isset($names[$user . '/' . $name])) {
				$names[$user . '/' . $name] = true;
				$state->addUploadNote($user, $name, (int)($record['created_at'] ?? 0));
				++$noted;
			}
			if ($taskId !== '') {
				$state->deleteUpload($user, (string)($record['sha256'] ?? ''), $taskId);
				++$ended;
			}
		}

		return [$ended, $noted];
	}
}
