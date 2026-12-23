<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Model;

/**
 * @psalm-type ReportEntry = array{type: string, document?: int, path?: string, target?: string, detail?: string, error?: RunError, values?: array<string, int|string>, user?: string}
 * @psalm-suppress PossiblyUnusedProperty
 */
final class SyncReport implements \JsonSerializable {
	/** The most lines of changes that the report lists; it counts those it leaves out in $omittedActions. */
	public const ACTION_LIMIT = 100;
	/** The most error messages that the report keeps; $errors counts them all. */
	public const ERROR_LIMIT = 50;

	/** The copy of a document is written anew, at its path. */
	public const TYPE_EXPORT = 'export';
	/** The copy of a document moves to its new path, without a download. */
	public const TYPE_MOVE = 'move';
	/** The copy of a document that got an excluded tag is removed. */
	public const TYPE_REMOVE_EXCLUDED = 'remove-excluded';
	/** The copy of a document that now belongs to another user of Nextcloud, in per-user ownership, is removed. */
	public const TYPE_REMOVE_REASSIGNED = 'remove-reassigned';
	/** The copy of a document in the trash of Paperless moves to the deleted folder. */
	public const TYPE_TRASH = 'trash';
	/** The copy of a document that is gone from Paperless moves to the deleted folder. */
	public const TYPE_MISSING = 'missing';
	/** The copy of a document is deleted for good. */
	public const TYPE_DELETE = 'delete';
	/** A document is gone from Paperless, and its copy waits for more scans without it. */
	public const TYPE_WAIT = 'wait';
	/** A file of the inbox goes to Paperless. */
	public const TYPE_UPLOAD = 'import';
	/** Paperless imported a file of the inbox. */
	public const TYPE_UPLOAD_SUCCEEDED = 'import-success';
	/** Paperless could not import a file of the inbox, which moves to the error folder. */
	public const TYPE_UPLOAD_FAILED = 'import-error';
	/** Paperless refused a file of the inbox, which waits there until it changes. */
	public const TYPE_UPLOAD_REJECTED = 'import-rejected';
	/** A file of the inbox of a type that never goes to Paperless, such as a video, which stays there. */
	public const TYPE_SET_ASIDE = 'import-set-aside';
	/** A tag that the run creates in Paperless, for the folder of a file of the inbox. */
	public const TYPE_NEW_TAG = 'new-tag';
	/** The tags of Nextcloud of a copy follow the tags of its document in Paperless. */
	public const TYPE_TAGS = 'tags';
	/** An error of a single document or file. */
	public const TYPE_ERROR = 'error';
	/** A notice: a list of Paperless came back incomplete, so no document counts as missing. */
	public const TYPE_SCAN_INCOMPLETE = 'scan-incomplete';
	/** A notice: Nextcloud cannot store files in the archive, so the run stopped its exports. */
	public const TYPE_EXPORT_STOPPED = 'export-stopped';
	/** A notice of a dry-run: documents went missing while the trash of Paperless lists none. */
	public const TYPE_TRASH_EMPTY = 'trash-empty';
	/** A notice: Paperless lacks tags of the inbox, so its files went to Paperless without them. */
	public const TYPE_TAGS_UNKNOWN = 'tags-unknown';
	/** A notice: folders of the inbox name a document type, a correspondent or a value of a custom field that Paperless lacks, so their files went to Paperless without it. */
	public const TYPE_FIELDS_UNKNOWN = 'fields-unknown';
	/** A notice: Nextcloud has tags with the names of tags of Paperless that the app did not make, so the copies don't get them. */
	public const TYPE_TAGS_TAKEN = 'tags-taken';
	/** A notice: Nextcloud let the run create no tag, so the copies get these tags with a later run. */
	public const TYPE_TAGS_NOT_CREATED = 'tags-not-created';
	/** A notice: files of the inbox are of types that never go to Paperless, and stay there. */
	public const TYPE_INBOX_SET_ASIDE = 'inbox-set-aside';
	/** A notice: storage paths of Paperless have templates that the archive can't follow, so their documents follow the path template. */
	public const TYPE_STORAGE_PATHS_UNSUPPORTED = 'storage-paths-unsupported';
	/** A notice: uploads of per-user ownership may still create their documents, so the documents of the account stay where they are. */
	public const TYPE_UPLOADS_WAITING = 'uploads-waiting';
	/** A notice: Paperless renamed a tag that the settings name, which works as before under its new name. */
	public const TYPE_TAG_RENAMED = 'tag-renamed';
	/** Paperless renamed a custom field that the archive path template names, and the template takes the new name. */
	public const TYPE_FIELD_RENAMED = 'field-renamed';
	/** A notice: Paperless renamed a user, who keeps the archive that they had, as the table of the users names them by the new name. */
	public const TYPE_USER_RENAMED = 'user-renamed';
	/** A notice: Paperless renamed the saved view that the archive mirrors, as before. */
	public const TYPE_VIEW_RENAMED = 'view-renamed';
	/** A notice: copies stay although the saved view doesn't show their documents, as its answer may not be complete. */
	public const TYPE_VIEW_COPIES_STAY = 'view-copies-stay';
	/** A notice: more copies leave an archive than the run removes, so the next runs go on. */
	public const TYPE_COPIES_GO = 'copies-go';
	/** A notice: Paperless has no tag of the names of excluded tags, which keep no document out. */
	public const TYPE_EXCLUDED_TAGS_MISSING = 'excluded-tags-missing';
	/** A notice: documents of the account of the app may come from uploads of a user, so no archive gets them until someone in Paperless gives them their owner. */
	public const TYPE_DOCUMENTS_WAITING = 'documents-waiting';
	/** A document of an upload that the account of the app no longer sees, since its user owns it in Paperless. */
	public const TYPE_IMPORT_HIDDEN = 'import-hidden';

	/**
	 * The priority of a line by its type, 1 the highest. A full report gives up its last line of
	 * the lowest priority for a line of a higher one, so that errors, deletions and moves to the
	 * deleted folder never hide behind exports, moves and imports, and no other line hides behind
	 * the files set aside, with which a folder of videos could fill every report; their notice stays.
	 */
	private const PRIORITIES = [
		self::TYPE_ERROR => 1,
		self::TYPE_DELETE => 2,
		self::TYPE_REMOVE_EXCLUDED => 2,
		self::TYPE_REMOVE_REASSIGNED => 2,
		self::TYPE_TRASH => 3,
		self::TYPE_MISSING => 3,
		self::TYPE_UPLOAD_FAILED => 4,
		self::TYPE_UPLOAD_REJECTED => 4,
		self::TYPE_SET_ASIDE => 6,
	];
	/** The priority of every other line: exports, moves, imports and documents that wait. */
	private const REGULAR = 5;
	/** The priority of a notice, which the report keeps past its limit and never gives up. */
	private const NOTICE = 0;
	/** The most files that the activity entry of a run names; it counts the others. */
	public const ACTIVITY_FILE_LIMIT = 5;
	/** A file of the inbox that Paperless imported. */
	public const IMPORTED = 'imported';
	/** A file of the inbox whose import failed in Paperless, now in the error folder. */
	public const IMPORT_FAILED = 'failed';
	/** A file of the inbox that Paperless refused, which waits in the inbox until it changes. */
	public const IMPORT_REJECTED = 'rejected';

	public int $activeDocuments = 0;
	public int $trashedDocuments = 0;
	public int $exported = 0;
	public int $moved = 0;
	public int $movedToTrash = 0;
	public int $permanentlyDeleted = 0;
	public int $removedExcluded = 0;
	/** The copies removed because their documents belong to another user of Nextcloud now, in per-user ownership. */
	public int $removedReassigned = 0;
	public int $importsSubmitted = 0;
	public int $importsSucceeded = 0;
	public int $importsFailed = 0;
	/** The files of the inbox of types that never go to Paperless, which stayed there. */
	public int $setAside = 0;
	public int $foldersPruned = 0;
	/** The copies whose tags of Nextcloud changed. */
	public int $tagged = 0;
	public int $unchanged = 0;
	public int $skipped = 0;
	/** Those of the skipped documents and files that a later run takes, as only the batch had no place for them. */
	public int $postponed = 0;
	public int $errors = 0;
	/** The lines of changes that the report leaves out, for want of room. */
	public int $omittedActions = 0;

	/** @var list<string> the lines of the changes, in English, as the log and the command line show them */
	public array $actions = [];
	/**
	 * The same changes, one for each line of $actions and in its order, for the settings page,
	 * which shows them in the language of its reader: the type of the change, the ID of the
	 * document in Paperless, the file in Nextcloud, relative to the home of the target user, the
	 * file in the error folder that a failed import went to, a detail, such as the reason of
	 * Paperless or an error message, the error itself, which the page translates, and the numbers
	 * of a notice or of a document that waits.
	 *
	 * @var list<ReportEntry>
	 */
	public array $entries = [];
	/** @var list<string> the first errors of the run, without the lines of its changes, in English */
	public array $errorMessages = [];
	/**
	 * The same errors, one for each of $errorMessages and in its order, with their texts and
	 * parameters, which the settings page translates into the language of its reader.
	 *
	 * @var list<RunError>
	 */
	public array $errorRecords = [];
	/**
	 * In per-user ownership, the counts of each user of Nextcloud whose archive the run reached, as
	 * counts() gives them, by the ID of the user; empty otherwise.
	 *
	 * @var array<string, array<string, int>>
	 */
	public array $users = [];

	/** @var list<int> the priority of each line of $actions */
	private array $priorities = [];
	private int $notices = 0;
	/** @var list<string> the first files that the run wrote or moved, which its activity entry names */
	private array $changedFiles = [];
	/** The files that the run wrote or moved, also those that its activity entry leaves out. */
	private int $changedFileCount = 0;
	/** @var list<array{outcome: self::IMPORT*, path: string, document: int|null, reason: string}> */
	private array $importResults = [];
	/** The documents that no archive gets in this run of per-user ownership, as their owner isn't clear yet. */
	private int $heldDocuments = 0;

	public function __construct(
		public readonly bool $dryRun,
		public readonly int $startedAt = 0,
		public int $completedAt = 0,
		/** Whether a dry-run used settings that were not saved, those of the settings page before a save. */
		public readonly bool $unsavedSettings = false,
	) {
	}

	/**
	 * A change of the copy of a document: an export, a move, the removal of an excluded copy, a
	 * move to the deleted folder or a deletion; $path is the file that the change concerns, at its
	 * new path after an export or a move.
	 *
	 * @param self::TYPE_EXPORT|self::TYPE_MOVE|self::TYPE_REMOVE_EXCLUDED|self::TYPE_REMOVE_REASSIGNED|self::TYPE_TRASH|self::TYPE_MISSING|self::TYPE_DELETE $type
	 */
	public function change(string $type, int $document, string $path): void {
		$this->action(strtoupper(str_replace('-', ' ', $type)) . " P{$document}: {$path}", ['type' => $type, 'document' => $document, 'path' => $path]);
	}

	/** A document that is gone from Paperless, whose copy at $path waits until $scans reaches $limit. */
	public function waiting(int $document, string $path, int $scans, int $limit): void {
		$this->action("WAIT P{$document}: missing run {$scans}/{$limit}", [
			'type' => self::TYPE_WAIT,
			'document' => $document,
			'path' => $path,
			'values' => ['scans' => $scans, 'limit' => $limit],
		]);
	}

	/**
	 * A file of the inbox that goes to Paperless, with the names of the tags that it gets there,
	 * whether its document is to have no owner, and its correspondent, its document type and the
	 * values of its custom fields, such as Project=House, if a folder names them.
	 *
	 * @param list<string> $tags
	 */
	public function upload(string $path, array $tags = [], bool $withoutOwner = false, string $correspondent = '', string $documentType = '', string $customFields = ''): void {
		$entry = ['type' => self::TYPE_UPLOAD, 'path' => $path];
		$given = array_filter(['tags' => implode(', ', $tags), 'documentType' => $documentType, 'correspondent' => $correspondent, 'customFields' => $customFields], static fn (string $value): bool => $value !== '');
		$values = $given + ($withoutOwner ? ['owner' => 'none'] : []);
		if ($values !== []) {
			$entry['values'] = $values;
		}
		$texts = [];
		foreach ($given as $key => $value) {
			$texts[] = (['documentType' => 'document type', 'customFields' => 'custom fields'][$key] ?? $key) . ": {$value}";
		}
		$this->action("IMPORT: {$path}" . ($texts !== [] ? ' (' . implode('; ', $texts) . ')' : '') . ($withoutOwner ? ', without an owner' : ''), $entry);
	}

	/** A tag that the run creates in Paperless, for the folder of a file of the inbox. */
	public function newTag(string $name): void {
		$this->action("NEW TAG: {$name}", ['type' => self::TYPE_NEW_TAG, 'detail' => $name]);
	}

	/**
	 * The tags of Nextcloud that the copy of a document at $path gets and loses, by their names, as
	 * its document in Paperless has them.
	 *
	 * @param list<string> $added
	 * @param list<string> $removed
	 */
	public function tags(int $document, string $path, array $added, array $removed): void {
		++$this->tagged;
		$changes = array_merge(
			array_map(static fn (string $name): string => '+' . $name, $added),
			array_map(static fn (string $name): string => '-' . $name, $removed),
		);
		$entry = ['type' => self::TYPE_TAGS, 'document' => $document, 'path' => $path];
		$values = array_filter(['added' => implode(', ', $added), 'removed' => implode(', ', $removed)], static fn (string $names): bool => $names !== '');
		if ($values !== []) {
			$entry['values'] = $values;
		}
		$this->action("TAGS P{$document}: " . implode(' ', $changes), $entry);
	}

	/**
	 * A file of the inbox that Paperless imported, as the document $document when Paperless names it,
	 * and whether its document, or each document of its parts, has no owner now.
	 */
	public function uploadSucceeded(string $path, ?int $document, bool $withoutOwner = false): void {
		$entry = ['type' => self::TYPE_UPLOAD_SUCCEEDED, 'path' => $path];
		if ($document !== null) {
			$entry['document'] = $document;
		}
		if ($withoutOwner) {
			$entry['values'] = ['owner' => 'none'];
		}
		$this->action("IMPORT SUCCESS: {$path}" . ($document !== null ? " -> P{$document}" : '') . ($withoutOwner ? ', without an owner' : ''), $entry);
	}

	/**
	 * A file that Paperless split by its barcodes into $parts documents, in per-user ownership, which
	 * stay with the account of the app until someone in Paperless gives them their owner; 0 while
	 * Paperless lists no part.
	 */
	public function uploadSplit(string $path, int $parts): void {
		$documents = $parts > 0 ? "{$parts} documents" : 'documents';
		$this->action("IMPORT SUCCESS: {$path}: split by its barcodes into {$documents}, which stay with the account of the app until someone in Paperless gives them their owner", ['type' => self::TYPE_UPLOAD_SUCCEEDED, 'path' => $path, 'values' => ['parts' => $parts]]);
	}

	/** A file of the inbox that Paperless could not import, for $reason, which moves to $destination in the error folder. */
	public function uploadFailed(string $path, string $destination, string $reason): void {
		$this->action("IMPORT ERROR: {$path} -> {$destination}", ['type' => self::TYPE_UPLOAD_FAILED, 'path' => $path, 'target' => $destination, 'detail' => $reason]);
	}

	/** A file of the inbox that Paperless refused, for $reason, which waits there until it changes. */
	public function uploadRejected(string $path, string $reason): void {
		$this->action("IMPORT REJECTED: {$path}: {$reason}", ['type' => self::TYPE_UPLOAD_REJECTED, 'path' => $path, 'detail' => $reason]);
	}

	/** A file of the inbox of the kind $kind, such as a video, which never goes to Paperless and stays there. */
	public function fileSetAside(string $path, string $kind): void {
		++$this->setAside;
		$this->action("IMPORT SET ASIDE: {$path}: {$kind}", ['type' => self::TYPE_SET_ASIDE, 'path' => $path, 'values' => ['kind' => $kind]]);
	}

	/**
	 * A line that the report keeps past the limit of its actions: a run that stopped its exports or
	 * counted no document as missing says so, also after a hundred other actions. $message is the
	 * line in English, $values the numbers and names that the settings page puts into its
	 * translation.
	 *
	 * @param self::TYPE_SCAN_INCOMPLETE|self::TYPE_EXPORT_STOPPED|self::TYPE_TRASH_EMPTY|self::TYPE_TAGS_UNKNOWN|self::TYPE_FIELDS_UNKNOWN|self::TYPE_TAGS_TAKEN|self::TYPE_TAGS_NOT_CREATED|self::TYPE_INBOX_SET_ASIDE|self::TYPE_STORAGE_PATHS_UNSUPPORTED|self::TYPE_UPLOADS_WAITING|self::TYPE_DOCUMENTS_WAITING|self::TYPE_TAG_RENAMED|self::TYPE_FIELD_RENAMED|self::TYPE_USER_RENAMED|self::TYPE_EXCLUDED_TAGS_MISSING|self::TYPE_VIEW_RENAMED|self::TYPE_VIEW_COPIES_STAY|self::TYPE_COPIES_GO|self::TYPE_IMPORT_HIDDEN $type
	 * @param array<string, int|string> $values
	 */
	public function notice(string $type, string $message, array $values = []): void {
		$entry = ['type' => $type];
		if ($values !== []) {
			$entry['values'] = $values;
		}
		$this->append($message, self::NOTICE, $entry);
		++$this->notices;
	}

	/**
	 * An error of a single document or file, with the ID of the document in Paperless or the path
	 * of the file where they are known. A text without its parameters stays as it is: plain().
	 */
	public function error(RunError|string $error, ?int $document = null, string $path = ''): void {
		$error = is_string($error) ? RunError::plain($error) : $error;
		$message = $error->message();
		++$this->errors;
		if (count($this->errorMessages) < self::ERROR_LIMIT) {
			$this->errorMessages[] = $message;
			$this->errorRecords[] = $error;
		}
		$entry = ['type' => self::TYPE_ERROR];
		if ($document !== null) {
			$entry['document'] = $document;
		}
		if ($path !== '') {
			$entry['path'] = $path;
		}
		$entry['detail'] = $message;
		// A plain error is its detail.
		if ($error->translatable) {
			$entry['error'] = $error;
		}
		$this->action('ERROR: ' . $message, $entry);
	}

	/**
	 * A file that the run wrote or moved, for its entry in the activity stream, which names the first
	 * files of a run and counts the others. A dry-run changes no file.
	 */
	public function changedFile(string $path): void {
		if ($this->dryRun) {
			return;
		}
		++$this->changedFileCount;
		if (count($this->changedFiles) < self::ACTIVITY_FILE_LIMIT) {
			$this->changedFiles[] = $path;
		}
	}

	/**
	 * The result of the import of a file of the inbox, for its own entry in the activity stream: the
	 * path of the file, in the error folder after a failure, the ID of its new document in Paperless,
	 * when Paperless names it, and the reason of a failure or a refusal.
	 *
	 * @param self::IMPORT* $outcome
	 */
	public function importResult(string $outcome, string $path, ?int $document = null, string $reason = ''): void {
		if (!$this->dryRun) {
			$this->importResults[] = ['outcome' => $outcome, 'path' => $path, 'document' => $document, 'reason' => $reason];
		}
	}

	/** A document that no archive gets in this run of per-user ownership, as its owner isn't clear yet: its copies stay where they are. */
	public function documentHeld(): void {
		++$this->heldDocuments;
	}

	public function heldDocuments(): int {
		return $this->heldDocuments;
	}

	/**
	 * Paperless renamed a tag that the settings, a folder of the inbox or the tags of Nextcloud name,
	 * which works as before. $message says what of it takes the new name.
	 *
	 * @param string $setting the key of the setting that the tag belongs to, such as excluded_tags
	 * @param bool $named whether the setting can name the tag by its new name
	 */
	public function tagRenamed(string $setting, string $from, string $to, string $message, bool $named = true): void {
		$this->notice(self::TYPE_TAG_RENAMED, "TAG RENAMED: Paperless renamed the tag {$from} to {$to}, {$message}", ['setting' => $setting, 'from' => $from, 'to' => $to, 'named' => $named ? 1 : 0]);
	}

	/**
	 * Takes in the report of the archive of one user of Nextcloud in per-user ownership: its counts,
	 * also those for the user, its lines of changes and its errors, each with the user, by the
	 * rules of the lines of this report. The files that it changed and the results of its imports
	 * stay with it, for the activity stream and the notifications of that user alone.
	 */
	public function absorb(self $user, string $userId): void {
		$this->users[$userId] = $user->counts();
		$this->exported += $user->exported;
		$this->moved += $user->moved;
		$this->movedToTrash += $user->movedToTrash;
		$this->permanentlyDeleted += $user->permanentlyDeleted;
		$this->removedExcluded += $user->removedExcluded;
		$this->removedReassigned += $user->removedReassigned;
		$this->importsSubmitted += $user->importsSubmitted;
		$this->importsSucceeded += $user->importsSucceeded;
		$this->importsFailed += $user->importsFailed;
		$this->setAside += $user->setAside;
		$this->foldersPruned += $user->foldersPruned;
		$this->tagged += $user->tagged;
		$this->unchanged += $user->unchanged;
		$this->skipped += $user->skipped;
		$this->postponed += $user->postponed;
		$this->errors += $user->errors;
		$this->omittedActions += $user->omittedActions;
		foreach ($user->actions as $index => $line) {
			$entry = $user->entries[$index] + ['user' => $userId];
			$line = "[{$userId}] {$line}";
			if ($user->priorities[$index] === self::NOTICE) {
				$this->append($line, self::NOTICE, $entry);
				++$this->notices;
			} else {
				$this->action($line, $entry);
			}
		}
		foreach ($user->errorMessages as $index => $message) {
			if (count($this->errorMessages) < self::ERROR_LIMIT) {
				$error = new RunError('[%1$s] %2$s', [$userId, $user->errorRecords[$index] ?? RunError::plain($message)]);
				$this->errorMessages[] = $error->message();
				$this->errorRecords[] = $error;
			}
		}
	}

	/**
	 * The counts of the changes of the report, and of the documents that stayed as they were or were skipped, by their keys.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		return [
			'exported' => $this->exported,
			'moved' => $this->moved,
			'movedToTrash' => $this->movedToTrash,
			'permanentlyDeleted' => $this->permanentlyDeleted,
			'removedExcluded' => $this->removedExcluded,
			'removedReassigned' => $this->removedReassigned,
			'importsSubmitted' => $this->importsSubmitted,
			'importsSucceeded' => $this->importsSucceeded,
			'importsFailed' => $this->importsFailed,
			'setAside' => $this->setAside,
			'foldersPruned' => $this->foldersPruned,
			'tagged' => $this->tagged,
			'unchanged' => $this->unchanged,
			'skipped' => $this->skipped,
			'postponed' => $this->postponed,
			'errors' => $this->errors,
		];
	}

	/** How many copies the run wrote, moved or removed, and how many files of the inbox it sent. */
	public function changes(): int {
		return $this->exported + $this->moved + $this->movedToTrash + $this->permanentlyDeleted + $this->removedExcluded + $this->removedReassigned + $this->importsSubmitted;
	}

	/** A document or a file that the run leaves as it is, for good or, with $postponed, for a later run. */
	public function skipped(bool $postponed): void {
		++$this->skipped;
		$this->postponed += $postponed ? 1 : 0;
	}

	/** @return list<string> */
	public function changedFiles(): array {
		return $this->changedFiles;
	}

	public function changedFileCount(): int {
		return $this->changedFileCount;
	}

	/** @return list<array{outcome: self::IMPORT*, path: string, document: int|null, reason: string}> */
	public function importResults(): array {
		return $this->importResults;
	}

	/** @return array<string, bool|int|list<string>|list<RunError>|list<ReportEntry>|array<string, array<string, int>>> */
	public function jsonSerialize(): array {
		$data = get_object_vars($this);
		unset($data['priorities'], $data['notices'], $data['changedFiles'], $data['changedFileCount'], $data['importResults'], $data['heldDocuments']);
		// Only per-user ownership has counts for each user.
		if ($this->users === []) {
			unset($data['users']);
		}

		/** @var array<string, bool|int|list<string>|list<RunError>|list<ReportEntry>|array<string, array<string, int>>> $data */
		return $data;
	}

	/** @return array<string, bool|int> */
	public function summary(): array {
		$data = $this->jsonSerialize();
		unset($data['actions'], $data['entries'], $data['errorMessages'], $data['errorRecords'], $data['users']);

		/** @var array<string, bool|int> $data */
		return $data;
	}

	/**
	 * A line and its entry. In a full report, the line takes the place of the last line of the
	 * lowest priority, when that is lower than its own, and the report counts the line that it
	 * leaves out.
	 *
	 * @param ReportEntry $entry
	 */
	private function action(string $message, array $entry): void {
		$priority = self::PRIORITIES[$entry['type']] ?? self::REGULAR;
		if (count($this->actions) - $this->notices < self::ACTION_LIMIT) {
			$this->append($message, $priority, $entry);
			return;
		}
		++$this->omittedActions;
		$replaced = null;
		$lowest = $priority;
		foreach ($this->priorities as $index => $candidate) {
			if ($candidate > $priority && $candidate >= $lowest) {
				$replaced = $index;
				$lowest = $candidate;
			}
		}
		if ($replaced !== null) {
			array_splice($this->actions, $replaced, 1);
			array_splice($this->entries, $replaced, 1);
			array_splice($this->priorities, $replaced, 1);
			$this->append($message, $priority, $entry);
		}
	}

	/** @param ReportEntry $entry */
	private function append(string $message, int $priority, array $entry): void {
		$this->actions[] = $message;
		$this->entries[] = $entry;
		$this->priorities[] = $priority;
	}
}
