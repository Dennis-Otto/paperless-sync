<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\DocumentLine;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;

/**
 * Where the copies of one document are, and why there is none, for the administrator whom someone
 * asks for a document that they miss in Nextcloud: "Look up a document" of the settings page and
 * occ paperless_sync:explain. It reads Paperless and the states of the copies and changes nothing.
 *
 * What the next run does with the document comes from a dry-run of the document alone, so that the
 * answer never differs from the run; the settings that keep a document out, which a report only
 * counts, come from the filter of the run.
 */
final class DocumentLookup {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private ConfigService $configService,
		private PaperlessClientFactoryInterface $clients,
		private SyncStateRepositoryInterface $state,
		private SyncService $syncService,
	) {
	}

	/** The ID of a document as people have it: 123, P123, [P123] or its address in Paperless; null for something else. */
	public static function id(string $text): ?int {
		return preg_match('#^\s*(?:\[?P?|https?://\S+/documents/)([1-9]\d{0,17})(?:\]|/\S*)?\s*$#i', $text, $match) === 1 ? (int)$match[1] : null;
	}

	/** The address of the document in Paperless, for the browser. */
	public function url(int $documentId): string {
		return $this->configService->configuredLinkUrl() . "/documents/{$documentId}/details";
	}

	/**
	 * What there is to say about the document, the reason before the copies.
	 *
	 * @return list<DocumentLine>
	 * @throws InvalidSettingException while the app is not completely configured
	 * @throws \Throwable when Paperless can't be read
	 */
	public function of(int $documentId): array {
		[$config, $connection] = $this->configService->snapshot();
		if (!$config->complete()) {
			throw new InvalidSettingException('Paperless Sync is not completely configured.');
		}
		$paperless = $this->clients->connect($connection);
		$document = $paperless->document($documentId, false, $config->sharedDocuments());
		$copies = $this->copies($config, $documentId);
		if ($document === null) {
			// Without a copy, nothing waits for a run, so no switch matters.
			return [self::gone($paperless, $documentId), ...self::linesOf($copies), ...($copies !== [] ? self::switches($config) : [])];
		}
		$title = is_string($document['title'] ?? null) ? $document['title'] : '';
		$lines = [new DocumentLine(DocumentLine::FINE, new RunError('Paperless has it: P%1$s, %2$s', [(string)$documentId, $title]))];
		if ($config->perUser()) {
			$lines[] = self::owner($paperless, $document);
		}
		if ($config->exportEnabled) {
			try {
				$reason = $this->reason($config, $paperless, $document);
				if ($reason !== null) {
					$lines[] = new DocumentLine(DocumentLine::NOTE, $reason);
				}
				$report = $this->syncService->tryDocument($config, $paperless, $document);
				array_push($lines, ...self::changes($config, $report, $copies));
			} catch (\Throwable $exception) {
				$lines[] = new DocumentLine(DocumentLine::ERROR, RunError::of($exception));
			}
		}

		return [...$lines, ...self::linesOf($copies), ...self::switches($config)];
	}

	/**
	 * The states of the copies of the document, by their users, which PHP turns into numbers when
	 * they are digits.
	 *
	 * @return array<array-key, array<string, int|string|null>>
	 */
	private function copies(SyncConfig $config, int $documentId): array {
		$copies = [];
		foreach (array_unique([$config->targetUser, ...$this->state->exportOwners()]) as $user) {
			$entry = $this->state->findExport($user, $documentId);
			if ($entry !== null && (string)($entry['path'] ?? '') !== '') {
				$copies[$user] = $entry;
			}
		}

		return $copies;
	}

	/** Why Paperless shows no such document: it is in its trash, or the account doesn't see it. */
	private static function gone(PaperlessClientInterface $paperless, int $documentId): DocumentLine {
		foreach ($paperless->trash()->documents as $document) {
			if (is_numeric($document['id'] ?? null) && (int)$document['id'] === $documentId) {
				return new DocumentLine(DocumentLine::NOTE, new RunError('It is in the trash of Paperless. "Paperless trash behavior" says what a run does with its copies.', [], 'trash_mode'));
			}
		}

		return new DocumentLine(DocumentLine::ERROR, new RunError('Paperless shows the account of the app no document P%s: it was deleted for good, or the account may not view it.', [(string)$documentId]));
	}

	/** @param array<string, mixed> $document */
	private static function owner(PaperlessClientInterface $paperless, array $document): DocumentLine {
		/** @psalm-suppress MixedAssignment */
		$owner = $document['owner'] ?? null;
		if ($owner === null) {
			return new DocumentLine(DocumentLine::FINE, new RunError('It has no owner in Paperless, so it goes to the target user.'));
		}
		$name = is_int($owner) || is_string($owner) ? ($paperless->users()[(string)$owner] ?? null) : null;

		return $name !== null
			? new DocumentLine(DocumentLine::FINE, new RunError('Its owner in Paperless is %s.', [$name]))
			: new DocumentLine(DocumentLine::ERROR, new RunError('Paperless does not list its owner among its users, so it stays where its copies are.'));
	}

	/**
	 * The setting that keeps the document out of every archive, or null.
	 *
	 * @param array<string, mixed> $document
	 */
	private function reason(SyncConfig $config, PaperlessClientInterface $paperless, array $document): ?RunError {
		$tags = $paperless->tags();
		$view = MirroredView::read($config, $paperless, $this->configService->knownView(), documentIds: is_numeric($document['id'] ?? null) ? [(int)$document['id']] : []);
		$reason = SyncService::filter(FollowedTags::of($config, $this->configService->knownTags(), $tags['names']), $tags['inbox'], $view)->reason($document);
		$tag = $reason[1] ?? '';

		return match ($reason[0] ?? '') {
			ExportFilter::INBOX => new RunError('It has the inbox tag %s in Paperless, and "Skip Paperless inbox documents" keeps such a document out until someone takes the tag away.', [$tag], 'skip_inbox'),
			ExportFilter::EXCLUDED => new RunError('It has the tag %s, which "Additional excluded Paperless tags" names, so it stays out.', [$tag], 'excluded_tags'),
			ExportFilter::NOT_INCLUDED => new RunError('It has none of the tags that "Only mirror documents with these tags" names, so it stays out.', [], 'included_tags'),
			ExportFilter::NOT_IN_VIEW => new RunError('The saved view %s of Paperless, whose documents the archive mirrors, does not show it, so it stays out.', [$tag], 'saved_view'),
			default => null,
		};
	}

	/**
	 * What the next run changes, and what stops it, and the copies that it leaves as they are.
	 *
	 * @param array<array-key, array<string, int|string|null>> $copies without those that a line here speaks of, after the call
	 * @return list<DocumentLine>
	 */
	private static function changes(SyncConfig $config, SyncReport $report, array &$copies): array {
		$lines = [];
		foreach ($report->entries as $entry) {
			$user = $entry['user'] ?? $config->targetUser;
			$path = $entry['path'] ?? '';
			$text = match ($entry['type']) {
				SyncReport::TYPE_EXPORT => isset($copies[$user])
					? new RunError('The next run writes the copy of %1$s anew: %2$s', [$user, $path])
					: new RunError('%1$s has no copy yet, and the next run writes it: %2$s', [$user, $path]),
				SyncReport::TYPE_MOVE => new RunError('The next run moves the copy of %1$s: %2$s', [$user, $path]),
				SyncReport::TYPE_REMOVE_EXCLUDED, SyncReport::TYPE_REMOVE_REASSIGNED => new RunError('The next run removes the copy of %1$s: %2$s', [$user, $path]),
				SyncReport::TYPE_VIEW_COPIES_STAY => new RunError('Its copy stays for now, as the answer of Paperless about the saved view is not sure enough to remove it.'),
				default => null,
			};
			if ($text !== null) {
				$lines[] = new DocumentLine(DocumentLine::NOTE, $text);
				unset($copies[$user]);
			} elseif ($entry['type'] === SyncReport::TYPE_ERROR) {
				$lines[] = new DocumentLine(DocumentLine::ERROR, $entry['error'] ?? RunError::plain($entry['detail'] ?? ''));
			}
		}
		if ($lines === [] && $report->heldDocuments() > 0) {
			$lines[] = new DocumentLine(DocumentLine::NOTE, new RunError('It is not clear yet whose it is, as an upload of a user may have created it, so it stays where its copies are.'));
		}

		return $lines;
	}

	/**
	 * The copies as the runs left them, each with the error of the last run that could not update it.
	 *
	 * @param array<array-key, array<string, int|string|null>> $copies
	 * @return list<DocumentLine>
	 */
	private static function linesOf(array $copies): array {
		$lines = [];
		foreach ($copies as $user => $entry) {
			$lines[] = new DocumentLine(DocumentLine::FINE, new RunError('Copy of %1$s: %2$s', [(string)$user, (string)($entry['path'] ?? '')]));
			$error = (string)($entry['last_error'] ?? '');
			if ($error !== '') {
				$lines[] = new DocumentLine(DocumentLine::ERROR, new RunError('The last run could not update this copy: %s', [$error]));
			}
		}

		return $lines;
	}

	/** @return list<DocumentLine> the switches that keep every change from the copies */
	private static function switches(SyncConfig $config): array {
		return array_values(array_filter([
			$config->exportEnabled ? null : new DocumentLine(DocumentLine::NOTE, new RunError('The archive export is off, so changes from Paperless reach no copy.', [], 'export_enabled')),
			$config->enabled ? null : new DocumentLine(DocumentLine::NOTE, new RunError('Scheduled synchronization is off, so changes from Paperless wait until it is on again.', [], 'enabled')),
		]));
	}
}
