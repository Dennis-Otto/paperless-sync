<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

/**
 * What the list of tasks of Paperless says about an upload that it split by its barcodes, read in
 * one request: the tasks of its parts, the first part first; the name of the file of every task of
 * consumption that the list holds, as Paperless cleaned it, by the task, so that the name of
 * another upload of the app counts as Paperless gave it, and not as the app would clean it; and
 * the end of the task of the upload.
 */
final class SplitUpload {
	/**
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts the tasks of the parts
	 * @param array<string, string> $names the name of the file of each task of the list, by the task
	 * @param int|null $done the end of the task of the upload, as a Unix time by the clock of
	 *                       Paperless, or null when Paperless doesn't name it
	 */
	public function __construct(
		public readonly array $parts = [],
		public readonly array $names = [],
		public readonly ?int $done = null,
	) {
	}
}
