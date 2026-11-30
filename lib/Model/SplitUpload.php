<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

/**
 * What the list of tasks of Paperless says about an upload that it split by its barcodes: the
 * tasks of its parts, the first part first, whose number the report names. The parts get no owner
 * from the app, as WaitingDocuments explains.
 */
final class SplitUpload {
	/**
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts the tasks of the parts
	 */
	public function __construct(
		public readonly array $parts = [],
	) {
	}
}
