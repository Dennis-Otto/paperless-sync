<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * What the uploads of one run, or of one round of Send to Paperless, find in a list of Paperless by
 * its name: the tags of "Tags for every import", of the folders of the inbox and of the rules of
 * Flow, and the correspondents, the document types and the custom fields that a folder of the inbox
 * names (UploadLists).
 * A folder and a rule keep the name that people gave them, while someone may rename the tag in
 * Paperless. So the app keeps the ID of each entry that an upload found, with the names that it had,
 * and a name that Paperless lists no entry of any more still finds the one that had it. The tags that
 * the other settings name count as well, as FollowedTags keeps them. An entry that has the name now
 * always goes before one that had it.
 *
 * It reads the list of Paperless once, when the first upload needs it, for the inboxes of every
 * user of the run.
 */
final class UploadNames {
	/** @var array<array-key, array{id: int|null, name: string}>|null the entries of the list by their names in lower case, once read; a tag that a dry-run would create has no ID */
	private ?array $entries = null;
	/** The failure of the read of the list, which every upload that needs it meets. */
	private ?\Throwable $failure = null;
	/** @var array<string, string>|null the names of the list by their IDs, once an upload read it */
	public ?array $listed = null;

	/**
	 * @param \Closure(): array<string, string> $read reads the list of Paperless, its names by their IDs
	 * @param array<int, list<string>> $kept the names of each entry that an earlier upload found, by its ID, the last one first, as ConfigService::uploadNames() has them
	 * @param array<string, array<array-key, list<string>>> $known the tags that the settings name, as ConfigService::knownTags() has them
	 */
	public function __construct(
		private \Closure $read,
		private array $kept = [],
		private array $known = [],
	) {
	}

	/** Whether Paperless couldn't give the list, so that no file that needs it can go. */
	public function unavailable(): bool {
		return $this->failure !== null;
	}

	/**
	 * The entry of a name: the one that Paperless lists under it, whatever its case, or else the one
	 * that had it when the app saw it last, or null without either. renamed is true for one of the
	 * second kind until the app has kept its new name.
	 *
	 * @return array{id: int|null, name: string, renamed: bool}|null
	 * @throws \Throwable when Paperless can't give the list
	 */
	public function find(string $name): ?array {
		$key = self::key($name);
		$entry = $this->entries()[$key] ?? null;
		if ($entry !== null) {
			if ($entry['id'] !== null) {
				$this->keep($entry['id'], [$entry['name']], $key);
			}

			return $entry + ['renamed' => false];
		}
		$id = $this->former($key);
		if ($id === null) {
			return null;
		}
		$now = $this->names()[$id];
		$renamed = self::key($this->kept[$id][0] ?? '') !== self::key($now);
		$this->keep($id, [$now, $name], $key);

		return ['id' => $id, 'name' => $now, 'renamed' => $renamed];
	}

	/** A tag that a run created for a name, or, without an ID, that a dry-run would create. */
	public function add(string $name, ?int $id): void {
		$this->entries[self::key($name)] = ['id' => $id, 'name' => $name];
		if ($id !== null) {
			$this->keep($id, [$name], self::key($name));
		}
	}

	/** @return array<int, string> the names of the list by their IDs, none until an upload read it */
	private function names(): array {
		$names = [];
		foreach ($this->listed ?? [] as $id => $name) {
			$names[(int)$id] = $name;
		}

		return $names;
	}

	/** @return array<int, list<string>> the names of each entry that an upload found, by its ID, for the next run */
	public function kept(): array {
		return $this->kept;
	}

	/** @return array<array-key, array{id: int|null, name: string}> */
	private function entries(): array {
		if ($this->failure !== null) {
			throw $this->failure;
		}
		if ($this->entries === null) {
			try {
				$this->listed = ($this->read)();
			} catch (\Throwable $exception) {
				$this->failure = $exception;
				throw $exception;
			}
			$entries = [];
			foreach ($this->names() as $id => $name) {
				$key = self::key($name);
				// Of those whose names differ in their case alone, such as of two owners, the oldest.
				if (!isset($entries[$key]) || $id < $entries[$key]['id']) {
					$entries[$key] = ['id' => $id, 'name' => $name];
				}
			}
			$this->entries = $entries;
		}

		return $this->entries;
	}

	/** The ID of the entry that had a name and has another one now: one that an upload found before one of the settings, and of two the oldest. */
	private function former(string $key): ?int {
		$listed = $this->names();
		foreach ([$this->kept, ...array_values($this->known)] as $tags) {
			$ids = [];
			foreach ($tags as $id => $names) {
				if (isset($listed[(int)$id]) && in_array($key, array_map(self::key(...), $names), true)) {
					$ids[] = (int)$id;
				}
			}
			if ($ids !== []) {
				return min($ids);
			}
		}

		return null;
	}

	/**
	 * Keeps the names of an entry, $names before the ones that it had, and takes the name $key from
	 * every other one that had it.
	 *
	 * @param non-empty-list<string> $names
	 */
	private function keep(int $id, array $names, string $key): void {
		foreach ($this->kept as $other => $had) {
			if ($other !== $id && in_array($key, array_map(self::key(...), $had), true)) {
				$this->kept[$other] = array_values(array_filter($had, static fn (string $name): bool => self::key($name) !== $key));
				if ($this->kept[$other] === []) {
					unset($this->kept[$other]);
				}
			}
		}
		$this->kept[$id] = FollowedTags::newestNames([...$names, ...($this->kept[$id] ?? [])]);
	}

	private static function key(string $name): string {
		return mb_strtolower(trim($name));
	}
}
