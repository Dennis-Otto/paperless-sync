<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SavedView;

/**
 * The saved views of Paperless that the lines of "Tags that a user may see" name, as one run sees
 * them: such a user gets the documents of a view beside those with one of their tags. A view that
 * the run can't follow, for any reason for which MirroredView would stop the run of the archive,
 * holds only the archives of the users who have it: their copies stay as they are, and every other
 * archive goes on.
 *
 * @psalm-import-type KnownView from MirroredView
 */
final class UserViews {
	/** @param array<int, MirroredView|RunError> $views each view by its ID, or why the run can't follow it */
	private function __construct(
		private array $views,
	) {
	}

	/**
	 * @param array<int, KnownView> $known the views as the last run or save knew them (ConfigService::knownUserViews())
	 * @param array{tags: array<array-key, string>, correspondents: array<array-key, string>, 'document types': array<array-key, string>, 'storage paths': array<array-key, string>}|null $listed as MirroredView::of() takes them
	 * @param list<int>|null $documentIds the only documents that matter, or null for all
	 */
	public static function read(UserTags $tags, PaperlessClientInterface $paperless, array $known, ?array $listed = null, ?array $documentIds = null): self {
		$views = [];
		foreach ($tags->views() as $id) {
			try {
				$views[$id] = MirroredView::of($id, $paperless, $known[$id] ?? null, $listed, $documentIds);
			} catch (\Throwable $exception) {
				$views[$id] = RunError::of($exception);
			}
		}

		return new self($views);
	}

	/**
	 * The views that the run follows, by their IDs, for the settings to keep their names.
	 *
	 * @return array<int, SavedView>
	 */
	public function followed(): array {
		return array_map(static fn (MirroredView $view): SavedView => $view->view, $this->following(array_keys($this->views)));
	}

	/**
	 * Why the run can't follow the views of a user, the first one that it can't, or null.
	 *
	 * @param list<int> $ids
	 */
	public function failure(array $ids): ?RunError {
		foreach ($ids as $id) {
			$view = $this->views[$id] ?? null;
			if ($view instanceof RunError) {
				return $view;
			}
		}

		return null;
	}

	/**
	 * Whether one of the views shows a document.
	 *
	 * @param list<int> $ids
	 */
	public function show(array $ids, int $documentId): bool {
		foreach ($this->following($ids) as $view) {
			if ($view->shows($documentId)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Those of the views that the run follows.
	 *
	 * @param list<int> $ids
	 * @return array<int, MirroredView>
	 */
	public function following(array $ids): array {
		return array_filter(array_intersect_key($this->views, array_flip($ids)), static fn (MirroredView|RunError $view): bool => $view instanceof MirroredView);
	}
}
