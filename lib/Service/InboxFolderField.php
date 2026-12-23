<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * A folder of the inbox that names the document type or the correspondent of its files instead of a
 * tag, such as Type=Invoice or Correspondent=Example GmbH: with a folder for each button of a
 * scanner, a scan arrives in Paperless with its type. Whoever may write to the inbox makes the
 * folder, in any language of the app and whatever the case, as the language of a scheduled run says
 * nothing about theirs.
 */
final class InboxFolderField {
	/** The words before the equals sign, in small letters, as the app and Paperless name both fields in each language. */
	private const WORDS = [
		UploadLists::CORRESPONDENTS => ['correspondent', 'korrespondent', 'interlocutor', 'correspondant', '往来方', '联系人', '關聯方', '聯絡人'],
		UploadLists::DOCUMENT_TYPES => ['type', 'document type', 'document_type', 'documenttype', 'typ', 'dokumenttyp', 'tipo', 'tipo de documento', 'type de document', '类型', '文档类型', '類型', '文件類型'],
	];

	/**
	 * @param UploadLists::CORRESPONDENTS|UploadLists::DOCUMENT_TYPES $list the list of Paperless that has the name
	 * @param string $folder the name of the folder, for the report of a name that Paperless doesn't have
	 */
	private function __construct(
		public readonly string $list,
		public readonly string $name,
		public readonly string $folder,
	) {
	}

	/** The document type or the correspondent that a folder of this name sets, or null for any other folder. */
	public static function of(string $folder): ?self {
		[$field, $name] = self::parts($folder) ?? ['', ''];
		foreach (self::WORDS as $list => $words) {
			if (in_array(mb_strtolower($field), $words, true)) {
				return new self($list, $name, trim($folder));
			}
		}

		return null;
	}

	/**
	 * What stands before and after the equals sign in the name of a folder, or null without both.
	 *
	 * @return array{string, string}|null
	 */
	public static function parts(string $folder): ?array {
		// The equals sign of a Chinese keyboard counts as any other.
		$parts = array_map(trim(...), preg_split('/[=＝]/u', $folder, 2) ?: []);

		return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], $parts[1]] : null;
	}

	/** Whether a folder may name a custom field of Paperless, which only the list of Paperless tells, and else names a tag. */
	public static function mayBeCustom(string $folder): bool {
		return self::parts($folder) !== null && self::of($folder) === null;
	}
}
