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

	/** The field that a folder of this name sets, or null for a folder that names a tag. */
	public static function of(string $folder): ?self {
		// The equals sign of a Chinese keyboard counts as any other.
		$parts = preg_split('/[=＝]/u', $folder, 2) ?: [];
		$name = trim($parts[1] ?? '');
		if ($name === '') {
			return null;
		}
		foreach (self::WORDS as $list => $words) {
			if (in_array(mb_strtolower(trim($parts[0])), $words, true)) {
				return new self($list, $name, trim($folder));
			}
		}

		return null;
	}
}
