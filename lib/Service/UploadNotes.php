<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The notes of the uploads of the app. The app keeps a note of every upload that it makes, in
 * single ownership too, also of a user who gets no record, as the target user, a user without a
 * user of Paperless and the user of the account: the user of Nextcloud, the name of the file as
 * cleaned() keeps it, the time right before the upload, and its task once Paperless names it. A
 * note without a task is an upload whose answer never came, or one whose answer the app has not
 * saved yet.
 *
 * In per-user ownership, a note of a user whose user of Paperless isn't the account catches the
 * documents of the account whose original name may be the name of its file, as Paperless gives
 * the document of an upload, and of each part of an upload that it split by its barcodes, the
 * original name of the uploaded file: such a document waits until someone in Paperless gives it
 * its owner, as WaitingDocuments explains. Paperless cleans a name further than the app can for sure,
 * so the comparison is on the safe side (mayName()). Each note ends UploadRecords::FOLLOW after
 * its upload, and not before the records that started within that time have ended (end()); in
 * per-user ownership, only in a scheduled run that held what it catches with rows.
 */
final class UploadNotes {
	/**
	 * Saves the note of an upload of the user $user right before it, without a task, so that an
	 * answer that never comes, and the moment between the task that Paperless creates and the
	 * answer, are noted as well. Single ownership notes its uploads too, so that a split upload
	 * after a switch to per-user ownership counts them.
	 */
	public static function begin(SyncStateRepositoryInterface $state, string $user, string $name, int $now): void {
		$state->addUploadNote($user, self::cleaned($name), $now);
	}

	/** Paperless named the task of the upload, which the note keeps from now on. */
	public static function started(SyncStateRepositoryInterface $state, string $user, string $name, string $taskId): void {
		$state->nameUploadNoteTask($user, self::cleaned($name), $taskId);
	}

	/** Paperless refused the file, so the upload created no task, and its note ends. */
	public static function refused(SyncStateRepositoryInterface $state, string $user, string $name): void {
		$state->deleteUploadNote($user, self::cleaned($name));
	}

	/**
	 * Ends the notes that no record can count any more: those of uploads UploadRecords::FOLLOW
	 * before now, or before the start of the oldest record that has not ended, when that is older,
	 * so that a note counts for as long as a record of its time is open, also one whose task waited
	 * long in the queue of Paperless.
	 *
	 * Single ownership ends them at the start of each run that is no dry-run, and in each round of
	 * Send to Paperless (SendService::process()). Per-user ownership ends them only after the
	 * export of a scheduled run that is no dry-run, whose lists of the documents and of the trash
	 * are complete, in which no waiting upload held the documents of the account, and which listed
	 * no document without its owner field whose name a note may give (SyncService::syncUsers()): such
	 * a run held with a row every document of the account that a note catches, so each such
	 * document still waits once the note has ended (WaitingDocuments). While no such run comes, as
	 * while the export or scheduled synchronization is off, or Paperless doesn't name its account,
	 * the notes stay, and so does the hold of what they catch.
	 */
	public static function end(SyncStateRepositoryInterface $state, int $now): void {
		$oldest = $now;
		foreach ($state->allUploads() as $record) {
			if (!UploadRecords::ended($record, $now)) {
				$oldest = min($oldest, (int)($record['created_at'] ?? 0));
			}
		}
		$state->deleteUploadNotesUntil($oldest - UploadRecords::FOLLOW);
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
	 * Whether Paperless may have named the file of one of the notes as $name, where $patterns are the
	 * patterns() of the names that the notes keep: on the safe side, as a note can't read the name
	 * that Paperless gave the file, and a document that it may name waits for its owner
	 * (WaitingDocuments). Paperless-ngx 2.x and 3.x clean a name in these steps: Django's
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
	 * A letter or a digit of the noted name that not every Python of Paperless knows may be gone,
	 * as Paperless drops what its Python doesn't count as printable (known()). Without the
	 * extension intl, a letter that isn't one of ASCII, or one with marks, counts as any such
	 * letters.
	 *
	 * Paperless gets the name that the app sends, without quotation marks
	 * (PaperlessApiService::postDocument()), so the cuts of a name at a quotation mark that
	 * Django's parser of the header of the upload would make don't happen. What stays is the cut of
	 * pathvalidate at 255 bytes, which only the name of the file and the task has: WaitingDocuments
	 * compares the original name of a document, which Paperless keeps whole, so no cut hides a
	 * document from its note.
	 *
	 * @param list<non-empty-string> $patterns
	 * @param bool|null $decompose whether to take the marks off the letters, by default when the extension intl is there, as for patterns()
	 */
	public static function mayName(array $patterns, string $name, ?bool $decompose = null): bool {
		$key = self::key($name, $decompose ?? class_exists(\Normalizer::class, false));
		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $key) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The patterns of the names that notes keep, each once, which mayName() compares with the names of
	 * documents: a run compares every document of the account with every note, and most of the work
	 * is in the pattern of a note, which doesn't change.
	 *
	 * @param list<string> $notedNames
	 * @param bool|null $decompose as for mayName()
	 * @return list<non-empty-string>
	 */
	public static function patterns(array $notedNames, ?bool $decompose = null): array {
		$decompose ??= class_exists(\Normalizer::class, false);

		return array_map(static fn (string $noted): string => self::pattern($noted, $decompose), array_values(array_unique($notedNames)));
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

	/**
	 * The pattern of a key, in which "*", the letters of a key without intl, may also stand for
	 * none, and so may a letter or a digit that not every Python of Paperless knows (known()). A
	 * key holds letters, digits and "*" alone, so no other character of it needs a quote.
	 */
	private static function literal(string $key): string {
		$pattern = '';
		foreach (mb_str_split($key, 1, 'UTF-8') as $character) {
			$pattern .= match (true) {
				$character === '*' => '\*?',
				self::known($character) => $character,
				default => '(?:' . $character . ')?',
			};
		}

		return $pattern;
	}

	/**
	 * Whether every Python that Paperless-ngx supports counts a character as printable, so that
	 * Django's MultiPartParser.sanitize_file_name() keeps it: a character of ASCII, or one of
	 * Unicode 13.0, the version of Python 3.10, the oldest that Paperless-ngx 2.x runs on. Python
	 * drops a character that its Unicode doesn't assign, while the PCRE2 of PHP may count it as a
	 * letter or a digit already. Without the extension intl, which IntlChar comes with, or for a
	 * character that its ICU doesn't know, no character beyond ASCII counts as known.
	 */
	public static function known(string $character): bool {
		// IntlChar comes with the extension intl; no Unicode came between 13.0 and 14.0.
		$age = extension_loaded('intl') ? \IntlChar::charAge($character) : null;

		return strlen($character) === 1 || (is_array($age) && $age !== [0, 0, 0, 0] && $age[0] <= 13);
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
