<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The value of a custom field of Paperless as a folder of the inbox writes it, such as House in
 * Project=House. Paperless refuses the whole file for one value that isn't of the type of its field,
 * so only a value that surely is goes with the upload.
 */
final class CustomFieldValue {
	/** The longest text that Paperless keeps in a field of the type string, in characters. */
	private const MAX_TEXT = 128;
	/** The words for yes and no, in small letters, in the languages of the app. */
	private const YES = ['true', '1', 'yes', 'ja', 'oui', 'sí', 'si', '是'];
	private const NO = ['false', '0', 'no', 'nein', 'nee', 'non', '否'];

	/**
	 * The value as Paperless takes it for a field of the type $type, or null for a text that is none:
	 * the ID of a choice, a number, a day such as 2026-12-23 or an amount such as EUR12.50. A field for
	 * an address or for links to documents gets none, as the name of a folder can't hold one.
	 *
	 * @param array<array-key, string> $options the choices of a select field, their labels by their IDs
	 */
	public static function of(string $type, array $options, string $text): bool|int|float|string|null {
		$text = trim($text);

		return match ($type) {
			'string' => mb_strlen($text) <= self::MAX_TEXT ? $text : null,
			'longtext' => $text,
			'select' => self::choice($options, $text),
			'integer' => self::integer($text),
			'float' => preg_match('/^-?\d{1,15}(?:[.,]\d{1,15})?$/', $text) === 1 ? (float)str_replace(',', '.', $text) : null,
			'monetary' => self::amount($text),
			'date' => self::day($text),
			'boolean' => self::yesOrNo($text),
			default => null,
		};
	}

	/** @param array<array-key, string> $options */
	private static function choice(array $options, string $text): ?string {
		foreach ($options as $id => $label) {
			if (mb_strtolower(trim($label)) === mb_strtolower($text)) {
				return (string)$id;
			}
		}

		return null;
	}

	/** A whole number that the database of Paperless holds. */
	private static function integer(string $text): ?int {
		$number = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]]);

		return $number !== false ? $number : null;
	}

	/** An amount with its cents, after the code of its currency if the folder names one. */
	private static function amount(string $text): ?string {
		if (preg_match('/^([A-Za-z]{3})?\s*(-?\d{1,10})(?:[.,](\d{1,2}))?$/', $text, $match) !== 1) {
			return null;
		}

		return strtoupper($match[1]) . $match[2] . '.' . str_pad($match[3] ?? '', 2, '0');
	}

	private static function day(string $text): ?string {
		return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $match) === 1 && checkdate((int)$match[2], (int)$match[3], (int)$match[1]) ? $text : null;
	}

	private static function yesOrNo(string $text): ?bool {
		$word = mb_strtolower($text);

		return match (true) {
			in_array($word, self::YES, true) => true,
			in_array($word, self::NO, true) => false,
			default => null,
		};
	}
}
