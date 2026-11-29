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
}
