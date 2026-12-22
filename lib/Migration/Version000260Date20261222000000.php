<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Migration;

use Closure;
use OCA\PaperlessSync\Service\ConfigService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Gives the states of the copies and of the inbox to their user as Nextcloud spells the ID.
 *
 * A version before 1.10 kept them under the target user as it was typed, such as Dennis for the
 * user dennis. Version000180Date20261112120000 then stored dennis alone, so the next run found no
 * state of any copy: it wrote the whole archive again, and with the archive of each user it took
 * the copies of Dennis for those of another user and removed them. An installation that comes
 * from such a version gets its states back here, before its first run.
 *
 * An installation that ran since then has states under both spellings. For a document or a file
 * with both, the one under the ID as Nextcloud spells it is the newer one and stays, unless it
 * names no copy, as after a run that took each copy for a file of the user and left it alone.
 *
 * Every part of the step may run again after an update that stopped in the middle of it.
 */
final class Version000260Date20261222000000 extends SimpleMigrationStep {
	/** The tables of the states, each with the column that is unique for an owner. */
	private const TABLES = ['paperless_sync_export' => 'document_id', 'paperless_sync_import' => 'path_hash'];
	/** The rows that one statement deletes at most, as a database limits the values of a statement. */
	private const CHUNK = 500;

	/** @psalm-suppress PossiblyUnusedMethod Nextcloud creates the step through its container. */
	public function __construct(
		private ConfigService $configService,
		private IDBConnection $connection,
		private IUserManager $userManager,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// The setting first, for a target user that occ stored in another case since: a run looks for
		// the states under the ID that the setting names.
		$this->configService->spellTargetUser();
		$changed = 0;
		foreach (self::TABLES as $table => $key) {
			foreach ($this->owners($table) as $owner) {
				$spelled = $this->userManager->get($owner)?->getUID() ?? $owner;
				// Only another case of the same ID: a backend of users may know a user by another name.
				if ($spelled !== $owner && mb_strtolower($spelled) === mb_strtolower($owner)) {
					$changed += $this->respell($table, $key, $owner, $spelled);
				}
			}
		}
		if ($changed > 0) {
			$output->info("Gave {$changed} states of Paperless Sync to their user as Nextcloud spells the ID.");
		}
	}

	/** @return list<string> the users with rows in the table, each spelling once */
	private function owners(string $table): array {
		$query = $this->connection->getQueryBuilder();
		$query->selectDistinct('owner_uid')->from($table);
		$result = $query->executeQuery();
		$owners = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$owners[] = self::text($row, 'owner_uid');
		}
		$result->closeCursor();

		return $owners;
	}

	/**
	 * Gives the rows of $owner to $spelled, after the older row of each pair is gone, which the
	 * unique index of the table would refuse.
	 *
	 * @return int how many rows it gave to $spelled
	 */
	private function respell(string $table, string $key, string $owner, string $spelled): int {
		/** @var array<array-key, array{id: int, copy: bool}> $newer */
		$newer = [];
		foreach ($this->rows($table, $key, $spelled) as $row) {
			$newer[self::text($row, $key)] = ['id' => (int)self::text($row, 'id'), 'copy' => self::text($row, 'path') !== ''];
		}
		$older = [];
		if ($newer !== []) {
			foreach ($this->rows($table, $key, $owner) as $row) {
				$pair = $newer[self::text($row, $key)] ?? null;
				if ($pair !== null) {
					$older[] = $pair['copy'] ? (int)self::text($row, 'id') : $pair['id'];
				}
			}
		}
		foreach (array_chunk($older, self::CHUNK) as $ids) {
			$query = $this->connection->getQueryBuilder();
			$query->delete($table)
				->where($query->expr()->in('id', $query->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
			$query->executeStatement();
		}
		$query = $this->connection->getQueryBuilder();
		$query->update($table)
			->set('owner_uid', $query->createNamedParameter($spelled))
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($owner)));

		return $query->executeStatement();
	}

	/**
	 * The rows of the user with exactly this spelling, also in a database that compares texts
	 * whatever their case, where a row would otherwise make a pair with itself.
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	private function rows(string $table, string $key, string $owner): \Generator {
		$query = $this->connection->getQueryBuilder();
		$query->select('id', 'owner_uid', $key, 'path')
			->from($table)
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($owner)));
		$result = $query->executeQuery();
		while (($row = $result->fetchAssociative()) !== false) {
			if (self::text($row, 'owner_uid') === $owner) {
				yield $row;
			}
		}
		$result->closeCursor();
	}

	/** @param array<string, mixed> $row */
	private static function text(array $row, string $column): string {
		return is_scalar($row[$column] ?? null) ? (string)$row[$column] : '';
	}
}
