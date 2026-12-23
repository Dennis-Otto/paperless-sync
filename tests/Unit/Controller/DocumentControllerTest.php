<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Controller;

use OCA\PaperlessSync\Controller\DocumentController;
use OCA\PaperlessSync\Tests\Doubles\GermanTranslations;
use OCA\PaperlessSync\Tests\Doubles\LookedUpDocuments;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** "Look up a document" of the settings page, in the language of the administrator. */
#[AllowMockObjectsWithoutExpectations]
final class DocumentControllerTest extends TestCase {
	use GermanTranslations;
	use LookedUpDocuments;

	public function testTheAnswerSaysWhatBecomesOfTheDocument(): void {
		$this->connect(['excluded_tags' => 'Private', 'paperless_public_url' => 'https://paperless.example.com']);
		$this->document(123, ['tags' => [5]]);

		$response = $this->controller()->explain('P123');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame([
			'document' => 123,
			'url' => 'https://paperless.example.com/documents/123/details',
			'lines' => [
				['status' => 'passed', 'message' => 'Paperless hat es: P123, Letter', 'setting' => ''],
				['status' => 'warning', 'message' => 'Es hat den Tag Private, den „Zusätzlich ausgeschlossene Paperless-Tags“ nennt, daher bleibt es draußen.', 'setting' => 'excluded_tags'],
			],
		], $response->getData());
	}

	public function testATextWithoutAnIdAndAPaperlessThatIsDownAreRefused(): void {
		$this->connect();
		$response = $this->controller()->explain('Letter');
		self::assertSame([Http::STATUS_BAD_REQUEST, ['message' => 'Nenne die Dokumente mit ihren IDs in Paperless, etwa 123 oder P123.']], [$response->getStatus(), $response->getData()]);
		$this->paperless->documentException = new RuntimeException('Paperless is down.');

		$response = $this->controller()->explain('123');

		self::assertSame([Http::STATUS_BAD_GATEWAY, ['message' => 'Paperless is down.']], [$response->getStatus(), $response->getData()]);
	}

	private function controller(): DocumentController {
		return new DocumentController('paperless_sync', $this->createStub(IRequest::class), $this->lookup, $this->germanL10n());
	}
}
