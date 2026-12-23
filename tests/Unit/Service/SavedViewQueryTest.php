<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Service\InvalidSettingException;
use OCA\PaperlessSync\Service\SavedViewQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The rules of a saved view as the filters of the list of documents, the same that the page of Paperless makes of them. */
final class SavedViewQueryTest extends TestCase {
	private const LISTS = ['tags' => ['5' => 'Tax'], 'correspondents' => ['4' => 'Example GmbH'], 'document types' => ['7' => 'Invoice'], 'storage paths' => ['3' => 'Household']];

	/** @return iterable<string, array{list<array{int, string|null}>, array<string, string>}> the rules and the filters, for Paperless-ngx 2.x */
	public static function views(): iterable {
		yield 'no rule, which shows every document' => [[], []];
		yield 'a title' => [[[0, ' Rent ']], ['title__icontains' => 'Rent']];
		yield 'a content' => [[[1, 'Rent']], ['content__icontains' => 'Rent']];
		yield 'a title or a content' => [[[19, 'Rent']], ['title_content' => 'Rent']];
		yield 'a text that is empty, which filters by nothing' => [[[0, ''], [20, null]], []];
		yield 'a search' => [[[20, 'created:[-1 week to now]']], ['query' => 'created:[-1 week to now]']];
		yield 'an archive serial number' => [[[2, '42'], [23, '7'], [24, '99']], ['archive_serial_number' => '42', 'archive_serial_number__gt' => '7', 'archive_serial_number__lt' => '99']];
		yield 'no archive serial number' => [[[18, 'true']], ['archive_serial_number__isnull' => 'true']];
		yield 'a correspondent, a type and a storage path' => [[[3, '4'], [4, '7'], [25, '3']], ['correspondent__id' => '4', 'document_type__id' => '7', 'storage_path__id' => '3']];
		yield 'none of each' => [[[3, null], [4, ''], [25, null]], ['correspondent__isnull' => '1', 'document_type__isnull' => '1', 'storage_path__isnull' => '1']];
		yield 'any of each' => [[[3, '-1'], [4, '-1'], [25, '-1']], ['correspondent__isnull' => '0', 'document_type__isnull' => '0', 'storage_path__isnull' => '0']];
		yield 'several correspondents, types and storage paths' => [
			[[26, '4'], [26, '5'], [27, '6'], [28, '7'], [29, '8'], [30, '3'], [31, '2']],
			['correspondent__id__in' => '4,5', 'correspondent__id__none' => '6', 'document_type__id__in' => '7', 'document_type__id__none' => '8', 'storage_path__id__in' => '3', 'storage_path__id__none' => '2'],
		];
		yield 'tags: all, any and none of them' => [[[6, '5'], [6, '9'], [22, '1'], [17, '2'], [17, '3']], ['tags__id__all' => '5,9', 'tags__id__in' => '1', 'tags__id__none' => '2,3']];
		yield 'with a tag, and out of the inbox' => [[[7, 'true'], [5, 'false']], ['is_tagged' => 'true', 'is_in_inbox' => 'false']];
		yield 'dates' => [
			[[8, '2026-01-01'], [9, '2025-01-01'], [13, '2026-01-02'], [14, '2025-01-02'], [15, '2026-01-03'], [16, '2025-01-03T00:00:00Z'], [43, '2026-01-04'], [44, '2025-01-04'], [45, '2026-01-05'], [46, '2025-01-05']],
			[
				'created__date__lt' => '2026-01-01', 'created__date__gt' => '2025-01-01', 'added__date__lt' => '2026-01-02', 'added__date__gt' => '2025-01-02',
				'modified__date__lt' => '2026-01-03', 'modified__date__gt' => '2025-01-03T00:00:00Z', 'created__date__lte' => '2026-01-04', 'created__date__gte' => '2025-01-04',
				'added__date__lte' => '2026-01-05', 'added__date__gte' => '2025-01-05',
			],
		];
		yield 'a year, a month and a day' => [[[10, '2026'], [11, '8'], [12, '26']], ['created__year' => '2026', 'created__month' => '8', 'created__day' => '26']];
		yield 'owners' => [[[32, '3'], [33, '4'], [33, '5'], [35, '6'], [34, '0'], [37, '7']], ['owner__id' => '3', 'owner__id__in' => '4,5', 'owner__id__none' => '6', 'owner__isnull' => 'false', 'shared_by__id' => '7']];
		yield 'custom fields' => [
			[[36, 'INV'], [38, '1'], [39, '2'], [40, '3'], [41, '1'], [42, '["OR",[[1,"exists",true]]]']],
			['custom_fields__icontains' => 'INV', 'custom_fields__id__all' => '1', 'custom_fields__id__in' => '2', 'custom_fields__id__none' => '3', 'has_custom_fields' => 'true', 'custom_field_query' => '["OR",[[1,"exists",true]]]'],
		];
		yield 'a type of file' => [[[47, 'application/pdf']], ['mime_type' => 'application/pdf']];
	}

	/**
	 * @param list<array{int, string|null}> $rules
	 * @param array<string, string> $query
	 */
	#[DataProvider('views')]
	public function testTheRulesAreTheFiltersOfThePageOfPaperless(array $rules, array $query): void {
		self::assertSame($query, SavedViewQuery::of(self::view($rules)));
	}

	/** Paperless-ngx 3.x searches where 2.x filters by the title and the text, and has rules of its own, which another version doesn't know and would ignore. */
	public function testPaperless3SearchesForTheTitleAndTheText(): void {
		self::assertSame(['title_search' => 'Rent', 'text' => 'heating', 'has_duplicates' => 'true'], SavedViewQuery::of(self::view([[0, 'Rent'], [19, 'heating'], [50, 'true']], '3.6.3')));
		self::assertSame(['title_search' => 'Rent', 'text' => 'heating'], SavedViewQuery::of(self::view([[48, 'Rent'], [49, 'heating']], '3.0.0')));
		self::assertSame(['tags__id__all' => '5'], SavedViewQuery::of(self::view([[6, '5']], '3.6.3')));
	}

	/** @return iterable<string, array{list<array{int, string|null}>, string, string}> */
	public static function refused(): iterable {
		$unknown = 'The saved view Taxes has a filter that Paperless Sync does not know (rule %s of Paperless), so a run can\'t tell which documents it shows. Every copy stays as it is. Update Paperless Sync, or choose a view without that filter.';
		yield 'a rule of a newer Paperless' => [[[6, '5'], [99, 'x']], '3.9.0', sprintf($unknown, '99')];
		yield 'a rule of 3.x that 2.x would ignore' => [[[48, 'Rent']], '2.20.15', sprintf($unknown, '48')];
		yield 'the same without a version' => [[[49, 'Rent']], '', sprintf($unknown, '49')];
		// Paperless lists every document for an ID that is no number.
		yield 'a tag without its ID' => [[[6, 'Tax']], '3.6.3', sprintf($unknown, '6')];
		yield 'no tag at all' => [[[22, null]], '3.6.3', sprintf($unknown, '22')];
		yield 'a type that is a name' => [[[4, 'Invoice']], '2.20.15', sprintf($unknown, '4')];
		yield 'a date that is none' => [[[9, 'yesterday']], '2.20.15', sprintf($unknown, '9')];
		yield 'documents like another one' => [[[21, '123']], '3.6.3', 'The saved view Taxes filters by "More like this", whose result changes with every new document, so the archive can\'t follow it. Choose a view without that filter.'];
	}

	/**
	 * A filter that Paperless would ignore shows every document, so a rule that isn't clear stops the run.
	 *
	 * @param list<array{int, string|null}> $rules
	 */
	#[DataProvider('refused')]
	public function testARuleThatIsNotClearIsRefused(array $rules, string $version, string $message): void {
		try {
			SavedViewQuery::of(self::view($rules, $version));
			self::fail('The view must be refused.');
		} catch (InvalidSettingException $exception) {
			self::assertSame([$message, 'saved_view'], [$exception->getMessage(), $exception->setting]);
		}
	}

	public function testOnlySomeRulesAskTheSearchIndex(): void {
		self::assertFalse(SavedViewQuery::searches(self::view([[0, 'Rent'], [6, '5']])));
		self::assertTrue(SavedViewQuery::searches(self::view([[6, '5'], [20, 'rent']])));
		self::assertTrue(SavedViewQuery::searches(self::view([[0, 'Rent']], '3.6.3')));
		self::assertTrue(SavedViewQuery::searches(self::view([[49, 'rent']], '3.6.3')));
		self::assertFalse(SavedViewQuery::searches(self::view([[20, '']])), 'A search for nothing is none.');
	}

	/** An object that a rule names by its ID and Paperless doesn't list is gone, each once; a rule without one names none. */
	public function testNamesTheObjectsThatAreGone(): void {
		$there = [[6, '5'], [17, '5'], [22, '5'], [3, '4'], [26, '4'], [27, '4'], [4, '7'], [28, '7'], [29, '7'], [25, '3'], [30, '3'], [31, '3'], [3, null], [4, '-1'], [32, '99'], [20, '99']];
		self::assertSame([], SavedViewQuery::gone(self::view($there), self::LISTS));

		self::assertSame(['9', '8', '6'], SavedViewQuery::gone(self::view([[4, '8'], [6, '9'], [17, '9'], [30, '6']]), self::LISTS));
	}

	/** @param list<array{int, string|null}> $rules */
	private static function view(array $rules, string $version = '2.20.15'): SavedView {
		return new SavedView(3, 'Taxes', array_map(static fn (array $rule): array => ['type' => $rule[0], 'value' => $rule[1]], $rules), $version);
	}
}
