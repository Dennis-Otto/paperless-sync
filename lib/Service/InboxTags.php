<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;

/**
 * The tags of Paperless that the files of the inbox get in one run: those of "Tags for every
 * import", and with "Subfolders become tags" one for each folder below the inbox that holds the
 * file, as PAPERLESS_CONSUMER_SUBDIRS_AS_TAGS does for the consume folder of Paperless. A name
 * matches the tag of Paperless with that name whatever its case. With "Create missing tags", a
 * name that Paperless has no tag of becomes a new tag, and otherwise the file goes without it and
 * the run reports the name, so that no name is lost without a word. A name whose tag someone
 * renamed in Paperless goes on giving that tag, as UploadNames finds it.
 *
 * With "Subfolders become tags", a folder such as Type=Invoice or Correspondent=Example GmbH gives
 * its files that document type or correspondent of Paperless instead of a tag (InboxFolderField); of
 * two in one path, the deeper one counts. The app creates none, and the run reports one that
 * Paperless doesn't have, whose files go without it.
 *
 * UploadLists reads each list of Paperless once, when the first file needs it; a dry-run reports
 * the tags that a run would create and creates none.
 *
 * @psalm-type FileTags = array{ids: list<int>, names: list<string>, missing: list<string>, correspondent: array{id: int, name: string}|null, documentType: array{id: int, name: string}|null}
 */
final class InboxTags {
	/** @var list<string> the names of "Tags for every import" */
	private array $defaultNames;
	private UploadNames $tags;
	private UploadLists $lists;
	/** @var array<string, string> the folders whose correspondent or document type Paperless doesn't have, by their names in lower case */
	private array $unknownFields = [];
	/** @var array<string, \Throwable> the failed creation of a tag, by its name in lower case, which every file that needs it meets in this run */
	private array $creationFailures = [];
	/** @var array<string, string> the names that Paperless has no tag of, by their names in lower case */
	private array $unknown = [];
	/** @var array<string, array{from: string, to: string}> the tags that a folder or a rule of Flow names by a former name, which this run found first under their new name, by the former one in lower case */
	private array $renamed = [];

	/** @param UploadLists|null $lists the lists of the whole run, which its inboxes share */
	public function __construct(
		private PaperlessClientInterface $paperless,
		private SyncConfig $config,
		private SyncReport $report,
		?UploadLists $lists = null,
	) {
		$this->lists = $lists ?? new UploadLists($paperless);
		$this->tags = $this->lists->names[UploadLists::TAGS];
		$this->defaultNames = self::names($config->inboxTags);
	}

	/**
	 * The names of a list of tags, as "Tags for every import" holds it: separated by commas or
	 * lines, without spaces at their ends, without empty ones, and each name once, whatever its case.
	 *
	 * @return list<string>
	 */
	public static function names(string $list): array {
		return array_values(self::unique(preg_split('/[,\r\n]+/', $list) ?: []));
	}

	/**
	 * The tags of a file in $folder, the path of its folder below the inbox, such as Taxes/2026, or
	 * '' for a file in the inbox itself, and with the names of $more, the tags of a rule of Flow that
	 * sends it: the IDs to upload it with, the names of the tags as Paperless writes them, for
	 * the report, the names that the file goes without, as they were written, and the correspondent
	 * and the document type of its folders. The tags of a rule follow the settings of the inbox as
	 * well: one that Paperless doesn't have is created with "Create missing tags", and else left out.
	 *
	 * @param list<string> $more
	 * @return FileTags
	 * @throws \Throwable when Paperless can't list its tags or create one that the file needs, so that the file waits
	 */
	public function forFolder(string $folder, array $more = []): array {
		$names = [...$this->namesFor($folder), ...$more];
		$ids = [];
		$found = [];
		$missing = [];
		foreach (self::unique($names) as $key => $name) {
			// A name of digits alone, such as 2026, is a key of type int.
			$tag = $this->tag((string)$key, $name);
			if ($tag === null) {
				$missing[] = $name;
				continue;
			}
			$found[] = $tag['name'];
			if ($tag['id'] !== null) {
				$ids[] = $tag['id'];
			}
		}

		$fields = [UploadLists::CORRESPONDENTS => null, UploadLists::DOCUMENT_TYPES => null];
		foreach ($this->fieldsOf($folder) as $list => $field) {
			$entry = $this->lists->names[$list]->find($field->name);
			if ($entry === null || $entry['id'] === null) {
				$missing[] = $field->folder;
				$this->unknownFields[mb_strtolower($field->folder)] ??= $field->folder;
				continue;
			}
			$fields[$list] = ['id' => $entry['id'], 'name' => $entry['name']];
		}

		return [
			'ids' => $ids,
			'names' => $found,
			'missing' => $missing,
			'correspondent' => $fields[UploadLists::CORRESPONDENTS],
			'documentType' => $fields[UploadLists::DOCUMENT_TYPES],
		];
	}

	/**
	 * The folders that name a correspondent or a document type, the deepest one for each.
	 *
	 * @return array<UploadLists::CORRESPONDENTS|UploadLists::DOCUMENT_TYPES, InboxFolderField>
	 */
	private function fieldsOf(string $folder): array {
		$fields = [];
		foreach ($this->foldersOf($folder) as $name) {
			$field = InboxFolderField::of($name);
			if ($field !== null) {
				$fields[$field->list] = $field;
			}
		}

		return $fields;
	}

	/** @return list<string> the folders below the inbox that hold a file, with "Subfolders become tags", and none otherwise */
	private function foldersOf(string $folder): array {
		return $this->config->inboxFolderTags && $folder !== '' ? explode('/', $folder) : [];
	}

	/** @return list<string> the names of the tags of a file in $folder: those for every import, and with "Subfolders become tags" its folders */
	private function namesFor(string $folder): array {
		return [...$this->defaultNames, ...array_values(array_filter($this->foldersOf($folder), static fn (string $name): bool => InboxFolderField::of($name) === null))];
	}

	/** Whether the files of the inbox get tags at all. */
	public function enabled(): bool {
		return $this->config->inboxFolderTags || $this->defaultNames !== [];
	}

	/** Whether Paperless couldn't give one of the lists in this run, so that no file that needs it can go. */
	public function unavailable(): bool {
		return array_filter($this->lists->names, static fn (UploadNames $names): bool => $names->unavailable()) !== [];
	}

	/** Whether a file in $folder, as forFolder() takes it, can't go in this run for that reason; one that gets no tag can. */
	public function unavailableFor(string $folder): bool {
		return ($this->tags->unavailable() && $this->namesFor($folder) !== [])
			|| array_filter($this->fieldsOf($folder), fn (InboxFolderField $field): bool => $this->lists->names[$field->list]->unavailable()) !== [];
	}

	/** @return list<string> the folders whose correspondent or document type Paperless doesn't have, each once, as it was written first */
	public function unknownFields(): array {
		return array_values($this->unknownFields);
	}

	/**
	 * The names that Paperless had no tag of in this run, in the order in which the files named
	 * them, as they were written first.
	 *
	 * @return list<string>
	 */
	public function unknown(): array {
		return array_values($this->unknown);
	}

	/**
	 * The tags that Paperless renamed since an earlier upload and that a folder or a rule of Flow
	 * still names by the former name, once for the first run that finds them.
	 *
	 * @return list<array{from: string, to: string}>
	 */
	public function renamed(): array {
		return array_values($this->renamed);
	}

	/** @return array{id: int|null, name: string}|null */
	private function tag(string $key, string $name): ?array {
		$tag = $this->tags->find($name);
		if ($tag !== null) {
			// The setting itself takes the new name with the run, which says so (FollowedTags).
			if ($tag['renamed'] && !in_array($key, array_map(mb_strtolower(...), $this->defaultNames), true)) {
				$this->renamed[$key] = ['from' => $name, 'to' => $tag['name']];
			}

			return ['id' => $tag['id'], 'name' => $tag['name']];
		}
		if (!$this->config->inboxCreateTags) {
			$this->unknown[$key] ??= $name;

			return null;
		}
		if (isset($this->creationFailures[$key])) {
			throw $this->creationFailures[$key];
		}
		$id = null;
		if (!$this->report->dryRun) {
			try {
				$id = $this->paperless->createTag($name);
			} catch (\Throwable $exception) {
				$this->creationFailures[$key] = $exception;
				throw $exception;
			}
		}
		$this->report->newTag($name);
		$this->tags->add($name, $id);

		return ['id' => $id, 'name' => $name];
	}

	/**
	 * Each name once, by its name in lower case, as written first, without spaces at its ends and
	 * without empty ones.
	 *
	 * @param list<string> $names
	 * @return array<array-key, string>
	 */
	private static function unique(array $names): array {
		$unique = [];
		foreach ($names as $name) {
			$name = trim($name);
			if ($name !== '') {
				$unique[mb_strtolower($name)] ??= $name;
			}
		}

		return $unique;
	}
}
