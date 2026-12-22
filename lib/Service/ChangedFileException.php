<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use RuntimeException;

/**
 * The content of a file is another one than the app looked for in Paperless right before: someone
 * saved the file meanwhile, or its storage gave only a part of it. Nothing went to Paperless, so
 * the file waits for its next attempt, which looks at its content anew.
 */
final class ChangedFileException extends RuntimeException {
	public function __construct() {
		parent::__construct('The file changed while it was read, or its storage gave only a part of it, so it did not go to Paperless');
	}
}
