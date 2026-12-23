<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\SyncConfig;

/**
 * The tags of Paperless that some users of Nextcloud may see, from the setting "Tags that a user
 * may see": one line for each such user, with their user ID of Nextcloud, an equals sign and the
 * names of the tags, separated by commas, such as robin = Robin, Household. Such a user gets, in
 * an archive of their own, every document with at least one of their tags, whatever the case of
 * the names, and no other document; a user without a line, or with a line without tags, gets what
 * they got before.
 *
 * Between the tags, view:3 stands for the saved view of Paperless with the ID 3, whose documents the
 * user gets as well, such as an accountant who gets those of one year.
 *
 * Paperless Unified Search reads the same lines, the value user_tags of the app paperless_sync,
 * to show such a user only the documents with one of their tags: they are the contract between
 * both apps, which a save writes as user = Tag, Tag, with the ID of the user as Nextcloud spells
 * it, each user once, never the target user, and only lines with tags. A user with a view meets in
 * the search the documents that the table paperless_sync_export notes as copies of theirs, by its
 * columns owner_uid, document_id and path; a version of the search from before takes view:3
 * for a tag that no document has and shows less, never more than they may see.
 */
final class UserTags {
	/** The name of the setting, which its messages name. */
	private const SETTING = 'user_tags';
	/** What stands before the ID of a saved view between the tags of a line. */
	public const VIEW = 'view:';

	/**
	 * @param array<array-key, list<string>> $tags the names of the tags that each user with a line may see, by the IDs of the users, as the line writes them, which PHP turns into numbers when they are digits
	 * @param array<array-key, list<int>> $views the IDs of the saved views of the same users
	 */
	private function __construct(
		private array $tags,
		private array $views,
	) {
	}

	/** The ID of the saved view that a name between the tags of a line stands for, such as view:3, or null for a tag. */
	public static function viewOf(string $name): ?int {
		return preg_match('/^' . self::VIEW . '([1-9]\d{0,17})$/i', trim($name), $match) === 1 ? (int)$match[1] : null;
	}

	/** The tags of the saved lines; a line that is no such line counts for nobody. */
	public static function of(SyncConfig $config): self {
		$tags = [];
		$views = [];
		foreach (self::parse($config->userTags, false) as $line) {
			if ($line['tags'] !== [] || $line['views'] !== []) {
				$tags[$line['user']] = $line['tags'];
				$views[$line['user']] = $line['views'];
			}
		}

		return new self($tags, $views);
	}

	/**
	 * The lines of the setting: the user of each, as written, and their tags, each once, whatever
	 * its case, and the IDs of their saved views. An empty line counts for nothing, and a line without an equals sign or without a
	 * user is refused when $strict, as a save checks the setting, and left out otherwise.
	 *
	 * @return list<array{line: int, user: string, tags: list<string>, views: list<int>}>
	 * @throws InvalidSettingException for a line that is no such line, when $strict
	 */
	public static function parse(string $value, bool $strict = true): array {
		$lines = [];
		// Bytes that are not UTF-8 would leave no line at all, and so lift the limit of every user.
		foreach (preg_split('/\R/u', mb_scrub($value, 'UTF-8')) ?: [] as $index => $text) {
			$text = trim($text);
			if ($text === '') {
				continue;
			}
			$parts = explode('=', $text, 2);
			$user = trim($parts[0]);
			if (count($parts) !== 2 || $user === '') {
				if ($strict) {
					throw new InvalidSettingException('"Tags that a user may see", line %s: write the user ID of Nextcloud, an equals sign and the tags of Paperless, separated by commas, such as robin = Robin, Household.', [(string)($index + 1)], self::SETTING);
				}
				continue;
			}
			$tags = [];
			$views = [];
			foreach (InboxTags::names($parts[1]) as $name) {
				$view = self::viewOf($name);
				if ($view === null) {
					$tags[] = $name;
				} else {
					$views[] = $view;
				}
			}
			$lines[] = ['line' => $index + 1, 'user' => $user, 'tags' => $tags, 'views' => $views];
		}

		return $lines;
	}

	/**
	 * The users with tags, in the order of their IDs.
	 *
	 * @return list<string>
	 */
	public function users(): array {
		$users = array_keys($this->tags);
		sort($users, SORT_STRING);

		return array_map('strval', $users);
	}

	/**
	 * The names of a line as a save writes them: the tags, then the views.
	 *
	 * @param array{tags: list<string>, views: list<int>, ...} $line
	 */
	public static function list(array $line): string {
		return implode(', ', [...$line['tags'], ...array_map(static fn (int $view): string => self::VIEW . $view, $line['views'])]);
	}

	/** Whether any line names a tag. */
	public function named(): bool {
		return array_filter($this->tags) !== [];
	}

	/**
	 * The IDs of the saved views of a user.
	 *
	 * @return list<int>
	 */
	public function viewsOf(string $user): array {
		return $this->views[$user] ?? [];
	}

	/**
	 * The IDs of the saved views of all lines, each once.
	 *
	 * @return list<int>
	 */
	public function views(): array {
		return array_values(array_unique(array_merge(...array_values($this->views))));
	}

	/** Whether the user may see only the documents with some tags or of some saved views. */
	public function restricts(string $user): bool {
		return isset($this->tags[$user]);
	}

	/**
	 * Whether the user may see the document: a user without a line every document, and a user with
	 * tags or views one with at least one of the tags, whatever the case of the names, or one that a
	 * view shows.
	 *
	 * @param array<string, mixed> $document
	 * @param array<string, string> $tagNames the names of the tags of Paperless, by their IDs
	 * @param UserViews|null $views the saved views as the run read them
	 */
	public function allows(string $user, array $document, array $tagNames, ?UserViews $views = null): bool {
		if (!isset($this->tags[$user])) {
			return true;
		}
		if (is_numeric($document['id'] ?? null) && $views?->show($this->viewsOf($user), (int)$document['id']) === true) {
			return true;
		}
		$names = [];
		foreach (ExportFilter::tagIds($document) as $tagId) {
			if (isset($tagNames[$tagId])) {
				$names[] = mb_strtolower($tagNames[$tagId]);
			}
		}

		return array_intersect($names, array_map('mb_strtolower', $this->tags[$user])) !== [];
	}

	/**
	 * The tags of each user that Paperless doesn't have, after a typo, or that are gone from it, as
	 * FollowedTags tells: a renamed one counts by its new name. A run leaves the archive of such a user as it is, as one that Nextcloud can't reach, as it would
	 * otherwise take from them the copies of the documents that they may see; the target user and
	 * every other user still get theirs. The lists of Paperless are complete, or PaperlessApiService
	 * fails the run, so a name that isn't there is missing indeed.
	 *
	 * @param array<string, string> $tagNames the names of the tags of Paperless, by their IDs
	 * @param list<string> $gone the names of the tags that are gone, also when Paperless has a new tag of the name
	 * @return array<array-key, list<string>> the names that Paperless doesn't have, by the IDs of their users, which PHP turns into numbers when they are digits
	 */
	public function unknown(array $tagNames, array $gone = []): array {
		$known = array_diff(array_map('mb_strtolower', array_values($tagNames)), array_map('mb_strtolower', $gone));
		$missing = [];
		foreach ($this->tags as $user => $tags) {
			$names = array_values(array_filter($tags, static fn (string $name): bool => !in_array(mb_strtolower($name), $known, true)));
			if ($names !== []) {
				$missing[$user] = $names;
			}
		}

		return $missing;
	}
}
