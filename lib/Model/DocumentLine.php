<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

use OCP\IL10N;

/**
 * One line of what DocumentLookup finds out about a document: a copy that is as it should be, a
 * change that the next run makes or a setting that keeps the document out, or an error.
 */
final class DocumentLine {
	public const FINE = 'passed';
	public const NOTE = 'warning';
	public const ERROR = 'failed';

	/**
	 * @param self::* $status
	 * @param RunError $text what the line says, whose setting is the one that decides it, or '' for none
	 */
	public function __construct(
		public readonly string $status,
		public readonly RunError $text,
	) {
	}

	/** @return array{status: string, message: string, setting: string} the line in the language of the reader */
	public function translated(IL10N $l10n): array {
		return ['status' => $this->status, 'message' => $this->text->translated($l10n), 'setting' => $this->text->setting];
	}
}
