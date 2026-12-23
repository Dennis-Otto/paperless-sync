<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\PaperlessScan;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SyncConfig;
use RuntimeException;

/**
 * A saved view of Paperless whose documents the archive mirrors, or that a user may see
 * (UserViews), as one run sees it: which documents Paperless shows in it, and for which of the
 * others that is sure enough to remove a copy.
 *
 * The settings hold the ID of the view, so a new name changes nothing. A run stops before a copy
 * moves when Paperless no longer shows the view, when a rule of it can't be followed or names a tag
 * that is gone, and when another Paperless has another view with that ID.
 *
 * An answer that leaves documents out isn't always the answer of the view. Its copies stay
 * (staying()) while the view shows no document at all, while the answer is incomplete, and, for a
 * view that searches, while the search index of Paperless doesn't hold the document: Paperless
 * answers a search with what its index has, which is nothing while it builds the index anew, and
 * says so nowhere.
 *
 * @psalm-type KnownView = array{id: int, name: string, other: bool}
 */
final class MirroredView {
	/** Why copies stay although the view doesn't show their documents. */
	public const EMPTY = 'empty';
	public const INCOMPLETE = 'incomplete';
	public const SEARCH = 'search';
	/** The documents that one request asks the search index for. */
	private const SEARCH_LIMIT = 100;

	/** @param array<int, true> $shown the documents that the view shows, of all or of those that read() asked for */
	private function __construct(
		private PaperlessClientInterface $paperless,
		public readonly SavedView $view,
		public readonly PaperlessScan $scan,
		private array $shown,
		private bool $everyDocument,
	) {
	}

	/**
	 * The view of the settings, or null when the archive doesn't mirror one.
	 *
	 * @param KnownView|null $known the view as the last run or save knew it (ConfigService::knownView())
	 * @param array{tags: array<array-key, string>, correspondents: array<array-key, string>, 'document types': array<array-key, string>, 'storage paths': array<array-key, string>}|null $listed the names of the lists of Paperless by their IDs, when the caller has read them already
	 * @param list<int>|null $documentIds the only documents that matter, such as that of the run of one document, or null for all
	 * @throws InvalidSettingException when the run can't follow the view
	 * @throws RuntimeException when Paperless can't be read
	 */
	public static function read(SyncConfig $config, PaperlessClientInterface $paperless, ?array $known, ?array $listed = null, ?array $documentIds = null): ?self {
		return $config->savedView === 0 ? null : self::of($config->savedView, $paperless, $known, $listed, $documentIds);
	}

	/**
	 * The view with an ID; the parameters are those of read().
	 *
	 * @param KnownView|null $known
	 * @param array{tags: array<array-key, string>, correspondents: array<array-key, string>, 'document types': array<array-key, string>, 'storage paths': array<array-key, string>}|null $listed
	 * @param list<int>|null $documentIds
	 * @throws InvalidSettingException when the run can't follow the view
	 * @throws RuntimeException when Paperless can't be read
	 */
	public static function of(int $id, PaperlessClientInterface $paperless, ?array $known, ?array $listed = null, ?array $documentIds = null): self {
		$known = $known !== null && $known['id'] === $id ? $known : null;
		$view = self::find($paperless, $id, $known['name'] ?? '');
		if ($known !== null && $known['other'] && $known['name'] !== $view->name) {
			throw new InvalidSettingException('The connection to Paperless changed since the saved view %1$s was chosen, and the view with its ID is %2$s there, so every copy stays as it is. Check the saved view in the settings and save them.', [$known['name'], $view->name], 'saved_view');
		}
		$gone = SavedViewQuery::gone($view, $listed ?? [
			'tags' => $paperless->tags()['names'],
			'correspondents' => $paperless->correspondents(),
			'document types' => $paperless->documentTypes(),
			'storage paths' => $paperless->storagePaths()['names'],
		]);
		if ($gone !== []) {
			throw new InvalidSettingException('The saved view %1$s filters by a tag, a correspondent, a document type or a storage path that Paperless does not show the account of the app (ID %2$s), so a run could remove copies that should stay. Every copy stays as it is. If it was deleted, change the view in Paperless; if not, share it with the account.', [$view->name, implode(', ', $gone)], 'saved_view');
		}
		$scan = $paperless->viewedDocuments($view, $documentIds);

		return new self($paperless, $view, $scan, self::ids($scan), $documentIds === null);
	}

	/**
	 * The view with an ID, with its rules, all of which the app knows.
	 *
	 * @param string $name its name when the app saw it last, or ''
	 */
	public static function find(PaperlessClientInterface $paperless, int $id, string $name = ''): SavedView {
		try {
			$view = $paperless->savedView($id);
		} catch (PaperlessRequestException $exception) {
			throw $exception->getCode() === 403
				? new RunException('Paperless did not show the saved view that the archive mirrors; the user of the API token needs the permission to view saved views: %s', [RunError::of($exception)], $exception)
				: $exception;
		}
		if ($view === null) {
			throw new InvalidSettingException('Paperless does not show the account of the app the saved view %s, whose documents the archive mirrors, so every copy stays as it is. If the view was deleted, choose another one and save; if not, share it with the account.', [$name !== '' ? $name : (string)$id], 'saved_view');
		}
		SavedViewQuery::of($view);

		return $view;
	}

	public function shows(int $documentId): bool {
		return isset($this->shown[$documentId]);
	}

	/**
	 * Those of the documents that the view doesn't show whose copies stay all the same, as the answer
	 * may not be that of the view, and why.
	 *
	 * @param list<int> $leftOut the documents with a copy that only the view leaves out
	 * @return array{ids: array<int, true>, reason: self::EMPTY|self::INCOMPLETE|self::SEARCH|''}
	 */
	public function staying(array $leftOut): array {
		if ($leftOut === []) {
			return ['ids' => [], 'reason' => ''];
		}
		$every = array_fill_keys($leftOut, true);
		if (!$this->scan->complete) {
			return ['ids' => $every, 'reason' => self::INCOMPLETE];
		}
		// The run of one document asked for that one alone: whether the view shows any takes the whole of it.
		if (($this->everyDocument ? $this->scan : $this->paperless->viewedDocuments($this->view))->listed === 0) {
			return ['ids' => $every, 'reason' => self::EMPTY];
		}
		if (!SavedViewQuery::searches($this->view)) {
			return ['ids' => [], 'reason' => ''];
		}
		foreach (array_chunk($leftOut, self::SEARCH_LIMIT) as $some) {
			$every = array_diff_key($every, self::ids($this->paperless->searchableDocuments($some)));
		}

		return ['ids' => $every, 'reason' => $every !== [] ? self::SEARCH : ''];
	}

	/** @return array<int, true> */
	private static function ids(PaperlessScan $scan): array {
		$ids = [];
		foreach ($scan->documents as $document) {
			if (is_numeric($document['id'] ?? null)) {
				$ids[(int)$document['id']] = true;
			}
		}

		return $ids;
	}
}
