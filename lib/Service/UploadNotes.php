<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The notes of the uploads of the app. Paperless names the parts of an upload that it split by
 * its barcodes by their name and their time alone: tasks of the account named
 * <stem>_document_<n>.pdf that it created while the task of the upload ran. A task of another
 * upload of the account with such a name would pass as a part, so the app keeps a note of every
 * upload that it makes, in single ownership too, also of a user who gets no record, as the target
 * user, a user without a user of Paperless and the user of the account: the user of Nextcloud,
 * the name of the file as cleaned() keeps it, the time right before the upload, and its task once
 * Paperless names it. A note without a task is an upload whose answer never came, or one whose
 * answer the app has not saved yet.
 *
 * UploadSettlement takes no task of a note as a part, and counts the parts of a noted upload that
 * Paperless split as that upload's own when Paperless gave the file of its task the stem of the
 * parts: it reads that name from Paperless's list of tasks, never from the note. When such a task
 * ended otherwise than with a split or a document, or Paperless no longer lists it, every part
 * counts as that upload's, as Paperless may have queued parts before the task failed. Paperless
 * cleans a name further than the app can for sure, so a note without a task compares its name on
 * the safe side, and leaves the parts of a split upload of its time untold when its file may have
 * become one of them (mayName()), or when Paperless may have given its file the stem of the parts
 * (mayStem()) and split it: then its task counts as a noted one when Paperless lists a task that
 * may be it, and otherwise every part counts as its upload's. A task of the account with the stem
 * of the parts that no note names counts by its own times as well, so a note that ended, or went
 * with its deleted user, takes nothing from a split whose task Paperless still lists. A note holds
 * no document of the account: the holds stay with the records of UploadRecords, and a record that
 * held its parts once keeps them held until it ends. Each note ends UploadRecords::FOLLOW after its
 * upload, and not before the records that started within that time have ended (end()).
 *
 * A single file of the account named like a part, which no note names, as an upload of another
 * client or of a user whom Nextcloud deleted with their notes, gets no owner from the split all
 * the same: its document keeps its own original name, which UploadSettlement compares with the
 * name of the split upload (fileName()).
 */
final class UploadNotes {
	/**
	 * The words that Windows reserves for a name, in capitals, as pathvalidate 3.3.1 of
	 * Paperless-ngx 2.x and 3.x lists them for every platform; its colon of macOS is left out, as no
	 * name keeps a colon (cleaned()).
	 */
	private const RESERVED = [
		'CON', 'PRN', 'AUX', 'CLOCK$', 'NUL',
		'COM0', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', "COM\u{00B9}", "COM\u{00B2}", "COM\u{00B3}",
		'LPT0', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9', "LPT\u{00B9}", "LPT\u{00B2}", "LPT\u{00B3}",
	];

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
	 * Ends the notes that no record can count any more, in each scheduled run of either ownership:
	 * those of uploads UploadRecords::FOLLOW before now, or before the start of the oldest record
	 * that has not ended, when that is older, so that a note counts for as long as a record of its
	 * time is open, also one whose task waited long in the queue of Paperless. Every note ends, at
	 * the latest twice UploadRecords::FOLLOW after its upload.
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
	 * The name of the file that Paperless writes for an upload whose document has $original as its
	 * original name, which names the task of that upload: PostDocumentView of Paperless-ngx 2.x and
	 * 3.x keeps the name that Django's parser gave the file, composed to NFC on 3.x, as the original
	 * name of the document, and of the document of each part once it splits the upload by its
	 * barcodes, and names its file, and so its task, with pathvalidate.sanitize_filename() of that
	 * name: without the characters of cleaned(), cut to 255 bytes of UTF-8, and then with "_" after
	 * every occurrence of its text before the first dot when that text is a word that Windows
	 * reserves, or else without spaces at its ends and dots at its end, unless it is a dot or two.
	 * tests/e2e/contract.py checks both names of the parts and of a single file on both lines.
	 */
	public static function fileName(string $original): string {
		$name = mb_strcut((string)preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/', '', $original), 0, 255, 'UTF-8');
		$root = in_array($name, ['.', '..'], true) || str_starts_with($name, '...') ? $name : (preg_match('/^[^.]+/', $name, $match) === 1 ? $match[0] : '');
		if (in_array(mb_strtoupper($root, 'UTF-8'), self::RESERVED, true)) {
			return str_replace($root, $root . '_', $name);
		}
		if (in_array($name, ['.', '..'], true)) {
			return $name;
		}
		$trimmed = trim($name, ' ');

		return in_array($trimmed, ['.', '..'], true) ? $trimmed : rtrim($trimmed, ' .');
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
	 * A letter or a digit of the noted name that not every Python of Paperless knows may be gone,
	 * as Paperless drops what its Python doesn't count as printable (known()). Without the
	 * extension intl, a letter that isn't one of ASCII, or one with marks, counts as any such
	 * letters.
	 *
	 * Paperless gets the name that the app sends, without quotation marks
	 * (PaperlessApiService::postDocument()), so the cuts of a name at a quotation mark that
	 * Django's parser of the header of the upload would make don't happen. What stays is the cut of
	 * pathvalidate at 255 bytes, after HTML entities grew in Django: this comparison misses a name
	 * that the cut makes the name of a part only when that name of a part is itself 254 or 255
	 * bytes long.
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

	/**
	 * Whether Paperless may have given the file of a note the stem $stem, which it names the parts
	 * of a split upload after, where $noted is the name that the note keeps: on the safe side, as
	 * mayName() compares. The stem is the name that Paperless made of the file up to its last dot,
	 * which is a dot of the noted name or an HTML entity of it that becomes one, unless Paperless
	 * dropped every character after the dot; so the text of the noted name before each of its dots
	 * and each of its entities counts, and so does the whole name, without a dot.
	 *
	 * @param bool|null $decompose whether to take the marks off the letters, by default when the extension intl is there
	 */
	public static function mayStem(string $noted, string $stem, ?bool $decompose = null): bool {
		preg_match_all('/[.&]/', $noted, $matches, PREG_OFFSET_CAPTURE);
		foreach ([...array_column($matches[0], 1), strlen($noted)] as $end) {
			if (self::mayName(substr($noted, 0, $end), $stem, $decompose)) {
				return true;
			}
		}

		return false;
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
