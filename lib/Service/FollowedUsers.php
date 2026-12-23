<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The users of Paperless in per-user ownership through a change of their name in Paperless. The
 * table "Paperless users with another Nextcloud ID" and the rule of the same ID go by names, while
 * Paperless knows a user by an ID, which stays. So the app keeps the user of Nextcloud of each user
 * of Paperless beside that ID, and a user with a new name keeps the archive that they had: the table
 * takes the new name, or a line of its own for a user who had none, as the IDs were the same.
 *
 * When Nextcloud has a user with the new name as well, the name says one user and the archive so
 * far another: the app doesn't guess, so the documents of that user of Paperless wait where their
 * copies are until a line of the table names the user of Nextcloud. A line of the table always wins.
 *
 * @psalm-type KnownUsers = array<int, array{name: string, user: string}>
 */
final class FollowedUsers {
	/**
	 * @param string $userMap the lines of the table with the names that the users have now
	 * @param list<array{from: string, to: string, user: string}> $renamed the users with a new name whose archive the table names now
	 * @param array<int, array{from: string, to: string, user: string}> $unclear the users with a new name that another user of Nextcloud has, by their IDs, with the user of Nextcloud who got their documents so far
	 */
	private function __construct(
		public readonly string $userMap,
		public readonly array $renamed,
		public readonly array $unclear,
	) {
	}

	/**
	 * @param KnownUsers $known the name and the user of Nextcloud of each user of Paperless, as the last run kept them
	 * @param array<string, string> $listed the names of the users of Paperless by their IDs, every one of them
	 * @param \Closure(string): ?string $uidOf the ID of a user of Nextcloud as Nextcloud spells it, or null for one that it doesn't have
	 */
	public static function of(string $userMap, array $known, array $listed, \Closure $uidOf): self {
		$renamed = [];
		$unclear = [];
		$names = array_map('mb_strtolower', $listed);
		foreach ($listed as $id => $name) {
			$before = $known[(int)$id] ?? null;
			if ($before === null || mb_strtolower($before['name']) === mb_strtolower($name) || self::line($userMap, $name) !== null) {
				continue;
			}
			$user = $uidOf($before['user']);
			if ($user === null) {
				continue;
			}
			$line = self::line($userMap, $before['name']);
			// Without its line, a user of the table is one whom an administrator took out of it since.
			if ($line === null && mb_strtolower($before['name']) !== mb_strtolower($before['user'])) {
				continue;
			}
			$user = $line !== null ? $uidOf($line) ?? $line : $user;
			$rename = ['from' => $before['name'], 'to' => $name, 'user' => $user];
			// Nextcloud finds a user whatever the case of the ID; only the same ID counts.
			$same = $uidOf($name);
			$same = $same !== null && mb_strtolower($same) === mb_strtolower($name) ? $same : null;
			if ($same !== null && $same !== $user) {
				$unclear[(int)$id] = $rename;
			} elseif ($line !== null && !in_array(mb_strtolower($before['name']), $names, true)) {
				$userMap = self::withNewName($userMap, $before['name'], $name);
				$renamed[] = $rename;
			} elseif ($same === null) {
				// The line of the former name stays for another user of Paperless who has that name now: the
				// table then names one user of Nextcloud for both, and neither gets it until someone decides.
				$userMap = ltrim("{$userMap}\n{$name} = {$user}", "\n");
				$renamed[] = $rename;
			}
		}

		return new self($userMap, $renamed, $unclear);
	}

	/** The user of Nextcloud that the table names for a user of Paperless, whatever the case of the name, or null without a line. */
	private static function line(string $userMap, string $name): ?string {
		foreach (OwnerMapping::parse($userMap, false) as $line) {
			if (mb_strtolower($line['paperless']) === mb_strtolower($name)) {
				return $line['nextcloud'];
			}
		}

		return null;
	}

	/** The table with a new name of a user of Paperless; every other line stays as it is written. */
	private static function withNewName(string $userMap, string $from, string $to): string {
		return implode("\n", array_map(static function (string $text) use ($from, $to): string {
			$line = OwnerMapping::parse($text, false)[0] ?? null;

			return $line !== null && mb_strtolower($line['paperless']) === mb_strtolower($from) ? "{$to} = {$line['nextcloud']}" : $text;
		}, explode("\n", $userMap)));
	}
}
