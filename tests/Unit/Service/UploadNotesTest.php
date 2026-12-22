<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Service\UploadNotes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UploadNotesTest extends TestCase {
	/**
	 * Names of files and what pathvalidate.sanitize_filename makes of them for Paperless-ngx,
	 * which names the task of the upload and its parts so.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function namesAsPaperlessCleansThem(): array {
		return [
			'a name that Paperless keeps' => ['Strom August (1).pdf', 'Strom August (1).pdf'],
			'the characters that Windows forbids' => ['a\b:c*d?e"f<g>h|i.pdf', 'abcdefghi.pdf'],
			'a slash' => ['a/b.pdf', 'ab.pdf'],
			'control characters' => ["a\tb\nc\x00d\x1fe\x7f.pdf", 'abcde.pdf'],
			'spaces at the start and the end' => ['  scan.pdf  ', 'scan.pdf'],
			'dots and spaces at the end' => ['scan.pdf. .', 'scan.pdf'],
			'a space before the suffix' => ['scan .pdf', 'scan .pdf'],
			'letters of other scripts' => ['Größe – 収据.pdf', 'Größe – 収据.pdf'],
		];
	}

	#[DataProvider('namesAsPaperlessCleansThem')]
	public function testANoteKeepsTheNameAsPaperlessCleansIt(string $name, string $cleaned): void {
		self::assertSame($cleaned, UploadNotes::cleaned($name));
	}

	/**
	 * Names of files and what Paperless-ngx 2.x and 3.x name them, as Django's
	 * MultiPartParser.sanitize_file_name(), NFC on 3.x and pathvalidate.sanitize_filename() clean
	 * them, which tests/e2e/contract.py checks against both: names that Paperless cleans as the
	 * app does, names that it cleans further, and names that Paperless may make of a name in steps
	 * that the contract tests don't reach, as a slash that an entity becomes.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function namesThatPaperlessGivesFiles(): array {
		return [
			'a name that Paperless keeps' => ['scan_document_2.pdf', 'scan_document_2.pdf', 'scan_document_2.pdf'],
			'the characters that Windows forbids' => ['Scan: August?_document_2.pdf', 'Scan August_document_2.pdf', 'Scan August_document_2.pdf'],
			'a quotation mark' => ['a"b.pdf', 'ab.pdf', 'ab.pdf'],
			'a semicolon' => ['a;b.pdf', 'a;b.pdf', 'a;b.pdf'],
			'a no-break space' => ["Strom\u{00A0}August.pdf", 'StromAugust.pdf', 'StromAugust.pdf'],
			'a narrow no-break space' => ["Scan 10.15\u{202F}AM.pdf", 'Scan 10.15AM.pdf', 'Scan 10.15AM.pdf'],
			'a zero-width space' => ["\u{200B}scan.pdf", 'scan.pdf', 'scan.pdf'],
			'a line separator' => ["Strom\u{2028}August.pdf", 'StromAugust.pdf', 'StromAugust.pdf'],
			'a soft hyphen' => ["Rech\u{00AD}nung.pdf", 'Rechnung.pdf', 'Rechnung.pdf'],
			'a soft hyphen in a part' => ["scan_docu\u{00AD}ment_2.pdf", 'scan_document_2.pdf', 'scan_document_2.pdf'],
			'a no-break space at the end' => ["x.pdf \u{00A0}", 'x.pdf', 'x.pdf'],
			'a word that Windows reserves' => ['aux.pdf', 'aux_.pdf', 'aux_.pdf'],
			'a reserved word in capitals' => ['CON.pdf', 'CON_.pdf', 'CON_.pdf'],
			'a reserved word before the first dot' => ['con.scan.pdf', 'con_.scan.pdf', 'con_.scan.pdf'],
			'a reserved word before the first dot and in a word' => ['con.icon.pdf', 'con_.icon_.pdf', 'con_.icon_.pdf'],
			'a reserved word with a superscript digit' => ["COM\u{00B9}.pdf", "COM\u{00B9}_.pdf", "COM\u{00B9}_.pdf"],
			'a reserved word that comes of an entity' => ['&#99;on.scan.pdf', 'con_.scan.pdf', 'con_.scan.pdf'],
			'a reserved word with an underscore, which Paperless keeps' => ['aux_document_2.pdf', 'aux_document_2.pdf', 'aux_document_2.pdf'],
			'an HTML entity' => ['Strom&amp;Gas.pdf', 'Strom&Gas.pdf', 'Strom&Gas.pdf'],
			'an HTML entity of a letter' => ['Caf&eacute;.pdf', "Caf\u{00E9}.pdf", "Caf\u{00E9}.pdf"],
			'an HTML entity without its semicolon' => ['Hans&notes.pdf', "Hans\u{00AC}es.pdf", "Hans\u{00AC}es.pdf"],
			'an ampersand that is no entity' => ['R&D.pdf', 'R&D.pdf', 'R&D.pdf'],
			'an entity that becomes a slash' => ['a&sol;b.pdf', 'b.pdf', 'b.pdf'],
			'a combining mark, which Paperless-ngx 3.x composes' => ["Mu\u{0308}ller.pdf", "Mu\u{0308}ller.pdf", "M\u{00FC}ller.pdf"],
			'a mark that an entity becomes' => ['Mu&#776;ller.pdf', "Mu\u{0308}ller.pdf", "M\u{00FC}ller.pdf"],
			'the Kelvin sign, which NFC makes a K' => ["\u{212A}elvin.pdf", "\u{212A}elvin.pdf", 'Kelvin.pdf'],
			'letters of other scripts' => ['Größe – 収据.pdf', 'Größe – 収据.pdf', 'Größe – 収据.pdf'],
			// The app sends a name without its quotation marks, so Django can't end it early or read a second filename.
			'a quotation mark before a semicolon' => ['scan_document_2.pdf";x.pdf', 'scan_document_2.pdf;x.pdf', 'scan_document_2.pdf;x.pdf'],
			'a second filename' => ['a"; filename="scan_document_2.pdf', 'a; filename=scan_document_2.pdf', 'a; filename=scan_document_2.pdf'],
			'an extended filename' => ['x"; filename*=utf-8\'\'scan_document_2.pdf', 'x; filename=utf-8\'\'scan_document_2.pdf', 'x; filename=utf-8\'\'scan_document_2.pdf'],
			// Python 3.10, which Paperless-ngx 2.x runs on, knows Unicode 13.0, and drops a letter of a later Unicode.
			'a letter of Unicode 14, which an older Python drops' => ["scan_document_2\u{1E290}.pdf", 'scan_document_2.pdf', "scan_document_2\u{1E290}.pdf"],
			'another letter of Unicode 14' => ["scan_document_2\u{10570}.pdf", 'scan_document_2.pdf', "scan_document_2\u{10570}.pdf"],
		];
	}

	/**
	 * A note of a file whose upload got no answer claims every name that Paperless-ngx 2.x or 3.x
	 * makes of its name, with the extension intl and without it.
	 */
	#[DataProvider('namesThatPaperlessGivesFiles')]
	public function testANoteMayClaimEveryNameThatPaperlessGivesItsFile(string $name, string $two, string $three): void {
		foreach ([null, true, false] as $decompose) {
			self::assertTrue(self::mayName(UploadNotes::cleaned($name), $two, $decompose), "Paperless-ngx 2.x names {$name} {$two}.");
			self::assertTrue(self::mayName(UploadNotes::cleaned($name), $three, $decompose), "Paperless-ngx 3.x names {$name} {$three}.");
		}
	}

	/**
	 * Names that Paperless never makes of the name of a note: other letters or digits, more of
	 * them, or fewer, also around an HTML entity, and letters of other scripts with the extension
	 * intl.
	 *
	 * @return array<string, array{string, string, bool|null}>
	 */
	public static function namesThatPaperlessNeverGivesFiles(): array {
		return [
			'another part' => ['scan_document_2.pdf', 'scan_document_3.pdf', null],
			'the upload of the parts' => ['scan.pdf', 'scan_document_2.pdf', null],
			'a part of the note' => ['scan_document_2.pdf', 'scan.pdf', null],
			'a letter that a quotation mark doesn\'t become' => ['a"b.pdf', 'acb.pdf', null],
			'another letter beside an entity' => ['Strom&amp;Gas.pdf', 'Strom&Glas.pdf', null],
			'more than an entity becomes' => ['a&amp;b.pdf', 'aXXXXb.pdf', null],
			'another start after an entity' => ['a&sol;b.pdf', 'c.pdf', null],
			'a letter fewer before an entity' => ['ab&amp;c.pdf', 'a&c.pdf', true],
			'a letter of another script' => ['Größe.pdf', 'Grösse.pdf', true],
			'without intl, another ASCII letter' => ['Größe.pdf', 'Grxße.pdf', false],
			'without intl, a letter fewer at the end' => ['scan.pdf', 'scan.pd', false],
			'without intl, another letter before an entity' => ['ab&#776;c.pdf', 'xbc.pdf', false],
			'a name that a quotation mark no longer cuts' => ['scan_document_2.pdf";x.pdf', 'scan_document_2.pdf', null],
			'a letter of Unicode 13.0, which every Python keeps' => ["scan\u{08BE}.pdf", 'scan.pdf', true],
		];
	}

	/**
	 * Characters and whether every Python that Paperless-ngx supports knows them, back to Python
	 * 3.10 and Unicode 13.0, which needs the extension intl beyond ASCII.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function charactersOfPython(): array {
		return [
			'a letter of ASCII' => ['a', true],
			'a letter of Unicode 1.1' => ["\u{00E9}", true],
			'a letter of Unicode 13.0' => ["\u{08BE}", true],
			'a letter of Unicode 14.0' => ["\u{1E290}", false],
			'a character that Unicode doesn\'t assign' => ["\u{0378}", false],
		];
	}

	#[DataProvider('charactersOfPython')]
	public function testALetterCountsOnlyWhenEveryPythonOfPaperlessKnowsIt(string $character, bool $known): void {
		self::assertSame($known, UploadNotes::known($character));
	}

	#[DataProvider('namesThatPaperlessNeverGivesFiles')]
	public function testANoteClaimsNoNameThatPaperlessNeverGivesItsFile(string $name, string $other, ?bool $decompose): void {
		self::assertFalse(self::mayName(UploadNotes::cleaned($name), $other, $decompose));
	}

	/**
	 * Names that differ only in characters that are neither letters nor digits count as the same,
	 * which may hold the parts of a split upload that the note's upload isn't, and never gives a
	 * part to the user of the note.
	 */
	public function testANoteClaimsTheNamesThatDifferOnlyInCharactersThatAreNoLettersOrDigits(): void {
		self::assertTrue(self::mayName('scan-document-2.pdf', 'scan_document_2.pdf'));
		self::assertTrue(self::mayName('Scan (2).pdf', 'Scan2.pdf'));
	}

	/** One pattern of several is enough, and notes of one name share theirs, so that a run compares a name with each once. */
	public function testANameIsComparedWithEveryNoteAndWithEachNameOnce(): void {
		$patterns = UploadNotes::patterns(['scan.pdf', 'letter.pdf', 'scan.pdf']);

		self::assertCount(2, $patterns);
		self::assertTrue(UploadNotes::mayName($patterns, 'letter.pdf'));
		self::assertFalse(UploadNotes::mayName($patterns, 'invoice.pdf'));
		self::assertFalse(UploadNotes::mayName([], 'letter.pdf'));
	}

	/** Whether Paperless may have named the file of a note of the name $noted as $name. */
	private static function mayName(string $noted, string $name, ?bool $decompose = null): bool {
		return UploadNotes::mayName(UploadNotes::patterns([$noted], $decompose), $name, $decompose);
	}
}
