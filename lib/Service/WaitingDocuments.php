<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SyncReport;

/**
 * The documents of the account of the app that a user's upload may have made, which wait in
 * per-user ownership until someone in Paperless gives them their owner. The app gives a document
 * an owner only by the proofs of UploadSettlement: the task of the upload names it, or a record
 * without a task finds the checksum of the whole file. The parts of an upload that Paperless split
 * by its barcodes have neither, so they stay with the account, like every document of the account
 * that no proof ties to an upload.
 *
 * Such a document must not reach the target user, who gets the documents of the account. So a note
 * of an upload (UploadNotes) of a user whose user of Paperless isn't the account catches every
 * document of the account whose original name may be the name of the note's file
 * (UploadNotes::mayName() of the note and the original name): Paperless
 * gives the document of each part the original name of the split file, whether or not the app can
 * read a task. A document without an original name counts as caught by every such note. The run
 * that first catches a document keeps a row for it and each user whose note names it, and the
 * report of each of them names it as an error. From then on the row holds the document, whatever
 * the notes say, and each run names the waiting documents of each user in one notice, until
 * Paperless names another owner for the document, also none, or a full run lists it neither among
 * its documents nor in its trash. To send a waiting document to the target user, an admin removes
 * its owner in Paperless.
 *
 * A note holds a document only while the note exists, so in per-user ownership a note ends only
 * after a scheduled run that held with a row every document of the account that it catches
 * (UploadNotes::end()), in the documents and in the trash of Paperless alike.
 *
 * A document that the hold of WaitingUploads holds already, while an upload waits, gets no row and
 * no line. The run of one document, which the webhook starts, holds what the rows and the notes
 * hold, but writes and ends no row and adds no line: the next scheduled run does, with the reports
 * of the users. A dry-run writes and ends no row. Single ownership holds nothing here.
 */
final class WaitingDocuments {
	/** @var array<array-key, list<non-empty-string>> the patterns of the names of the open notes (UploadNotes::patterns()), by the user of Nextcloud, of the users who have a user of Paperless, which PHP turns into a number when it is digits */
	private array $notes;
	/** @var array<array-key, int> the users of Paperless of the users of the notes */
	private array $owners = [];
	/** @var array<int, array<array-key, true>> the users of the rows, by the document, which PHP turns into numbers when they are digits */
	private array $rows = [];
	/** Whether the run asked Paperless for its account already. */
	private bool $asked = false;
	private ?int $account = null;
	/** Whether the run listed a document without its owner field whose name a note may give, and that no row holds. */
	private bool $unsure = false;

	public function __construct(
		private SyncStateRepositoryInterface $state,
		Owners $owners,
		private int $now,
	) {
		/** @var array<array-key, list<string>> $names */
		$names = [];
		foreach ($state->allUploadNotes() as $note) {
			$user = (string)($note['user_id'] ?? '');
			$owner = $owners->paperlessUserOf($user);
			if ($owner !== null) {
				$names[$user][] = (string)($note['name'] ?? '');
				$this->owners[$user] = $owner;
			}
		}
		$this->notes = array_map(static fn (array $noted): array => UploadNotes::patterns($noted), $names);
		foreach ($state->allHeldDocuments() as $row) {
			$this->rows[(int)($row['document_id'] ?? 0)][(string)($row['user_id'] ?? '')] = true;
		}
	}

	/**
	 * Whether a note or a row may hold a document of the account in this run, which then needs the
	 * ID of the account: without it, the export waits.
	 */
	public function catches(): bool {
		return $this->notes !== [] || $this->rows !== [];
	}

	/**
	 * Whether the run may end the notes after hold() (UploadNotes::end()): unless it listed a
	 * document without its owner field whose name a note may give, and that no row holds, as the run
	 * can't tell whether the account owns it, and so held it with no row.
	 */
	public function sure(): bool {
		return !$this->unsure;
	}

	/** The ID of the account of the app, which the run asks Paperless for once, or null when Paperless doesn't name it. */
	public function account(PaperlessClientInterface $paperless): ?int {
		if (!$this->asked) {
			$this->asked = true;
			$this->account = $paperless->accountId();
		}

		return $this->account;
	}

	/**
	 * The documents among $documents and $trash that wait, by their IDs: those of the account
	 * $account that a row holds or a note catches. A scheduled run ($scheduled) writes a row for each
	 * document that a note catches first, unless it is the dry-run or the hold of the uploads holds
	 * the documents of $held already, and names it in the report of each user whose note names it;
	 * then each user's waiting documents come in one notice of their report, or of $report for a user
	 * without one. A row goes once Paperless names another owner for its document, and, when the
	 * lists of the scheduled run are complete ($complete), once Paperless lists it neither among its
	 * documents nor in its trash.
	 *
	 * The trash of Paperless counts like its documents, so that a document of the account that
	 * someone moves into the trash, before or after a run caught it, keeps or gets its row there and
	 * still waits once it comes back, also after the note of its upload has ended. The run routes
	 * no document of the trash: it only holds it. The run of one document, which reads no trash,
	 * passes null.
	 *
	 * @param list<array<string, mixed>> $documents
	 * @param list<array<string, mixed>>|null $trash
	 * @param array<array-key, SyncReport> $reports
	 * @return array<int, true>
	 */
	public function hold(array $documents, ?array $trash, int $account, ?int $held, bool $scheduled, bool $complete, SyncReport $report, array $reports): array {
		$writes = $scheduled && !$report->dryRun;
		/** @var array<int, true> $waiting */
		$waiting = [];
		/** @var array<int, true> $listed */
		$listed = [];
		/** @var array<int, true> $caught the documents that a note caught in this run, which the report names as an error */
		$caught = [];
		foreach ([...$documents, ...$trash ?? []] as $document) {
			$id = is_numeric($document['id'] ?? null) ? (int)$document['id'] : 0;
			if ($id <= 0) {
				continue;
			}
			// Paperless lists it, so its row stays, even when the answer leaves its owner out: a
			// document without an owner field is one that the run holds anyway (SyncService::ownerOf()).
			$listed[$id] = true;
			if (!array_key_exists('owner', $document)) {
				// The run can't tell whether the account owns it, so no note that may name it ends.
				$this->unsure = $this->unsure || (!isset($this->rows[$id]) && $this->usersWhoseNotesName($document, $account) !== []);
				continue;
			}
			if (!is_numeric($document['owner']) || (int)$document['owner'] !== $account) {
				$this->release($id, $writes);
				continue;
			}
			if (isset($this->rows[$id])) {
				$waiting[$id] = true;
				continue;
			}
			$users = $this->usersWhoseNotesName($document, $account);
			if ($users === []) {
				continue;
			}
			$waiting[$id] = true;
			if ($account === $held || !$scheduled) {
				continue;
			}
			$caught[$id] = true;
			$name = self::nameOf($document);
			foreach ($users as $user) {
				if ($writes) {
					$this->state->holdDocument($id, $user, $this->now);
				}
				($reports[$user] ?? $report)->error(new RunError('Document %1$s (%2$s): the account of the app owns it, and it may come from an upload of yours, so no archive gets it until someone in Paperless gives it its owner', [(string)$id, $name]), $id);
			}
		}
		if ($scheduled && $complete) {
			foreach (array_keys(array_diff_key($this->rows, $listed)) as $id) {
				$this->release($id, $writes);
			}
		}
		if ($scheduled) {
			$this->noticeOfWaitingDocuments(array_diff_key($waiting, $caught), $report, $reports);
		}

		return $waiting;
	}

	/**
	 * The users of Nextcloud whose notes name a document of the account: every user of an open
	 * note whose user of Paperless isn't the account, and whose name of the file may be the one
	 * that Paperless gave the document as its original name, or every such user for a document
	 * without an original name.
	 *
	 * @param array<string, mixed> $document
	 * @return list<string>
	 */
	private function usersWhoseNotesName(array $document, int $account): array {
		/** @psalm-suppress MixedAssignment */
		$original = $document['original_file_name'] ?? null;
		// The original name, which Paperless keeps whole, unlike the name of its file, which
		// pathvalidate cuts at 255 bytes: mayName() compares the letters and digits alone, which
		// pathvalidate doesn't change otherwise.
		$original = is_string($original) && $original !== '' ? $original : null;
		$users = [];
		foreach ($this->notes as $user => $patterns) {
			if ($this->owners[$user] !== $account && ($original === null || UploadNotes::mayName($patterns, $original))) {
				$users[] = (string)$user;
			}
		}

		return $users;
	}

	/** Ends every row of a document, which no longer waits, in a run that $writes rows. */
	private function release(int $id, bool $writes): void {
		if (isset($this->rows[$id]) && $writes) {
			$this->state->releaseDocument($id);
		}
		unset($this->rows[$id]);
	}

	/**
	 * The documents that rows hold in this run, other than those that a note caught first, in one
	 * notice of each user's report, or of the run's report for a user without one, such as a user
	 * whom Nextcloud deleted.
	 *
	 * @param array<int, true> $waiting
	 * @param array<array-key, SyncReport> $reports
	 */
	private function noticeOfWaitingDocuments(array $waiting, SyncReport $report, array $reports): void {
		/** @var array<array-key, list<string>> $documents */
		$documents = [];
		foreach (array_keys(array_intersect_key($this->rows, $waiting)) as $id) {
			foreach (array_keys($this->rows[$id]) as $user) {
				$documents[(string)$user][] = 'P' . $id;
			}
		}
		foreach ($documents as $user => $ids) {
			$list = implode(', ', $ids);
			($reports[$user] ?? $report)->notice(SyncReport::TYPE_DOCUMENTS_WAITING, "DOCUMENTS WAITING: no archive gets the documents of the account of the app that may come from uploads of {$user} until someone in Paperless gives them their owner: {$list}.", [
				'user' => (string)$user,
				'documents' => $list,
				'count' => count($ids),
			]);
		}
	}

	/**
	 * The name of a document in its line: its original name, or its title for one without.
	 *
	 * @param array<string, mixed> $document
	 */
	private static function nameOf(array $document): string {
		/** @psalm-suppress MixedAssignment */
		$original = $document['original_file_name'] ?? null;
		/** @psalm-suppress MixedAssignment */
		$title = $document['title'] ?? null;

		return is_string($original) && $original !== '' ? $original : (is_string($title) ? $title : '');
	}
}
