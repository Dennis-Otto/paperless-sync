<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model\Plan;

/**
 * Paperless imported a file of the inbox. A file that changed since its upload, whose new content
 * Paperless doesn't have, goes up again in the next run.
 */
final class ImportSucceeded implements ImportAction {
	/**
	 * @param int|null $document the new document, when Paperless names it
	 * @param bool $uploaded whether the task of the upload named the document, which the upload created, rather than a search found a document with the content of the file, which may be another one's
	 * @param bool $lostUpload whether the search found the user's own upload whose answer never came, which the account of the app still owns, so that it gets its owner as the upload's document does
	 * @param bool $split whether Paperless split the upload by its barcodes, which names no document: in per-user ownership, the documents of its parts wait for their owner, and the record of the upload reports the split
	 */
	public function __construct(
		public readonly ImportContext $context,
		public readonly string $etag,
		public readonly bool $sameContent,
		public readonly ?int $document,
		public readonly bool $uploaded,
		public readonly bool $lostUpload = false,
		public readonly bool $split = false,
	) {
	}
}
