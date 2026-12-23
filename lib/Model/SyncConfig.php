<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

final class SyncConfig implements \JsonSerializable {
	/** The target user gets every document, as before per-user ownership. */
	public const SINGLE = 'single';
	/** Each user of Nextcloud gets the documents that their user of Paperless owns. */
	public const PER_USER = 'per-user';
	/** Each user of Nextcloud gets the documents that their user of Paperless owns or may view. */
	public const PER_USER_SHARED = 'per-user-shared';
	/** The documents that the app sends to Paperless belong to the account of the app, as Paperless gives them to it. */
	public const UPLOAD_OWNER_ACCOUNT = 'account';
	/** The documents that the app sends to Paperless get no owner, so that every user of Paperless who may view documents sees them. */
	public const UPLOAD_OWNER_NONE = 'none';

	public function __construct(
		public readonly string $paperlessUrl,
		public readonly bool $tokenConfigured,
		public readonly bool $enabled,
		public readonly string $targetUser,
		public readonly string $basePath,
		public readonly string $archiveFolder,
		public readonly string $inboxFolder,
		public readonly string $errorFolder,
		public readonly string $deletedFolder,
		public readonly string $pathTemplate,
		public readonly bool $exportEnabled,
		public readonly bool $inboxEnabled,
		public readonly bool $preferArchive,
		public readonly bool $skipInbox,
		public readonly string $excludedTags,
		public readonly int $syncIntervalMinutes,
		public readonly int $batchSize,
		public readonly string $trashMode,
		public readonly bool $permanentDelete,
		public readonly bool $allowDirectDelete,
		public readonly int $missingGraceRuns,
		public readonly bool $pruneEmptyFolders,
		public readonly bool $deleteInboxAfterSuccess,
		public readonly bool $recursiveInbox,
		public readonly string $conflictMode,
		public readonly string $emptyCorrespondent,
		public readonly string $emptyDocumentType,
		public readonly string $emptyDate,
		public readonly string $untitled,
		/** Whether Nextcloud may connect to Paperless at an address of the local network, such as http://paperless:8000. */
		public readonly bool $paperlessLocalNetwork = false,
		/** Whether a file of the inbox gets a tag of Paperless for each folder below the inbox that holds it. */
		public readonly bool $inboxFolderTags = false,
		/** The names of the tags of Paperless that every file of the inbox gets, separated by commas. */
		public readonly string $inboxTags = '',
		/** Whether a run creates the tags that Paperless lacks for the files of the inbox. */
		public readonly bool $inboxCreateTags = false,
		/**
		 * Whether a call of the webhook of Paperless mirrors its document at once, while Paperless
		 * waits for the answer, or leaves it to the next background jobs.
		 */
		public readonly bool $webhookImmediate = true,
		/**
		 * Whether a run writes what Paperless knows of each document next to the archive, in the
		 * folder .paperless of the archive: a sidecar P123.json for each copy and the index index.csv.
		 */
		public readonly bool $writeMetadata = false,
		/**
		 * The ID of the group of Nextcloud whose members may send files and folders to Paperless from
		 * the menu of Files, with the token of the app; '' turns the action off.
		 */
		public readonly string $sendGroup = 'admin',
		/**
		 * The names of the tags of Paperless whose documents the archive mirrors, separated by
		 * commas: a document needs one of them, whatever the case of its name; '' mirrors every
		 * document. Excluded tags and the inbox of Paperless still leave a document out.
		 */
		public readonly string $includedTags = '',
		/**
		 * Whether a run gives each copy of the archive the tags of its document as tags of Nextcloud,
		 * which the app makes visible to every user and assignable by administrators alone, and keeps
		 * them in step with Paperless.
		 */
		public readonly bool $nextcloudTags = false,
		/**
		 * Who gets the documents: single, the target user all of them; per-user, each user of
		 * Nextcloud those that their user of Paperless owns, and the target user the others; or
		 * per-user-shared, each user of Nextcloud those that their user of Paperless owns or may view.
		 */
		public readonly string $ownership = self::SINGLE,
		/**
		 * The users of Paperless whose documents go to a user of Nextcloud with another ID, one on
		 * each line, as paperless-name = nextcloud-id; they win over the users with the same ID.
		 */
		public readonly string $userMap = '',
		/** The ID of the group of Nextcloud whose members alone get their documents in per-user ownership; '' for every user. */
		public readonly string $userGroup = '',
		/**
		 * Whether a document with a storage path in Paperless goes to the path of its template, as
		 * Paperless files it, when the app can render that template; the others follow $pathTemplate.
		 */
		public readonly bool $followStoragePaths = false,
		/**
		 * The tags of Paperless that some users of Nextcloud may see, one line for each as
		 * user = Tag, Tag: such a user gets every document with one of their tags, in an archive of
		 * their own, in every choice of $ownership, and no other; see UserTags.
		 */
		public readonly string $userTags = '',
		/**
		 * The address of Paperless that a browser opens, for the links to its documents, when it is
		 * not $paperlessUrl, the one that Nextcloud reaches, such as https://paperless.example.com for
		 * http://paperless:8000 in a Docker network; '' for $paperlessUrl. See linkUrl().
		 */
		public readonly string $paperlessPublicUrl = '',
		/**
		 * Who owns the documents in Paperless that the app sends there: account or none, for the
		 * inbox, Send to Paperless and the rules of Flow alike. See withoutOwner().
		 */
		public readonly string $uploadOwner = self::UPLOAD_OWNER_ACCOUNT,
		/**
		 * The ID of the saved view of Paperless whose documents the archive mirrors, or 0 for every
		 * document. The other settings still leave documents out of it; see MirroredView.
		 */
		public readonly int $savedView = 0,
	) {
	}

	/**
	 * The address of Paperless for the links that a browser opens, without a trailing slash: the
	 * address in the browser, or else the Paperless URL, '' without either.
	 */
	public function linkUrl(): string {
		$public = rtrim(trim($this->paperlessPublicUrl), '/');

		return $public !== '' ? $public : rtrim(trim($this->paperlessUrl), '/');
	}

	/** Whether each user of Nextcloud gets the documents that their user of Paperless owns, also those that it may view or not. */
	public function perUser(): bool {
		return in_array($this->ownership, [self::PER_USER, self::PER_USER_SHARED], true);
	}

	/**
	 * Whether the documents that the app sends to Paperless get no owner. Never in per-user
	 * ownership, in which each gets the user of Paperless whose file it was: a document without an
	 * owner would go to the target user there.
	 */
	public function withoutOwner(): bool {
		return $this->uploadOwner === self::UPLOAD_OWNER_NONE && !$this->perUser();
	}

	/** Whether each user of Nextcloud also gets the documents that their user of Paperless may view. */
	public function sharedDocuments(): bool {
		return $this->ownership === self::PER_USER_SHARED;
	}

	/** Whether a run can start: with the address of Paperless, its token and the target user. */
	public function complete(): bool {
		return $this->paperlessUrl !== '' && $this->tokenConfigured && $this->targetUser !== '';
	}

	/** The same settings with another batch size, for a run by hand that makes more or fewer changes. */
	public function withBatchSize(int $batchSize): self {
		$values = get_object_vars($this);
		$values['batchSize'] = $batchSize;

		return new self(...$values);
	}

	/** The same settings with another path template, such as that of a storage path of Paperless that a document follows, or one with the new name of a renamed custom field. */
	public function withPathTemplate(string $pathTemplate): self {
		$values = get_object_vars($this);
		$values['pathTemplate'] = $pathTemplate;

		return new self(...$values);
	}

	/** The same settings with other names of tags, such as those that renamed tags have now; see FollowedTags. */
	public function withTags(string $excludedTags, string $includedTags, string $userTags, string $inboxTags): self {
		$values = get_object_vars($this);
		$values['excludedTags'] = $excludedTags;
		$values['includedTags'] = $includedTags;
		$values['userTags'] = $userTags;
		$values['inboxTags'] = $inboxTags;

		return new self(...$values);
	}

	/**
	 * The same settings for the archive of another user of Nextcloud, in per-user ownership or for
	 * a user with tags: the folders below the same base folder of that user, whose files, states,
	 * activity and time zone a run then takes. Without $inbox, such as for a user who gets only the
	 * documents with their tags, that user has no inbox.
	 */
	public function withTargetUser(string $targetUser, bool $inbox = true): self {
		$values = get_object_vars($this);
		$values['targetUser'] = $targetUser;
		$values['inboxEnabled'] = $this->inboxEnabled && $inbox;

		return new self(...$values);
	}

	/** @return array<string, bool|int|string> */
	public function jsonSerialize(): array {
		return get_object_vars($this);
	}
}
