<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Controller;

use OCA\PaperlessSync\Model\DocumentLine;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Service\DocumentLookup;
use OCA\PaperlessSync\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * "Look up a document" of the settings page: where its copies are, and why there is none. Only
 * those who may open the settings may ask, as the answer names the document and its users.
 */
final class DocumentController extends Controller {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		string $appName,
		IRequest $request,
		private DocumentLookup $lookup,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The lines of DocumentLookup for the document of $id, as people have it, such as P123, and its address in Paperless.
	 *
	 * @return JSONResponse<Http::STATUS_OK, array{document: int, url: string, lines: list<array{status: string, message: string, setting: string}>}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|JSONResponse<Http::STATUS_BAD_GATEWAY, array{message: string}, array{}>
	 */
	#[FrontpageRoute(verb: 'GET', url: '/settings/document')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	public function explain(string $id = ''): JSONResponse {
		$documentId = DocumentLookup::id($id);
		if ($documentId === null) {
			return new JSONResponse(['message' => $this->l10n->t('Name the documents by their IDs in Paperless, such as 123 or P123.')], Http::STATUS_BAD_REQUEST);
		}
		try {
			$lines = $this->lookup->of($documentId);
		} catch (\Throwable $exception) {
			return new JSONResponse(['message' => RunError::of($exception)->translated($this->l10n)], Http::STATUS_BAD_GATEWAY);
		}

		return new JSONResponse([
			'document' => $documentId,
			'url' => $this->lookup->url($documentId),
			'lines' => array_map(fn (DocumentLine $line): array => $line->translated($this->l10n), $lines),
		]);
	}
}
