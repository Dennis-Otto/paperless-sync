<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\SyncConfig;

/**
 * The tags of Paperless that the settings name: those that decide which documents an archive gets,
 * the excluded tags, the tags to mirror and the tags that a user may see, and the tags for every
 * import. The settings name them, as an administrator reads and types names, while Paperless knows
 * a tag by its ID, which a rename leaves as it is. So the app keeps the ID of each such tag beside
 * its name, and a renamed tag goes on doing what it did, while the settings take its new name.
 * UploadNames does the same for the names that the app can't change, of folders and rules of Flow.
 *
 * - A name that Paperless lists counts, whatever its case. The tags that had the name when a run or
 *   a save saw them last count as well, under the name that they have now.
 * - A tag that Paperless no longer lists, as someone deleted it or hid it from the account of the
 *   app, is gone. Paperless then no longer says which documents had it, so the run holds back what
 *   depended on it (SyncService), and says so, until an administrator takes the name out of the
 *   setting. A new tag of that name doesn't take its place, as no document has it yet; only a tag
 *   for every import, which says nothing about the documents of Paperless, gets that successor.
 * - A name that Paperless never had, such as a typo, is missing, which the run says as well.
 *
 * @psalm-type Known = array<string, array<array-key, list<string>>>
 * @psalm-type Rename = array{setting: string, from: string, to: string, named: bool, stays: bool}
 */
final class FollowedTags {
	public const EXCLUDED = 'excluded_tags';
	public const INCLUDED = 'included_tags';
	public const USERS = 'user_tags';
	public const INBOX = 'inbox_tags';
	/** The settings that name such tags, by their keys. */
	public const SETTINGS = [self::EXCLUDED, self::INCLUDED, self::USERS, self::INBOX];
	/**
	 * What stands before the ID of a tag that the app knew through another connection, whose
	 * Paperless may be another one that gives the ID to another tag: only its name counts then.
	 */
	private const OTHER_CONNECTION = '-';
	/** The most names that the app keeps of a tag: the last one, and earlier ones that a page that was open during the rename may still save. */
	private const MOST_NAMES = 10;

	/**
	 * @param SyncConfig $config the settings with the names that their tags have now
	 * @param array<string, string> $names the names of the tags of Paperless by their IDs, for the comparison with those of $config: a tag that $config can't name as Paperless does has the name that $config gives it
	 * @param Known $known the tags to keep for the next run: for each setting, the names of each tag by its ID, the last one first
	 * @param list<Rename> $renamed the renamed tags, each with whether the setting can hold its new name, and whether Paperless has another tag of the former one
	 * @param array<string, list<string>> $gone for each setting, the names of the tags that are gone
	 * @param array<string, string> $hidden the names of the excluded tags that are gone, by their IDs, as a document still names a tag by its ID that only the account can't see
	 * @param list<string> $missing the excluded tags that Paperless never had
	 */
	private function __construct(
		public readonly SyncConfig $config,
		public readonly array $names,
		public readonly array $known,
		public readonly array $renamed,
		public readonly array $gone,
		public readonly array $hidden,
		public readonly array $missing,
	) {
	}

	/**
	 * @param Known $known the tags that the last run or save kept
	 * @param array<string, string> $listed the names of the tags of Paperless by their IDs, every one of them
	 */
	public static function of(SyncConfig $config, array $known, array $listed): self {
		/** @var array<array-key, list<string>> $byName the IDs of the tags of each name in lower case */
		$byName = [];
		foreach ($listed as $id => $name) {
			$byName[self::key($name)][] = (string)$id;
		}
		$names = $listed;
		$kept = [];
		$renamed = [];
		$gone = [];
		$hidden = [];
		$missing = [];
		foreach (self::namesOf($config) as $setting => $named) {
			$tags = $known[$setting] ?? [];
			$kept[$setting] = [];
			$gone[$setting] = [];
			foreach ($named as $name) {
				$present = $byName[self::key($name)] ?? [];
				$ids = self::idsOf($tags, self::key($name), $present !== []);
				$there = array_filter($ids, static fn (string $id): bool => isset($listed[$id]));
				if ($ids !== [] && $there === [] && ($setting !== self::INBOX || $present === [])) {
					$gone[$setting][] = $name;
					foreach ($ids as $id) {
						$kept[$setting][$id] = $tags[$id];
						if ($setting === self::EXCLUDED) {
							$hidden[$id] = $name;
						}
					}
					continue;
				}
				if ($there === [] && $present === [] && $setting === self::EXCLUDED) {
					$missing[] = $name;
				}
				foreach ($present as $id) {
					$kept[$setting][$id] = self::newestNames([$listed[$id], ...($tags[$id] ?? [])]);
				}
				foreach (array_diff($there, $present) as $id) {
					$new = trim($listed[$id]);
					// Commas and line breaks separate the names of a setting, so it can't hold such a name,
					// nor, in the line of a user, one that stands for a saved view there.
					$holds = InboxTags::names($new) === [$new] && ($setting !== self::USERS || UserTags::viewOf($new) === null);
					$kept[$setting][$id] = $holds ? self::newestNames([$new, ...$tags[$id]]) : $tags[$id];
					if (!$holds) {
						$names[$id] = $name;
					}
					$renamed[] = ['setting' => $setting, 'from' => $name, 'to' => $new, 'named' => $holds, 'stays' => $present !== []];
				}
			}
		}
		$followed = $renamed === [] ? $config : $config->withTags(
			self::rename(self::EXCLUDED, $config->excludedTags, $renamed),
			self::rename(self::INCLUDED, $config->includedTags, $renamed),
			self::rename(self::USERS, $config->userTags, $renamed),
			self::rename(self::INBOX, $config->inboxTags, $renamed),
		);

		return new self($followed, $names, $kept, $renamed, $gone, $hidden, $missing);
	}

	/**
	 * The same tags once the run showed that every document has a copy, so that an excluded tag that
	 * is gone kept none out: it counts as one that Paperless never had.
	 */
	public function withoutGoneExcludedTags(): self {
		$known = $this->known;
		$names = $this->gone[self::EXCLUDED] ?? [];
		$known[self::EXCLUDED] = array_filter(
			$known[self::EXCLUDED] ?? [],
			static fn (array $of): bool => array_intersect(array_map(self::key(...), $of), array_map(self::key(...), $names)) === [],
		);

		return new self($this->config, $this->names, $known, $this->renamed, [self::EXCLUDED => []] + $this->gone, [], [...$this->missing, ...$names]);
	}

	/**
	 * The value of a setting with the new names of its renamed tags: the names of a list, or of each
	 * line of the tags that a user may see. A name without a rename stays as it is written.
	 *
	 * @param list<Rename> $renamed
	 */
	public static function rename(string $setting, string $value, array $renamed): string {
		$renamed = array_values(array_filter($renamed, static fn (array $rename): bool => $rename['setting'] === $setting));
		if (!in_array(true, array_column($renamed, 'named'), true)) {
			return $value;
		}
		if ($setting !== self::USERS) {
			return self::renamedList($value, $renamed);
		}

		return implode("\n", array_map(static function (string $line) use ($renamed): string {
			$parts = explode('=', $line, 2);

			return isset($parts[1]) ? trim($parts[0]) . ' = ' . self::renamedList($parts[1], $renamed) : $line;
		}, explode("\n", $value)));
	}

	/**
	 * The known tags of the names that the settings still have: a tag whose name an administrator
	 * took out of a setting is forgotten there, so that the same name counts anew once it is added
	 * again.
	 *
	 * @param Known $known
	 * @return Known
	 */
	public static function stillNamed(SyncConfig $config, array $known): array {
		$kept = [];
		foreach (self::namesOf($config) as $setting => $named) {
			$keys = array_map(self::key(...), $named);
			$kept[$setting] = array_filter($known[$setting] ?? [], static fn (array $names): bool => array_intersect(array_map(self::key(...), $names), $keys) !== []);
		}

		return $kept;
	}

	/**
	 * The known tags for another connection to Paperless, such as one with another token: Paperless
	 * may have been installed anew there, so only their names count until a run or a save finds them.
	 *
	 * @param Known $known
	 * @return Known
	 */
	public static function ofAnotherConnection(array $known): array {
		return array_map(static function (array $tags): array {
			$unbound = [];
			foreach ($tags as $id => $names) {
				$unbound[self::OTHER_CONNECTION . ltrim((string)$id, self::OTHER_CONNECTION)] = $names;
			}

			return $unbound;
		}, $known);
	}

	/**
	 * The names of the tags of each setting, each once, whatever its case.
	 *
	 * @return array<string, list<string>>
	 */
	private static function namesOf(SyncConfig $config): array {
		$ofUsers = [];
		foreach (UserTags::parse($config->userTags, false) as $line) {
			array_push($ofUsers, ...$line['tags']);
		}

		return [
			self::EXCLUDED => InboxTags::names($config->excludedTags),
			self::INCLUDED => InboxTags::names($config->includedTags),
			self::USERS => InboxTags::names(implode(',', $ofUsers)),
			self::INBOX => InboxTags::names($config->inboxTags),
		];
	}

	/**
	 * The IDs of the known tags that a name of a setting stands for: those whose last name it is, or
	 * else, when Paperless lists no tag of the name ($present), those that had it earlier. A tag of
	 * another connection counts only then, too.
	 *
	 * @param array<array-key, list<string>> $tags
	 * @return list<string>
	 */
	private static function idsOf(array $tags, string $key, bool $present): array {
		$last = [];
		$earlier = [];
		foreach ($tags as $id => $names) {
			$id = (string)$id;
			$keys = array_map(self::key(...), $names);
			if ($present && str_starts_with($id, self::OTHER_CONNECTION)) {
				continue;
			}
			if (($keys[0] ?? null) === $key) {
				$last[] = $id;
			} elseif (in_array($key, $keys, true)) {
				$earlier[] = $id;
			}
		}

		return $last !== [] || $present ? $last : $earlier;
	}

	/**
	 * The names of a tag to keep, the one that it has now first: each once, whatever its case.
	 *
	 * @param non-empty-list<string> $names
	 * @return non-empty-list<string>
	 */
	public static function newestNames(array $names): array {
		$newest = [];
		foreach ($names as $name) {
			$newest[self::key($name)] ??= trim($name);
		}

		return array_slice(array_values($newest), 0, self::MOST_NAMES);
	}

	/**
	 * A list of names with the new names of the renamed tags. A name stays beside them for another
	 * tag that Paperless has of it, and for a renamed one that the setting can't name.
	 *
	 * @param list<Rename> $renamed
	 */
	private static function renamedList(string $list, array $renamed): string {
		$names = [];
		foreach (InboxTags::names($list) as $name) {
			$of = array_filter($renamed, static fn (array $rename): bool => self::key($rename['from']) === self::key($name));
			if ($of === [] || array_filter($of, static fn (array $rename): bool => $rename['stays'] || !$rename['named']) !== []) {
				$names[] = $name;
			}
			array_push($names, ...array_column(array_filter($of, static fn (array $rename): bool => $rename['named']), 'to'));
		}

		return implode(', ', InboxTags::names(implode(',', $names)));
	}

	private static function key(string $name): string {
		return mb_strtolower(trim($name));
	}
}
