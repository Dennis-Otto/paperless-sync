<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Doubles;

use OC;
use OCP\RichObjectStrings\InvalidObjectExeption;
use OCP\RichObjectStrings\IRichTextFormatter;
use OCP\RichObjectStrings\IValidator;
use PHPUnit\Framework\Attributes\After;

/**
 * Nextcloud's rich texts, a sentence with {name} for each of its values: the check of a SetupResult
 * with values, which asks the server container for it, and the plain text that occ setupchecks and
 * the settings page show.
 */
trait RichTexts {
	/** A SetupResult refuses a sentence with {name} for a value that it lacks, and a value without its type, ID or name. */
	private function checkRichTexts(): void {
		$validator = $this->createStub(IValidator::class);
		$validator->method('validate')->willReturnCallback(static function (string $subject, array $parameters): void {
			preg_match_all('/\{(' . IValidator::PLACEHOLDER_REGEX . ')\}/', $subject, $placeholders);
			if (array_diff($placeholders[1], array_keys($parameters)) !== []) {
				throw new InvalidObjectExeption('Parameter is undefined');
			}
			foreach ($parameters as $parameter) {
				if (array_diff(['type', 'id', 'name'], array_keys(array_filter($parameter, is_string(...)))) !== []) {
					throw new InvalidObjectExeption('Object is invalid');
				}
			}
		});
		OC::$server = new TestServer([IValidator::class => $validator]);
	}

	#[After]
	protected function removeTheServerOfTheRichTexts(): void {
		OC::$server = null;
	}

	private function richTextFormatter(): IRichTextFormatter {
		$formatter = $this->createStub(IRichTextFormatter::class);
		$formatter->method('richToParsed')->willReturnCallback(static function (string $message, array $parameters): string {
			foreach ($parameters as $name => $parameter) {
				$message = str_replace('{' . $name . '}', $parameter['name'], $message);
			}

			return $message;
		});

		return $formatter;
	}
}
