<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\DocumentPermissions;
use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncConfig;

/**
 * Why a document isn't there, for a user of Files who asks for it by its number in Paperless.
 *
 * The answer must not tell anyone that a document exists which the settings hide from them. So it
 * says more than UNKNOWN only to a user who has it already or may see it in Paperless:
 *
 * - Whoever sees a copy among their files, their own or one that the target user shares with them,
 *   gets its place: a new title or type in Paperless moves a copy to another folder.
 * - In per-user ownership, whoever owns the document in Paperless, or may view it there when the
 *   settings share such documents, gets the reason, such as the tag that keeps it out.
 *
 * Everyone else gets the same words for a document that Paperless doesn't have, that is in its
 * trash, that waits and that the settings keep out: also the target user, who may be meant not to see
 * the documents of an excluded tag, and a user with "Tags that a user may see", from whom the
 * documents of all other tags are kept. The lists of Paperless are read before the document, so
 * that neither a failure nor the time of the answer depends on whether there is one.
 */
final class MissingDocument {
	private const UNKNOWN = 'You have no copy of this document here. Paperless may have no document with this number, the document may still be on its way, or the settings of Paperless Sync do not give it to you. An administrator can look it up.';

	/** @psalm-suppress PossiblyUnusedMethod Nextcloud creates the class through its container. */
	public function __construct(
		private ConfigService $configService,
		private PaperlessClientFactoryInterface $clients,
		private SyncStateRepositoryInterface $state,
		private NextcloudStorageInterface $storage,
		private OwnerMapping $ownerMapping,
	) {
	}

	/** @return array{answer: RunError, file: array{id: int, path: string}|null} the answer, and the copy that the user sees, if any */
	public function of(string $userId, int $documentId): array {
		$config = $this->configService->settings();
		$file = $this->copy($config, $userId, $documentId);

		return $file !== null
			? ['answer' => new RunError('Here is the copy of the document:'), 'file' => $file]
			: ['answer' => $this->reason($config, $userId, $documentId), 'file' => null];
	}

	/**
	 * The copy of the document that the user sees: their own, or that of the target user through a share.
	 *
	 * @return array{id: int, path: string}|null
	 */
	private function copy(SyncConfig $config, string $userId, int $documentId): ?array {
		foreach (array_unique([$userId, $config->targetUser]) as $owner) {
			$path = (string)($this->state->findExport($owner, $documentId)['path'] ?? '');
			$id = $path !== '' ? $this->storage->findFileId($owner, $path) : null;
			$seen = $id === null || $owner === $userId ? $path : ($this->storage->nodeById($userId, $id)['path'] ?? '');
			if ($id !== null && $seen !== '') {
				return ['id' => $id, 'path' => $seen];
			}
		}

		return null;
	}

	/** Why a user has no copy, as far as they may know it. */
	private function reason(SyncConfig $config, string $userId, int $documentId): RunError {
		if (!$config->complete() || !$config->perUser() || UserTags::of($config)->restricts($userId)) {
			return new RunError(self::UNKNOWN);
		}
		$shared = $config->sharedDocuments();
		try {
			$paperless = $this->clients->connect($this->configService->snapshot()[1]);
			$tags = $paperless->tags();
			$view = $this->view($config, $paperless, $documentId);
			$owners = $this->ownerMapping->owners($config, $paperless->users(), $shared ? $paperless->groupMembers() : [], $shared ? $paperless->accountId() : null, $this->configService->knownUsers());
		} catch (\Throwable) {
			return new RunError('Paperless does not answer at the moment, so it can not say anything about a document. Try again later.');
		}
		try {
			$document = $paperless->document($documentId, false, $shared);
		} catch (\Throwable) {
			// A failure for this document alone would tell that there is one.
			$document = null;
		}
		if ($document === null || !self::mayView($owners, $userId, $document)) {
			return new RunError(self::UNKNOWN);
		}
		if (!$config->exportEnabled || !$config->enabled) {
			return new RunError('Paperless has the document, but the runs that bring it here are off. An administrator can turn them on.');
		}
		if ($view === false) {
			return self::stopped();
		}
		try {
			$reason = SyncService::filter(FollowedTags::of($config, $this->configService->knownTags(), $tags['names']), $tags['inbox'], $view)->reason($document);
		} catch (InvalidSettingException) {
			// A tag to mirror that Paperless doesn't have stops every run.
			return self::stopped();
		}

		return match ($reason[0] ?? '') {
			ExportFilter::INBOX => new RunError('The document is still in the inbox of Paperless, with the tag %s. Once someone files it there and takes the tag away, the next run brings it here.', [$reason[1] ?? '']),
			ExportFilter::EXCLUDED => new RunError('The document has the tag %s in Paperless, which keeps it out of Nextcloud.', [$reason[1] ?? '']),
			ExportFilter::NOT_INCLUDED => new RunError('The document has none of the tags that bring a document from Paperless to Nextcloud. An administrator knows them.'),
			ExportFilter::NOT_IN_VIEW => new RunError('Only the documents of one saved view of Paperless come to Nextcloud, and this one is not among them. An administrator knows the view.'),
			default => (string)($this->state->findExport($userId, $documentId)['last_error'] ?? '') !== ''
				? self::stopped()
				: new RunError('Paperless has the document, and one of the next runs brings it here.'),
		};
	}

	/** Whether the saved view of the settings shows the document, null without a view, or false for a view that stops every run. */
	private function view(SyncConfig $config, PaperlessClientInterface $paperless, int $documentId): MirroredView|false|null {
		try {
			return MirroredView::read($config, $paperless, $this->configService->knownView(), documentIds: [$documentId]);
		} catch (InvalidSettingException) {
			return false;
		}
	}

	private static function stopped(): RunError {
		return new RunError('Paperless has the document, but the last run could not bring it here. An administrator sees the reason in the settings of Paperless Sync.');
	}

	/**
	 * Whether the user of Paperless whom the settings give this user of Nextcloud owns the document,
	 * or may view it when the settings give everyone a copy of what they may view.
	 *
	 * @param array<string, mixed> $document
	 * @psalm-suppress MixedAssignment
	 */
	private static function mayView(Owners $owners, string $userId, array $document): bool {
		$paperlessUser = $owners->paperlessUserOf($userId);
		$owner = $document['owner'] ?? null;
		if ($paperlessUser === null || $owner === null) {
			return false;
		}
		if (is_scalar($owner) && (string)$owner === (string)$paperlessUser) {
			return true;
		}
		$permissions = DocumentPermissions::of($document);

		return $permissions !== null && in_array($paperlessUser, array_column($owners->viewersOf($permissions) ?? [], 'id'), true);
	}
}
