<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\PerUserScope;

/**
 * The notes of the uploads of per-user ownership. Paperless names the parts of an upload that it
 * split by its barcodes by their name and their time alone: tasks of the account named
 * <stem>_document_<n>.pdf that it created while the task of the upload ran. A task of another
 * upload of the account with such a name would pass as a part, so the app keeps a note of every
 * upload that it makes in per-user ownership, also of a user who gets no record, as the target
 * user, a user without a user of Paperless and the user of the account: the user of Nextcloud,
 * the name of the file as cleaned() keeps it, the time right before the upload, and its task once
 * Paperless names it. A note without a task is an upload whose answer never came, or one whose
 * answer the app has not saved yet.
 *
 * UploadSettlement takes no task of a note as a part, and counts the parts of a noted upload that
 * Paperless split as that upload's own when Paperless gave the file of its task the stem of the
 * parts: it reads that name from Paperless's list of tasks, never from the note. Paperless cleans
 * a name further than the app can for sure, so a note without a task compares its name on the
 * safe side with mayName(), and leaves the parts of a split upload of its time untold when its
 * file may have become one of them. A note holds no document of the account: the holds stay with
 * the records of UploadRecords. Each note ends UploadRecords::FOLLOW after its upload, when no
 * split upload can list its task any more, as the record of a split upload ends then too.
 *
 * An upload of the account by another client has no note, so such a file, named like a part and
 * uploaded while Paperless works on the split upload, still counts as a part.
 */
final class UploadNotes {
	/**
	 * Saves the note of an upload of per-user ownership right before it, without a task, so that
	 * an answer that never comes, and the moment between the task that Paperless creates and the
	 * answer, are noted as well. Single ownership notes nothing.
	 */
	public static function begin(SyncStateRepositoryInterface $state, ?PerUserScope $scope, string $name, int $now): void {
		if ($scope !== null) {
			$state->addUploadNote($scope->user, self::cleaned($name), $now);
		}
	}

	/** Paperless named the task of the upload, which the note keeps from now on. */
	public static function started(SyncStateRepositoryInterface $state, ?PerUserScope $scope, string $name, string $taskId): void {
		if ($scope !== null) {
			$state->nameUploadNoteTask($scope->user, self::cleaned($name), $taskId);
		}
	}

	/** Paperless refused the file, so the upload created no task, and its note ends. */
	public static function refused(SyncStateRepositoryInterface $state, ?PerUserScope $scope, string $name): void {
		if ($scope !== null) {
			$state->deleteUploadNote($scope->user, self::cleaned($name));
		}
	}

	/**
	 * The name of a file as a note keeps it, which names the note in each of its steps: without
	 * the characters that pathvalidate.sanitize_filename removes for every platform in
	 * PostDocumentView of Paperless-ngx, those that a name may not have on Windows or POSIX, the
	 * control characters among them, and without spaces at the start and spaces and dots at the
	 * end. Paperless cleans many names alike, but not all: mayName() says which names Paperless
	 * may make of this one.
	 */
	public static function cleaned(string $name): string {
		$name = (string)preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/', '', $name);

		return rtrim(ltrim($name, ' '), ' .');
	}

	/**
	 * Whether Paperless may have named the file of a note as $name, where $noted is the name that
	 * the note keeps: on the safe side, as the note can't read Paperless's name of an upload whose
	 * answer never came. Paperless-ngx 2.x and 3.x clean a name in these steps: Django's
	 * MultiPartParser.sanitize_file_name() replaces HTML entities, also those without their
	 * semicolon, such as "&not" in "&notes", keeps what follows the last slash or backslash, and
	 * drops every character that Python doesn't count as printable, such as a no-break space, a
	 * zero-width space or a soft hyphen; 3.x then composes the name to NFC; and
	 * pathvalidate.sanitize_filename() drops the characters of cleaned(), adds "_" to every
	 * occurrence of a word that Windows reserves when the name starts with it before its first
	 * dot, such as "con.scan.pdf" to "con_.scan.pdf", and trims the name.
	 *
	 * None of these steps changes a letter or a digit in its form without marks, except where an
	 * HTML entity stands, so both names are compared by those alone (key()): each without marks,
	 * which needs the extension intl, and the noted name with each HTML entity as up to three
	 * letters or digits followed by any end of the entity, or as the start of the name, after a
	 * slash that the entity may be. Names that differ only in other characters count as the same.
	 * Without the extension intl, a letter that isn't one of ASCII, or one with marks, counts as
	 * any such letters.
	 *
	 * @param bool|null $decompose whether to take the marks off the letters, by default when the extension intl is there
	 */
	public static function mayName(string $noted, string $name, ?bool $decompose = null): bool {
		$decompose ??= class_exists(\Normalizer::class, false);

		return preg_match(self::pattern($noted, $decompose), self::key($name, $decompose)) === 1;
	}

	/**
	 * The pattern of the keys of every name that Paperless may make of the noted name: the keys of
	 * its text between the HTML entities in their order, and for each entity what it may become.
	 * As an entity may become a slash, after which Paperless keeps the rest alone, everything up
	 * to each entity may be gone as well.
	 *
	 * @return non-empty-string
	 */
	private static function pattern(string $noted, bool $decompose): string {
		$pieces = preg_split('/(&[A-Za-z0-9#]*;?)/', $noted, -1, PREG_SPLIT_DELIM_CAPTURE);
		$pattern = '';
		// The text before each entity with the entity, and the text after the last one.
		foreach (array_chunk($pieces === false ? [$noted] : $pieces, 2) as $pair) {
			$key = self::key($pair[0], $decompose);
			if (!isset($pair[1])) {
				$pattern .= self::literal($key);
				continue;
			}
			// Without intl, a mark that the entity becomes may join the last letter before it.
			$text = $decompose ? self::literal($key) : self::literal(substr($key, 0, -1)) . '(?:' . preg_quote(substr($key, -1), '/') . '|\*)?';
			$pattern = '(?:' . $pattern . $text . '.{0,3})?' . self::ends($pair[1], $decompose);
		}

		return '/^' . $pattern . '$/Du';
	}

	/**
	 * The pattern of the keys of every end of the text of an HTML entity, which Paperless keeps
	 * after the up to two characters that the start of the entity becomes, the whole text and none
	 * of it included.
	 */
	private static function ends(string $entity, bool $decompose): string {
		$ends = '';
		foreach (str_split(self::key($entity, $decompose)) as $character) {
			$ends = '(?:' . $ends . $character . ')?';
		}

		return $ends;
	}

	/** The pattern of a key, in which "*", the letters of a key without intl, may also stand for none. */
	private static function literal(string $key): string {
		return str_replace('\*', '\*?', preg_quote($key, '/'));
	}

	/**
	 * The letters and digits of a name, each without its marks: in their decomposed form, which
	 * NFC on Paperless-ngx 3.x doesn't change. Without the extension intl, each run of letters
	 * that aren't ASCII or have marks counts as one "*", as the composed letters of NFC are none of
	 * ASCII, and the Kelvin sign, which NFC makes a K, as a K.
	 */
	private static function key(string $name, bool $decompose): string {
		$name = mb_scrub($name, 'UTF-8');
		if ($decompose) {
			// Normalizer comes with the extension intl, so there is nothing to autoload.
			/**
			 * @psalm-suppress InternalMethod
			 * @psalm-suppress MixedAssignment
			 */
			$decomposed = class_exists(\Normalizer::class, false) ? \Normalizer::normalize($name, \Normalizer::FORM_D) : $name;

			return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', is_string($decomposed) ? $decomposed : $name);
		}
		$name = (string)preg_replace('/[^\p{L}\p{N}\p{M}]+/u', '', str_replace("\u{212A}", 'K', $name));

		return (string)preg_replace('/(?:(?:[A-Za-z0-9]\p{M}|[^\x00-\x7F])\p{M}*)+/u', '*', $name);
	}

	/**
	 * The stem of the name of a file as Python's pathlib names it, which Paperless names the parts
	 * of a split upload after: the name without its last suffix, unless the name starts with its
	 * only dot or ends with one.
	 */
	public static function stem(string $name): string {
		$dot = strrpos($name, '.');

		return $dot !== false && $dot > 0 && $dot < strlen($name) - 1 ? substr($name, 0, $dot) : $name;
	}
}
