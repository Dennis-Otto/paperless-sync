<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\PerUserScope;
use OCA\PaperlessSync\Model\Plan\ForgetImport;
use OCA\PaperlessSync\Model\Plan\ImportAction;
use OCA\PaperlessSync\Model\Plan\ImportCheckFailed;
use OCA\PaperlessSync\Model\Plan\ImportContext;
use OCA\PaperlessSync\Model\Plan\ImportFailed;
use OCA\PaperlessSync\Model\Plan\ImportSucceeded;
use OCA\PaperlessSync\Model\Plan\MoveImport;
use OCA\PaperlessSync\Model\Plan\RetryUnfinished;
use OCA\PaperlessSync\Model\Plan\SetAside;
use OCA\PaperlessSync\Model\Plan\Skipped;
use OCA\PaperlessSync\Model\Plan\Unchanged;
use OCA\PaperlessSync\Model\Plan\Upload;
use OCA\PaperlessSync\Model\SyncConfig;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * What a run does with the files of the inbox, the same in a dry-run and in a run: first how the
 * uploads of earlier runs ended, by the tasks of Paperless, then which files go to Paperless, and
 * which stay aside for their type, however many of each there are. It reads Paperless, the inbox
 * and the states of the uploads, but it changes none of them: it reaches the inbox through
 * TargetFiles, which can't write, and ImportExecutor applies its plan, or reports it in a dry-run.
 *
 * The state of an upload follows its file by the ID of the file, when the file is renamed or moved
 * inside the inbox, so that its upload goes on instead of starting again at the new path.
 *
 * The plan is lazy, as that of the export: it plans each upload once the executor has applied
 * the one before, so that it sees the batch as it stands, and after a failure that may pass, such
 * as a Paperless that is down, the other files wait for the next run.
 */
final class ImportPlanner {
	/** The statuses of a task of Paperless that imported its file. */
	public const TASK_SUCCEEDED = ['SUCCESS', 'SUCCEEDED'];
	/** The statuses of a task that ended without a document; Paperless-ngx 3.x revokes a task that it cancels. */
	public const TASK_FAILED = ['FAILURE', 'FAILED', 'ERROR', 'REVOKED'];
	/** How long after its upload a task that Paperless has not finished, or doesn't list, may take, in seconds. */
	public const TASK_TIMEOUT = 86400;
	/**
	 * The seconds after which a failed question for a task means that Paperless hangs: the client
	 * waits for up to a minute, while an answer with an error comes at once.
	 */
	private const PATIENCE = 30;
	/**
	 * The longest name of a file of the error folder, in bytes: its .error.txt is 10 bytes longer,
	 * and the temporary file of the write of that text another 33 (NextcloudStorageService::write()),
	 * while a file system takes names of 255 bytes, and Nextcloud of 250 characters. A Chinese
	 * character has three bytes, so that 70 of them are longer than 207.
	 */
	private const MAX_ERROR_NAME_BYTES = 207;
	/** The longest extension that a name keeps when it is cut, in bytes, with its dot. */
	private const MAX_EXTENSION_BYTES = 20;

	/** @var array<string, true> the places in the error folder that this plan gave out: a dry-run moves nothing, so that storage doesn't know them */
	private array $errorPaths = [];
	/** Whether Paperless left the question for a task without an answer, which leaves the other tasks for a later run. */
	private bool $hangs = false;

	/**
	 * @param \Closure(): void $heartbeat the sign of life of the run, for each upload that the plan looks at and each file that it may upload
	 * @param PerUserScope|null $scope whose inbox it is in per-user ownership, or null in single ownership
	 */
	public function __construct(
		private SyncConfig $config,
		private SyncStateRepositoryInterface $state,
		private SyncBatch $batch,
		private TargetFiles $files,
		private PaperlessClientInterface $paperless,
		private ITimeFactory $clock,
		private string $inboxRoot,
		private string $errorRoot,
		private \Closure $heartbeat,
		private ?PerUserScope $scope = null,
	) {
	}

	/** @return \Generator<int, ImportAction, mixed, void> */
	public function plan(): \Generator {
		$byPath = [];
		foreach ($this->files->list($this->inboxRoot, $this->config->recursiveInbox) as $file) {
			$byPath[$file['path']] = $file;
		}
		/** @var array<string, int> $attempts the failed uploads of each file whose next attempt is due */
		$attempts = [];
		$now = $this->clock->getTime();
		$imports = $this->state->allImports($this->config->targetUser);
		$moved = $this->movedFiles($byPath, $imports);

		foreach ($imports as $pending) {
			$path = (string)($pending['path'] ?? '');
			$file = $byPath[$path] ?? null;
			$fileId = (int)($pending['file_id'] ?? 0);
			if ($file === null && isset($moved[$fileId]) && ($pending['status'] ?? '') !== 'rejected') {
				// The file was renamed or moved inside the inbox, or one of its folders was: its upload
				// goes on at its new path instead of starting again there. A file that Paperless refused
				// gets a new chance, as with a change, since its new name may be one that Paperless takes.
				yield new MoveImport($path, $moved[$fileId]);
				$path = $moved[$fileId];
				unset($moved[$fileId]);
				$pending['path'] = $path;
				$file = $byPath[$path];
			}
			if ($file === null) {
				yield new ForgetImport($path);
				continue;
			}
			$status = (string)($pending['status'] ?? '');
			$unchangedFile = ($pending['etag'] ?? '') === $file['etag'];
			if ($status === 'success' && $unchangedFile) {
				unset($byPath[$path]);
				yield new Unchanged();
				continue;
			}
			// A file of a type that the inbox sets aside has no upload left to wait for, and the plan
			// names it below. Only an upload that Paperless has already may still end.
			if ($status !== 'pending' && InboxFileTypes::setAsideKind($file['name']) !== null) {
				yield new ForgetImport($path);
				continue;
			}
			// A file that Paperless refused waits until it changes, and a file whose upload failed
			// for a reason that may pass waits until its next attempt is due.
			if ($status === 'retry' && $unchangedFile && (int)($pending['retry_at'] ?? 0) <= $now) {
				$attempts[$path] = (int)($pending['attempts'] ?? 0);
				continue;
			}
			if (($status === 'rejected' || $status === 'retry') && $unchangedFile) {
				unset($byPath[$path]);
				yield new Skipped();
				continue;
			}
			if ($status !== 'pending') {
				yield new ForgetImport($path);
				continue;
			}
			unset($byPath[$path]);
			($this->heartbeat)();
			yield from $this->checkTask(new ImportContext($path, $pending), $file['etag'], $unchangedFile, $now);
		}

		foreach ($byPath as $path => $file) {
			($this->heartbeat)();
			$kind = InboxFileTypes::setAsideKind($file['name']);
			if ($kind !== null) {
				yield new SetAside($path, $file['name'], $kind);
				continue;
			}
			// Every upload takes its place in the batch, also one that fails. After a failure that may
			// pass, Paperless is down or overloaded, and the other files wait for the next run.
			if (!$this->batch->fits(SyncBatch::WRITE)) {
				yield new Skipped(postponed: true);
				continue;
			}
			yield new Upload($path, $file['name'], $file['etag'], $attempts[$path] ?? 0, $this->folderBelow($path), $file['id']);
		}
	}

	/**
	 * The files of the inbox that have no state of their own, by their file ID, at the path where
	 * they are now: a file keeps its ID when it is renamed or moved inside its storage, so a state
	 * whose path is gone finds its file here. A state that an earlier version saved has no file ID,
	 * and neither has a file that came from another storage, such as an external one; the executor
	 * asks Paperless for the content of such a file before it uploads it.
	 *
	 * @param array<string, array{path: string, name: string, etag: string, id: int}> $byPath
	 * @param list<array<string, int|string|null>> $imports
	 * @return array<int, string>
	 */
	private function movedFiles(array $byPath, array $imports): array {
		$stated = array_flip(array_map(static fn (array $import): string => (string)($import['path'] ?? ''), $imports));
		$moved = [];
		foreach ($byPath as $path => $file) {
			if ($file['id'] > 0 && !isset($stated[$path])) {
				$moved[$file['id']] = $path;
			}
		}

		return $moved;
	}

	/**
	 * How the upload of a file of an earlier run ended, by the task of Paperless; a task that has
	 * not ended within its time stays pending. A Paperless that hangs would keep the run for a
	 * minute with each upload, so after the first question that it leaves without an answer the
	 * others stay pending for the next run, without an error of their own. One that answers with an
	 * error fails that upload alone, so that a task with a lasting error holds up no other.
	 *
	 * @return list<ImportAction>
	 */
	private function checkTask(ImportContext $context, string $etag, bool $unchangedFile, int $now): array {
		if ($this->hangs) {
			return [];
		}
		$pending = $context->pending;
		$asked = $this->clock->getTime();
		try {
			$taskId = (string)($pending['task_id'] ?? '');
			$task = $this->paperless->taskStatus($taskId);
			if (in_array($task['status'], self::TASK_SUCCEEDED, true)) {
				return [new ImportSucceeded($context, $etag, $unchangedFile, $task['documentId'], true, false, $task['documentId'] === null && str_contains($task['message'], UploadSettlement::SPLIT))];
			}
			if (in_array($task['status'], self::TASK_FAILED, true)) {
				$reason = self::failureReason($task, $this->config->perUser());

				// The failure is that of the content of the upload: a file that changed since then
				// stays in the inbox, and its new content goes to Paperless in the next run.
				return [new ImportFailed($context, $this->errorPath($context->path), $reason, $this->diagnostic($taskId, $reason) . $this->formerName($context->path), changed: !$unchangedFile)];
			}
			if ($now - (int)($pending['submitted_at'] ?? 0) >= self::TASK_TIMEOUT) {
				return [$this->endUnfinished($context, $etag, $unchangedFile, (int)($pending['attempts'] ?? 0) + 1, $taskId, $task)];
			}

			return [];
		} catch (\Throwable $exception) {
			$this->hangs = $this->clock->getTime() - $asked >= self::PATIENCE;

			return [new ImportCheckFailed($context, $exception)];
		}
	}

	/**
	 * Paperless has not finished the task of an upload a day after it. Without an end of the task,
	 * the file would wait in the inbox for good, so the run ends it:
	 *
	 * - Paperless has a document with the content of the file, as when the task was removed after
	 *   it finished: the import succeeded. A document that the MD5 alone found has it only when
	 *   the SHA-256 of its original is the file's; a failed download of the original fails the
	 *   check, and the next run asks again. In per-user ownership, only a document of the inbox's
	 *   user counts, or the account's document of this upload, whose ID is higher than the one that
	 *   the record of the upload keeps, and which then gets its owner; a document that the run
	 *   holds for an upload of another user fails the check, and any other goes on to the ends
	 *   below.
	 * - Paperless still lists the task, as pending or started: its worker may be down, or the task
	 *   may wait in a long queue. Paperless-ngx 3.x imports a duplicate as a second document unless
	 *   PAPERLESS_CONSUMER_DELETE_DUPLICATES is on, so a new upload could create the document
	 *   twice. The file moves to the error folder instead, with a note that the document may still
	 *   appear in Paperless: in per-user ownership, the record of the upload follows the task for
	 *   FOLLOW of UploadRecords, and gives the document its owner once it appears.
	 * - Paperless doesn't list the task at all, so its queue lost it, as after a restart of Redis,
	 *   or the file changed since its upload, so Paperless doesn't have its content: the file is
	 *   uploaded again after the wait of a failed upload.
	 *
	 * @param array{status: string, message: string, documentId: int|null, listed: bool} $task
	 */
	private function endUnfinished(ImportContext $context, string $etag, bool $unchangedFile, int $attempts, string $taskId, array $task): ImportAction {
		$content = $this->files->fingerprint($context->path);
		$known = $content !== null ? (new KnownContent($this->paperless, $this->state))->own($content, $this->scope) : null;
		if ($known !== null) {
			return new ImportSucceeded($context, $etag, true, $known->id, false, $known->lostUpload);
		}
		$state = $task['status'] . ($task['message'] !== '' ? ": {$task['message']}" : '');
		$error = "Paperless has not finished the import task {$taskId} a day after the upload ({$state})";
		if (!$task['listed'] || !$unchangedFile) {
			return new RetryUnfinished($context, $etag, $attempts, $taskId, $error);
		}

		return new ImportFailed($context, $this->errorPath($context->path), "Paperless has not finished the import a day after the upload ({$state}), so it may still create the document.", $this->unfinishedDiagnostic($taskId, $state, UploadRecords::owner($this->scope, $this->paperless) !== null) . $this->formerName($context->path), $taskId, $error);
	}

	/**
	 * What Paperless said about the task of a failed import, for the .error.txt next to the file and
	 * for the entry in the activity stream, or for the notification of a sent file.
	 *
	 * Paperless-ngx 2.x refuses a duplicate with the title of the document that has its content,
	 * whoever owns it: "It is a duplicate of Insurance (#12)." In per-user ownership, that document
	 * may be another user's, so the reason names it by its ID alone, in the words of the answers of
	 * Paperless-ngx 3.x: "It is a duplicate of document #12".
	 *
	 * @param array{status: string, message: string, documentId: int|null, listed: bool} $task
	 * @param bool $perUser whether the run is one of per-user ownership
	 */
	public static function failureReason(array $task, bool $perUser = false): string {
		$message = $perUser ? self::withoutTitleOfDuplicate($task['message']) : $task['message'];
		if ($task['status'] === 'REVOKED') {
			return 'Paperless cancelled the task before it finished (REVOKED), so it created no document' . ($message !== '' ? ': ' . $message : '.');
		}

		return $message !== '' ? $message : 'Paperless gave no reason; its log may have one.';
	}

	/**
	 * The reason of Paperless-ngx 2.x for a duplicate, with the document named by its ID instead of
	 * its title. A reason that Paperless cut short before the ID names no document at all.
	 */
	private static function withoutTitleOfDuplicate(string $message): string {
		$phrase = 'It is a duplicate of ';
		$at = strpos($message, $phrase);
		if ($at === false || str_starts_with(substr($message, $at + strlen($phrase)), 'document #')) {
			return $message;
		}
		$start = substr($message, 0, $at + strlen($phrase));

		return preg_match('/\(#(\d+)\)\.?\s*$/', $message, $match) === 1 ? "{$start}document #{$match[1]}" : "{$start}a document of Paperless";
	}

	/**
	 * The text of the .error.txt next to a file whose import failed: the reason, and the ID of the
	 * task, by which the task list of Paperless shows more.
	 */
	private function diagnostic(string $taskId, string $reason): string {
		return "Paperless import failed\n\n{$reason}\n\nPaperless task: {$taskId}\n";
	}

	/**
	 * The text of the .error.txt next to a file whose task Paperless still lists, unfinished, a day
	 * after the upload. $followed says whether the record of the upload follows the task further,
	 * in per-user ownership.
	 */
	private function unfinishedDiagnostic(string $taskId, string $state, bool $followed): string {
		return "Paperless import not finished\n\n"
			. "Paperless has not finished the import task a day after the upload ({$state}). Its worker may be down, or the task may still wait in its queue, so Paperless may still create the document. The file was not uploaded again, because Paperless-ngx 3.x imports a duplicate as a second document.\n\n"
			. ($followed
				? 'Paperless Sync follows the task for 30 days after the upload: once Paperless creates the document, a run gives it its owner and names it in the report, and this file can go. '
				: 'Once the document appears in Paperless, this file can go. ')
			. "Should the document not appear, check that the worker of Paperless runs, then move the file back into the inbox.\n\n"
			. "Paperless task: {$taskId}\n";
	}

	/**
	 * Where a file of the inbox goes when its import failed: the same path below the error folder,
	 * without a marker such as [P123] in its name. Whoever may write into the inbox chooses that name,
	 * and for those who may only read the error folder, Paperless Unified Search would take the file
	 * for the copy of that document, and show them its title and excerpt.
	 *
	 * A file meets another one there when a scanner names every scan the same, or when names lost
	 * their markers, so it takes the next free number, where neither it nor its .error.txt exists, as Nextcloud does, instead of replacing the
	 * other one or failing on a conflict. The conflict policy is for the copies of the archive, which
	 * Paperless can write again; a file of the error folder is the only original of a document that
	 * Paperless never created. A long name is cut, so that Nextcloud can write its .error.txt.
	 */
	private function errorPath(string $path): string {
		$clean = Paths::withoutMarkers(self::nameOf($path), $this->config->untitled);
		$folder = Paths::join($this->errorRoot, $this->folderBelow($path));
		$number = 1;
		do {
			$destination = Paths::join($folder, self::errorName($clean, $number++));
		} while ($this->errorPathTaken($destination));
		$this->errorPaths[$destination] = true;
		$this->errorPaths[$destination . '.error.txt'] = true;

		return $destination;
	}

	/**
	 * The name of a file of the error folder with its number, from 2 on, before its extension, in at
	 * most MAX_ERROR_NAME_BYTES bytes: a longer name loses the end of what stands before the number.
	 * What follows the last dot of such a name counts as its extension only when it is short, as it
	 * may as well be the rest of a sentence.
	 */
	private static function errorName(string $name, int $number): string {
		$count = $number > 1 ? " ({$number})" : '';
		$extension = (string)strrchr($name, '.');
		if (strlen($name . $count) <= self::MAX_ERROR_NAME_BYTES) {
			return substr($name, 0, strlen($name) - strlen($extension)) . $count . $extension;
		}
		$end = $count . (strlen($extension) <= self::MAX_EXTENSION_BYTES ? $extension : '');
		$stem = mb_strcut($name, 0, self::MAX_ERROR_NAME_BYTES - strlen($end), 'UTF-8');

		return rtrim($stem, ' .') . $end;
	}

	/**
	 * Whether a name of the error folder is taken: by a file there, by a file that this plan already
	 * sends there, or by the .error.txt that would go next to it, such as one that outlived its file
	 * or a failed file of the inbox that bore that name.
	 */
	private function errorPathTaken(string $destination): bool {
		foreach ([$destination, $destination . '.error.txt'] as $path) {
			if (isset($this->errorPaths[$path]) || $this->files->exists($path)) {
				return true;
			}
		}

		return false;
	}

	/** The line of the .error.txt that names a file that lost a marker or its end on its way to the error folder, or nothing for any other. */
	private function formerName(string $path): string {
		$name = self::nameOf($path);

		return self::errorName(Paths::withoutMarkers($name, $this->config->untitled), 1) === $name ? '' : "Name in the inbox: {$name}\n";
	}

	/** The name of a file of the inbox; every such path has a folder, which is never empty, in front of it. */
	private static function nameOf(string $path): string {
		return substr((string)strrchr($path, '/'), 1);
	}

	/** The path of the folder of a file of the inbox below the inbox, such as Taxes/2026, or '' for the inbox itself. */
	private function folderBelow(string $path): string {
		// The inbox folder is never empty, so its files are below $inboxRoot/.
		$relative = substr($path, strlen($this->inboxRoot) + 1);
		$slash = strrpos($relative, '/');

		return $slash === false ? '' : substr($relative, 0, $slash);
	}
}
