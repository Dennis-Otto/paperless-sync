<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\ConnectionCheck;
use OCA\PaperlessSync\Model\PaperlessConnection;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncConfig;

/**
 * The connection checklist of settings, which the settings page shows after Test connection, a
 * save that tests and the setup of the account in Paperless, and which occ
 * paperless_sync:create-account prints.
 *
 * @psalm-import-type Known from FollowedTags
 * @psalm-import-type KnownUsers from FollowedUsers
 */
final class ConnectionChecklist {
	/**
	 * The names of the tags of Paperless by their IDs, as the last checks() read them for settings
	 * that name tags, which a save keeps with the settings (ConfigService::save()); null without.
	 *
	 * @var array<string, string>|null
	 */
	public ?array $listedTags = null;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private PaperlessClientFactoryInterface $clients,
		private NextcloudStorageInterface $storage,
		private OwnerMapping $ownerMapping,
		private TagShares $tagShares,
	) {
	}

	/**
	 * The checks of Paperless, with $token to the URL of $config and its local network, in
	 * per-user ownership who gets the documents of whom, and whether Paperless has the excluded tags
	 * and the tags of the users with tags, once Paperless answered, then whether the target user may create files in the
	 * base folder, which every run needs, whatever Paperless answered, and with users with tags
	 * whether a share of the target user shows them more than their tags.
	 *
	 * @param Known $known the tags that the app keeps, by which it knows a renamed one (ConfigService::knownTags())
	 * @param KnownUsers $knownUsers the users of Paperless that the app keeps, by which it knows a renamed one (ConfigService::knownUsers())
	 * @return list<ConnectionCheck>
	 */
	public function checks(SyncConfig $config, #[\SensitiveParameter] string $token, array $known = [], array $knownUsers = []): array {
		$paperless = $this->clients->connect(PaperlessConnection::of($config, $token));
		$checks = $paperless->preflight($config);
		$answered = array_filter($checks, static fn (ConnectionCheck $check): bool => $check->blocks()) === [];
		if ($config->perUser() && $answered) {
			array_push($checks, ...$this->ownerMapping->checks($config, $paperless, $this->storage, $knownUsers));
		}
		$this->listedTags = null;
		if ($config->excludedTags . $config->includedTags . $config->userTags . $config->inboxTags !== '' && $answered) {
			array_push($checks, ...$this->tags($config, $paperless, $known));
		}
		$checks[] = $this->folder($config);
		$shares = $this->tagShares->check($config);
		if ($shares !== null) {
			$checks[] = $shares;
		}

		return $checks;
	}

	/**
	 * Whether Paperless has the excluded tags and those that the lines of "Tags that a user may see"
	 * name. A renamed tag is no such line, as the runs follow it, and a tag to mirror that Paperless
	 * doesn't have stops them with a message of its own.
	 *
	 * @param Known $known
	 * @return list<ConnectionCheck>
	 */
	private function tags(SyncConfig $config, PaperlessClientInterface $paperless, array $known): array {
		$users = UserTags::of($config)->users() !== [];
		try {
			$this->listedTags = $paperless->tags()['names'];
		} catch (\Throwable $exception) {
			// Without users with tags, the line of the permission for the tags says it.
			return $users ? [new ConnectionCheck(ConnectionCheck::USER_TAGS, ConnectionCheck::WARNING, 'Paperless did not list its tags: %s', [$exception->getMessage()], 'The runs need them to give the users with tags their documents.', [], false, 'user_tags')] : [];
		}
		$followed = FollowedTags::of($config, $known, $this->listedTags);
		$checks = $config->excludedTags !== '' ? [self::excludedTags($followed)] : [];

		return $users ? [...$checks, self::userTags($followed)] : $checks;
	}

	/** Whether Paperless has every excluded tag: one that it never had keeps no document out, and one that is gone holds the documents without a copy back. */
	private static function excludedTags(FollowedTags $followed): ConnectionCheck {
		$gone = $followed->gone[FollowedTags::EXCLUDED];
		if ($gone !== []) {
			return new ConnectionCheck(ConnectionCheck::EXCLUDED_TAGS, ConnectionCheck::WARNING, 'Paperless no longer shows these tags, which "Additional excluded Paperless tags" names: %s.', [implode(', ', $gone)], 'The documents without a copy wait, as a run can\'t tell which of them such a tag kept out. If the tag was deleted, remove it from the list and save, and they follow.', [], false, FollowedTags::EXCLUDED);
		}
		if ($followed->missing !== []) {
			return new ConnectionCheck(ConnectionCheck::EXCLUDED_TAGS, ConnectionCheck::WARNING, 'Paperless has no tag of these names, which "Additional excluded Paperless tags" names: %s.', [implode(', ', $followed->missing)], 'They keep no document out of the archive: correct the name, or create the tag in Paperless.', [], false, FollowedTags::EXCLUDED);
		}

		return ConnectionCheck::passed(ConnectionCheck::EXCLUDED_TAGS, 'Paperless has every tag that "Additional excluded Paperless tags" names.');
	}

	/**
	 * Whether Paperless has every tag that the lines of "Tags that a user may see" name: the runs
	 * leave the archive of a user with a tag that it doesn't have as it is.
	 */
	private static function userTags(FollowedTags $followed): ConnectionCheck {
		$unknown = UserTags::of($followed->config)->unknown($followed->names, $followed->gone[FollowedTags::USERS]);
		if ($unknown === []) {
			return ConnectionCheck::passed(ConnectionCheck::USER_TAGS, 'Paperless has every tag that "Tags that a user may see" names.');
		}
		$lines = [];
		foreach ($unknown as $user => $names) {
			$lines[] = $user . ': "' . implode('", "', $names) . '"';
		}

		return new ConnectionCheck(ConnectionCheck::USER_TAGS, ConnectionCheck::WARNING, 'Paperless has no tag of these names, which "Tags that a user may see" names: %s.', [implode('; ', $lines)], $followed->gone[FollowedTags::USERS] !== []
			? 'The runs leave the archive of such a user as it is. If the tag was deleted in Paperless, remove it from their row and save; a new tag of the same name can be added after that.'
			: 'The runs leave the archive of such a user as it is until the line or Paperless names the tag: correct the line, or create the tag in Paperless.', [], false, 'user_tags');
	}

	/** Whether the target user may create files in the base folder, which every run needs. */
	public function folder(SyncConfig $config): ConnectionCheck {
		try {
			$this->storage->test($config->targetUser, $config->basePath);

			return ConnectionCheck::passed(ConnectionCheck::FOLDER, '%s may create files in %s.', [$config->targetUser, $config->basePath]);
		} catch (\Throwable $exception) {
			return ConnectionCheck::failed(
				ConnectionCheck::FOLDER,
				'Nextcloud cannot store the files there: %s',
				[RunError::of($exception)],
				'Check the target user ID, and that the base folder is a folder in which that user may create files.',
				true,
			);
		}
	}
}
