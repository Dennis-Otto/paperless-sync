<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

/**
 * A saved view of Paperless: its ID, which a rename leaves as it is, its name, and the rules by
 * which the page of Paperless filters the documents, each a number and a value, which
 * SavedViewQuery turns into a request.
 */
final class SavedView {
	/**
	 * @param list<array{type: int, value: string|null}> $rules
	 * @param string $version the version of Paperless-ngx that gave the view, or '' when it didn't say: 3.x searches where 2.x filters
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly array $rules = [],
		public readonly string $version = '',
	) {
	}
}
