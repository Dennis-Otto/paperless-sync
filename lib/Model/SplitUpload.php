<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

/**
 * What the list of tasks of Paperless says about an upload that it split by its barcodes, read in
 * one request: the tasks of its parts, the first part first; the name of the file of the task of
 * the upload, which the original name of the document of each part gives once Paperless cleans it
 * (UploadNotes::fileName()); the name of the file of every task of consumption that the list
 * holds, as Paperless cleaned it, by the task, so that the name of another upload of the app
 * counts as Paperless gave it, and not as the app would clean it; the
 * start and the end of the task of the upload; and the start and the end of every task of the
 * owner of that task, the account, so that a task that ended without a split counts only when it
 * ran while the task of the upload ran, when Paperless queued its parts.
 */
final class SplitUpload {
	/**
	 * @param list<array{taskId: string, fileName: string, part: int}> $parts the tasks of the parts
	 * @param array<string, string> $names the name of the file of each task of the list, by the task
	 * @param int|null $done the end of the task of the upload, as a Unix time by the clock of
	 *                       Paperless, or null when Paperless doesn't name it
	 * @param int|null $created the start of the task of the upload, when Paperless created it, as a
	 *                          Unix time by the clock of Paperless, or null when it doesn't name it
	 * @param array<string, array{int|null, int|null}> $times when Paperless created and when it
	 *                                                        ended each task of the owner of the
	 *                                                        task of the upload, by the task, as
	 *                                                        Unix times by its clock, null for a
	 *                                                        time that it doesn't name
	 * @param string $fileName the name of the file of the task of the upload, as Paperless names
	 *                         it, '' for an upload without parts
	 */
	public function __construct(
		public readonly array $parts = [],
		public readonly array $names = [],
		public readonly ?int $done = null,
		public readonly ?int $created = null,
		public readonly array $times = [],
		public readonly string $fileName = '',
	) {
	}
}
