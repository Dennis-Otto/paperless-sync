<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\SyncConfig;

/**
 * The documents that a run leaves out of the archive: those of the inbox of Paperless, while the
 * settings skip them, those with an excluded tag, while the settings name tags to mirror, those
 * without any of them, whatever the case of the names, and, while the archive mirrors a saved view
 * of Paperless, those that the view doesn't show. An excluded tag and the inbox win over a tag to
 * mirror and over the view, and a document needs both of the latter.
 */
final class ExportFilter {
	/** The reasons to leave a document out: an inbox tag, an excluded tag, none of the tags to mirror, or a saved view that doesn't show it. */
	public const INBOX = 'inbox';
	public const EXCLUDED = 'excluded';
	public const NOT_INCLUDED = 'not-included';
	public const NOT_IN_VIEW = 'not-in-view';

	/** @var list<string> the excluded tags, in lower case */
	private array $excludedNames;
	/** @var list<string> the tags to mirror, in lower case; none mirrors every document */
	private array $includedNames;

	/**
	 * @param array{names: array<string, string>, inbox: list<string>} $tags the tags of Paperless, every one of them
	 * @param MirroredView|null $view the saved view that the archive mirrors
	 * @throws InvalidSettingException when Paperless has no tag of a name to mirror
	 */
	public function __construct(
		private SyncConfig $config,
		private array $tags,
		private ?MirroredView $view = null,
	) {
		$this->excludedNames = self::lowerCase(InboxTags::names($config->excludedTags));
		$this->includedNames = self::lowerCase(InboxTags::names($config->includedTags));
		// An excluded tag that Paperless doesn't have excludes nothing yet, but a tag to mirror
		// that it doesn't have, after a typo, would remove the copies of the documents that the
		// archive should keep. FollowedTags follows a renamed one before. The lists of Paperless are
		// complete, or PaperlessApiService fails the run, so a name that isn't there is missing indeed.
		$known = self::lowerCase(array_values($tags['names']));
		$missing = array_values(array_filter(
			InboxTags::names($config->includedTags),
			static fn (string $name): bool => !in_array(mb_strtolower($name), $known, true),
		));
		if ($missing !== []) {
			throw new InvalidSettingException('Paperless has no tag named %s, which "Only mirror documents with these tags" names; a run would remove the copies of the documents that should stay.', ['"' . implode('", "', $missing) . '"'], 'included_tags');
		}
	}

	/** @param array<string, mixed> $document */
	public function excludes(array $document): bool {
		return $this->reason($document) !== null;
	}

	/**
	 * Why the archive leaves the document out, with the name of the tag or the view that decides it, or null.
	 *
	 * @param array<string, mixed> $document
	 * @return array{self::INBOX|self::EXCLUDED|self::NOT_INCLUDED|self::NOT_IN_VIEW, string}|null
	 */
	public function reason(array $document): ?array {
		$names = [];
		foreach (self::tagIds($document) as $tagId) {
			$name = $this->tags['names'][$tagId] ?? null;
			if ($this->config->skipInbox && in_array($tagId, $this->tags['inbox'], true)) {
				return [self::INBOX, $name ?? $tagId];
			}
			if ($name !== null) {
				$names[mb_strtolower($name)] = $name;
			}
		}
		foreach (array_map('strval', array_keys($names)) as $key) {
			if (in_array($key, $this->excludedNames, true)) {
				return [self::EXCLUDED, $names[$key]];
			}
		}

		if ($this->includedNames !== [] && array_intersect(array_map('strval', array_keys($names)), $this->includedNames) === []) {
			return [self::NOT_INCLUDED, ''];
		}
		if ($this->view === null || !is_numeric($document['id'] ?? null)) {
			// A document without a valid ID fails the export, as without a view.
			return null;
		}

		return $this->view->shows((int)$document['id']) ? null : [self::NOT_IN_VIEW, $this->view->view->name];
	}

	/**
	 * The IDs of the tags of a document, as Paperless lists them, by their IDs or as objects with one.
	 *
	 * @param array<string, mixed> $document
	 * @return list<string>
	 * @psalm-suppress MixedAssignment
	 */
	public static function tagIds(array $document): array {
		$ids = [];
		$rawTags = $document['tags'] ?? null;
		foreach (is_array($rawTags) ? $rawTags : [] as $tag) {
			if (is_scalar($tag)) {
				$ids[] = (string)$tag;
			} elseif (is_array($tag) && isset($tag['id']) && is_scalar($tag['id'])) {
				$ids[] = (string)$tag['id'];
			}
		}

		return $ids;
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function lowerCase(array $names): array {
		return array_map('mb_strtolower', $names);
	}
}
