<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Controller;

use OCA\PaperlessSync\Service\DocumentLookup;
use OCA\PaperlessSync\Service\FolderInfo;
use OCA\PaperlessSync\Service\MissingDocument;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The note above the list of Files in a folder of the app, for every user of Files: which folders
 * have one for the user who asks, never for another, and which kinds of it they hid.
 *
 * @psalm-import-type Folder from FolderInfo
 * @psalm-import-type Kind from FolderInfo
 */
final class FolderInfoController extends Controller {
	/** The clicks of a user in a minute at most, on the buttons that hide a note and bring it back. */
	public const RATE_LIMIT = 30;
	public const RATE_PERIOD = 60;
	/** The documents that a user may ask for in RATE_PERIOD, each of which may read Paperless. */
	public const LOOKUP_LIMIT = 10;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		string $appName,
		IRequest $request,
		private FolderInfo $folderInfo,
		private MissingDocument $missingDocument,
		private IUserSession $userSession,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The folders of the app that the user sees, with what the note needs to say about them.
	 *
	 * @return JSONResponse<Http::STATUS_OK, array{folders: list<Folder>, lastSuccess: int, nextRun: int|null, dismissed: list<Kind>, stopped?: bool, waits?: bool, leaves?: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, array{}, array{}>
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/folder-info')]
	public function show(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse($this->folderInfo->of($user->getUID()));
	}

	/**
	 * Why the document of $id, as people have it, such as 123 or P123, isn't there, and where its copy
	 * is when the user sees one (MissingDocument), in the language of the user. Only whoever sees the
	 * archive may ask, as the note above it does.
	 *
	 * @return JSONResponse<Http::STATUS_OK, array{message: string, file: array{id: int, path: string}|null}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, array{}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN, array{}, array{}>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::LOOKUP_LIMIT, period: self::RATE_PERIOD)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/missing-document')]
	public function missing(string $id = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		if (!in_array(FolderInfo::ARCHIVE, array_column($this->folderInfo->of($user->getUID())['folders'], 'kind'), true)) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}
		$documentId = DocumentLookup::id($id);
		if ($documentId === null) {
			return new JSONResponse(['message' => $this->l10n->t('Enter the number of the document in Paperless, such as 123, or its address there.')], Http::STATUS_BAD_REQUEST);
		}
		$found = $this->missingDocument->of($user->getUID(), $documentId);

		return new JSONResponse(['message' => $found['answer']->translated($this->l10n), 'file' => $found['file']]);
	}

	/**
	 * Hides a kind of the note for the user, or with $dismissed false brings it back.
	 *
	 * @return JSONResponse<Http::STATUS_OK, array{kind: Kind, dismissed: bool}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, array{}, array{}>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::RATE_LIMIT, period: self::RATE_PERIOD)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/folder-info/dismissed')]
	public function dismiss(string $kind = '', bool $dismissed = true): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		if (!in_array($kind, FolderInfo::KINDS, true)) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		$this->folderInfo->dismiss($user->getUID(), $kind, $dismissed);

		return new JSONResponse(['kind' => $kind, 'dismissed' => $dismissed]);
	}
}
