<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\SavedView;

/**
 * The rules of a saved view of Paperless as the filters of its list of documents. Paperless keeps a
 * view as numbered rules and has no request for "the documents of this view": its page turns the
 * rules into filters, and so does this class, with the same ones.
 *
 * Paperless ignores a filter that it doesn't know and an ID that is no number, and then lists every
 * document. So a rule that this class can't turn into its filter is refused here, before a request
 * could bring documents into the archive that the view doesn't show.
 */
final class SavedViewQuery {
	private const TEXT = 'text';
	private const DATE = 'date';
	private const NUMBER = 'number';
	private const YES_NO = 'yes-no';
	/** One ID; without a value, the documents that have none, and with -1 those that have any. */
	private const ONE = 'one';
	/** An ID for each rule of the type, which one filter takes together, separated by commas. */
	private const MANY = 'many';
	/** The rule "more like this document", whose result is a ranking that changes with every new document. */
	private const MORE_LIKE = 21;

	/**
	 * The filter of each rule and the kind of its value, by the number of the rule in Paperless
	 * (SavedViewFilterRule.RULE_TYPES). Contract tests ask Paperless-ngx 2 and 3 for each.
	 */
	private const FILTERS = [
		0 => ['title__icontains', self::TEXT],
		1 => ['content__icontains', self::TEXT],
		2 => ['archive_serial_number', self::NUMBER],
		3 => ['correspondent__id', self::ONE],
		4 => ['document_type__id', self::ONE],
		5 => ['is_in_inbox', self::YES_NO],
		6 => ['tags__id__all', self::MANY],
		7 => ['is_tagged', self::YES_NO],
		8 => ['created__date__lt', self::DATE],
		9 => ['created__date__gt', self::DATE],
		10 => ['created__year', self::NUMBER],
		11 => ['created__month', self::NUMBER],
		12 => ['created__day', self::NUMBER],
		13 => ['added__date__lt', self::DATE],
		14 => ['added__date__gt', self::DATE],
		15 => ['modified__date__lt', self::DATE],
		16 => ['modified__date__gt', self::DATE],
		17 => ['tags__id__none', self::MANY],
		18 => ['archive_serial_number__isnull', self::YES_NO],
		19 => ['title_content', self::TEXT],
		20 => ['query', self::TEXT],
		22 => ['tags__id__in', self::MANY],
		23 => ['archive_serial_number__gt', self::NUMBER],
		24 => ['archive_serial_number__lt', self::NUMBER],
		25 => ['storage_path__id', self::ONE],
		26 => ['correspondent__id__in', self::MANY],
		27 => ['correspondent__id__none', self::MANY],
		28 => ['document_type__id__in', self::MANY],
		29 => ['document_type__id__none', self::MANY],
		30 => ['storage_path__id__in', self::MANY],
		31 => ['storage_path__id__none', self::MANY],
		32 => ['owner__id', self::NUMBER],
		33 => ['owner__id__in', self::MANY],
		34 => ['owner__isnull', self::YES_NO],
		35 => ['owner__id__none', self::MANY],
		36 => ['custom_fields__icontains', self::TEXT],
		37 => ['shared_by__id', self::MANY],
		38 => ['custom_fields__id__all', self::MANY],
		39 => ['custom_fields__id__in', self::MANY],
		40 => ['custom_fields__id__none', self::MANY],
		41 => ['has_custom_fields', self::YES_NO],
		42 => ['custom_field_query', self::TEXT],
		43 => ['created__date__lte', self::DATE],
		44 => ['created__date__gte', self::DATE],
		45 => ['added__date__lte', self::DATE],
		46 => ['added__date__gte', self::DATE],
		47 => ['mime_type', self::TEXT],
	];
	/**
	 * What Paperless-ngx 3.x has beside them, and the search that its page makes of the rules for the
	 * title and the text that 2.x filters by. 2.x knows none of these filters.
	 */
	private const FILTERS_OF_3 = [
		0 => ['title_search', self::TEXT],
		19 => ['text', self::TEXT],
		48 => ['title_search', self::TEXT],
		49 => ['text', self::TEXT],
		50 => ['has_duplicates', self::YES_NO],
	];
	/** The filters that the search index of Paperless answers, not its database. */
	private const SEARCHES = ['query', 'title_search', 'text'];
	/** The rules that name an object of Paperless by its ID, by the list that has it. */
	private const NAMED = [
		'tags' => [6, 17, 22],
		'correspondents' => [3, 26, 27],
		'document types' => [4, 28, 29],
		'storage paths' => [25, 30, 31],
	];

	/**
	 * The filters of /api/documents/ that show what the view shows; a view without rules shows every document.
	 *
	 * @return array<string, string>
	 * @throws InvalidSettingException for a rule whose filter the app doesn't know, or whose value is none
	 */
	public static function of(SavedView $view): array {
		$filters = (version_compare($view->version, '3', '>=') ? self::FILTERS_OF_3 : []) + self::FILTERS;
		$query = [];
		foreach ($view->rules as $rule) {
			if ($rule['type'] === self::MORE_LIKE) {
				throw new InvalidSettingException('The saved view %s filters by "More like this", whose result changes with every new document, so the archive can\'t follow it. Choose a view without that filter.', [$view->name], 'saved_view');
			}
			[$filter, $kind] = $filters[$rule['type']] ?? throw self::unknown($view, $rule['type']);
			$value = trim((string)$rule['value']);
			if ($kind === self::TEXT) {
				// Without a text, the page of Paperless filters by nothing either.
				if ($value !== '') {
					$query[$filter] = $value;
				}
			} elseif ($kind === self::YES_NO) {
				// As words: Paperless ignores is_in_inbox=1, and then lists every document.
				$query[$filter] = in_array(strtolower($value), ['true', '1'], true) ? 'true' : 'false';
			} elseif ($kind === self::ONE && in_array($value, ['', '-1'], true)) {
				$query[str_replace('__id', '__isnull', $filter)] = $value === '' ? '1' : '0';
			} elseif (preg_match($kind === self::DATE ? '/^\d{4}-\d{2}-\d{2}/' : '/^\d+$/', $value) !== 1) {
				throw self::unknown($view, $rule['type']);
			} else {
				$query[$filter] = $kind === self::MANY && isset($query[$filter]) ? "{$query[$filter]},{$value}" : $value;
			}
		}

		return $query;
	}

	/** Whether the search index of Paperless decides which documents the view shows, which knows none while Paperless builds it anew. */
	public static function searches(SavedView $view): bool {
		return array_intersect(self::SEARCHES, array_keys(self::of($view))) !== [];
	}

	/**
	 * The IDs of the objects that the rules name and that Paperless doesn't list, such as a deleted
	 * tag: without it, the view shows other documents than whoever saved it meant.
	 *
	 * @param array{tags: array<array-key, string>, correspondents: array<array-key, string>, 'document types': array<array-key, string>, 'storage paths': array<array-key, string>} $listed the names of each list of Paperless by their IDs
	 * @return list<string>
	 */
	public static function gone(SavedView $view, array $listed): array {
		$gone = [];
		foreach (self::NAMED as $list => $types) {
			foreach ($view->rules as $rule) {
				$id = trim((string)$rule['value']);
				if (in_array($rule['type'], $types, true) && ctype_digit($id) && !isset($listed[$list][$id])) {
					$gone[] = $id;
				}
			}
		}

		return array_values(array_unique($gone));
	}

	private static function unknown(SavedView $view, int $type): InvalidSettingException {
		return new InvalidSettingException('The saved view %1$s has a filter that Paperless Sync does not know (rule %2$s of Paperless), so a run can\'t tell which documents it shows. Every copy stays as it is. Update Paperless Sync, or choose a view without that filter.', [$view->name, (string)$type], 'saved_view');
	}
}
