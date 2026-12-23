<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Service\CustomFieldValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the name of a folder becomes as the value of a custom field: Paperless refuses the whole file for a value that isn't of its type, so that one goes without it. */
final class CustomFieldValueTest extends TestCase {
	/** @return iterable<string, array{string, string, bool|int|float|string|null}> the type of the field, the text of the folder and the value */
	public static function values(): iterable {
		yield 'a text' => ['string', ' House ', 'House'];
		yield 'the longest text' => ['string', str_repeat('ß', 128), str_repeat('ß', 128)];
		yield 'a text that is too long' => ['string', str_repeat('ß', 129), null];
		yield 'a long text' => ['longtext', str_repeat('ß', 129), str_repeat('ß', 129)];
		yield 'a choice, whatever its case' => ['select', 'high', 'aB3'];
		yield 'a choice of digits' => ['select', '2026', '7'];
		yield 'a choice that the field does not have' => ['select', 'Highest', null];
		yield 'a whole number' => ['integer', '-42', -42];
		yield 'the largest whole number' => ['integer', '2147483647', 2147483647];
		yield 'a whole number that is too large' => ['integer', '2147483648', null];
		yield 'no whole number' => ['integer', '4.2', null];
		yield 'a number with a comma' => ['float', '4,25', 4.25];
		yield 'a number with a point' => ['float', '-4.25', -4.25];
		yield 'no number' => ['float', '4,25 kg', null];
		yield 'an amount' => ['monetary', '12,5', '12.50'];
		yield 'an amount with its currency' => ['monetary', 'eur 1200', 'EUR1200.00'];
		yield 'an amount with a point' => ['monetary', 'USD-12.50', 'USD-12.50'];
		yield 'no amount' => ['monetary', '12.505', null];
		yield 'an amount with a sign' => ['monetary', '12 €', null];
		yield 'a day' => ['date', '2026-12-23', '2026-12-23'];
		yield 'a day that does not exist' => ['date', '2026-02-30', null];
		yield 'a day in another spelling' => ['date', '23.12.2026', null];
		yield 'yes' => ['boolean', 'Ja', true];
		yield 'no' => ['boolean', 'NON', false];
		yield 'neither' => ['boolean', 'maybe', null];
		yield 'an address, which no folder can name' => ['url', 'example.com', null];
		yield 'a link to a document' => ['documentlink', '12', null];
		yield 'a type of a newer Paperless' => ['unknown', 'House', null];
	}

	#[DataProvider('values')]
	public function testAFolderGivesAValueOfTheTypeOfItsFieldOrNone(string $type, string $text, bool|int|float|string|null $value): void {
		self::assertSame($value, CustomFieldValue::of($type, ['aB3' => 'High', '7' => '2026'], $text));
	}
}
