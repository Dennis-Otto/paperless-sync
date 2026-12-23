<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The lists of Paperless that the uploads of one run, or of one round of Send to Paperless, find
 * names in: the tags, the correspondents, the document types and the custom fields, each read once,
 * when the first upload needs it. The constants are the keys under which the app keeps what an upload found.
 */
final class UploadLists {
	public const TAGS = 'upload_tags';
	public const CORRESPONDENTS = 'upload_correspondents';
	public const DOCUMENT_TYPES = 'upload_document_types';
	public const CUSTOM_FIELDS = 'upload_custom_fields';

	/** @var array{upload_tags: UploadNames, upload_correspondents: UploadNames, upload_document_types: UploadNames, upload_custom_fields: UploadNames} */
	public readonly array $names;
	/** @var array<array-key, array{name: string, type: string, options: array<string, string>}> the custom fields by their IDs, once an upload read them */
	public array $customFields = [];

	/**
	 * @param array<string, array<int, list<string>>> $kept what earlier uploads found, by the list, as ConfigService::uploadNames() has it
	 * @param array<string, array<array-key, list<string>>> $knownTags the tags that the settings name, as ConfigService::knownTags() has them
	 */
	public function __construct(PaperlessClientInterface $paperless, array $kept = [], array $knownTags = []) {
		$this->names = [
			self::TAGS => new UploadNames(static fn (): array => $paperless->tags()['names'], $kept[self::TAGS] ?? [], $knownTags),
			self::CORRESPONDENTS => new UploadNames($paperless->correspondents(...), $kept[self::CORRESPONDENTS] ?? []),
			self::DOCUMENT_TYPES => new UploadNames($paperless->documentTypes(...), $kept[self::DOCUMENT_TYPES] ?? []),
			self::CUSTOM_FIELDS => new UploadNames(function () use ($paperless): array {
				$this->customFields = $paperless->uploadFields();

				return array_map(static fn (array $field): string => $field['name'], $this->customFields);
			}, $kept[self::CUSTOM_FIELDS] ?? []),
		];
	}
}
