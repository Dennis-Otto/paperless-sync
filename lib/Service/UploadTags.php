<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The tags of Paperless that the uploads of one run, or of one round of Send to Paperless, find by
 * their names: those of "Tags for every import", of the folders of the inbox and of the rules of
 * Flow. A folder and a rule keep the name that people gave them, while someone may rename the tag in
 * Paperless. So the app keeps the ID of each tag that an upload found, with the names that it had,
 * and a name that Paperless lists no tag of any more still finds the tag that had it. The tags that
 * the other settings name count as well, as FollowedTags keeps them. A tag that has the name now
 * always goes before one that had it.
 *
 * It reads the tags of Paperless once, when the first upload needs them, for the inboxes of every
 * user of the run.
 */
final class UploadTags {
	/** @var array<array-key, array{id: int|null, name: string}>|null the tags of Paperless by their names in lower case, once read; a tag that a dry-run would create has no ID */
	private ?array $tags = null;
	/** The failure of the read of the tags, which every upload that needs them meets. */
	private ?\Throwable $failure = null;
	/** @var array<string, string>|null the names of the tags of Paperless by their IDs, once an upload read them */
	public ?array $listed = null;

	/**
	 * @param array<int, list<string>> $kept the names of each tag that an earlier upload found, by its ID, the last one first, as ConfigService::uploadTags() has them
	 * @param array<string, array<array-key, list<string>>> $known the tags that the settings name, as ConfigService::knownTags() has them
	 */
	public function __construct(
		private PaperlessClientInterface $paperless,
		private array $kept = [],
		private array $known = [],
	) {
	}

	/** Whether Paperless couldn't list its tags, so that no file that needs them can go. */
	public function unavailable(): bool {
		return $this->failure !== null;
	}

	/**
	 * The tag of a name: the one that Paperless lists under it, whatever its case, or else the one
	 * that had it when the app saw it last, or null without either. renamed is true for a tag of
	 * the second kind until the app has kept its new name.
	 *
	 * @return array{id: int|null, name: string, renamed: bool}|null
	 * @throws \Throwable when Paperless can't list its tags
	 */
	public function find(string $name): ?array {
		$key = self::key($name);
		$tag = $this->tags()[$key] ?? null;
		if ($tag !== null) {
			if ($tag['id'] !== null) {
				$this->keep($tag['id'], [$tag['name']], $key);
			}

			return $tag + ['renamed' => false];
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
		$this->tags[self::key($name)] = ['id' => $id, 'name' => $name];
		if ($id !== null) {
			$this->keep($id, [$name], self::key($name));
		}
	}

	/** @return array<int, string> the names of the tags of Paperless by their IDs, none until an upload read them */
	private function names(): array {
		$names = [];
		foreach ($this->listed ?? [] as $id => $name) {
			$names[(int)$id] = $name;
		}

		return $names;
	}

	/** @return array<int, list<string>> the names of each tag that an upload found, by its ID, for the next run */
	public function kept(): array {
		return $this->kept;
	}

	/** @return array<array-key, array{id: int|null, name: string}> */
	private function tags(): array {
		if ($this->failure !== null) {
			throw $this->failure;
		}
		if ($this->tags === null) {
			try {
				$this->listed = $this->paperless->tags()['names'];
			} catch (\Throwable $exception) {
				$this->failure = $exception;
				throw $exception;
			}
			$tags = [];
			foreach ($this->names() as $id => $name) {
				$key = self::key($name);
				// Of the tags whose names differ in their case alone, such as of two owners, the oldest.
				if (!isset($tags[$key]) || $id < $tags[$key]['id']) {
					$tags[$key] = ['id' => $id, 'name' => $name];
				}
			}
			$this->tags = $tags;
		}

		return $this->tags;
	}

	/** The ID of the tag that had a name and has another one now: one that an upload found before one of the settings, and of two the oldest. */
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
	 * Keeps the names of a tag, $names before the ones that it had, and takes the name $key from
	 * every other tag that had it.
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
