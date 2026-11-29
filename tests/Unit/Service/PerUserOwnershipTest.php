<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Notification\NotificationPublisher;
use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\ImportExecutor;
use OCA\PaperlessSync\Service\PaperlessOwnerException;
use OCA\PaperlessSync\Service\PaperlessRequestException;
use OCA\PaperlessSync\Service\PaperlessUploadException;
use OCA\PaperlessSync\Service\PathTemplateService;
use OCA\PaperlessSync\Service\SendService;
use OCA\PaperlessSync\Service\StatusService;
use OCA\PaperlessSync\Service\SyncService;
use OCA\PaperlessSync\Service\UploadNotes;
use OCA\PaperlessSync\Service\UploadSettlement;
use OCA\PaperlessSync\Service\UserTimeZones;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\RecordedActivities;
use OCA\PaperlessSync\Tests\Doubles\RecordedNotifications;
use OCA\PaperlessSync\Tests\Doubles\TestActivityEvent;
use OCA\PaperlessSync\Tests\Doubles\TestClock;
use OCA\PaperlessSync\Tests\Doubles\TestPaperlessClient;
use OCA\PaperlessSync\Tests\Doubles\TestStateRepository;
use OCA\PaperlessSync\Tests\Doubles\TestStorage;
use OCA\PaperlessSync\Tests\Doubles\TestTimeZones;
use OCP\Config\IUserConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Per-user ownership: each user of Nextcloud gets the documents that their user of Paperless owns,
 * in their own archive below the same base folder, and the target user the others. The users of
 * Paperless are alice, bob, dave, whom Nextcloud doesn't know, and the account of the app; the
 * users of Nextcloud are the target user paperless, alice and bob.
 */
#[AllowMockObjectsWithoutExpectations]
final class PerUserOwnershipTest extends TestCase {
	use InMemoryConfiguration;
	use RecordedActivities;
	use RecordedNotifications;

	private const ARCHIVE = 'Dokumente/Paperless/Archiv';
	private const INBOX = 'Dokumente/Paperless/Eingang';
	private const ALICE = 1;
	private const BOB = 2;
	private const DAVE = 3;
	private const ACCOUNT = 9;
	/** The user of Paperless of the user of Nextcloud whose ID is digits. */
	private const NUMERIC = 4;

	private TestClock $clock;
	private TestPaperlessClient $paperless;
	private TestStorage $storage;
	private TestStateRepository $state;
	private ConfigService $configService;
	private StatusService $status;
	private SyncService $service;

	protected function setUp(): void {
		$this->defaultLanguage = 'de';
		$this->usersOfNextcloud = ['paperless', 'alice', 'bob'];
		$this->clock = new TestClock();
		$this->paperless = new TestPaperlessClient();
		$this->paperless->users = [(string)self::ALICE => 'alice', (string)self::BOB => 'Bob', (string)self::DAVE => 'dave', (string)self::ACCOUNT => 'paperless-sync'];
		$this->paperless->accountId = self::ACCOUNT;
		$this->paperless->correspondents = ['4' => 'Energie GmbH'];
		$this->paperless->documentTypes = ['7' => 'Rechnung'];
		$this->storage = new TestStorage();
		$this->state = new TestStateRepository();
		$paths = new PathTemplateService();
		$this->configService = $this->configService($paths);
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::PER_USER], 'test-token');
		$logger = $this->createStub(LoggerInterface::class);
		$this->status = $this->statusService($this->clock);
		$userConfig = $this->createStub(IUserConfig::class);
		$userConfig->method('getValueString')->willReturn('');
		$this->service = new SyncService(
			$this->configService,
			$this->paperless,
			$this->storage,
			$this->state,
			$paths,
			$this->status,
			$this->createStub(ILockingProvider::class),
			$logger,
			$this->clock,
			$this->activityPublisher($this->storage, $logger),
			new UserTimeZones($userConfig, new TestTimeZones()),
			$this->notificationPublisher($this->status, $this->storage, $this->clock, $logger),
			$this->systemTagService($this->storage),
			$this->ownerMapping(),
		);
	}

	/**
	 * Each user gets the documents of their user of Paperless, Bob as bob whatever the case; the
	 * target user those without an owner, those of dave, whom Nextcloud doesn't know, and those
	 * of the account of the app. Each user's activity names their own files alone.
	 */
	public function testEachUserGetsTheDocumentsThatTheyOwn(): void {
		$report = $this->sync([
			$this->document(1, self::ALICE),
			$this->document(2, self::BOB),
			$this->document(3, self::DAVE),
			$this->document(4, null),
			$this->document(5, self::ACCOUNT),
		]);

		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
		self::assertSame([$this->path(2)], array_keys($this->filesOf('bob')));
		self::assertSame([$this->path(5), $this->path(4), $this->path(3)], array_keys($this->storage->files));
		self::assertSame(5, $report->exported);
		self::assertSame(['paperless', 'alice', 'bob'], array_keys($report->users));
		self::assertSame([3, 1, 1], array_column($report->users, 'exported'));
		self::assertSame([
			'[paperless] EXPORT P5: ' . $this->path(5),
			'[paperless] EXPORT P4: ' . $this->path(4),
			'[paperless] EXPORT P3: ' . $this->path(3),
			'[alice] EXPORT P1: ' . $this->path(1),
			'[bob] EXPORT P2: ' . $this->path(2),
		], $report->actions);
		self::assertSame(['paperless', 'paperless', 'paperless', 'alice', 'bob'], array_column($report->entries, 'user'));
		self::assertSame(['paperless' => 3, 'alice' => 1, 'bob' => 1], $this->changedFilesOfTheActivities());
		self::assertSame([[5, 4, 3], [1], [2]], [array_keys($this->state->exports), array_keys($this->state->exportsOfOthers['alice']), array_keys($this->state->exportsOfOthers['bob'])], 'Each user keeps the states of their own copies.');
		self::assertSame(['alice', 'bob'], array_values(array_unique(array_map(static fn (array $call): string => $call[1], array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'prepare' && $call[1] !== 'paperless')))), 'The run prepares the folders of each user.');
		self::assertSame(['users'], array_values(array_unique($this->paperless->listsRead)), 'The run reads the users of Paperless once.');
	}

	/** The batch size is that of each archive, so that the backlog of one user never holds up another. */
	public function testEachArchiveHasABatchOfItsOwn(): void {
		$this->configService->save(['batch_size' => 1] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);

		$report = $this->sync([$this->document(1, self::ALICE), $this->document(2, self::ALICE), $this->document(3, self::BOB)]);

		self::assertSame([1, 1], [$report->users['alice']['exported'], $report->users['bob']['exported']]);
		self::assertSame([$this->path(2)], array_keys($this->filesOf('alice')), 'The newest document of alice first.');
	}

	/** A document whose owner changes in Paperless goes to the new owner, and its copy leaves the archive of the old one. */
	public function testADocumentWhoseOwnerChangesMovesToTheArchiveOfTheNewOwner(): void {
		$this->sync([$this->document(1, self::ALICE)]);
		$fileOfAlice = $this->storage->fileId($this->path(1), 'alice');

		$report = $this->sync([$this->document(1, self::BOB)]);

		self::assertSame([], $this->filesOf('alice'));
		self::assertSame([$this->path(1)], array_keys($this->filesOf('bob')));
		self::assertSame([
			'[alice] REMOVE REASSIGNED P1: ' . $this->path(1),
			'[bob] EXPORT P1: ' . $this->path(1),
		], $report->actions);
		self::assertSame(['type' => SyncReport::TYPE_REMOVE_REASSIGNED, 'document' => 1, 'path' => $this->path(1), 'user' => 'alice'], $report->entries[0]);
		self::assertSame([1, 1], [$report->users['alice']['removedReassigned'], $report->users['bob']['exported']]);
		self::assertArrayNotHasKey(1, $this->state->exportsOfOthers['alice'], 'The state of the copy of alice is gone with it.');
		self::assertGreaterThan(0, $fileOfAlice);
	}

	/** The copy of a document whose owner Paperless didn't list stays where it is, and counts as no missing document. */
	public function testADocumentOfAnOwnerThatPaperlessDidNotListStaysWhereItIs(): void {
		$this->sync([$this->document(1, self::ALICE)]);

		$report = $this->sync([$this->document(1, 42)]);

		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
		self::assertSame([], $this->storage->files);
		self::assertSame([], $report->actions);
		self::assertSame(0, (int)$this->state->exportsOfOthers['alice'][1]['missing_runs']);
	}

	/** A document without the field owner goes to nobody: the run can't tell whose it is. */
	public function testADocumentWithoutTheFieldOwnerGoesToNobody(): void {
		$document = $this->document(1, null);
		unset($document['owner']);

		$report = $this->sync([$document]);

		self::assertSame([0, []], [$report->exported, $this->storage->files]);
	}

	/**
	 * An archive that Nextcloud can't reach is an error of the run, and the documents that it would
	 * get stay where their copies are; the other archives go on.
	 */
	public function testTheDocumentsOfAnArchiveThatNextcloudCantReachWait(): void {
		$this->sync([$this->document(1, self::ALICE), $this->document(2, self::ALICE)]);
		$this->storage->testFailures['bob'] = new RuntimeException('The configured Nextcloud base folder is not a writable folder.');

		$report = $this->sync([$this->document(1, self::BOB), $this->document(2, self::ALICE), $this->document(3, null)]);

		self::assertSame([$this->path(2), $this->path(1)], array_keys($this->filesOf('alice')), 'The copy of the document of bob stays with alice until bob can take it.');
		self::assertSame([], $this->filesOf('bob'));
		self::assertSame([$this->path(3)], array_keys($this->storage->files));
		self::assertSame(['[bob] Archive of bob: The configured Nextcloud base folder is not a writable folder. Its documents wait until Nextcloud can store them.'], $report->errorMessages);
		self::assertSame('completed-with-errors', $this->status->get()['state']);
	}

	/**
	 * Turning per-user ownership on gives each user their documents, whose copies leave the archive
	 * of the target user, who had them all.
	 */
	public function testPerUserOwnershipTakesOverTheArchiveOfTheTargetUser(): void {
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::SINGLE]);
		$single = $this->sync([$this->document(1, self::ALICE), $this->document(2, null)]);
		self::assertSame([$this->path(2), $this->path(1)], array_keys($this->storage->files));
		self::assertArrayNotHasKey('users', $single->jsonSerialize(), 'Single ownership counts no users.');
		self::assertSame([], $this->state->exportsOfOthers);

		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$report = $this->sync([$this->document(1, self::ALICE), $this->document(2, null)]);

		self::assertSame([$this->path(2)], array_keys($this->storage->files));
		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
		self::assertSame(['[paperless] REMOVE REASSIGNED P1: ' . $this->path(1), '[alice] EXPORT P1: ' . $this->path(1)], $report->actions);
	}

	/** A user who gets no documents now, such as after they left the group of the setting, loses the copies of their archive. */
	public function testAUserWhoLeavesTheGroupLosesTheirCopies(): void {
		$this->membersOfGroups = ['scanners' => ['alice', 'bob']];
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::PER_USER, 'user_group' => 'scanners']);
		$this->sync([$this->document(2, self::BOB)]);
		self::assertSame([$this->path(2)], array_keys($this->filesOf('bob')));

		$this->membersOfGroups = ['scanners' => ['alice']];
		$this->storage->calls = [];
		$report = $this->sync([$this->document(2, self::BOB)]);

		self::assertSame([], $this->filesOf('bob'));
		self::assertSame([$this->path(2)], array_keys($this->storage->files));
		self::assertSame(['[paperless] EXPORT P2: ' . $this->path(2), '[bob] REMOVE REASSIGNED P2: ' . $this->path(2)], $report->actions);
		self::assertSame([], array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'prepare' && $call[1] === 'bob'), 'A user who gets no documents gets no new folders.');
	}

	/**
	 * A user who gets no documents now, such as after they left the group of the setting, keeps the
	 * files of their inbox: the run reaches their archive for the copies that leave it, not their
	 * inbox. It tests the folder of each user once, also of one who gets documents and has copies.
	 */
	public function testTheInboxOfAUserWhoGetsNoDocumentsStaysAsItIs(): void {
		$this->membersOfGroups = ['scanners' => ['alice', 'bob']];
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::PER_USER, 'user_group' => 'scanners']);
		$this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB)]);
		$this->membersOfGroups = ['scanners' => ['bob']];
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->storage->calls = [];

		$report = $this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB)]);

		self::assertSame([], $this->paperless->uploads);
		self::assertArrayHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'));
		self::assertSame(['[paperless] EXPORT P1: ' . $this->path(1), '[alice] REMOVE REASSIGNED P1: ' . $this->path(1)], $report->actions);
		self::assertSame(['paperless', 'bob', 'alice'], array_column(array_values(array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'test')), 1));
	}

	/** The states of a user whom Nextcloud no longer has stay as they are: the files went with the user. */
	public function testTheStatesOfAUserWhoIsGoneStayAsTheyAre(): void {
		$this->state->exportsOfOthers['ghost'] = [1 => ['document_id' => 1, 'path' => $this->path(1), 'fingerprint' => 'x', 'state' => 'active']];

		$report = $this->sync([$this->document(1, self::ALICE)]);

		self::assertSame([], array_filter($this->storage->calls, static fn (array $call): bool => $call[1] === 'ghost'));
		self::assertArrayNotHasKey('ghost', $report->users);
		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
	}

	/** The files of the inbox of each user go to Paperless, and their documents become those of the user of Paperless of the user. */
	public function testTheInboxOfEachUserGivesItsDocumentsTheirOwner(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->storage->files[self::INBOX . '/brief.pdf'] = '%PDF-target';

		$first = $this->sync([]);

		self::assertSame([1, 1], [$first->users['alice']['importsSubmitted'], $first->users['paperless']['importsSubmitted']]);
		self::assertSame([], $this->paperless->ownerChanges);
		// The target user uploads first, then alice.
		self::assertSame(['brief.pdf', 'scan.pdf'], array_keys($this->paperless->uploads));
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasks['task-2'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];

		$second = $this->sync([]);

		self::assertSame([[77, self::ALICE]], $this->paperless->ownerChanges, 'The document of the target user, who has no user of Paperless, keeps the account of the app as its owner.');
		self::assertSame(2, $second->importsSucceeded);
		self::assertSame([], $this->filesOf('alice'));
	}

	/**
	 * A user of Nextcloud whose ID is digits, which Nextcloud allows and LDAP often gives, gets the
	 * documents of their user of Paperless, with a report of their own, and the files of their inbox
	 * get that user as their owner, as for any other ID.
	 */
	public function testAUserWhoseIdIsDigitsGetsTheirDocumentsAndTheirInbox(): void {
		$this->usersOfNextcloud[] = '1001';
		$this->paperless->users[(string)self::NUMERIC] = '1001';
		$this->storage->filesOfOthers['1001'][self::INBOX . '/scan.pdf'] = '%PDF-1001';

		$first = $this->sync([$this->document(1, self::NUMERIC), $this->document(2, self::ALICE)]);

		self::assertSame([], $first->errorMessages);
		self::assertSame([self::INBOX . '/scan.pdf', $this->path(1)], array_keys($this->filesOf('1001')), 'The upload stays in the inbox until Paperless has its document.');
		self::assertSame([$this->path(2)], array_keys($this->filesOf('alice')));
		self::assertSame([1, 1], [$first->users['1001']['exported'], $first->users['1001']['importsSubmitted']]);
		self::assertContains('[1001] EXPORT P1: ' . $this->path(1), $first->actions);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];

		$second = $this->sync([$this->document(1, self::NUMERIC), $this->document(2, self::ALICE)]);

		self::assertSame([], $second->errorMessages);
		self::assertSame([[77, self::NUMERIC]], $this->paperless->ownerChanges);
		self::assertSame([$this->path(1)], array_keys($this->filesOf('1001')), 'The next run leaves their copy where it is.');
	}

	/** A target user whose ID is digits gets the documents without an owner, and each other user theirs. */
	public function testATargetUserWhoseIdIsDigitsGetsTheDocumentsWithoutAnOwner(): void {
		$this->usersOfNextcloud[] = '1000';
		$this->configService->save(['target_user' => '1000'] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);

		$report = $this->sync([$this->document(1, self::ALICE), $this->document(2, null)]);

		self::assertSame([], $report->errorMessages);
		self::assertSame([$this->path(2)], array_keys($this->filesOf('1000')));
		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
		self::assertSame([1, 1], [$report->users['1000']['exported'], $report->users['alice']['exported']]);
	}

	/** While Paperless refuses the owner, the upload stays pending, and the next run gives the document its owner. */
	public function testAnOwnerThatPaperlessRefusesWaitsForTheNextRun(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->ownerException = new RuntimeException('Paperless did not make the user 1 the owner of the document 77: HTTP 403.');

		$refused = $this->sync([]);

		self::assertSame(['[alice] Import task ' . self::INBOX . '/scan.pdf: Paperless did not make the user 1 the owner of the document 77: HTTP 403.'], $refused->errorMessages);
		self::assertArrayHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'), 'The file waits for its owner.');
		$this->paperless->ownerException = null;

		$this->sync([]);

		self::assertSame([[77, self::ALICE], [77, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame([], $this->filesOf('alice'));
	}

	/**
	 * Paperless makes the account of the app the owner of every upload until the app gives the
	 * document its owner: while Paperless refuses, the document of alice's upload stays out of the
	 * archive of the target user, and of every other, and goes to alice once it is hers.
	 */
	public function testTheDocumentOfAnUploadWaitsForItsOwner(): void {
		$this->sync([$this->document(5, self::ACCOUNT)]);
		self::assertSame([$this->path(5)], array_keys($this->storage->files), 'Without a waiting upload, a document of the account goes to the target user.');
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([$this->document(5, self::ACCOUNT)]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->ownerException = new RuntimeException('Paperless did not make the user 1 the owner of the document 77: HTTP 403.');

		$refused = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT)]);

		self::assertSame([$this->path(5)], array_keys($this->storage->files), 'The document of the upload of alice never reaches the target user.');
		self::assertSame([], array_filter(array_keys($this->filesOf('alice')), static fn (string $path): bool => str_starts_with($path, self::ARCHIVE)));
		self::assertSame(0, $refused->exported);
		self::assertSame([], $this->archiveDeletions());
		$this->paperless->ownerException = null;

		// The run gives the document its owner first, then exports it.
		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT)]);

		self::assertSame([$this->path(77)], array_keys($this->filesOf('alice')));
		self::assertSame([$this->path(5)], array_keys($this->storage->files));
		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
	}

	/** The webhook calls for a new document of an upload before the app has given it its owner: the call leaves it to a later run. */
	public function testTheWebhookLeavesTheDocumentOfAWaitingUploadAlone(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->documents = [$this->document(77, self::ACCOUNT)];
		$this->paperless->contents[77] = '%PDF-content';

		$report = $this->service->syncDocument(77);

		self::assertSame([[], [], []], [$report->actions, $this->storage->files, $this->archiveDeletions()]);
	}

	/** A file that alice sent to Paperless waits for its owner in the same way. */
	public function testTheDocumentOfASentFileWaitsForItsOwner(): void {
		$this->state->saveSend('alice', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(2, self::BOB)]);

		self::assertSame(['[bob] EXPORT P2: ' . $this->path(2)], $report->actions);
	}

	/** Paperless may give an owner as a string of digits: the document of the account waits for its owner all the same. */
	public function testADocumentOfTheAccountWithItsOwnerAsDigitsWaitsForItsOwner(): void {
		$this->state->saveSend('alice', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);

		$report = $this->sync([['owner' => (string)self::ACCOUNT] + $this->document(77, null), $this->document(2, self::BOB)]);

		self::assertSame(['[bob] EXPORT P2: ' . $this->path(2)], $report->actions);
	}

	/** The upload of the user of Nextcloud whose user of Paperless is the account keeps the account as the owner, so it holds nothing. */
	public function testAnUploadOfTheUserOfTheAccountHoldsNothing(): void {
		$this->usersOfNextcloud[] = 'paperless-sync';
		$this->state->saveSend('paperless-sync', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame(['[paperless-sync] EXPORT P5: ' . $this->path(5)], $report->actions);
	}

	/** An upload that keeps the account as the owner, such as one of the target user without a user of Paperless, holds nothing. */
	public function testAnUploadWithoutAnotherOwnerHoldsNothing(): void {
		$this->state->saveSend('paperless', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);
		$this->state->saveSend('alice', 13, ['path' => 'Scans/letter.pdf', 'status' => 'imported', 'task_id' => 'task-8']);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame(['[paperless] EXPORT P5: ' . $this->path(5)], $report->actions);
		self::assertSame(0, $this->paperless->accountReads, 'Without a waiting upload, the run does not ask for the account.');
	}

	/** Without the ID of the account, the run can't tell the document of a waiting upload, so the export waits. */
	public function testTheExportWaitsWhilePaperlessDoesNotNameItsAccount(): void {
		$this->paperless->accountId = null;
		$this->state->saveSend('alice', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(2, self::BOB)]);

		self::assertSame([0, []], [$report->exported, $this->filesOf('bob')]);
		self::assertSame(['Paperless did not name its account, which per-user ownership needs while an upload waits for its owner, so the export waits until it has it: in Paperless, under Users & Groups, give the account the permission View for UI Settings.'], $report->errorMessages);
	}

	/** Two users of Paperless for one user of Nextcloud: the run does not guess whose they are, and their copies stay where they are. */
	public function testTheDocumentsOfTwoUsersOfPaperlessForOneUserOfNextcloudStayWhereTheyAre(): void {
		$this->sync([$this->document(1, self::ALICE)]);
		$this->paperless->users['6'] = 'Alice';

		$report = $this->sync([$this->document(1, self::ALICE), $this->document(6, 6)]);

		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
		self::assertSame([[], []], [$report->actions, $this->storage->files]);
	}

	/** A failed import is news for the user whose inbox held the file, not for the target user. */
	public function testAUserHearsOfTheFailedImportsOfTheirInbox(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'FAILURE', 'message' => 'not a PDF'];

		$this->sync([]);

		self::assertSame(['alice'], $this->notifiedUsers(NotificationPublisher::SUBJECT_IMPORT_FAILED));
	}

	/** Without the users of Paperless, a run can't tell whose a document is, so it fails before a copy changes. */
	public function testARunFailsWithoutTheUsersOfPaperless(): void {
		$this->paperless->usersException = new PaperlessRequestException('HTTP 403');

		try {
			$this->sync([$this->document(1, self::ALICE)]);
			self::fail('The run needs the users of Paperless.');
		} catch (RuntimeException $exception) {
			self::assertStringStartsWith('Paperless did not list its users, which per-user ownership needs', $exception->getMessage());
		}
		self::assertSame([], $this->storage->files);
	}

	/** A document without a valid ID fails the run, as it does in single ownership. */
	public function testADocumentWithoutAValidIdFailsTheRun(): void {
		$this->expectExceptionMessage('Paperless returned a document without a valid ID.');

		$this->sync([['id' => 'x', 'owner' => null] + $this->document(1, null)]);
	}

	/** @return array<string, array{mixed}> */
	public static function invalidIds(): array {
		return [
			'no number' => ['x'],
			'zero' => [0],
		];
	}

	/** A document without a valid ID fails the export of the target user, whoever owns it, before a copy changes. */
	#[DataProvider('invalidIds')]
	public function testADocumentWithoutAValidIdFailsTheExportOfTheTargetUser(mixed $id): void {
		try {
			$this->sync([['id' => $id] + $this->document(1, self::ALICE), $this->document(4, null)]);
			self::fail('A document without a valid ID fails the run.');
		} catch (RuntimeException $exception) {
			self::assertSame('Paperless returned a document without a valid ID.', $exception->getMessage());
		}

		self::assertSame([[], []], [$this->storage->files, $this->filesOf('alice')]);
	}

	/** A run that fails after the inboxes still shows each user what changed for them. */
	public function testARunThatFailsAfterTheInboxesShowsEachUserTheirUploads(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';

		try {
			$this->sync([['id' => 'x'] + $this->document(1, null)]);
			self::fail('A document without a valid ID fails the run.');
		} catch (RuntimeException) {
		}

		self::assertSame(['scan.pdf'], array_keys($this->paperless->uploads));
		self::assertSame(['alice'], array_map(static fn (TestActivityEvent $event): string => $event->getAffectedUser(), $this->activities));
	}

	/**
	 * A dry-run says so when documents go missing while the trash of Paperless lists none, as in
	 * single ownership, with the missing documents of every archive.
	 */
	public function testADryRunCountsTheMissingDocumentsOfEveryArchive(): void {
		$this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB), $this->document(3, null)]);
		$this->paperless->documents = [$this->document(3, null)];

		$report = $this->service->run(true);

		self::assertSame(['2'], array_map(
			static fn (string $action): string => (string)preg_replace('/^TRASH EMPTY: documents of the archive are gone from Paperless \((\d+)\).*$/s', '$1', $action),
			array_values(array_filter($report->actions, static fn (string $action): bool => str_starts_with($action, 'TRASH EMPTY:'))),
		));
	}

	/** A dry-run shows the changes of each user and changes nothing, nor prepares the folders of the users. */
	public function testADryRunShowsTheChangesOfEachUser(): void {
		$this->paperless->documents = [$this->document(1, self::ALICE)];
		$this->paperless->contents[1] = '%PDF-content';

		$report = $this->service->run(true);

		self::assertSame(['[alice] EXPORT P1: ' . $this->path(1)], $report->actions);
		self::assertSame([], $this->filesOf('alice'));
		self::assertSame([], array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'prepare'));
		self::assertSame([], $this->activities);
	}

	/** The inbox alone, with the export off: the uploads of each user, and no read of the documents. */
	public function testTheInboxRunsWithoutTheExport(): void {
		$this->configService->save(['export_enabled' => false] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->paperless->documents = [$this->document(1, self::ALICE)];

		$report = $this->service->run();

		self::assertSame([1, 0], [$report->importsSubmitted, $report->exported]);
	}

	/** The export alone, with the inbox off: the files of the inboxes stay where they are. */
	public function testTheExportRunsWithoutTheInbox(): void {
		$this->configService->save(['inbox_enabled' => false] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';

		$report = $this->sync([$this->document(1, self::ALICE)]);

		self::assertSame([0, 1], [$report->importsSubmitted, $report->exported]);
		self::assertSame([], $this->paperless->uploads);
	}

	/** The run of one document that the webhook asks for reaches the archives that get it or have a copy of it, and no other. */
	public function testTheRunOfOneDocumentReachesTheArchivesThatGetItOrHaveACopy(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->sync([$this->document(1, self::ALICE), $this->document(2, null)]);
		$this->paperless->documents = [$this->document(1, self::BOB), $this->document(2, null)];
		$this->storage->calls = [];
		$this->activities = [];

		$report = $this->service->syncDocument(1);

		self::assertSame(['[alice] REMOVE REASSIGNED P1: ' . $this->path(1), '[bob] EXPORT P1: ' . $this->path(1)], $report->actions);
		self::assertSame(['alice', 'bob'], array_values(array_unique(array_map(static fn (array $call): string => $call[1], array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'test' && $call[1] !== 'paperless')))));
		self::assertSame(['alice', 'bob'], array_map(static fn (TestActivityEvent $event): string => $event->getAffectedUser(), $this->activities), 'The target user, whose archive the run does not reach, gets no entry.');
	}

	/** Paperless may give the ID of a document as a string of digits: the run of that document reaches the same archives. */
	public function testTheRunOfADocumentWithItsIdAsDigitsReachesTheArchivesThatGetItOrHaveACopy(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->sync([$this->document(1, self::ALICE)]);
		$this->paperless->documents = [['id' => '1'] + $this->document(1, self::BOB)];

		$report = $this->service->syncDocument(1);

		self::assertSame(['[alice] REMOVE REASSIGNED P1: ' . $this->path(1), '[bob] EXPORT P1: ' . $this->path(1)], $report->actions);
	}

	/** The webhook names a document that Paperless doesn't show the account: no archive changes. */
	public function testTheRunOfADocumentThatPaperlessDoesNotShowChangesNothing(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->sync([$this->document(1, self::ALICE)]);

		$report = $this->service->syncDocument(99);

		self::assertSame([], $report->actions);
	}

	/** "Forget" asks every archive of per-user ownership to write the copies anew. */
	public function testForgettingReachesTheCopiesOfEveryUser(): void {
		$this->sync([$this->document(1, self::ALICE), $this->document(2, null), $this->document(3, self::BOB)]);

		self::assertSame([2, 1, 3], $this->service->forget());
		self::assertSame(DocumentFingerprint::PENDING, $this->state->exportsOfOthers['alice'][1]['fingerprint']);
		self::assertSame(DocumentFingerprint::PENDING, $this->state->exportsOfOthers['bob'][3]['fingerprint']);
		self::assertSame(DocumentFingerprint::PENDING, $this->state->exports[2]['fingerprint']);
	}

	/**
	 * A file in alice's inbox with the content of a document of the target user, which the account
	 * of the app owns, leaves that document as it is: it keeps its owner, its copy stays in the
	 * archive of the target user, and alice's file goes up as a document of her own.
	 */
	public function testAFileWithTheContentOfADocumentOfTheTargetUserLeavesItsOwnerAsItIs(): void {
		$this->sync([$this->document(5, self::ACCOUNT)]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/same.pdf'] = '%PDF-content';
		$this->paperless->originals[hash('sha256', '%PDF-content')] = 5;

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['same.pdf'], array_keys($this->paperless->uploads));
		self::assertSame([$this->path(5)], array_keys($this->storage->files), 'The copy stays with the target user.');
		self::assertSame([self::INBOX . '/same.pdf'], array_keys($this->filesOf('alice')), 'The file stays until Paperless has imported it.');
		self::assertSame([], $this->archiveDeletions());
		self::assertSame([1, 0], [$report->users['alice']['importsSubmitted'], $report->users['alice']['importsSucceeded']]);
	}

	/**
	 * An upload of alice whose answer never came, which Paperless imported all the same, ends as
	 * imported in the next run without a second upload, and its document, which the account of
	 * the app owns, becomes hers.
	 */
	public function testAnUploadWhoseAnswerNeverCameStillEndsAsImported(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(900);

		$report = $this->sync([['added' => '2026-08-28T12:05:00+02:00'] + $this->document(77, self::ACCOUNT)]);

		self::assertSame([[77, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame([], $this->paperless->uploads);
		self::assertSame([$this->path(77)], array_keys($this->filesOf('alice')), 'The file left the inbox, and the copy of its document is hers.');
		self::assertSame(1, $report->users['alice']['importsSucceeded']);
	}

	/**
	 * A document of the account of the app counts as alice's own upload only when its ID is higher
	 * than the one that the record of her upload keeps: without an upload of her file, or with a
	 * document that Paperless had before it, her file goes up, and the document keeps its owner.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function documentsOfTheAccountThatAreNoUploadOfTheFile(): array {
		return [
			'a file without an earlier upload' => [false],
			'a document that Paperless had before the first upload' => [true],
		];
	}

	#[DataProvider('documentsOfTheAccountThatAreNoUploadOfTheFile')]
	public function testAFileWithTheContentOfADocumentOfTheAccountGoesUpWithoutProofOfItsUpload(bool $failedBefore): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		if ($failedBefore) {
			$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
			$this->sync([]);
			$this->paperless->uploadFailures = [];
			$this->paperless->uploadAttempts = [];
			// The file waits for a day after the lost answer before it goes up again.
			$this->clock->advance(86400);
		}

		$this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['scan.pdf'], array_keys($this->paperless->uploads));
		self::assertArrayHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'));
	}

	/**
	 * While an upload of bob waits for its owner, a document of the account may be his: alice's
	 * file with its content waits, neither uploaded nor deleted.
	 */
	public function testAFileWithTheContentOfAHeldDocumentWaits(): void {
		$this->state->saveSend('bob', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/same.pdf'] = '%PDF-content';
		$this->paperless->originals[hash('sha256', '%PDF-content')] = 5;

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame([[], []], [$this->paperless->uploadAttempts, $this->paperless->ownerChanges]);
		self::assertSame([self::INBOX . '/same.pdf'], array_keys($this->filesOf('alice')));
		self::assertSame('retry', $this->state->importsOfOthers['alice'][self::INBOX . '/same.pdf']['status']);
		self::assertSame(0, $report->users['alice']['importsSucceeded']);
	}

	/** An upload of alice in a run holds the documents of the account for the inboxes after hers in the same run. */
	public function testAnUploadOfTheRunHoldsTheDocumentsOfTheAccountForTheInboxesAfterIt(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->storage->filesOfOthers['bob'][self::INBOX . '/same.pdf'] = '%PDF-content';
		$this->paperless->originals[hash('sha256', '%PDF-content')] = 5;

		$this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts);
		self::assertSame('retry', $this->state->importsOfOthers['bob'][self::INBOX . '/same.pdf']['status']);
		self::assertSame([self::INBOX . '/same.pdf'], array_keys($this->filesOf('bob')));
	}

	/**
	 * A task that Paperless still lists a day after the upload, and one that its queue lost.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function listedTasks(): array {
		return ['a task that Paperless lists' => [true], 'a task that Paperless lost' => [false]];
	}

	/**
	 * Paperless has not finished alice's upload a day later, and bob has a document with its
	 * content: the upload doesn't end on bob's document. While Paperless lists the task, the file
	 * goes to the error folder, as Paperless may still import it; otherwise it goes up again. No
	 * owner changes, and alice's activity names no document of bob.
	 */
	#[DataProvider('listedTasks')]
	public function testAnUnfinishedUploadDoesNotEndOnADocumentOfAnotherUser(bool $listed): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(86400);
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 2;
		if (!$listed) {
			$this->paperless->tasks['task-1'] = ['status' => 'PENDING', 'message' => 'Paperless does not list the task.', 'listed' => false];
		}

		$report = $this->sync([$this->document(2, self::BOB)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'delete' && $call[1] === 'alice'), 'Nothing of alice is deleted.');
		self::assertSame(0, $report->users['alice']['importsSucceeded']);
		self::assertSame([], array_filter($this->activities, static fn (TestActivityEvent $event): bool => str_contains(json_encode($event->getSubjectParameters(), JSON_THROW_ON_ERROR), '"document":2')), 'No activity names the document of bob.');
		$import = $this->state->importsOfOthers['alice'][self::INBOX . '/scan.pdf'] ?? null;
		if ($listed) {
			self::assertNull($import);
			self::assertSame(1, $report->users['alice']['importsFailed']);
			self::assertNotContains(self::INBOX . '/scan.pdf', array_keys($this->filesOf('alice')), 'The file went to the error folder.');
		} else {
			self::assertSame('retry', $import['status'] ?? null, 'The file goes up again.');
			self::assertSame(TestClock::START, $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['created_at'] ?? null, 'The record of its upload stays.');
			self::assertArrayHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'));
		}
	}

	/**
	 * The target user has no user of Paperless, so their inbox counts the documents that go to
	 * their archive: those without an owner, of the account of the app while nothing is held, and
	 * of an owner without a user of Nextcloud. A file with the content of bob's document goes up.
	 *
	 * @return array<string, array{int|null, bool}>
	 */
	public static function documentsForTheInboxOfTheTargetUser(): array {
		return [
			'a document of bob' => [self::BOB, false],
			'a document without an owner' => [null, true],
			'a document of the account' => [self::ACCOUNT, true],
			'a document of dave, whom Nextcloud does not know' => [self::DAVE, true],
		];
	}

	#[DataProvider('documentsForTheInboxOfTheTargetUser')]
	public function testTheInboxOfTheTargetUserCountsOnlyTheDocumentsOfTheTargetUser(?int $owner, bool $imported): void {
		$this->storage->files[self::INBOX . '/brief.pdf'] = '%PDF-content';
		$this->paperless->originals[hash('sha256', '%PDF-content')] = 2;

		$report = $this->sync([$this->document(2, $owner)]);

		self::assertSame($imported ? [] : ['brief.pdf'], array_keys($this->paperless->uploads));
		self::assertSame(!$imported, array_key_exists(self::INBOX . '/brief.pdf', $this->storage->files));
		self::assertSame($imported ? 1 : 0, $report->users['paperless']['importsSucceeded']);
		self::assertSame([], $this->paperless->ownerChanges);
	}

	/**
	 * Alice's upload waits for its task, and her file leaves the inbox before the task ends: the
	 * record of the upload follows the task, so its document gets her as its owner and reaches her
	 * archive in the run that sees it, never that of the target user.
	 */
	public function testAPendingUploadWhoseFileLeavesTheInboxGetsItsOwner(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertContains('[alice] IMPORT SUCCESS: ' . self::INBOX . '/scan.pdf -> P77', $report->actions, 'Her report names the document of her file.');
		self::assertNotSame([], array_filter($this->activities, static fn (TestActivityEvent $event): bool => $event->getAffectedUser() === 'alice' && str_contains(json_encode($event->getSubjectParameters(), JSON_THROW_ON_ERROR), '"document":77')), 'Her Activity names it.');
		self::assertSame([], $this->state->uploads, 'The record ends once the document has its owner.');
		self::assertNotContains(77, $this->paperless->documentReads, 'The run takes the owner from the documents that it read.');
	}

	/**
	 * Alice's upload lost its answer, and Paperless created its document before her next attempt:
	 * the run gives the document its owner at once, by its content and its ID, and the attempt
	 * then ends the file as imported, without a second upload.
	 */
	public function testAnUploadWhoseAnswerNeverCameGetsItsOwnerBeforeItsNextAttempt(): void {
		$this->lostAnswer();
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		$this->clock->advance(900);

		$this->sync([$this->document(77, $this->ownerOf77())]);

		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts, 'The attempt finds the document of the upload and uploads nothing.');
		self::assertArrayNotHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'));
		self::assertSame([], $this->state->uploads);
	}

	/**
	 * The file whose upload lost its answer leaves the inbox, or changes, before the next attempt:
	 * the record of the upload still finds its document.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function filesAfterALostAnswer(): array {
		return ['a file that leaves the inbox' => [null], 'a file that changes' => ['%PDF-alice, signed']];
	}

	#[DataProvider('filesAfterALostAnswer')]
	public function testTheDocumentOfALostAnswerGetsItsOwnerWhenTheFileLeavesOrChanges(?string $content): void {
		$this->lostAnswer();
		if ($content === null) {
			unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		} else {
			$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = $content;
		}
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(900);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertSame($content === null ? ['scan.pdf'] : ['scan.pdf', 'scan.pdf'], $this->paperless->uploadAttempts, 'A changed file goes up with its new content.');
	}

	/**
	 * The proof of a lost upload is the ID of its document, not a clock: Paperless says that it
	 * added the document two days before the upload, as a clock of Paperless that runs behind
	 * would, and the document is alice's all the same, on Paperless-ngx 3.x by its SHA-256 and on
	 * 2.x by its MD5 and its original. The file never goes up again.
	 *
	 * @return array<string, array{string}>
	 */
	public static function linesOfPaperless(): array {
		return ['Paperless-ngx 3.x' => ['sha256'], 'Paperless-ngx 2.x' => ['md5']];
	}

	#[DataProvider('linesOfPaperless')]
	public function testTheProofOfALostUploadNeedsNoClock(string $checksum): void {
		$this->lostAnswer();
		$this->paperless->originals[hash($checksum, '%PDF-alice')] = 77;
		$this->paperless->originalContents[77] = '%PDF-alice';
		$this->clock->advance(900);

		$report = $this->sync([['added' => '2026-08-26T10:00:00+02:00'] + $this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts);
		self::assertSame(1, $report->users['alice']['importsSucceeded']);
		self::assertSame([], $this->state->uploads, 'The record ends on the document that the attempt gave its owner.');
	}

	/**
	 * Paperless lists alice's task unfinished a day after the upload, so her file moves to the
	 * error folder, and finishes it an hour later: the record follows the task, the document gets
	 * her as its owner, and her report names it. The file in the error folder stays, and so does a
	 * file that changed since its upload, which goes up again with its new content.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function filesOfLateTasks(): array {
		return ['an unchanged file' => [false], 'a changed file' => [true]];
	}

	#[DataProvider('filesOfLateTasks')]
	public function testAnUploadThatPaperlessFinishesLateGetsItsOwner(bool $changed): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		if ($changed) {
			$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice, signed';
		}
		$this->clock->advance(86400);
		$this->sync([]);
		self::assertSame($changed ? [] : ['Fehler/scan.pdf'], array_values(array_filter(array_map(static fn (string $path): string => substr($path, strlen('Dokumente/Paperless/')), array_keys($this->filesOf('alice'))), static fn (string $path): bool => str_starts_with($path, 'Fehler/scan.pdf') && !str_ends_with($path, '.txt'))));
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertContains('[alice] IMPORT SUCCESS: ' . self::INBOX . '/scan.pdf -> P77', $report->actions);
		if (!$changed) {
			self::assertArrayHasKey('Dokumente/Paperless/Fehler/scan.pdf', $this->filesOf('alice'), 'Nothing is deleted.');
		}
	}

	/** An upload waits for its task when an administrator turns the inbox off: its record follows it all the same. */
	public function testAnUploadGetsItsOwnerWithTheInboxTurnedOff(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->configService->save(['inbox_enabled' => false] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);

		$held = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([], array_filter($held->actions, static fn (string $action): bool => str_contains($action, 'EXPORT')), 'While the task runs, the documents of the account wait.');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * The webhook calls for a new document of the account while an upload may have created it,
	 * also once the record only watches for it: the call leaves it to a scheduled run, which gives
	 * it its owner.
	 *
	 * @return array<string, array{int}>
	 */
	public static function waitsOfARecord(): array {
		return ['an open record' => [300], 'a watching record' => [2 * 86400]];
	}

	#[DataProvider('waitsOfARecord')]
	public function testTheWebhookLeavesADocumentOfTheAccountWhileAnUploadMayCreateIt(int $after): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->lostAnswer();
		$this->clock->advance($after);
		$this->paperless->documents = [$this->document(77, self::ACCOUNT)];
		$this->paperless->contents[77] = '%PDF-content';
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);

		$report = $this->service->syncDocument(77);

		self::assertSame([[], [], []], [$report->actions, $this->storage->files, $this->paperless->ownerChanges]);
		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * Alice moves her file back from the error folder after Paperless created its document late:
	 * the file ends as imported, and doesn't become a second document.
	 */
	public function testAFileMovedBackFromTheErrorFolderEndsAsImported(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(86400);
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(3600);
		$this->sync([$this->document(77, self::ACCOUNT)]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->clock->advance(3600);

		$report = $this->sync([$this->document(77, $this->ownerOf77())]);

		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts);
		self::assertSame(1, $report->users['alice']['importsSucceeded']);
		self::assertArrayNotHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'));
	}

	/**
	 * A record ends, and nothing is held for good: without a task, a day after an answer that never
	 * came it holds nothing any more; 30 days after its upload it ends, and the report says that
	 * no document appeared; a task that ended without a document ends it at once. A document that
	 * someone gave the account by hand, of another content, then goes to the target user again.
	 *
	 * @return array<string, array{\Closure(self): void, list<string>}>
	 */
	public static function endsOfRecords(): array {
		return [
			'a day after an answer that never came' => [static function (self $test): void {
				$test->lostAnswer();
				unset($test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
				$test->clock->advance(86400);
			}, []],
			'30 days after the upload' => [static function (self $test): void {
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$test->clock->advance(30 * 86400);
			}, ['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it']],
			'a task without a document' => [static function (self $test): void {
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$test->paperless->tasks['task-1'] = ['status' => 'FAILURE', 'message' => 'Unsupported mime type', 'documentId' => null];
				$test->clock->advance(300);
			}, []],
		];
	}

	/**
	 * @param \Closure(self): void $arrange
	 * @param list<string> $errors
	 */
	#[DataProvider('endsOfRecords')]
	public function testARecordOfAnUploadEnds(\Closure $arrange, array $errors): void {
		$arrange($this);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		self::assertSame([], $this->paperless->ownerChanges, 'The document of other content keeps its owner.');
		foreach ($errors as $error) {
			self::assertContains($error, $this->errorsOf($report, 'alice'));
		}
		if ($errors !== []) {
			self::assertSame([], $this->state->uploads);
		}
	}

	/**
	 * Alice and bob uploaded files of the same content, and both answers got lost: the document of
	 * that content that Paperless created after both gets neither owner, stays with the account,
	 * and both reports name it.
	 */
	public function testTwoUploadsOfTheSameContentGiveTheDocumentToNeither(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-same';
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf'] = '%PDF-same';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->paperless->originals[hash('sha256', '%PDF-same')] = 77;
		$this->clock->advance(2 * 86400);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'], $this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf']);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(5, self::ACCOUNT)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT')), 'The documents of the account stay where they are.');
		$error = 'Paperless created the document 77 with its content after the uploads of more than one user, so it stays with the account of the app until someone in Paperless gives it its owner';
		self::assertContains('Import ' . self::INBOX . "/scan.pdf: {$error}", $this->errorsOf($report, 'alice'));
		self::assertContains('Import ' . self::INBOX . "/scan.pdf: {$error}", $this->errorsOf($report, 'bob'));
		$this->clock->advance(300);

		// Someone in Paperless gives the document to alice: both records end, and nothing waits any more.
		$report = $this->sync([$this->document(77, self::ALICE), $this->document(5, self::ACCOUNT)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], $this->state->uploads, 'Both records ended.');
		self::assertSame([], [...$this->errorsOf($report, 'alice'), ...$this->errorsOf($report, 'bob')]);
		self::assertContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
	}

	/** Paperless can't name the owner of a document that two records found: the run holds the documents of the account, and says why. */
	public function testTwoUploadsOfTheSameContentHoldWhileTheOwnerIsUnknown(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-same';
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf'] = '%PDF-same';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->paperless->originals[hash('sha256', '%PDF-same')] = 77;
		$this->clock->advance(2 * 86400);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'], $this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf']);
		$this->paperless->documentException = new RuntimeException('Paperless answered with HTTP 500');

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertNotContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		self::assertContains('Import ' . self::INBOX . '/scan.pdf: Paperless answered with HTTP 500', $this->errorsOf($report, 'alice'));
		self::assertCount(2, $this->state->uploads, 'Both records stay.');
	}

	/**
	 * The task of alice's upload names the document that bob's record without a task finds by
	 * its content: alice gets it, and bob's record looks on for its own document, without an error.
	 */
	public function testADocumentThatATaskNamesStaysThatTasks(): void {
		$sha256 = hash('sha256', '%PDF-same');
		$record = ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-same'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START];
		$this->state->saveUpload('alice', $sha256, '', ['task_id' => 'task-1'] + $record);
		$this->state->saveUpload('bob', $sha256, '', ['task_id' => ''] + $record);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->originals[$sha256] = 77;
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertSame([], $this->errorsOf($report, 'bob'));
		self::assertNotNull($this->state->findUploads('bob', $sha256)[0] ?? null, 'Bob\'s record looks on.');
		self::assertNull($this->state->findUploads('alice', $sha256)[0] ?? null);
	}

	/**
	 * Alice's upload lost its answer: for a day her file waits instead of going up again, so that
	 * a second upload can't fail as a duplicate of the first one's document, or create a second
	 * one, while the first leaves its document with the account. The document that the first
	 * upload creates gets her as its owner.
	 */
	public function testAFileWaitsForADayAfterALostAnswer(): void {
		$this->lostAnswer();
		$this->clock->advance(900);

		$report = $this->sync([]);

		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts, 'The file did not go up again.');
		self::assertContains('Import ' . self::INBOX . '/scan.pdf: An earlier upload of this content got no answer from Paperless, which may still create its document, so the file waits up to a day before it goes up again (attempt 2, the next in 30 minutes)', $this->errorsOf($report, 'alice'));
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(3600);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts);
	}

	/**
	 * A day after a lost answer, alice's file goes up again, and the record follows its content
	 * instead of the new task: when the first upload then creates its document and Paperless-ngx
	 * 2.x refuses the second as its duplicate, the document still gets her as its owner, and the
	 * target user never gets it.
	 */
	public function testARetryAfterALostAnswerThatFailsAsADuplicateStillGivesTheDocumentItsOwner(): void {
		$this->lostAnswer();
		$this->clock->advance(86400);

		$this->sync([]);

		self::assertSame(['scan.pdf', 'scan.pdf'], $this->paperless->uploadAttempts);
		self::assertSame('', $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['task_id'] ?? null, 'The record follows the content.');
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->paperless->tasks['task-1'] = ['status' => 'FAILURE', 'message' => 'scan.pdf: Not consuming scan.pdf: It is a duplicate of Strom August (#77).'];
		$this->clock->advance(300);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * A sent file whose upload lost its answer waits for a day too, without using up its attempts,
	 * and then goes up again.
	 */
	public function testASentFileWaitsForADayAfterALostAnswer(): void {
		$send = $this->sendService();
		$this->queueSend('Scans/receipt.pdf', '%PDF-alice');
		$this->paperless->uploadException = new RuntimeException('Paperless did not answer in time');
		$send->process();
		$this->paperless->uploadException = null;
		$this->clock->advance(900);

		$send->process();

		self::assertSame(['receipt.pdf'], $this->paperless->uploadAttempts);
		$sent = $this->state->allSends()[0] ?? [];
		self::assertSame([SendService::RETRY, 1], [$sent['status'] ?? null, $sent['attempts'] ?? null]);
		self::assertStringContainsString('got no answer from Paperless', (string)($sent['last_error'] ?? ''));
		$this->clock->advance(86400);

		$send->process();

		self::assertSame(['receipt.pdf', 'receipt.pdf'], $this->paperless->uploadAttempts);
		self::assertSame('', $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['task_id'] ?? null);
	}

	/** Paperless can't answer the search of a record: the run holds the documents of the account, and says why. */
	public function testAFailedSearchHoldsTheDocumentsOfTheAccount(): void {
		$this->lostAnswer();
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->clock->advance(2 * 86400);
		$this->paperless->findException = new RuntimeException('Paperless answered with HTTP 500');

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertNotContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		self::assertContains('Import ' . self::INBOX . '/scan.pdf: Paperless answered with HTTP 500', $this->errorsOf($report, 'alice'));
		self::assertNotSame([], $this->state->uploads, 'The record stays.');
	}

	/**
	 * Once no record holds, a document of the account with other content keeps its owner and goes
	 * to the target user, also while a record still looks for its own document.
	 */
	public function testADocumentOfTheAccountWithOtherContentKeepsItsOwner(): void {
		$this->lostAnswer();
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->clock->advance(2 * 86400);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame(['[paperless] EXPORT P5: ' . $this->path(5)], $report->actions);
		self::assertSame([], $this->paperless->ownerChanges);
		self::assertCount(1, $this->state->uploads, 'The record looks for its document until 30 days after the upload.');
	}

	/** Single ownership keeps no record, and asks Paperless nothing more than before. */
	public function testSingleOwnershipKeepsNoRecordAndAsksNothingMore(): void {
		$this->configService->save(self::validSettings(), 'test-token');
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-scan';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->clock->advance(900);

		$this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame([], $this->state->uploads);
		self::assertSame([hash('sha256', '%PDF-scan'), hash('sha256', '%PDF-scan')], $this->paperless->searches, 'One search before each upload.');
		self::assertSame([[], 0], [$this->paperless->documentReads, $this->paperless->accountReads]);
	}

	/** While a record holds the documents of the account, the report says whose upload, and since when, without naming a document. */
	public function testTheReportSaysWhoseUploadHoldsTheDocumentsOfTheAccount(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertContains('UPLOADS WAITING: the documents of the account of the app stay where they are while an upload may still create its document, of alice (2026-08-28 10:00 UTC).', $report->actions);
		self::assertContains(['type' => SyncReport::TYPE_UPLOADS_WAITING, 'values' => ['uploads' => 'alice (2026-08-28 10:00 UTC)', 'count' => 1]], $report->entries);
	}

	/** A dry-run shows where the document of an upload goes, and changes neither its owner nor the record. */
	public function testADryRunShowsTheDocumentOfAnUploadWithItsUser(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->documents = [$this->document(77, self::ACCOUNT)];
		$this->paperless->contents[77] = '%PDF-content';

		$report = $this->service->run(true);

		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertSame([[], 1], [$this->paperless->ownerChanges, count($this->state->uploads)]);
	}

	/**
	 * Paperless no longer lists the task of an upload, or names no document for it: the record
	 * looks for its document by its content, as after an answer that never came.
	 *
	 * @return array<string, array{array{status: string, message: string, documentId?: int|null, listed?: bool}}>
	 */
	public static function tasksWithoutTheirDocument(): array {
		return [
			'a task that Paperless lost' => [['status' => 'PENDING', 'message' => '', 'listed' => false]],
			'a task that names no document' => [['status' => 'SUCCESS', 'message' => '', 'documentId' => null]],
		];
	}

	/** @param array{status: string, message: string, documentId?: int|null, listed?: bool} $task */
	#[DataProvider('tasksWithoutTheirDocument')]
	public function testARecordWhoseTaskNamesNoDocumentFindsItByItsContent(array $task): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = $task;
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(300);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * The document that a task names keeps an owner that someone gave it in Paperless meanwhile,
	 * and the record ends; one that the inbox gave its owner already ends it as well.
	 *
	 * @return array<string, array{int}>
	 */
	public static function ownersOfTheDocumentOfATask(): array {
		return ['an owner given by hand' => [self::BOB], 'the owner given by the inbox' => [self::ALICE]];
	}

	#[DataProvider('ownersOfTheDocumentOfATask')]
	public function testARecordEndsOnTheDocumentOfItsTaskWithAnOwner(int $owner): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);

		$this->sync([$this->document(77, $owner)]);

		self::assertSame([[], []], [$this->paperless->ownerChanges, $this->state->uploads]);
	}

	/**
	 * A document with the content of a record that another user's task names is that task's: the
	 * record by content doesn't take it.
	 */
	public function testARecordDoesNotTakeTheDocumentOfAnotherUsersTask(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-same';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->state->saveUpload('bob', hash('sha256', '%PDF-same'), '', ['md5' => hash('md5', '%PDF-same'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->originals[hash('sha256', '%PDF-same')] = 77;
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertSame(['bob'], array_column($this->state->uploads, 'user_id'), 'The record of bob looks on.');
	}

	/**
	 * Paperless refuses the owner of the document of a record: the record waits for it while the
	 * refusal may pass, and the document stays where it is; a refusal for good ends the record,
	 * and the document keeps its owner, which the report says.
	 */
	public function testARecordWaitsWhilePaperlessRefusesTheOwner(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->ownerException = new RuntimeException('Paperless answered with HTTP 503');
		$this->clock->advance(300);

		$waiting = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([[], 1], [array_filter($waiting->actions, static fn (string $action): bool => str_contains($action, 'P77')), count($this->state->uploads)]);
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not make the user 1 the owner of the document 77: HTTP 403.', 403);

		$ended = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([], $this->state->uploads);
		self::assertContains('Import ' . self::INBOX . '/scan.pdf: Paperless refused to change the owner of the document 77, which keeps the owner that Paperless gave it: Paperless did not make the user 1 the owner of the document 77: HTTP 403.', $this->errorsOf($ended, 'alice'));
	}

	/** While Paperless doesn't name its account, the export waits for an upload of bob, and a record of alice still ends after 30 days. */
	public function testARecordEndsWhilePaperlessDoesNotNameItsAccount(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->accountId = null;
		$this->clock->advance(30 * 86400);
		$this->state->saveSend('bob', 12, ['path' => 'Scans/receipt.pdf', 'status' => 'pending', 'task_id' => 'task-9']);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame([0, []], [$report->exported, $this->state->uploads]);
		self::assertContains('Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it', $this->errorsOf($report, 'alice'));
	}

	/** The records of a user who has no user of Paperless any more end, as their documents stay with the account. */
	public function testARecordOfAUserWithoutAUserOfPaperlessEnds(): void {
		$this->state->saveUpload('carol', hash('sha256', '%PDF-carol'), '', ['created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame([[], ['[paperless] EXPORT P5: ' . $this->path(5)]], [$this->state->uploads, $report->actions]);
	}

	/** Without the export, the run still settles the records, with the owners that Paperless names. */
	public function testTheRunSettlesTheRecordsWithoutTheExport(): void {
		$this->configService->save(['export_enabled' => false] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);

		$this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([[[77, self::ALICE]], []], [$this->paperless->ownerChanges, $this->state->uploads]);
	}

	/**
	 * A file that alice sent to Paperless loses the answer of each upload until the send gives up:
	 * the record of the upload outlives the send, and the document that Paperless created all the
	 * same gets her as its owner.
	 */
	public function testASendThatGivesUpGivesItsLateDocumentItsOwner(): void {
		$send = $this->sendService();
		$this->queueSend('Scans/receipt.pdf', '%PDF-alice');
		$this->paperless->uploadException = new RuntimeException('Paperless did not answer in time');
		for ($attempt = 0; $attempt < SendService::MAX_ATTEMPTS; ++$attempt) {
			$send->process();
			$this->clock->advance(ImportExecutor::MAX_RETRY_DELAY);
		}
		self::assertSame([], $this->state->allSends(), 'The send gave up.');
		$this->paperless->uploadException = null;
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * Paperless has not finished the task of a sent file a day after the upload, so the send ends,
	 * and it finishes the task an hour later: the record follows the task, and the document gets
	 * alice as its owner.
	 */
	public function testASendThatPaperlessFinishesLateGivesItsDocumentItsOwner(): void {
		$send = $this->sendService();
		$this->queueSend('Scans/receipt.pdf', '%PDF-alice');
		$send->process();
		$this->clock->advance(86400);
		$send->process();
		self::assertSame([], $this->state->allSends(), 'The send ended a day after the upload.');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(3600);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/** Send to Paperless, with the doubles of the run. */
	private function sendService(): SendService {
		$logger = $this->createStub(LoggerInterface::class);

		return new SendService($this->configService, $this->paperless, $this->state, $this->storage, $this->notificationPublisher($this->status, $this->storage, $this->clock, $logger), $this->clock, $logger, $this->ownerMapping());
	}

	/** A file that a user, alice unless named, sent to Paperless from Files. */
	private function queueSend(string $path, string $content, string $user = 'alice'): void {
		if ($user === 'paperless') {
			$this->storage->files[$path] = $content;
		} else {
			$this->storage->filesOfOthers[$user][$path] = $content;
		}
		$this->state->saveSend($user, $this->storage->fileId($path, $user), ['path' => $path, 'status' => SendService::QUEUED]);
	}

	/**
	 * For a day after an answer that never came, the record holds the documents of the account: a
	 * document of other content that someone gave the account by hand waits, and goes to the
	 * target user once the day is over.
	 */
	public function testAnOpenRecordWithoutATaskHoldsTheDocumentsOfTheAccount(): void {
		$this->lostAnswer();
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->clock->advance(86400 - 1);

		$held = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertNotContains('[paperless] EXPORT P5: ' . $this->path(5), $held->actions);
		$this->clock->advance(1);

		self::assertContains('[paperless] EXPORT P5: ' . $this->path(5), $this->sync([$this->document(5, self::ACCOUNT)])->actions);
	}

	/** A document of the account that Paperless had with the content before the upload is no document of the upload: it keeps its owner. */
	public function testARecordDoesNotTakeADocumentThatPaperlessHadBeforeTheUpload(): void {
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->lostAnswer();
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->clock->advance(2 * 86400);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([[], 77], [$this->paperless->ownerChanges, $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['known_id'] ?? null]);
		self::assertContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
	}

	/**
	 * Paperless refuses for a reason that may pass to give the owner to the document that a record
	 * found by its content, a day after its answer got lost: the run holds the documents of the
	 * account, and the report of the user says why; the next run asks again.
	 */
	public function testARecordWaitsForTheOwnerOfADocumentThatItFoundByItsContent(): void {
		$this->lostAnswer();
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->paperless->ownerException = new RuntimeException('Paperless answered with HTTP 503');
		$this->clock->advance(2 * 86400);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([], array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT')));
		self::assertContains('Import ' . self::INBOX . '/scan.pdf: Paperless answered with HTTP 503', $this->errorsOf($report, 'alice'));
		$this->paperless->ownerException = null;

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * A record that ends, one of a user without a user of Paperless, one whose task still runs and
	 * one without a document leave the records after them to be settled in the same run.
	 */
	public function testEachRecordIsSettledOnItsOwn(): void {
		$this->state->saveUpload('bob', hash('sha256', '%PDF-old'), '', ['created_at' => TestClock::START - 31 * 86400, 'last_attempt_at' => TestClock::START - 31 * 86400]);
		$this->state->saveUpload('carol', hash('sha256', '%PDF-carol'), '', ['created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->state->saveUpload('bob', hash('sha256', '%PDF-bob'), '', ['task_id' => 'task-8', 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->state->saveUpload('bob', hash('sha256', '%PDF-gone'), '', ['created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([[77, self::ALICE]], $this->paperless->ownerChanges);
		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertSame([hash('sha256', '%PDF-bob'), hash('sha256', '%PDF-gone')], array_column($this->state->allUploads(), 'sha256'));
	}

	/**
	 * Paperless no longer lists the task of a record, and has no document of its content: the record
	 * goes on without the task, as after an answer that never came; a dry-run keeps it as it is.
	 */
	public function testARecordWhoseTaskPaperlessLostGoesOnWithoutIt(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = ['status' => 'PENDING', 'message' => '', 'listed' => false];
		$this->clock->advance(300);
		$this->paperless->documents = [];

		$this->service->run(true);

		self::assertSame('task-1', $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['task_id'] ?? null);

		$this->sync([]);

		self::assertSame('', $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['task_id'] ?? null);
	}

	/** Paperless may give the owner of a document as a string of digits: the document of the account gets its owner all the same. */
	public function testTheDocumentOfARecordWithItsOwnerAsDigitsGetsItsOwner(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);

		$this->assertTheDocumentIsAlices($this->sync([['owner' => (string)self::ACCOUNT] + $this->document(77, null)]));
	}

	/** The report names the uploads of each user once, since the first of them. */
	public function testTheReportNamesEachUserWithTheirFirstUpload(): void {
		$this->state->saveUpload('alice', hash('sha256', '%PDF-later'), '', ['task_id' => 'task-8', 'created_at' => TestClock::START + 60, 'last_attempt_at' => TestClock::START + 60]);
		$this->state->saveUpload('alice', hash('sha256', '%PDF-first'), '', ['task_id' => 'task-9', 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->state->saveUpload('bob', hash('sha256', '%PDF-bob'), '', ['task_id' => 'task-7', 'created_at' => TestClock::START + 120, 'last_attempt_at' => TestClock::START + 120]);
		$this->clock->advance(300);

		$report = $this->sync([]);

		self::assertContains(['type' => SyncReport::TYPE_UPLOADS_WAITING, 'values' => ['uploads' => 'alice (2026-08-28 10:00 UTC), bob (2026-08-28 10:02 UTC)', 'count' => 2]], $report->entries);
	}

	/**
	 * The second task of a further upload of the same content: Paperless-ngx 2.x refuses it as a
	 * duplicate of the first upload's document, 3.x creates a second document.
	 *
	 * @return array<string, array{array<string, int|string|null>, list<int>}>
	 */
	public static function secondTasks(): array {
		return [
			'Paperless-ngx 2.x refuses the second upload as a duplicate' => [['status' => 'FAILURE', 'message' => 'scan.pdf: Not consuming scan.pdf: It is a duplicate of Strom August (#77).'], [77]],
			'Paperless-ngx 3.x creates a second document' => [['status' => 'SUCCESS', 'message' => '', 'documentId' => 78], [77, 78]],
		];
	}

	/**
	 * Paperless still queues the task of alice's upload a day later, so her file moves to the error
	 * folder; she moves it back, and it goes up again before Paperless gets to the first task. The
	 * record follows both tasks: each document that they create gets her as its owner. On 2.x, the
	 * run that sees both tasks ended judges the second as a duplicate while the account still owns
	 * the first one's document, so the moved-back file goes to the error folder again, and the same
	 * run gives her the document.
	 *
	 * @param array<string, int|string|null> $second
	 * @param list<int> $documents
	 */
	#[DataProvider('secondTasks')]
	public function testAFileMovedBackWhilePaperlessStillQueuesItsFirstTaskGetsTheDocumentsOfBothTasks(array $second, array $documents): void {
		$actions = $this->moveBackWhileTheFirstTaskWaits();
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['task-2'] = $second;
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = $documents[count($documents) - 1];
		$this->clock->advance(300);

		$actions = [...$actions, ...$this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), $documents))->actions];

		$this->assertTheDocumentsAreAlices($documents, $actions);
		self::assertSame([], $this->state->allUploads(), 'Both tasks ended, and so did the record.');
		if (count($documents) === 1) {
			self::assertArrayHasKey('Dokumente/Paperless/Fehler/scan (2).pdf', $this->filesOf('alice'), 'On 2.x the moved-back file ends in the error folder as a duplicate, beside the note of its first stay.');
		} else {
			self::assertArrayNotHasKey(self::INBOX . '/scan.pdf', $this->filesOf('alice'));
			self::assertArrayNotHasKey('Dokumente/Paperless/Fehler/scan (2).pdf', $this->filesOf('alice'));
		}
	}

	/**
	 * Paperless still queues the second task too a day after the moved-back file went up, so that
	 * file moves to the error folder as well; then the worker creates the document of the first
	 * task, and that of the second in the same run or a run later. The record follows both tasks
	 * until each has ended.
	 *
	 * @return array<string, array{array<string, int|string|null>, list<int>, bool}>
	 */
	public static function lateSecondTasks(): array {
		[$duplicate, $second] = array_values(array_map(static fn (array $case): array => $case[0], self::secondTasks()));

		return [
			'3.x, both tasks end between the same two runs' => [$second, [77, 78], true],
			'3.x, the second task ends a run after the first' => [$second, [77, 78], false],
			'2.x, the second task fails as a duplicate a run after the first' => [$duplicate, [77], false],
		];
	}

	/**
	 * @param array<string, int|string|null> $second
	 * @param list<int> $documents
	 */
	#[DataProvider('lateSecondTasks')]
	public function testARecordFollowsTheSecondTaskWhilePaperlessStillQueuesIt(array $second, array $documents, bool $sameRun): void {
		$sha256 = hash('sha256', '%PDF-alice');
		$actions = $this->moveBackWhileTheFirstTaskWaits();
		$this->clock->advance(86400);
		$actions = [...$actions, ...$this->sync([])->actions];
		self::assertArrayHasKey('Dokumente/Paperless/Fehler/scan (2).pdf', $this->filesOf('alice'), 'The moved-back file ended as well, beside the note of its first stay.');
		self::assertSame(['task-1', 'task-2'], $this->tasksOfAlicesRecords());
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->originals[$sha256] = 77;
		if ($sameRun) {
			$this->paperless->tasks['task-2'] = $second;
			$this->paperless->originals[$sha256] = 78;
		}
		$this->clock->advance(300);
		$actions = [...$actions, ...$this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), $sameRun ? $documents : [77]))->actions];
		if (!$sameRun) {
			self::assertSame(['task-2'], $this->tasksOfAlicesRecords(), 'The record still follows the second task.');
			$this->paperless->tasks['task-2'] = $second;
			$this->paperless->originals[$sha256] = $documents[count($documents) - 1];
			$this->clock->advance(300);
			$actions = [...$actions, ...$this->sync(array_map(fn (int $id): array => $this->document($id, $this->ownerOf($id)), $documents))->actions];
		}
		$this->clock->advance(7 * 86400);

		$actions = [...$actions, ...$this->sync(array_map(fn (int $id): array => $this->document($id, $this->ownerOf($id)), $documents))->actions];

		$this->assertTheDocumentsAreAlices($documents, $actions);
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * Paperless had not finished the task of a file that alice sent a day after the upload, so the
	 * send ended; she sends the file again an hour later, before Paperless gets to the first task.
	 * The record follows both tasks, on both lines of Paperless.
	 *
	 * @param array<string, int|string|null> $second
	 * @param list<int> $documents
	 */
	#[DataProvider('secondTasks')]
	public function testAFileSentAgainWhilePaperlessStillQueuesItsFirstTaskGetsTheDocumentsOfBothTasks(array $second, array $documents): void {
		$send = $this->sendService();
		$this->queueSend('Scans/receipt.pdf', '%PDF-alice');
		$send->process();
		$this->clock->advance(86400);
		$send->process();
		self::assertSame([], $this->state->allSends(), 'The send ended a day after the upload.');
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->clock->advance(3600);
		$this->queueSend('Scans/receipt.pdf', '%PDF-alice');
		$send->process();
		self::assertSame(['receipt.pdf', 'receipt.pdf'], $this->paperless->uploadAttempts);
		self::assertSame(['task-1', 'task-2'], $this->tasksOfAlicesRecords());
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['task-2'] = $second;
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = $documents[count($documents) - 1];
		$this->clock->advance(300);
		$send->process();

		$actions = $this->sync(array_map(fn (int $id): array => $this->document($id, $this->ownerOf($id)), $documents))->actions;

		$this->assertTheDocumentsAreAlices($documents, $actions);
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * Alice's file waits in the error folder for its first task; she moves it back, and the answer
	 * of the second upload never comes. The record follows the first task and the content: the
	 * document of the first task gets her as its owner, with no note of a document that several
	 * users' uploads found. The record without a task looks on for a newer document of the content:
	 * Paperless-ngx 3.x imports the second upload as a second document, which gets her as its owner
	 * a run later; Paperless-ngx 2.x refuses it as a duplicate, and the record ends after 30 days
	 * with the note that its upload created no document.
	 */
	#[DataProvider('secondDocuments')]
	public function testAFurtherUploadWithoutAnAnswerWhilePaperlessStillQueuesTheFirstTaskGivesTheDocumentItsOwner(bool $second): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(86400);
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice']['Dokumente/Paperless/Fehler/scan.pdf']);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->clock->advance(3600);
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		self::assertSame(['task-1', ''], $this->tasksOfAlicesRecords());
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		$this->assertTheDocumentIsAlices($report);
		self::assertSame([], array_filter($this->errorsOf($report, 'alice'), static fn (string $error): bool => str_contains($error, 'more than one user')));
		self::assertSame([''], $this->tasksOfAlicesRecords());
		if ($second) {
			$this->paperless->originals[hash('sha256', '%PDF-alice')] = [77, 78];
			$this->clock->advance(300);

			$report = $this->sync([$this->document(77, self::ALICE), $this->document(78, self::ACCOUNT)]);

			self::assertContains([78, self::ALICE], $this->paperless->ownerChanges);
			self::assertContains('[alice] EXPORT P78: ' . $this->path(78), $report->actions);
			self::assertNotContains('[paperless] EXPORT P78: ' . $this->path(78), $report->actions);
			self::assertSame([], $this->state->allUploads());
			return;
		}
		$this->clock->advance(30 * 86400);

		$report = $this->sync([$this->document(77, self::ALICE)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * Whether Paperless imports a further upload of a content as a second document, as 3.x does.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function secondDocuments(): array {
		return ['Paperless-ngx 2.x' => [false], 'Paperless-ngx 3.x' => [true]];
	}

	/**
	 * Paperless no longer lists the first task of a record while the record already follows the
	 * content of a further upload whose answer never came: the task ends, and the record that
	 * follows the content goes on alone.
	 */
	public function testALostTaskLeavesTheContentToTheRecordThatFollowsIt(): void {
		$sha256 = hash('sha256', '%PDF-alice');
		$record = ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-alice'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START];
		$this->state->saveUpload('alice', $sha256, 'task-1', $record);
		$this->state->saveUpload('alice', $sha256, '', $record);
		$this->paperless->tasks['task-1'] = ['status' => 'PENDING', 'message' => '', 'listed' => false];
		$this->clock->advance(300);

		$this->sync([]);

		self::assertSame([''], $this->tasksOfAlicesRecords());
		$this->paperless->originals[$sha256] = 77;
		$this->clock->advance(300);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
	}

	/**
	 * Neither task of two uploads of one content created a document within 30 days: both records
	 * end in the same run, the report says it once, and nothing stays held.
	 */
	public function testTheRecordsOfTheTasksOfOneContentEndTogetherAfter30Days(): void {
		$sha256 = hash('sha256', '%PDF-alice');
		$record = ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-alice'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START];
		$this->state->saveUpload('alice', $sha256, 'task-1', $record);
		$this->state->saveUpload('alice', $sha256, 'task-2', ['last_attempt_at' => TestClock::START + 86400] + $record);
		$this->clock->advance(30 * 86400);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
		self::assertContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
	}

	/**
	 * The names of a file that Paperless splits by its barcodes, the original name that the
	 * document of each part keeps, and the name of the task of the upload, after whose stem
	 * Paperless names the parts, which the client reads from the task, as Paperless-ngx 2.x and 3.x
	 * give them and tests/e2e/contract.py checks.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function namesOfSplitUploads(): array {
		return [
			'a name that Paperless keeps' => ['scan.pdf', 'scan.pdf', 'scan.pdf'],
			'a name that Paperless cleans' => ['Scan: August?.pdf', 'Scan: August?.pdf', 'Scan August.pdf'],
			'a quotation mark' => ['a"b.pdf', 'ab.pdf', 'ab.pdf'],
			'an extended filename' => ["x\"; filename*=utf-8''y.pdf", "x; filename*=utf-8''y.pdf", "x; filename=utf-8''y.pdf"],
			'a no-break space' => ["Strom\u{00A0}August.pdf", 'StromAugust.pdf', 'StromAugust.pdf'],
			'a word that Windows reserves' => ['aux.pdf', 'aux.pdf', 'aux_.pdf'],
			'a reserved word before the first dot' => ['con.scan.pdf', 'con.scan.pdf', 'con_.scan.pdf'],
			'an HTML entity' => ['Strom&amp;Gas.pdf', 'Strom&Gas.pdf', 'Strom&Gas.pdf'],
			'an HTML entity without its semicolon' => ['Hans&notes.pdf', "Hans\u{00AC}es.pdf", "Hans\u{00AC}es.pdf"],
			'a combining mark on Paperless-ngx 2.x' => ["Mu\u{0308}ller.pdf", "Mu\u{0308}ller.pdf", "Mu\u{0308}ller.pdf"],
			'a combining mark, which Paperless-ngx 3.x composes' => ["Mu\u{0308}ller.pdf", "M\u{00FC}ller.pdf", "M\u{00FC}ller.pdf"],
		];
	}

	/**
	 * Paperless splits alice's upload by its barcodes: the task of the upload names no document, and
	 * the tasks of its parts create 77 and 78, one in the run after the split and one a run later,
	 * while a third fails. Each part's document gets alice as its owner, her report says that
	 * Paperless split the upload, the record of the upload follows the tasks of the parts until each
	 * has ended, and the target user's archive never gets a part.
	 */
	#[DataProvider('namesOfSplitUploads')]
	public function testEachPartOfAnUploadThatPaperlessSplitsByBarcodesGetsItsOwner(string $file, string $original, string $task): void {
		$stem = UploadNotes::stem($task);
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$file}"] = '%PDF-alice';
		$actions = $this->sync([])->actions;
		// Paperless names the task of the upload, and the parts, after the name as it cleaned it,
		// and keeps the name as Django gave it as the original name of each part's document.
		$this->paperless->taskFileNames['task-1'] = $task;
		$this->splitIntoParts('task-1', $stem, 3);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 77 created', 'documentId' => 77];
		$this->paperless->tasks['part-2'] = ['status' => 'FAILURE', 'message' => "{$stem}_document_2.pdf: Not consuming {$stem}_document_2.pdf: It is a duplicate of Strom August (#5)."];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT, $original), $this->document(78, self::ACCOUNT, $original)]);
		$actions = [...$actions, ...$report->actions];

		self::assertContains('[alice] IMPORT SUCCESS: ' . self::INBOX . "/{$file}: split by its barcodes into 3 documents", $report->actions);
		self::assertContains(['type' => 'import-success', 'path' => self::INBOX . "/{$file}", 'values' => ['parts' => 3], 'user' => 'alice'], $report->entries);
		self::assertSame(['part-1'], $this->tasksOfAlicesRecords(), 'The record follows the part that Paperless still works on.');
		self::assertSame([], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[paperless] EXPORT P78: ' . $this->path(78), $report->actions, 'The account\'s documents stay where they are while a part may still create its document.');
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 78 created', 'documentId' => 78];
		$this->clock->advance(300);

		$actions = [...$actions, ...$this->sync([$this->document(77, self::ALICE, $original), $this->document(78, self::ACCOUNT, $original)])->actions];
		$this->clock->advance(86400);
		$actions = [...$actions, ...$this->sync([$this->document(77, self::ALICE, $original), $this->document(78, self::ALICE, $original)])->actions];

		$this->assertTheDocumentsAreAlices([77, 78], $actions);
		self::assertSame([], $this->state->allUploads());
		self::assertSame(['task-1'], $this->paperless->partsAsked, 'The app looks for the parts once, and the tasks of the parts, which named their documents, ask nothing more.');
		self::assertNotContains('[alice] IMPORT SUCCESS: ' . self::INBOX . "/{$file}", $actions, 'The report names the success of the file once, with its parts.');
	}

	/**
	 * A record of bob already follows a task among the parts that Paperless lists for alice's split
	 * upload of the same name, as the part of his earlier upload: alice's parts can't be told apart
	 * from his, so they get no owner and stay held, while bob's record gives his part its owner.
	 */
	public function testPartsAmongWhichARecordOfAnotherUploadFollowsOneGetNoOwner(): void {
		$this->state->saveUpload('bob', hash('sha256', '%PDF-bob'), 'part-1', ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-bob'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)]);

		self::assertSame([[78, self::BOB]], $this->paperless->ownerChanges);
		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless split the upload by its barcodes, and its parts scan_document_0.pdf, scan_document_1.pdf can\'t be told apart from those of another upload of the same name, so they stay with the account of the app until someone in Paperless gives them their owner'], $this->errorsOf($report, 'alice'));
		self::assertSame(['task-1'], $this->tasksOfAlicesRecords());
		self::assertNotContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
	}

	/**
	 * A record of alice's own content already follows a task of the parts of her split upload, as
	 * after a run that stopped while it handed the upload over: the parts are still hers, and each
	 * part's document gets her as its owner.
	 */
	public function testPartsOfWhichTheUploadsOwnContentAlreadyFollowsOneGetTheirOwner(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->state->saveUpload('alice', hash('sha256', '%PDF-alice'), 'part-0', ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-alice'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/** Paperless splits a file that alice sent to Paperless from Files: each part's document gets her as its owner. */
	public function testEachPartOfASentFileThatPaperlessSplitsByBarcodesGetsItsOwner(): void {
		$this->queueSend('Scans/receipt.pdf', '%PDF-alice');
		$this->sendService()->process();
		$this->splitIntoParts('task-1', 'receipt', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT, 'receipt.pdf'), $this->document(78, self::ACCOUNT, 'receipt.pdf')]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertContains('[alice] IMPORT SUCCESS: Scans/receipt.pdf: split by its barcodes into 2 documents', $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/** An upload that Paperless doesn't split asks nothing more of Paperless than its task. */
	public function testAnUploadThatPaperlessDoesNotSplitAsksForNoParts(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 77 created', 'documentId' => 77];
		$this->clock->advance(300);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(77, self::ACCOUNT)]));
		self::assertSame([], $this->paperless->partsAsked);
	}

	/**
	 * The tasks of the parts that the app can't tie to one upload: two users' uploads of the same
	 * name that Paperless split at the same time, or parts of another upload of that name among
	 * the parts of alice's.
	 *
	 * @return array<string, array{\Closure(self): void, list<string>}>
	 */
	public static function partsThatCantBeToldApart(): array {
		return [
			'two users\' uploads of the same name' => [static function (self $test): void {
				// The double names a task after the number of the names that it got, so bob's upload gets one of its own.
				$test->paperless->uploads['another-upload.pdf'] = '';
				$test->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf'] = '%PDF-bob';
				$test->sync([]);
				$test->splitIntoParts('task-1', 'scan', 2);
				$test->paperless->tasks['task-2'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
				$test->paperless->parts['task-2'] = $test->paperless->parts['task-1'];
			}, ['alice', 'bob']],
			'parts of another upload of the same name' => [static function (self $test): void {
				$test->splitIntoParts('task-1', 'scan', 2);
				$test->paperless->parts['task-1'][] = ['taskId' => 'other-0', 'fileName' => 'scan_document_0.pdf', 'part' => 0];
				usort($test->paperless->parts['task-1'], static fn (array $first, array $second): int => $first['part'] <=> $second['part']);
			}, ['alice']],
		];
	}

	/**
	 * Parts that the app can't tie to one upload get no owner: the documents of the account stay
	 * where they are, and the report of each user names the parts, until someone in Paperless gives
	 * them their owner, which ends the records.
	 *
	 * @param \Closure(self): void $arrange
	 * @param list<string> $users
	 */
	#[DataProvider('partsThatCantBeToldApart')]
	public function testPartsThatCantBeToldApartGetNoOwnerAndStayHeld(\Closure $arrange, array $users): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$arrange($this);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		// The part of the other upload failed, as a duplicate, so it has no document to wait for.
		$this->paperless->tasks['other-0'] = ['status' => 'FAILURE', 'message' => 'scan_document_0.pdf: Not consuming scan_document_0.pdf: It is a duplicate of Strom August (#5).'];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT'))), 'The documents of the account stay where they are.');
		foreach ($users as $user) {
			self::assertCount(1, array_filter($this->errorsOf($report, $user), static fn (string $error): bool => str_starts_with($error, 'Import ' . self::INBOX . '/scan.pdf: Paperless split the upload by its barcodes, and its parts scan_document_0.pdf, ') && str_ends_with($error, ' can\'t be told apart from those of another upload of the same name, so they stay with the account of the app until someone in Paperless gives them their owner')), "The report of {$user} names the parts.");
		}
		self::assertSame(['task-1'], $this->tasksOfAlicesRecords());
		$this->clock->advance(86400);

		// A day later, the documents of the account still stay where they are.
		self::assertNotContains('[paperless] EXPORT P77: ' . $this->path(77), $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT)])->actions);
		$this->clock->advance(300);

		// Someone in Paperless gives every part its owner: the records end, and nothing waits any more.
		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ALICE), $this->document(78, self::BOB), $this->document(79, self::DAVE)]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], $this->state->allUploads());
		self::assertSame([], [...$this->errorsOf($report, 'alice'), ...$this->errorsOf($report, 'bob')]);
		self::assertContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
	}

	/**
	 * Paperless split alice's upload, but lists no task of its parts: the record holds the
	 * documents of the account and says so, up to 30 days after the upload; after that, a document
	 * of the account goes to the target user again.
	 */
	public function testASplitUploadWithoutTheTasksOfItsPartsHoldsTheDocumentsOfTheAccountFor30Days(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->clock->advance(86400);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless split the upload by its barcodes, but lists no task of its parts, so the documents of the account of the app stay where they are until it does, up to 30 days after the upload'], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
		$this->clock->advance(29 * 86400);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * The task of a part that Paperless never finishes: its record holds the documents of the
	 * account up to 30 days after the upload, and then ends, so that nothing is held for good.
	 */
	public function testTheRecordOfAPartEnds30DaysAfterTheUpload(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 1);
		$this->clock->advance(300);
		$this->sync([]);
		self::assertSame(['part-0'], $this->tasksOfAlicesRecords());
		$this->clock->advance(29 * 86400);

		self::assertNotContains('[paperless] EXPORT P77: ' . $this->path(77), $this->sync([$this->document(77, self::ACCOUNT)])->actions);
		$this->clock->advance(86400);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/** Paperless can't list its tasks: the record of the split upload stays, and the run holds the documents of the account and says why. */
	public function testASplitUploadWaitsWhilePaperlessCantListItsTasks(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 1);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->partsException = new RuntimeException('Paperless answered with HTTP 500');
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless answered with HTTP 500'], $this->errorsOf($report, 'alice'));
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT'))));
		self::assertSame(['task-1'], $this->tasksOfAlicesRecords());
		$this->paperless->partsException = null;
		$this->clock->advance(300);

		$this->assertTheDocumentIsAlices($this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT)]));
	}

	/**
	 * Parts that the app can't tie to one upload, of which Paperless can't name a task or the owner
	 * of a document: the records stay, and the run holds the documents of the account and says why.
	 */
	public function testPartsThatCantBeToldApartWaitWhilePaperlessCantAnswer(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 1);
		$this->paperless->parts['task-1'][] = ['taskId' => 'other-0', 'fileName' => 'scan_document_0.pdf', 'part' => 0];
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->documentException = new RuntimeException('Paperless answered with HTTP 500');
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless answered with HTTP 500'], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		self::assertSame(['task-1'], $this->tasksOfAlicesRecords());
	}

	/** A dry-run shows each part's document with alice and changes nothing in Paperless or in the records. */
	public function testADryRunShowsThePartsOfASplitUploadWithTheirUser(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->paperless->documents = [$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)];
		$this->paperless->contents = [77 => '%PDF-content', 78 => '%PDF-content'];

		$report = $this->service->run(true);

		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertContains('[alice] EXPORT P78: ' . $this->path(78), $report->actions);
		self::assertSame([[], ['task-1']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
	}

	/**
	 * Another upload of the app whose file is named like the next part of alice's split upload, and
	 * which Paperless queued while it split hers: the target user's file of the inbox, a file that
	 * the target user sends, and the same with a name that Paperless cleans.
	 *
	 * @return array<string, array{\Closure(self): void, string, string, string}>
	 */
	public static function uploadsNamedLikeAPart(): array {
		return [
			'a file of the inbox of the target user' => [static function (self $test): void {
				$test->storage->files[self::INBOX . '/scan_document_2.pdf'] = '%PDF-target';
				$test->sync([]);
			}, 'scan.pdf', 'scan', 'scan_document_2.pdf'],
			'a file that the target user sends' => [static function (self $test): void {
				$test->queueSend('Scans/scan_document_2.pdf', '%PDF-target', 'paperless');
				$test->sendService()->process();
			}, 'scan.pdf', 'scan', 'scan_document_2.pdf'],
			'a name that Paperless cleans' => [static function (self $test): void {
				$test->storage->files[self::INBOX . '/Scan: August_document_2?.pdf'] = '%PDF-target';
				$test->sync([]);
			}, 'Scan: August?.pdf', 'Scan August', 'Scan August_document_2.pdf'],
		];
	}

	/**
	 * Paperless lists the task of another upload of the app among the parts of alice's split
	 * upload, as it has the name of the next part and came while Paperless split hers. The app
	 * knows that task as an upload of its own, so it is no part: 77 and 78 get alice as their
	 * owner, her report says 2 documents, and 79 keeps the account as its owner and reaches the
	 * target user, whose upload it is.
	 *
	 * @param \Closure(self): void $upload
	 */
	#[DataProvider('uploadsNamedLikeAPart')]
	public function testAnUploadOfTheAppNamedLikeAPartIsNoPartOfASplitUpload(\Closure $upload, string $name, string $stem, string $part): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$name}"] = '%PDF-alice';
		$this->sync([]);
		$upload($this);
		self::assertSame([], $this->state->findUploads('paperless', hash('sha256', '%PDF-target')), 'The target user has no record.');
		self::assertSame(['task-1', 'task-2'], array_column($this->state->notes, 'task_id'));
		// Paperless names the task of alice's upload, and the parts, after the name as it cleaned it.
		$this->paperless->taskFileNames['task-1'] = "{$stem}.pdf";
		$this->splitIntoParts('task-1', $stem, 2);
		$this->paperless->parts['task-1'][] = ['taskId' => 'task-2', 'fileName' => $part, 'part' => 2];
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasks['task-2'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT, $name), $this->document(78, self::ACCOUNT, $name), $this->document(79, self::ACCOUNT, $part)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertContains('[alice] IMPORT SUCCESS: ' . self::INBOX . "/{$name}: split by its barcodes into 2 documents", $report->actions);
		self::assertContains('[paperless] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * The target user's split upload of the same name, whose task of part 2 Paperless queued after
	 * alice's upload went up, so that it continues the numbering of her parts. The app read the
	 * parts of the target user's noted upload as well, which lists that task too: alice's parts
	 * can't be told apart, so none gets an owner and her report names them, and 79 never goes to
	 * her. After 30 days the record ends, and the documents go where the documents of the account
	 * go, to the target user, with the line that names the 30 days.
	 */
	public function testALaterPartOfAnotherSplitUploadOfTheSameNameLeavesThePartsUntold(): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		self::assertSame(['task-2'], $this->tasksOfAlicesRecords());
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->parts['task-1'] = [
			['taskId' => 't-0', 'fileName' => 'scan_document_0.pdf', 'part' => 0],
			['taskId' => 't-1', 'fileName' => 'scan_document_1.pdf', 'part' => 1],
			['taskId' => 't-2', 'fileName' => 'scan_document_2.pdf', 'part' => 2],
		];
		$this->splitIntoParts('task-2', 'scan', 2);
		$this->paperless->parts['task-2'][] = ['taskId' => 't-2', 'fileName' => 'scan_document_2.pdf', 'part' => 2];
		foreach (['part-0' => 77, 'part-1' => 78, 't-2' => 79, 't-0' => 80, 't-1' => 81] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$documents = fn (): array => array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]);
		$this->clock->advance(300);

		$report = $this->sync($documents());

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT'))), 'The documents of the account stay where they are.');
		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless split the upload by its barcodes, and its parts scan_document_0.pdf, scan_document_1.pdf, scan_document_2.pdf can\'t be told apart from those of another upload of the same name, so they stay with the account of the app until someone in Paperless gives them their owner'], $this->errorsOf($report, 'alice'));
		self::assertSame(['task-2', 'task-1'], $this->paperless->partsAsked);
		$this->clock->advance(30 * 86400);

		$report = $this->sync($documents());

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * The names of a file of bob that Paperless would give the next part of alice's split upload:
	 * as it is, and one that Paperless cleans to it.
	 *
	 * @return array<string, array{string}>
	 */
	public static function namesOfAPart(): array {
		return ['a name that Paperless keeps' => ['scan_document_2.pdf'], 'a name that Paperless cleans' => ['scan_document_2?.pdf']];
	}

	/**
	 * Bob's upload of a file named like the next part of alice's split upload got no answer, so the
	 * app doesn't know its task, which may be the one that Paperless lists as her part 2: her parts
	 * can't be told apart, none gets an owner, and her report names them. Bob's record finds his
	 * document by its content, and it gets him as its owner.
	 */
	#[DataProvider('namesOfAPart')]
	public function testAnUploadWithoutAnAnswerNamedLikeAPartLeavesThePartsUntold(string $name): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->storage->filesOfOthers['bob'][self::INBOX . "/{$name}"] = '%PDF-bob';
		$this->paperless->uploadFailures[$name] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->parts['task-1'][] = ['taskId' => 'bob-task', 'fileName' => 'scan_document_2.pdf', 'part' => 2];
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasks['bob-task'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->paperless->originals[hash('sha256', '%PDF-bob')] = 79;
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT)]);

		self::assertSame([[79, self::BOB]], $this->paperless->ownerChanges);
		self::assertContains('[bob] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless split the upload by its barcodes, and its parts scan_document_0.pdf, scan_document_1.pdf, scan_document_2.pdf can\'t be told apart from those of another upload of the same name, so they stay with the account of the app until someone in Paperless gives them their owner'], $this->errorsOf($report, 'alice'));
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT P77') || str_contains($action, 'EXPORT P78'))));
		self::assertSame(['task-1'], $this->tasksOfAlicesRecords());
	}

	/**
	 * Alice's own upload whose answer never came, named like a part of her split upload, leaves
	 * her parts as they are: whichever upload a part is, its document is hers.
	 */
	public function testAnUploadWithoutAnAnswerOfTheSameUserLeavesThePartsTied(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan_document_1.pdf'] = '%PDF-alice-2';
		$this->paperless->uploadFailures['scan_document_1.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Whether the noted upload of the target user of the same name still runs in Paperless, which
	 * may have queued the parts of a split already, or waits in its queue, with none yet.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function statesOfANotedUpload(): array {
		return ['running' => ['STARTED', true], 'queued' => ['PENDING', false]];
	}

	/**
	 * The target user's noted upload of the same name as alice's split upload still runs: its parts
	 * may be among hers already, so her record waits, without an owner for any part and without an
	 * error, and the documents of the account stay where they are. Once the task has ended without
	 * a split, the parts get alice as their owner. A task in the queue has queued no part yet, so
	 * the parts get their owner at once.
	 */
	#[DataProvider('statesOfANotedUpload')]
	public function testASplitUploadWaitsWhileANotedUploadOfTheSameNameRuns(string $status, bool $waits): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => $status, 'message' => ''];
		$this->splitIntoParts('task-2', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)]);

		self::assertSame([], $this->errorsOf($report, 'alice'));
		if (!$waits) {
			$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
			return;
		}
		self::assertSame([[], ['task-2']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
		self::assertNotContains('[paperless] EXPORT P5: ' . $this->path(5), $report->actions);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 80];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(80, self::ACCOUNT)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertContains('[paperless] EXPORT P80: ' . $this->path(80), $report->actions);
		self::assertSame(['task-2', 'task-2'], $this->paperless->partsAsked, 'A noted task that ended without a split lists no parts.');
	}

	/**
	 * Paperless can't list the parts of a noted upload of the same name that it split: the record
	 * of alice's split upload stays, and the run holds the documents of the account and says why.
	 */
	public function testASplitUploadWaitsWhilePaperlessCantAnswerForANotedUpload(): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->splitIntoParts('task-2', 'scan', 1);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->partsFailures['task-1'] = new RuntimeException('Paperless answered with HTTP 500');
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(77, self::ACCOUNT)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless answered with HTTP 500'], $this->errorsOf($report, 'alice'));
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT'))));
		self::assertSame(['task-2'], $this->tasksOfAlicesRecords());
	}

	/**
	 * The original names of the document of a single file of the account named like the next part
	 * of alice's split upload: its own name, as Paperless keeps it, none, and a name that differs
	 * from hers only in a capital.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function originalNamesOfASingleFile(): array {
		return [
			'its own name' => ['scan_document_2.pdf'],
			'no name' => [null],
			'a name of another case' => ['Scan.pdf'],
		];
	}

	/**
	 * A task of the account named like the next part that no upload of the app made, as one of
	 * another client of the account, which Paperless lists among the parts of alice's split
	 * upload: its document has another original name than her upload, so it is no part of it. 77
	 * and 78 get alice as their owner, 79 keeps the account as its owner and goes to the target
	 * user, and alice's report names the part's file alone.
	 */
	#[DataProvider('originalNamesOfASingleFile')]
	public function testAFileOfAnotherClientNamedLikeAPartIsNoPartOfASplitUpload(?string $original): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->parts['task-1'][] = ['taskId' => 'another-client', 'fileName' => 'scan_document_2.pdf', 'part' => 2];
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasks['another-client'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), ['original_file_name' => $original] + $this->document(79, self::ACCOUNT)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertContains('[paperless] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertSame([$this->notAPart(self::INBOX . '/scan.pdf', 'scan_document_2.pdf')], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * Without the export, the run reads the document of a part from Paperless, once, for its owner
	 * and its original name: the parts of alice's split upload get her as their owner, and the
	 * single file of another client named like a part keeps the account as its owner.
	 */
	public function testWithoutTheExportTheRunReadsTheDocumentOfEachPartOnce(): void {
		$this->configService->save(['export_enabled' => false] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->parts['task-1'][] = ['taskId' => 'another-client', 'fileName' => 'scan_document_2.pdf', 'part' => 2];
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasks['another-client'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->clock->advance(300);
		$this->paperless->documentReads = [];

		$this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT, 'scan_document_2.pdf')]);

		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame([77, 78, 79], $this->paperless->documentReads);
	}

	/**
	 * A record of a part from before the update that keeps the names of the split upload and of the
	 * part: it has neither, so it settles as before, and its document gets alice as its owner.
	 */
	public function testARecordOfAPartFromBeforeTheNamesSettlesAsBefore(): void {
		$this->state->saveUpload('alice', hash('sha256', '%PDF-alice'), 'part-0', ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-alice'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];

		$report = $this->sync([$this->document(77, self::ACCOUNT, 'scan_document_0.pdf')]);

		$this->assertTheDocumentsAreAlices([77], $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * The records of the parts of a split upload keep the name of the file of its task and of
	 * each part, as Paperless lists them, while a part's task still runs. The records of the parts
	 * of a part that Paperless splits again keep the name of the split upload, and each the name of
	 * its own part.
	 */
	public function testTheRecordOfAPartKeepsTheNamesOfTheSplitUploadAndOfThePart(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/Scan: August?.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->taskFileNames['task-1'] = 'Scan August.pdf';
		$this->splitIntoParts('task-1', 'Scan August', 3);
		$this->paperless->tasks['part-2'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->taskFileNames['part-2'] = 'Scan August_document_2.pdf';
		$this->paperless->parts['part-2'] = [['taskId' => 'sub-0', 'fileName' => 'Scan August_document_2_document_0.pdf', 'part' => 0]];
		$this->clock->advance(300);

		$this->sync([]);

		self::assertSame([['part-0', 'Scan August.pdf', 'Scan August_document_0.pdf'], ['part-1', 'Scan August.pdf', 'Scan August_document_1.pdf'], ['sub-0', 'Scan August.pdf', 'Scan August_document_2_document_0.pdf']], array_map(static fn (array $record): array => [$record['task_id'], $record['split_name'], $record['part_name']], $this->state->allUploads()));
	}

	/**
	 * The uploads of bob of a single file named like the next part of alice's split upload, which
	 * Paperless queued while it split hers: from his inbox, noted with its task; sent with Send to
	 * Paperless; and from his inbox without an answer, whose task Paperless lists by its name.
	 *
	 * @return array<string, array{\Closure(self): string}>
	 */
	public static function singleFilesOfBobNamedLikeAPart(): array {
		return [
			'a noted upload of his inbox' => [static function (self $test): string {
				$test->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-other';
				$test->sync([]);
				unset($test->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);

				return 'task-1';
			}],
			'a file that he sends' => [static function (self $test): string {
				$test->queueSend('Scans/scan_document_2.pdf', '%PDF-other', 'bob');
				$test->sendService()->process();

				return 'task-1';
			}],
			'an upload of his inbox without an answer' => [static function (self $test): string {
				$test->lostUploadOf('bob', 'inbox', 'scan_document_2.pdf', '%PDF-other');

				return 'lost-task';
			}],
		];
	}

	/**
	 * Nextcloud deletes bob, whose notes and records go with him, before a run settles alice's
	 * split upload, among whose parts Paperless lists the task of his single file named like the
	 * next part: its document keeps its own original name, so it is no part of her upload. 77 and
	 * 78 get alice as their owner, 79 keeps the account as its owner and goes to the target user,
	 * and alice's report names the part's file alone.
	 *
	 * @param \Closure(self): string $upload
	 */
	#[DataProvider('singleFilesOfBobNamedLikeAPart')]
	public function testASingleFileNamedLikeAPartOfADeletedUserIsNoPartOfASplitUpload(\Closure $upload): void {
		$bobs = $upload($this);
		$this->clock->advance(600);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->partOfAlicesSplit($bobs === 'task-1' ? 'task-2' : 'task-1', $bobs);
		$this->state->deleteOwner('bob');
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT, 'scan_document_2.pdf')]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertContains('[paperless] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertSame([$this->notAPart(self::INBOX . '/scan.pdf', 'scan_document_2.pdf')], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * Alice's record waits while the target user's noted upload of scan.pdf still runs, and
	 * Nextcloud deletes bob in that time, whose single file named like the next part Paperless
	 * lists among her parts, before his task ended: once the target user's task ended with its
	 * document, 77 and 78 get alice as their owner, and 79 goes to the target user with the target
	 * user's own document.
	 */
	public function testASingleFileNamedLikeAPartOfAUserDeletedWhileASplitUploadWaitsIsNoPartOfIt(): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-other';
		$this->sync([]);
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);
		// The double names a task after the number of the names that it got, so alice's upload gets one of its own.
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->partOfAlicesSplit('task-3', 'task-2');
		// The target user's task still runs, and so does bob's, which has no document yet to give him.
		$this->paperless->tasks['task-1'] = ['status' => 'STARTED', 'message' => ''];
		$this->paperless->tasks['task-2'] = ['status' => 'STARTED', 'message' => ''];
		$documents = fn (int ...$more): array => [$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT, 'scan_document_2.pdf'), ...array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), $more)];
		$this->clock->advance(300);
		$this->sync($documents());
		self::assertSame([[], ['task-3']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()], 'The record waits for the target user\'s task.');
		$this->state->deleteOwner('bob');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 80];
		$this->paperless->tasks['task-2'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->clock->advance(300);

		$report = $this->sync($documents(80));

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertContains('[paperless] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertContains('[paperless] EXPORT P80: ' . $this->path(80), $report->actions);
		self::assertSame([$this->notAPart(self::INBOX . '/scan.pdf', 'scan_document_2.pdf')], $this->errorsOf($report, 'alice'));
	}

	/**
	 * The files named like the next part of alice's split upload, with a separator sheet of their
	 * own, that no note names once a run settles her split: one of another client of the account;
	 * the uploads of bob from his inbox, with Send to Paperless and without an answer, each before
	 * Nextcloud deletes him; and his upload without an answer of two days before, whose task
	 * Paperless created only as it split hers, more than a day after his note. Each closure makes
	 * the upload and names its task; the flag says whether Nextcloud deletes bob before the run.
	 *
	 * @return array<string, array{\Closure(self): string, bool}>
	 */
	public static function filesNamedLikeAPartThatPaperlessSplitsInTurn(): array {
		return [
			'a file of another client of the account' => [static fn (self $test): string => 'another-client', false],
			'a noted upload of bob\'s inbox' => [static fn (self $test): string => $test->notedUploadOfBob(), true],
			'a file that bob sends' => [static fn (self $test): string => $test->sentUploadOfBob(), true],
			'an upload of bob\'s inbox without an answer' => [static fn (self $test): string => $test->lostUploadOfBob(600), true],
			'an upload of bob\'s inbox without an answer of two days before' => [static fn (self $test): string => $test->lostUploadOfBob(2 * 86400), false],
		];
	}

	/**
	 * Paperless lists the task of a file named like the next part among the parts of alice's split
	 * upload, and splits that file in turn by its own separator sheet: the documents of its parts
	 * have its original name, not hers, so they are no parts of her upload. 77 and 78 get alice as
	 * their owner, 79 and 80 keep the account as their owner and go to the target user, and
	 * alice's report names the file of each of those parts alone.
	 *
	 * @param \Closure(self): string $upload
	 */
	#[DataProvider('filesNamedLikeAPartThatPaperlessSplitsInTurn')]
	public function testThePartsOfAFileNamedLikeAPartThatPaperlessSplitsInTurnAreNoPartsOfASplitUpload(\Closure $upload, bool $deleted): void {
		$others = $upload($this);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitInTurnAmongAlicesParts($others === 'task-1' ? 'task-2' : 'task-1', $others);
		if ($deleted) {
			$this->state->deleteOwner('bob');
		}
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfASplitInTurn());

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertContains('[paperless] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertContains('[paperless] EXPORT P80: ' . $this->path(80), $report->actions);
		self::assertSame([$this->notAPart(self::INBOX . '/scan.pdf', 'scan_document_2_document_0.pdf'), $this->notAPart(self::INBOX . '/scan.pdf', 'scan_document_2_document_1.pdf')], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->tasksOfAlicesRecords());
	}

	/**
	 * Bob's noted upload of a file named like the next part of alice's split upload, which
	 * Paperless split in turn, while bob is still there: its note keeps it out of her parts, so 79
	 * and 80 get bob as their owner, and 77 and 78 alice.
	 */
	public function testThePartsOfANotedFileNamedLikeAPartThatPaperlessSplitsInTurnGetItsUser(): void {
		$bobs = $this->notedUploadOfBob();
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitInTurnAmongAlicesParts('task-2', $bobs);
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfASplitInTurn());

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertEqualsCanonicalizing([[77, self::ALICE], [78, self::ALICE], [79, self::BOB], [80, self::BOB]], $this->paperless->ownerChanges);
		self::assertContains('[bob] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertContains('[bob] EXPORT P80: ' . $this->path(80), $report->actions);
		self::assertSame([[], []], [$this->errorsOf($report, 'alice'), $this->errorsOf($report, 'bob')]);
	}

	/**
	 * Bob's upload without an answer of a file named like the next part of alice's split upload,
	 * within its day, which Paperless split in turn, while bob is still there: it may be her part
	 * 2, so her parts can't be told apart, and her record holds them.
	 */
	public function testThePartsBesideAnUploadWithoutAnAnswerNamedLikeAPartThatPaperlessSplitsInTurnStayHeld(): void {
		$bobs = $this->lostUploadOfBob(600);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitInTurnAmongAlicesParts('task-1', $bobs);
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfASplitInTurn());

		self::assertSame([[], ['task-1']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
	}

	/**
	 * How often Paperless splits a part of alice's upload again, as when the page that starts the
	 * part carries a separator and an ASN barcode, which keeps the page at the start of the part.
	 *
	 * @return array<string, array{int}>
	 */
	public static function splitsOfAPartAgain(): array {
		return ['once' => [1], 'twice' => [2]];
	}

	/**
	 * Paperless splits the second part of alice's upload of asn.pdf again, once or twice: it
	 * queues each part with the metadata of the file that it splits, so the document of the last
	 * part has the original name of her upload. 77 and 78 get alice as their owner, and her report
	 * names no other original name.
	 */
	#[DataProvider('splitsOfAPartAgain')]
	public function testAPartOfASplitUploadThatPaperlessSplitsAgainGetsTheUserOfTheUpload(int $times): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/asn.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'asn', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$task = 'part-1';
		$name = 'asn_document_1';
		for ($split = 0; $split < $times; $split++) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
			$this->paperless->taskFileNames[$task] = "{$name}.pdf";
			$this->paperless->parts[$task] = [['taskId' => "sub-{$split}", 'fileName' => "{$name}_document_0.pdf", 'part' => 0]];
			$task = "sub-{$split}";
			$name .= '_document_0';
		}
		$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT, 'asn.pdf'), $this->document(78, self::ACCOUNT, 'asn.pdf')]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([[77, self::ALICE], [78, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame([], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/** Bob's noted upload of a file of his inbox named like the next part of alice's split upload, ten minutes before hers: its task. */
	private function notedUploadOfBob(): string {
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-other';
		$this->sync([]);
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);
		$this->clock->advance(600);

		return 'task-1';
	}

	/** Bob's file named like the next part of alice's split upload, which he sends with Send to Paperless ten minutes before her upload: its task. */
	private function sentUploadOfBob(): string {
		$this->queueSend('Scans/scan_document_2.pdf', '%PDF-other', 'bob');
		$this->sendService()->process();
		$this->clock->advance(600);

		return 'task-1';
	}

	/** Bob's upload without an answer of a file named like the next part of alice's split upload, $before seconds before hers: the task that Paperless lists for it. */
	private function lostUploadOfBob(int $before): string {
		$this->lostUploadOf('bob', 'inbox', 'scan_document_2.pdf', '%PDF-other');
		$this->clock->advance($before);

		return 'lost-task';
	}

	/**
	 * Paperless split alice's upload $alices into two parts, which create 77 and 78, and lists
	 * the task $other, named like part 2, as her part 2; that file has a separator sheet of its
	 * own, so Paperless splits it in turn into two parts, which create 79 and 80.
	 */
	private function splitInTurnAmongAlicesParts(string $alices, string $other): void {
		$this->partOfAlicesSplit($alices, $other);
		$this->paperless->tasks[$other] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->parts[$other] = array_map(static fn (int $part): array => ['taskId' => "b-{$part}", 'fileName' => "scan_document_2_document_{$part}.pdf", 'part' => $part], [0, 1]);
		$this->paperless->tasks['b-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->paperless->tasks['b-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 80];
	}

	/**
	 * The documents of alice's parts with her upload's original name, and those of the parts of
	 * the file named like her part 2, which Paperless split in turn, with that file's.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function documentsOfASplitInTurn(): array {
		return [$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT, 'scan_document_2.pdf'), $this->document(80, self::ACCOUNT, 'scan_document_2.pdf')];
	}

	/**
	 * Alice's two uploads of scan.pdf, from her inbox and with Send to Paperless, which Paperless
	 * split beside each other, so that it continues the numbering of the second's parts with a part
	 * of the first: every part's document has the original name scan.pdf, as Paperless gives it
	 * the name of its upload, so the names tell the parts apart no more than before. Each part is
	 * hers whichever upload it is: the parts of the first get her as their owner, and those of the
	 * second, which a record of the first already follows in part, stay held.
	 */
	public function testTwoSplitUploadsOfOneNameByOneUserStayAsTheyWere(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->queueSend('Scans/scan.pdf', '%PDF-alice-2');
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->sendService()->process();
		$this->splitAroundAlicesUpload('task-1', 'task-2', 'scan');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([[80, self::ALICE], [81, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame([$this->untold('Scans/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
	}

	/**
	 * The names of the files of the target user and of alice, and the name that Paperless gives
	 * both, of which it names the parts after the stem: names that Paperless cleans as the app
	 * does, and names that it cleans further, as Django and pathvalidate do on Paperless-ngx 2.x
	 * and 3.x, which tests/e2e/contract.py checks against both.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function namesOfTwoSplitUploads(): array {
		$names = [
			'a name that Paperless keeps' => ['scan.pdf', 'scan.pdf'],
			'a name that Paperless cleans as the app does' => ['Scan: August?.pdf', 'Scan August.pdf'],
			'a quotation mark' => ['a"b.pdf', 'ab.pdf'],
			'a semicolon' => ['a;b.pdf', 'a;b.pdf'],
			'a no-break space' => ["Strom\u{00A0}August.pdf", 'StromAugust.pdf'],
			'a narrow no-break space' => ["Scan 10.15\u{202F}AM.pdf", 'Scan 10.15AM.pdf'],
			'a zero-width space' => ["\u{200B}scan.pdf", 'scan.pdf'],
			'a line separator' => ["Strom\u{2028}August.pdf", 'StromAugust.pdf'],
			'a soft hyphen' => ["Rech\u{00AD}nung.pdf", 'Rechnung.pdf'],
			'a word that Windows reserves' => ['aux.pdf', 'aux_.pdf'],
			'a reserved word in capitals' => ['CON.pdf', 'CON_.pdf'],
			'a reserved word before the first dot' => ['con.scan.pdf', 'con_.scan.pdf'],
			'an HTML entity' => ['Strom&amp;Gas.pdf', 'Strom&Gas.pdf'],
			'an HTML entity without its semicolon' => ['Hans&notes.pdf', "Hans\u{00AC}es.pdf"],
			'a combining mark, which Paperless-ngx 3.x composes' => ["Mu\u{0308}ller.pdf", "M\u{00FC}ller.pdf"],
		];
		$cases = [];
		foreach ($names as $case => [$name, $paperless]) {
			$cases[$case] = [$name, $name, $paperless];
		}
		$cases['a plain name of alice beside a no-break space in the other'] = ["Strom\u{00A0}August.pdf", 'StromAugust.pdf', 'StromAugust.pdf'];

		return $cases;
	}

	/**
	 * The target user's split upload of a file that Paperless names as it names alice's, whose task
	 * of part 2 Paperless queued after alice's upload went up: whatever characters the names hold,
	 * the app reads the name of the target user's task from Paperless's list of tasks, so alice's
	 * parts can't be told apart, none gets an owner, her report names them, and 79 never goes to
	 * her. The run asks for no task beyond the two uploads and alice's parts, and for no list of
	 * tasks beyond those of the two split uploads.
	 */
	#[DataProvider('namesOfTwoSplitUploads')]
	public function testALaterPartOfAnotherSplitUploadLeavesThePartsUntoldByTheNameThatPaperlessGaveIt(string $targets, string $alices, string $paperless): void {
		$this->storage->files[self::INBOX . "/{$targets}"] = '%PDF-target';
		$this->sync([]);
		if ($targets === $alices) {
			// The double names a task after the number of the names that it got, so alice's upload gets one of its own.
			$this->paperless->uploads['another-upload.pdf'] = '';
		}
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$alices}"] = '%PDF-alice';
		$this->sync([]);
		self::assertSame(['task-1', 'task-2'], array_column($this->state->notes, 'task_id'));
		$this->paperless->taskFileNames = ['task-1' => $paperless, 'task-2' => $paperless];
		$stem = UploadNotes::stem($paperless);
		$this->splitAroundAlicesUpload('task-1', 'task-2', $stem);
		$this->paperless->tasksAsked = [];
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT'))), 'The documents of the account stay where they are.');
		self::assertSame([$this->untold(self::INBOX . "/{$alices}", $stem, 3)], $this->errorsOf($report, 'alice'));
		self::assertSame(['task-2', 'task-1'], $this->paperless->partsAsked);
		self::assertSame([], array_values(array_diff($this->paperless->tasksAsked, ['task-1', 'task-2', 'part-0', 'part-1', 't-2'])), 'The run asks for no task beyond the two uploads and alice\'s parts.');
	}

	/**
	 * The target user sends a file to Paperless whose name Paperless cleans further than the app,
	 * and Paperless splits it as it splits alice's upload of the same file name: alice's parts
	 * can't be told apart, and 79 never goes to her.
	 */
	public function testALaterPartOfAnotherSplitUploadThatTheTargetUserSentLeavesThePartsUntold(): void {
		$name = "Strom\u{00A0}August.pdf";
		$this->queueSend("Scans/{$name}", '%PDF-target', 'paperless');
		$this->sendService()->process();
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$name}"] = '%PDF-alice';
		$this->sync([]);
		self::assertSame(['task-1', 'task-2'], array_column($this->state->notes, 'task_id'));
		$this->paperless->taskFileNames = ['task-1' => 'StromAugust.pdf', 'task-2' => 'StromAugust.pdf'];
		$this->splitAroundAlicesUpload('task-1', 'task-2', 'StromAugust');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . "/{$name}", 'StromAugust', 3)], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
	}

	/**
	 * Names of files that Paperless cleans further than the app, and one that it keeps.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function namesOfARunningSplitUpload(): array {
		return [
			'a name that Paperless keeps' => ['scan.pdf', 'scan.pdf'],
			'a no-break space' => ["Strom\u{00A0}August.pdf", 'StromAugust.pdf'],
			'a word that Windows reserves' => ['aux.pdf', 'aux_.pdf'],
		];
	}

	/**
	 * The target user's noted upload of a file that Paperless names as it names alice's still runs:
	 * whatever characters the name holds, alice's record waits, without an owner for any part and
	 * without an error.
	 */
	#[DataProvider('namesOfARunningSplitUpload')]
	public function testASplitUploadWaitsWhileANotedUploadThatPaperlessNamesAlikeRuns(string $name, string $paperless): void {
		$this->storage->files[self::INBOX . "/{$name}"] = '%PDF-target';
		$this->sync([]);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$name}"] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->taskFileNames = ['task-1' => $paperless, 'task-2' => $paperless];
		$stem = UploadNotes::stem($paperless);
		$this->splitAroundAlicesUpload('task-1', 'task-2', $stem);
		$this->paperless->tasks['task-1'] = ['status' => 'STARTED', 'message' => ''];
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame([], $this->errorsOf($report, 'alice'));
		self::assertSame([[], ['task-2']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
	}

	/**
	 * Paperless can't answer for the task of the target user's noted upload, which it names as it
	 * names alice's split upload: alice's record stays, gives no part an owner, and her report says
	 * why.
	 */
	public function testASplitUploadWaitsWhilePaperlessCantAnswerForTheTaskOfANotedUpload(): void {
		$name = "Strom\u{00A0}August.pdf";
		$this->storage->files[self::INBOX . "/{$name}"] = '%PDF-target';
		$this->sync([]);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$name}"] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->taskFileNames = ['task-1' => 'StromAugust.pdf', 'task-2' => 'StromAugust.pdf'];
		$this->splitAroundAlicesUpload('task-1', 'task-2', 'StromAugust');
		$this->paperless->taskFailures['task-1'] = new RuntimeException('Paperless answered with HTTP 500');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame(['Import ' . self::INBOX . "/{$name}: Paperless answered with HTTP 500"], $this->errorsOf($report, 'alice'));
		self::assertSame([[], ['task-2']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
		self::assertSame([], array_values(array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT'))));
	}

	/**
	 * A noted upload of another user whose task Paperless names otherwise than alice's split upload
	 * is none of hers: the run doesn't ask for its task, and the parts get alice as their owner.
	 */
	public function testANotedUploadThatPaperlessNamesOtherwiseAsksNothing(): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		// The target user's file leaves the inbox, so that no run asks for its task for the inbox.
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 80];
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([$this->document(80, self::ACCOUNT)]);
		$this->paperless->taskFileNames['task-1'] = 'invoice.pdf';
		$this->splitIntoParts('task-2', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasksAsked = [];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertNotContains('task-1', $this->paperless->tasksAsked);
		self::assertSame(['task-2'], $this->paperless->partsAsked);
	}

	/**
	 * The names of alice's file and of bob's file named like the next part of her split upload,
	 * whose answer never came, and the stem that Paperless gives the parts of hers: names that
	 * Paperless cleans further than the app, also where only bob's name holds such a character.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function namesOfALostAnswerLikeAPart(): array {
		return [
			'a soft hyphen in bob\'s name alone' => ['scan.pdf', "scan_docu\u{00AD}ment_2.pdf", 'scan'],
			'a zero-width space in bob\'s name alone' => ['scan.pdf', "\u{200B}scan_document_2.pdf", 'scan'],
			'a no-break space' => ["Strom\u{00A0}August.pdf", "Strom\u{00A0}August_document_2.pdf", 'StromAugust'],
			'a reserved word before the first dot' => ['con.scan.pdf', 'con.scan_document_2.pdf', 'con_.scan'],
			'an HTML entity' => ['Strom&amp;Gas.pdf', 'Strom&amp;Gas_document_2.pdf', 'Strom&Gas'],
			'an HTML entity without its semicolon' => ['Hans&notes.pdf', 'Hans&notes_document_2.pdf', "Hans\u{00AC}es"],
			'a combining mark, which Paperless-ngx 3.x composes' => ["Mu\u{0308}ller.pdf", "Mu\u{0308}ller_document_2.pdf", "M\u{00FC}ller"],
			// Paperless-ngx 2.x runs on Python 3.10, which drops a letter of a Unicode after 13.0 that PHP may know.
			'a letter of Unicode 14 in bob\'s name alone' => ['scan.pdf', "scan_document_2\u{1E290}.pdf", 'scan'],
			'another letter of Unicode 14 in bob\'s name alone' => ['scan.pdf', "scan_document_2\u{10570}.pdf", 'scan'],
		];
	}

	/**
	 * Bob's upload of a file that Paperless names like the next part of alice's split upload got no
	 * answer: the app can't know which name Paperless made of his, so it compares on the safe side,
	 * and her parts can't be told apart, none gets an owner, and her report names them. Bob's
	 * record finds his document by its content, and it gets him as its owner.
	 */
	#[DataProvider('namesOfALostAnswerLikeAPart')]
	public function testAnUploadWithoutAnAnswerThatPaperlessMayNameLikeAPartLeavesThePartsUntold(string $alices, string $bobs, string $stem): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$alices}"] = '%PDF-alice';
		$this->sync([]);
		$this->storage->filesOfOthers['bob'][self::INBOX . "/{$bobs}"] = '%PDF-bob';
		$this->paperless->uploadFailures[$bobs] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		$this->splitIntoParts('task-1', $stem, 2);
		$this->paperless->parts['task-1'][] = ['taskId' => 'bob-task', 'fileName' => "{$stem}_document_2.pdf", 'part' => 2];
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->tasks['bob-task'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->paperless->originals[hash('sha256', '%PDF-bob')] = 79;
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT), $this->document(79, self::ACCOUNT)]);

		self::assertSame([[79, self::BOB]], $this->paperless->ownerChanges);
		self::assertContains('[bob] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertSame([$this->untold(self::INBOX . "/{$alices}", $stem, 3)], $this->errorsOf($report, 'alice'));
		self::assertSame(['task-1'], $this->tasksOfAlicesRecords());
	}

	/**
	 * How long before the start of alice's split upload bob's upload without an answer went up, and
	 * whether it may still be a part of hers: within a day, which covers an upload that takes up to
	 * an hour, a Paperless that takes the file after the app stopped waiting, and clocks that differ.
	 *
	 * @return array<string, array{int, bool}>
	 */
	public static function lostAnswersBeforeASplit(): array {
		return ['a day before' => [86400, true], 'more than a day before' => [86401, false], '20 days before' => [20 * 86400, false]];
	}

	/**
	 * Bob's upload of a file named like part 2 of alice's later split upload got no answer, and he
	 * took the file out of his inbox: within a day before her upload it may be her part 2, so her
	 * parts can't be told apart; earlier it can't, so each part gets her as its owner, and his note
	 * holds none of hers for the rest of its 30 days.
	 */
	#[DataProvider('lostAnswersBeforeASplit')]
	public function testAnUploadWithoutAnAnswerClaimsOnlyThePartsOfASplitUploadOfItsTime(int $before, bool $claims): void {
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-bob';
		$this->paperless->uploadFailures['scan_document_2.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);
		$this->clock->advance($before);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		if ($claims) {
			self::assertSame([], $this->paperless->ownerChanges);
			self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
			return;
		}
		self::assertSame([[77, self::ALICE], [78, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame([], $this->errorsOf($report, 'alice'));
	}

	/**
	 * How long after the end of the task of alice's split upload bob's upload without an answer
	 * went up, and whether it may still be a part of hers: within a day, for clocks that differ.
	 *
	 * @return array<string, array{int, bool}>
	 */
	public static function lostAnswersAfterASplit(): array {
		return ['a day after' => [86400, true], 'more than a day after' => [86401, false]];
	}

	/**
	 * Paperless ended the task of alice's split upload, but couldn't list its tasks for a while, in
	 * which bob's upload of a file named like her part 2 got no answer: within a day after the end
	 * of her task it may be her part 2, so her parts can't be told apart; later it can't, so each
	 * part gets her as its owner.
	 */
	#[DataProvider('lostAnswersAfterASplit')]
	public function testAnUploadWithoutAnAnswerAfterASplitClaimsNoneOfItsParts(int $after, bool $claims): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->paperless->splitsDone['task-1'] = TestClock::START + 60;
		$this->paperless->partsFailures['task-1'] = new RuntimeException('Paperless answered with HTTP 502');
		$this->clock->advance(60 + $after);
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-bob';
		$this->paperless->uploadFailures['scan_document_2.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = $this->paperless->partsFailures = [];
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame($claims ? [] : [[77, self::ALICE], [78, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame($claims ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
	}

	/**
	 * How far the clock of Paperless is behind that of Nextcloud, in seconds, which moves neither
	 * end of the window of a note: a day ahead, the same, a day behind and more.
	 *
	 * @return array<string, array{int}>
	 */
	public static function clocksOfPaperless(): array {
		return ['a day ahead' => [-86400], 'the same' => [0], 'a day behind' => [86400], 'a day and 2 minutes behind' => [86520], 'two days behind' => [2 * 86400]];
	}

	/**
	 * The window of a note after a split for each clock of Paperless.
	 *
	 * @return array<string, array{int, bool, int}>
	 */
	public static function lostAnswersAfterASplitByEachClock(): array {
		$cases = [];
		foreach (self::clocksOfPaperless() as $clock => [$behind]) {
			foreach (self::lostAnswersAfterASplit() as $case => [$after, $claims]) {
				$cases["{$case}, {$clock}"] = [$after, $claims, $behind];
			}
		}

		return $cases;
	}

	/**
	 * The window of a note compares times of the clock of Nextcloud alone: the end of the task of
	 * alice's split upload is the start of her upload plus the time that the task took by the clock
	 * of Paperless, so bob's upload without an answer after her split claims her parts as with
	 * clocks that agree, whatever the clock of Paperless says.
	 */
	#[DataProvider('lostAnswersAfterASplitByEachClock')]
	public function testTheWindowAfterASplitFollowsTheClockOfNextcloud(int $after, bool $claims, int $behind): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->paperless->splitsCreated['task-1'] = TestClock::START - $behind;
		$this->paperless->splitsDone['task-1'] = TestClock::START + 60 - $behind;
		$this->paperless->partsFailures['task-1'] = new RuntimeException('Paperless answered with HTTP 502');
		$this->clock->advance(60 + $after);
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-bob';
		$this->paperless->uploadFailures['scan_document_2.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = $this->paperless->partsFailures = [];
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame($claims ? [] : [[77, self::ALICE], [78, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame($claims ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
	}

	/**
	 * The window of a note before a split for each clock of Paperless.
	 *
	 * @return array<string, array{int, bool, int}>
	 */
	public static function lostAnswersBeforeASplitByEachClock(): array {
		$cases = [];
		foreach (self::clocksOfPaperless() as $clock => [$behind]) {
			foreach (self::lostAnswersBeforeASplit() as $case => [$before, $claims]) {
				$cases["{$case}, {$clock}"] = [$before, $claims, $behind];
			}
			// Bob's upload went up two minutes after alice's, while Paperless split hers.
			$cases["while the split ran, {$clock}"] = [-120, true, $behind];
		}

		return $cases;
	}

	/**
	 * Bob's upload without an answer of a file named like part 2 of alice's split upload, before it
	 * or while it ran, claims her parts as with clocks that agree, whatever the clock of Paperless
	 * says.
	 */
	#[DataProvider('lostAnswersBeforeASplitByEachClock')]
	public function testTheWindowBeforeASplitFollowsTheClockOfNextcloud(int $before, bool $claims, int $behind): void {
		if ($before < 0) {
			$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
			$this->sync([]);
			$this->clock->advance(-$before);
		}
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf'] = '%PDF-bob';
		$this->paperless->uploadFailures['scan_document_2.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan_document_2.pdf']);
		if ($before >= 0) {
			$this->clock->advance($before);
			$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
			$this->sync([]);
		}
		$alices = $this->tasksOfAlicesRecords()[0];
		$this->splitIntoParts($alices, 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$start = TestClock::START + max(0, $before) - $behind;
		$this->paperless->splitsCreated[$alices] = $start;
		$this->paperless->splitsDone[$alices] = $start + 180;
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame($claims ? [] : [[77, self::ALICE], [78, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame($claims ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Who uploaded a file of the same name as alice's, and how, whose answer never came.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function lostUploadsOfOthers(): array {
		return [
			'the target user, from the inbox' => ['paperless', 'inbox'],
			'the target user, sent to Paperless' => ['paperless', 'send'],
			'bob, from the inbox' => ['bob', 'inbox'],
			'bob, sent to Paperless' => ['bob', 'send'],
		];
	}

	/**
	 * Another user's upload of scan.pdf got no answer, but Paperless took the file, split it and
	 * queued its part 2 after alice's upload of scan.pdf went up: Paperless lists its task, which
	 * no note or record names, so it counts as the task of that upload, whose parts are its own.
	 * Alice's parts can't be told apart, none gets an owner, her report names them, and 79 never
	 * goes to her.
	 */
	#[DataProvider('lostUploadsOfOthers')]
	public function testAnotherUploadWithoutAnAnswerThatPaperlessSplitLeavesThePartsUntold(string $who, string $source): void {
		$this->lostUploadOf($who, $source, 'scan.pdf', '%PDF-other');
		$this->clock->advance(60);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$alices = $this->tasksOfAlicesRecords()[0];
		$this->paperless->taskFileNames['lost-task'] = 'scan.pdf';
		$this->splitAroundAlicesUpload('lost-task', $alices, 'scan');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertSame([$alices, 'lost-task'], $this->paperless->partsAsked);
	}

	/**
	 * What the task of another user's upload without an answer, which Paperless lists, did while
	 * alice's upload of the same name ran from 5000 to 5060 by the clock of Paperless, and what
	 * that does to her three parts: they wait while it runs, can't be told apart when it may have
	 * queued one of them, and get her as their owner when it can't have; and whether the run asks
	 * for the task, which it doesn't when the times of the list show that it ran at another time.
	 *
	 * @return array<string, array{array{status: string, message: string, documentId?: int}, array{int|null, int|null}, string, bool}>
	 */
	public static function tasksOfAnotherUploadWithoutAnAnswer(): array {
		$failure = ['status' => 'FAILURE', 'message' => 'No space left on device'];

		return [
			'it runs' => [['status' => 'STARTED', 'message' => ''], [5000, null], 'waits', true],
			'it waits in the queue' => [['status' => 'PENDING', 'message' => ''], [5030, null], 'tied', true],
			'it created a document' => [['status' => 'SUCCESS', 'message' => 'Success. New document id 80 created', 'documentId' => 80], [5000, 5030], 'tied', true],
			'it failed while the split ran' => [$failure, [4990, 5030], 'untold', true],
			'it failed as the split started' => [$failure, [4990, 5000], 'untold', true],
			'it failed once it started as the split ended' => [$failure, [5060, 5070], 'untold', true],
			'it failed, at times that Paperless doesn\'t name' => [$failure, [null, null], 'untold', true],
			'it failed before the split started' => [$failure, [4000, 4999], 'tied', false],
			'it started after the split ended' => [$failure, [5061, 5100], 'tied', false],
			'it runs, since after the split ended' => [['status' => 'STARTED', 'message' => ''], [5061, null], 'tied', false],
			'it ended without a document' => [['status' => 'SUCCESS', 'message' => 'Stopped'], [5000, 5030], 'untold', true],
			'it was revoked' => [['status' => 'REVOKED', 'message' => ''], [5000, 5030], 'untold', true],
		];
	}

	/**
	 * @param array{status: string, message: string, documentId?: int} $task
	 * @param array{int|null, int|null} $times
	 */
	#[DataProvider('tasksOfAnotherUploadWithoutAnAnswer')]
	public function testTheTaskOfAnotherUploadWithoutAnAnswerCountsAsTheTaskOfANotedUpload(array $task, array $times, string $parts, bool $asked): void {
		$this->lostUploadOf('bob', 'inbox', 'scan.pdf', '%PDF-other');
		$this->clock->advance(60);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->taskFileNames['lost-task'] = 'scan.pdf';
		$this->paperless->tasks['lost-task'] = $task;
		$this->paperless->taskTimes['lost-task'] = $times;
		$this->splitIntoParts('task-1', 'scan', 3);
		$this->paperless->splitsCreated['task-1'] = 5000;
		$this->paperless->splitsDone['task-1'] = 5060;
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $part => $id) {
			$this->paperless->tasks[$part] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame($asked, in_array('lost-task', $this->paperless->tasksAsked, true));
		if ($parts === 'tied') {
			$this->assertTheDocumentsAreAlices([77, 78, 79], $report->actions);
			return;
		}
		self::assertSame([[], ['task-1']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
		self::assertSame($parts === 'untold' ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Bob's upload of scan.pdf got no answer two days before alice's upload of the same name, and
	 * its task waited in the queue of Paperless until it ran beside hers and split his file: its
	 * times in the list of tasks show it, so alice's parts can't be told apart, also long after the
	 * day of the window of a note.
	 */
	public function testTheTaskOfAnUploadWithoutAnAnswerThatWaitedInTheQueueLeavesThePartsUntold(): void {
		$this->lostUploadOf('bob', 'inbox', 'scan.pdf', '%PDF-other');
		$this->clock->advance(2 * 86400);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->taskFileNames['lost-task'] = 'scan.pdf';
		$this->paperless->taskTimes['lost-task'] = [5000 - 2 * 86400, 5040];
		$this->splitAroundAlicesUpload('lost-task', 'task-1', 'scan');
		$this->paperless->splitsCreated['task-1'] = 5000;
		$this->paperless->splitsDone['task-1'] = 5060;
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Paperless lists two tasks that may be the uploads of scan.pdf without an answer of bob and of
	 * the target user, one with a document and one, under a name with a space at its start, that
	 * it split beside alice's upload of the same name: each counts, so her parts can't be told
	 * apart, and the run asks for each task, and for the parts of the split one, once.
	 */
	public function testEveryTaskThatMayBeAnUploadWithoutAnAnswerCounts(): void {
		$this->lostUploadOf('bob', 'inbox', 'scan.pdf', '%PDF-other');
		$this->lostUploadOf('paperless', 'inbox', 'scan.pdf', '%PDF-target');
		$this->clock->advance(60);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->taskFileNames['with-a-document'] = 'scan.pdf';
		$this->paperless->tasks['with-a-document'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 90 created', 'documentId' => 90];
		$this->paperless->taskFileNames['lost-task'] = ' scan.pdf';
		$this->splitAroundAlicesUpload('lost-task', 'task-1', 'scan');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertSame([1, 1], [count(array_keys($this->paperless->tasksAsked, 'with-a-document', true)), count(array_keys($this->paperless->tasksAsked, 'lost-task', true))]);
		self::assertSame(['task-1', 'lost-task'], $this->paperless->partsAsked);
	}

	/**
	 * Without the end of the task of alice's split upload, as when Paperless names no start of it
	 * or no end, the window of a note has no end either: bob's upload without an answer of a file
	 * named like her part 2, two days after her upload, still claims it.
	 *
	 * @return array<string, array{int|null}>
	 */
	public static function startsOfASplitWithoutAnEnd(): array {
		return ['neither its start nor its end' => [null], 'its start alone' => [TestClock::START]];
	}

	#[DataProvider('startsOfASplitWithoutAnEnd')]
	public function testWithoutTheEndOfItsTaskTheWindowOfASplitHasNoEnd(?int $start): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(2 * 86400);
		$this->lostUploadOf('bob', 'inbox', 'scan_document_2.pdf', '%PDF-bob');
		$this->splitIntoParts('task-1', 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		if ($start !== null) {
			$this->paperless->splitsCreated['task-1'] = $start;
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
	}

	/**
	 * A task that a record follows, as one of an upload of bob from before the notes, is that
	 * record's upload and no upload of a note without a task: bob's note of scan.pdf from two days
	 * before alice's upload of the same name, outside the day of the window, claims nothing by
	 * that task, which failed while her upload ran, and her parts get her as their owner.
	 */
	public function testATaskThatARecordFollowsIsNoUploadOfANoteWithoutATask(): void {
		$this->lostUploadOf('bob', 'inbox', 'scan.pdf', '%PDF-other');
		$this->clock->advance(2 * 86400);
		$this->state->saveUpload('bob', hash('sha256', '%PDF-older'), 'followed', ['path' => self::INBOX . '/scan.pdf', 'last_attempt_at' => $this->clock->getTime(), 'created_at' => $this->clock->getTime()]);
		$this->paperless->taskFileNames['followed'] = 'scan.pdf';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['followed'] = ['status' => 'FAILURE', 'message' => 'No space left on device'];
		$this->splitIntoParts('task-1', 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		$this->assertTheDocumentsAreAlices([77, 78, 79], $report->actions);
		self::assertSame([], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Alice's own sent file of the same name still runs in Paperless beside her split upload: her
	 * uploads count for nothing, as each part's document is hers either way, so her parts get her
	 * as their owner at once.
	 */
	public function testANotedUploadOfTheSameUserThatStillRunsLeavesThePartsTied(): void {
		$this->queueSend('Scans/scan.pdf', '%PDF-alice-sent');
		$this->sendService()->process();
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		self::assertSame([['alice', 'task-1'], ['alice', 'task-2']], array_map(static fn (array $note): array => [$note['user_id'], $note['task_id']], $this->state->notes));
		$this->paperless->tasks['task-1'] = ['status' => 'STARTED', 'message' => ''];
		$this->splitIntoParts('task-2', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(78, self::ACCOUNT)]);

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertSame([], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Another user's file, whose upload got no answer, and whether Paperless may have given it the
	 * stem of the parts of alice's split upload of scan.pdf a minute later, or a day and more later.
	 *
	 * @return array<string, array{string, int, bool}>
	 */
	public static function uploadsWithoutAnAnswerThatPaperlessListsNoTaskOf(): array {
		return [
			'the same name' => ['scan.pdf', 60, true],
			'a name that Paperless may clean into it' => ["scan\u{00AD}.pdf", 60, true],
			'an HTML entity that becomes its dot' => ['scan&period;pdf', 60, true],
			'another name' => ['invoice.pdf', 60, false],
			'a name of another stem' => ['scans.pdf', 60, false],
			'the same name, more than a day before' => ['scan.pdf', 86401, false],
		];
	}

	/**
	 * The target user's upload of a file that Paperless may name with the stem of alice's parts got
	 * no answer, and Paperless lists no task that may be it, as when it took the file and someone
	 * deleted its task: Paperless may have split it while alice's upload ran, so her parts can't be
	 * told apart, none gets an owner, and her report names them. Another stem, or an upload of
	 * another time, holds nothing.
	 */
	#[DataProvider('uploadsWithoutAnAnswerThatPaperlessListsNoTaskOf')]
	public function testAnotherUploadWithoutAnAnswerThatPaperlessListsNoTaskOfLeavesThePartsUntold(string $name, int $before, bool $claims): void {
		$this->lostUploadOf('paperless', 'inbox', $name, '%PDF-other');
		$this->clock->advance($before);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 3);
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame($claims ? [] : [[77, self::ALICE], [78, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame($claims ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
		self::assertSame(['task-1'], $this->paperless->partsAsked, 'Without a task of the upload, there is no list of its parts to read.');
	}

	/**
	 * How the task of the target user's noted upload of scan.pdf ended, which Paperless lists from
	 * 4990 to 5030 by its clock, while alice's upload of the same name ran from 5000 to 5060, or at
	 * other times: an end without a split, other than with a document, may come after Paperless
	 * queued parts, as a failure while it copied the next one; a task that Paperless no longer
	 * lists may have done anything.
	 *
	 * @return array<string, array{array{status: string, message: string}|null, array{int|null, int|null}|null, bool}>
	 */
	public static function endsOfANotedUploadWithoutASplit(): array {
		$failure = ['status' => 'FAILURE', 'message' => 'No space left on device'];

		return [
			'a failure' => [$failure, [4990, 5030], true],
			'a revoked task' => [['status' => 'REVOKED', 'message' => ''], [4990, 5030], true],
			'an end without a document' => [['status' => 'SUCCESS', 'message' => 'Stopped'], [4990, 5030], true],
			'a failure whose reason Paperless has not written yet' => [['status' => 'PENDING', 'message' => 'Paperless has marked the task as failed, but not yet written the reason.'], [4990, 5030], true],
			'a task that Paperless no longer lists' => [null, [null, null], true],
			'a failure of a task of another owner, whose times the list leaves out' => [$failure, null, true],
			'a failure whose reason Paperless has not written yet, of a task of another owner' => [['status' => 'PENDING', 'message' => 'Paperless has marked the task as failed, but not yet written the reason.'], null, true],
			'a failure before the split started' => [$failure, [4000, 4999], false],
			'a failure that started after the split ended' => [$failure, [5061, 5100], false],
		];
	}

	/**
	 * The target user's noted upload of scan.pdf, beside alice's, ended without a split, while
	 * Paperless queued a part 2 among alice's parts: when it ran while hers ran, or Paperless no
	 * longer lists it, her parts can't be told apart, none gets an owner, and 79 never goes to her.
	 * A task that ran at another time queued none of hers.
	 *
	 * @param array{status: string, message: string}|null $task null for a task that Paperless no longer lists
	 * @param array{int|null, int|null}|null $times null for a task of another owner, whose times the list leaves out
	 */
	#[DataProvider('endsOfANotedUploadWithoutASplit')]
	public function testANotedUploadOfTheSameNameThatEndedWithoutASplitLeavesThePartsUntold(?array $task, ?array $times, bool $claims): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		unset($this->storage->files[self::INBOX . '/scan.pdf']);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-2', 'scan', 2);
		$this->paperless->parts['task-2'][] = ['taskId' => 't-2', 'fileName' => 'scan_document_2.pdf', 'part' => 2];
		foreach (['part-0' => 77, 'part-1' => 78, 't-2' => 79] as $part => $id) {
			$this->paperless->tasks[$part] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->paperless->splitsCreated['task-2'] = 5000;
		$this->paperless->splitsDone['task-2'] = 5060;
		if ($times === null) {
			$this->paperless->tasksOfOtherOwners = ['task-1'];
		} else {
			$this->paperless->taskTimes['task-1'] = $times;
		}
		if ($task === null) {
			unset($this->paperless->taskFileNames['task-1'], $this->paperless->taskTimes['task-1']);
		} else {
			$this->paperless->tasks['task-1'] = $task;
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		if (!$claims) {
			$this->assertTheDocumentsAreAlices([77, 78, 79], $report->actions);
			return;
		}
		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
	}

	/**
	 * Names of bob's file with a quotation mark, and the name that Paperless gives it, as the app
	 * sends it without its quotation marks, which tests/e2e/contract.py checks against Paperless-ngx
	 * 2.x and 3.x: Django's parser of the header would have ended each of them at the quotation
	 * mark and read scan_document_2.pdf.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function namesWithAQuotationMark(): array {
		return [
			'a quotation mark before a semicolon' => ['scan_document_2.pdf";x.pdf', 'scan_document_2.pdf;x.pdf'],
			'a second filename' => ['a"; filename="scan_document_2.pdf', 'a; filename=scan_document_2.pdf'],
			'an extended filename' => ['x"; filename*=utf-8\'\'scan_document_2.pdf', 'x; filename=utf-8\'\'scan_document_2.pdf'],
		];
	}

	/**
	 * Bob's upload of a file whose name holds a quotation mark got no answer: Paperless names it as
	 * the note keeps it, which is no part of alice's split upload, so her parts get her as their
	 * owner, and his document, which his record finds by its content, gets him: 79 stays his.
	 */
	#[DataProvider('namesWithAQuotationMark')]
	public function testAnUploadWithoutAnAnswerWithAQuotationMarkKeepsItsDocument(string $bobs, string $paperless): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->lostUploadOf('bob', 'inbox', $bobs, '%PDF-bob');
		self::assertSame(['alice' => 'scan.pdf', 'bob' => $paperless], array_column($this->state->notes, 'name', 'user_id'));
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->originals[hash('sha256', '%PDF-bob')] = 79;
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		$this->assertTheDocumentsAreAlices([77, 78], $report->actions);
		self::assertContains([79, self::BOB], $this->paperless->ownerChanges);
		self::assertContains('[bob] EXPORT P79: ' . $this->path(79), $report->actions);
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
	}

	/**
	 * Other uploads of scan.pdf that Paperless split beside alice's upload of the same name, each
	 * with the seconds by which it went up before hers. Each closure arranges both uploads and both
	 * splits: the target user's and bob's noted uploads, the target user's upload whose answer never
	 * came and whose task Paperless lists, bob's such upload whose task waited two days in the queue
	 * of Paperless, the target user's upload without an answer of a file named like her part 2,
	 * whose task became that part, and bob's noted upload at the times that a real Paperless lists.
	 *
	 * @return array<string, array{\Closure(self): void, int}>
	 */
	public static function uploadsBesideASplitWhoseNotesEndFirst(): array {
		$noted = static function (self $test, string $who, ?\Closure $times = null): void {
			if ($who === 'paperless') {
				$test->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
			} else {
				$test->storage->filesOfOthers[$who][self::INBOX . '/scan.pdf'] = '%PDF-other';
			}
			$test->sync([]);
			unset($test->storage->files[self::INBOX . '/scan.pdf'], $test->storage->filesOfOthers[$who][self::INBOX . '/scan.pdf']);
			$test->paperless->uploads['another-upload.pdf'] = '';
			$test->clock->advance(900);
			$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
			$test->sync([]);
			$test->splitAroundAlicesUpload('task-1', 'task-2', 'scan');
			if ($times !== null) {
				$times($test);
			}
		};

		return [
			'the target user\'s noted upload' => [static fn (self $test) => $noted($test, 'paperless'), 900],
			'bob\'s noted upload' => [static fn (self $test) => $noted($test, 'bob'), 900],
			'bob\'s noted upload, at the times that Paperless lists' => [static fn (self $test) => $noted($test, 'bob', static function (self $test): void {
				$test->paperless->taskTimes['task-1'] = [4000, 5030];
				$test->paperless->taskTimes['task-2'] = [5000, 5060];
				$test->paperless->splitsCreated['task-1'] = 4000;
				$test->paperless->splitsDone['task-1'] = 5030;
				$test->paperless->splitsCreated['task-2'] = 5000;
				$test->paperless->splitsDone['task-2'] = 5060;
			}), 900],
			'the target user\'s upload without an answer, whose task Paperless lists' => [static function (self $test): void {
				$test->lostUploadOf('paperless', 'inbox', 'scan.pdf', '%PDF-target');
				$test->paperless->taskFileNames['lost-task'] = 'scan.pdf';
				$test->clock->advance(900);
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$test->splitAroundAlicesUpload('lost-task', 'task-1', 'scan');
			}, 900],
			'bob\'s upload without an answer, whose task waited two days in the queue' => [static function (self $test): void {
				$test->lostUploadOf('bob', 'inbox', 'scan.pdf', '%PDF-other');
				$test->clock->advance(2 * 86400);
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$test->paperless->taskFileNames['lost-task'] = 'scan.pdf';
				$test->paperless->taskTimes['lost-task'] = [5000 - 2 * 86400, 5040];
				$test->splitAroundAlicesUpload('lost-task', 'task-1', 'scan');
				$test->paperless->splitsCreated['task-1'] = 5000;
				$test->paperless->splitsDone['task-1'] = 5060;
			}, 2 * 86400],
			'the target user\'s upload without an answer of a file named like a part' => [static function (self $test): void {
				$test->lostUploadOf('paperless', 'inbox', 'scan_document_2.pdf', '%PDF-target');
				$test->clock->advance(600);
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$test->partOfAlicesSplit('task-1', 'lost-task');
			}, 600],
		];
	}

	/**
	 * Another upload of the same name split beside alice's, or may have become one of her parts,
	 * so her parts can't be told apart, and her record holds them: in the first run after the note
	 * of the other upload would have ended, 30 days after it, while her record still follows her
	 * upload, no run ties them, and when her record ends, the documents go to the target user, as
	 * held parts do.
	 */
	#[DataProvider('uploadsBesideASplitWhoseNotesEndFirst')]
	public function testPartsThatCantBeToldApartStayHeldUntilTheRecordEnds(\Closure $arrange, int $before): void {
		$arrange($this);
		$documents = fn (): array => array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]);
		$this->clock->advance(300);

		$report = $this->sync($documents());

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		$this->clock->time = TestClock::START + 30 * 86400 + intdiv($before, 2);

		$report = $this->sync($documents());

		self::assertSame([], $this->paperless->ownerChanges, 'No run ties the parts while the record of the split upload holds them.');
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertNotContains('[alice] EXPORT P79: ' . $this->path(79), $report->actions);
		$this->clock->time = TestClock::START + 30 * 86400 + $before;

		$report = $this->sync($documents());

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertContains('[paperless] EXPORT P79: ' . $this->path(79), $report->actions);
	}

	/**
	 * Bob's upload of a file named like alice's part 2 got no answer, and Paperless took the file
	 * while her upload ran, so its task became that part: her record holds the parts from the run
	 * that found it, and keeps them held after Nextcloud deleted bob, whose notes went with him.
	 */
	public function testPartsThatCantBeToldApartStayHeldAfterTheOtherUserIsDeleted(): void {
		$this->lostUploadOf('bob', 'inbox', 'scan_document_2.pdf', '%PDF-other');
		$this->clock->advance(600);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->partOfAlicesSplit('task-1', 'lost-task');
		$documents = fn (): array => array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]);
		$this->clock->advance(300);
		$this->sync($documents());
		self::assertSame([TestClock::START + 900], array_column($this->state->findUploads('alice', hash('sha256', '%PDF-alice')), 'held_at'), 'The record keeps when a run first held its parts.');
		$this->state->deleteOwner('bob');
		$this->clock->advance(900);

		$report = $this->sync($documents());

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertNotContains('bob', array_column($this->state->notes, 'user_id'));
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertSame([TestClock::START + 900], array_column($this->state->findUploads('alice', hash('sha256', '%PDF-alice')), 'held_at'));
	}

	/**
	 * Nextcloud deleted bob, whose notes went with him, before a run settled alice's upload of
	 * scan.pdf, which Paperless split beside his of the same name: his task is still in the list,
	 * so her parts can't be told apart.
	 */
	public function testASplitOfADeletedUserBesideASplitUploadLeavesThePartsUntold(): void {
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf'] = '%PDF-other';
		$this->sync([]);
		unset($this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf']);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitAroundAlicesUpload('task-1', 'task-2', 'scan');
		$this->state->deleteOwner('bob');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertNotContains('bob', array_column($this->state->notes, 'user_id'));
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
	}

	/**
	 * The target user's upload of scan.pdf went up in single ownership, and a minute later the
	 * admin turned on per-user ownership, in which alice's upload of the same name went up, and
	 * Paperless split both beside each other: the note of the first upload counts, so her parts
	 * can't be told apart.
	 */
	public function testAnUploadOfSingleOwnershipBeforeTheSwitchLeavesThePartsUntold(): void {
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::SINGLE], 'test-token');
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		unset($this->storage->files[self::INBOX . '/scan.pdf']);
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::PER_USER], 'test-token');
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->clock->advance(60);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitAroundAlicesUpload('task-1', 'task-2', 'scan');
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
	}

	/**
	 * How a task of the account of a file named scan.pdf that no note or record names ended, as an
	 * upload of another client or one whose note ended, while alice's upload of the same name ran
	 * from 5000 to 5060 by the clock of Paperless, or at other times, with what becomes of her parts
	 * and whether the run asks Paperless for that task.
	 *
	 * @return array<string, array{array{status: string, message: string, documentId?: int}, array{int|null, int|null}, string, bool}>
	 */
	public static function tasksOfTheStemThatNoNoteNames(): array {
		$split = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$failure = ['status' => 'FAILURE', 'message' => 'No space left on device'];

		return [
			'it split its file while the split ran' => [$split, [4990, 5030], 'untold', true],
			'it split its file, at times that Paperless doesn\'t name' => [$split, [null, null], 'untold', true],
			'it failed while the split ran' => [$failure, [4990, 5030], 'untold', true],
			'it created a document' => [['status' => 'SUCCESS', 'message' => 'Success. New document id 80 created', 'documentId' => 80], [null, null], 'tied', true],
			'it runs' => [['status' => 'STARTED', 'message' => ''], [5000, null], 'waits', true],
			'it runs since a day before the split started' => [['status' => 'STARTED', 'message' => ''], [5000 - 86400, null], 'waits', true],
			'it was left running more than a day before the split started' => [['status' => 'STARTED', 'message' => ''], [5000 - 86401, null], 'untold', true],
			'it was left running a month before the split started' => [['status' => 'STARTED', 'message' => ''], [5000 - 30 * 86400, null], 'untold', true],
			'it was left running more than a month before the split started' => [['status' => 'STARTED', 'message' => ''], [5000 - 30 * 86400 - 1, null], 'tied', false],
			'it waits in the queue since more than a day before the split started' => [['status' => 'PENDING', 'message' => ''], [5000 - 86401, null], 'tied', true],
			'it split its file before the split started' => [$split, [4000, 4999], 'tied', false],
			'it split its file after the split ended' => [$split, [5061, 5100], 'tied', false],
		];
	}

	/**
	 * A task of the account with the stem of alice's parts that no note names counts by its own
	 * times as the task of a noted upload: when it ran beside her split and split its file or
	 * failed, or when it was left running, as by a stopped worker of Paperless, for more than a day
	 * when her split started, her parts can't be told apart; while it runs, her record waits; a
	 * task created more than a month before her split is of no upload whose record is open; and at other times,
	 * as when two users scan files of the same name on the same day, or when it created a document,
	 * her parts are hers.
	 *
	 * @param array{status: string, message: string, documentId?: int} $task
	 * @param array{int|null, int|null} $times
	 */
	#[DataProvider('tasksOfTheStemThatNoNoteNames')]
	public function testATaskOfTheStemThatNoNoteNamesCountsAsTheTaskOfANotedUpload(array $task, array $times, string $parts, bool $asked): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitAroundAlicesUpload('another-client', 'task-1', 'scan');
		$this->paperless->tasks['another-client'] = $task;
		$this->paperless->taskFileNames['another-client'] = 'scan.pdf';
		$this->paperless->taskTimes['another-client'] = $times;
		$this->paperless->splitsCreated['task-1'] = 5000;
		$this->paperless->splitsDone['task-1'] = 5060;
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]));

		self::assertSame($asked, in_array('another-client', $this->paperless->tasksAsked, true));
		if ($parts === 'tied') {
			$this->assertTheDocumentsAreAlices([77, 78, 79], $report->actions);
			return;
		}
		self::assertSame([[], ['task-1']], [$this->paperless->ownerChanges, $this->tasksOfAlicesRecords()]);
		self::assertSame($parts === 'untold' ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
	}

	/**
	 * The start of a listed task of a file named scan.pdf by the clock of Paperless, which an
	 * upload of the app made long before, while the target user's upload of the same name whose
	 * answer never came went up 60 s before alice's, and Paperless lists no task of it, as after
	 * someone deleted it. Alice's task starts at 5000 by the clock of Paperless, 60 s after the
	 * note, which places the note at 4940 on that clock.
	 *
	 * @return array<string, array{int|null, bool}>
	 */
	public static function startsOfAnOlderTaskOfTheSameName(): array {
		return [
			'a day before the note' => [4940 - 86400, false],
			'more than a day before the note' => [4940 - 86401, true],
			'more than a month before the note' => [4940 - 40 * 86400, true],
			'a day after the note' => [4940 + 86400, false],
			'more than a day after the note' => [4940 + 86401, true],
		];
	}

	/**
	 * A listed task of the same name counts as the task of an upload without an answer only when
	 * Paperless created it within a day of the note: an older one, which ran long before alice's
	 * split, isn't that upload, whose missing task may have split beside hers, so her parts can't
	 * be told apart. One within a day may be it, and its times say that it didn't run beside her
	 * split.
	 */
	#[DataProvider('startsOfAnOlderTaskOfTheSameName')]
	public function testOnlyATaskOfTheTimeOfANoteWithoutATaskCountsAsItsTask(int $start, bool $claims): void {
		$this->lostUploadOf('paperless', 'inbox', 'scan.pdf', '%PDF-target');
		$this->clock->advance(60);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 3);
		$this->paperless->splitsCreated['task-1'] = 5000;
		$this->paperless->splitsDone['task-1'] = 5060;
		$this->paperless->taskFileNames['old-task'] = 'scan.pdf';
		$this->paperless->taskTimes['old-task'] = [$start, $start + 100];
		$this->paperless->tasks['old-task'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 60 created', 'documentId' => 60];
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->clock->advance(300);

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame($claims ? [] : [[77, self::ALICE], [78, self::ALICE], [79, self::ALICE]], $this->paperless->ownerChanges);
		self::assertSame($claims ? [$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)] : [], $this->errorsOf($report, 'alice'));
	}

	/**
	 * Alice's upload of scan.pdf went up most of a day after the target user's of the same name,
	 * whose answer never came and whose task Paperless doesn't list, and her task waited 29.5 days
	 * in the queue of Paperless before it split her file: the note of the target user's upload,
	 * 30 days old by then, still counts while her record is open, so her parts can't be told apart.
	 */
	public function testANoteCountsWhileARecordOfItsTimeIsOpen(): void {
		$this->lostUploadOf('paperless', 'inbox', 'scan.pdf', '%PDF-target');
		$this->clock->advance(77760);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 3);
		$this->paperless->splitsCreated['task-1'] = 5000;
		$this->paperless->splitsDone['task-1'] = 5000 + 2548800;
		foreach (['part-0' => 77, 'part-1' => 78, 'part-2' => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
		$this->clock->time = TestClock::START + 77760 + 2548800 + 300;

		$report = $this->sync(array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79]));

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertSame(['paperless', 'alice'], array_column($this->state->notes, 'user_id'));
	}

	/**
	 * A note ends 30 days after its upload, unless a record that started within those 30 days is
	 * still open: then it ends once that record has ended.
	 */
	public function testANoteEndsOnceNoRecordOfItsTimeIsOpen(): void {
		$this->storage->files[self::INBOX . '/target.pdf'] = '%PDF-target';
		$this->sync([]);
		unset($this->storage->files[self::INBOX . '/target.pdf']);
		$this->clock->advance(10 * 86400);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->time = TestClock::START + 40 * 86400 - 1;

		$this->sync([]);

		self::assertSame(['paperless', 'alice'], array_column($this->state->notes, 'user_id'), 'Alice\'s record is still open.');
		self::assertCount(1, $this->state->allUploads());
		$this->clock->advance(1);

		$this->sync([]);

		self::assertSame([[], []], [$this->state->notes, $this->state->allUploads()]);
	}

	/** A dry-run that can't tell the parts of a split upload apart keeps no hold on its record; the next run does. */
	public function testADryRunKeepsNoHoldOfTheParts(): void {
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		unset($this->storage->files[self::INBOX . '/scan.pdf']);
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitAroundAlicesUpload('task-1', 'task-2', 'scan');
		$this->paperless->documents = array_map(fn (int $id): array => $this->document($id, self::ACCOUNT), [77, 78, 79, 80, 81]);
		foreach ([77, 78, 79, 80, 81] as $id) {
			$this->paperless->contents[$id] = '%PDF-content';
		}
		$this->clock->advance(300);

		$report = $this->service->run(true);

		self::assertSame([$this->untold(self::INBOX . '/scan.pdf', 'scan', 3)], $this->errorsOf($report, 'alice'));
		self::assertSame([0], array_map(static fn (array $record): int => (int)($record['held_at'] ?? 0), $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))));
		$this->clock->advance(300);

		$this->sync($this->paperless->documents);

		self::assertSame([TestClock::START + 600], array_column($this->state->findUploads('alice', hash('sha256', '%PDF-alice')), 'held_at'));
	}

	/**
	 * Paperless split alice's upload $alices into two parts, and lists the task $other, named like
	 * part 2, as her part 2, which creates 79, while her parts create 77 and 78.
	 */
	private function partOfAlicesSplit(string $alices, string $other): void {
		$this->splitIntoParts($alices, 'scan', 2);
		$this->paperless->parts[$alices][] = ['taskId' => $other, 'fileName' => 'scan_document_2.pdf', 'part' => 2];
		$this->paperless->taskFileNames[$other] = 'scan_document_2.pdf';
		foreach (['part-0' => 77, 'part-1' => 78, $other => 79] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
	}

	/**
	 * The upload of a file of the target user or of bob, from the inbox or with Send to Paperless,
	 * whose answer never came; a file of the inbox then leaves it.
	 */
	private function lostUploadOf(string $who, string $source, string $name, string $content): void {
		$this->paperless->uploadFailures[$name] = new RuntimeException('Paperless did not answer in time');
		if ($source === 'send') {
			$this->queueSend("Scans/{$name}", $content, $who);
			$this->sendService()->process();
		} elseif ($who === 'paperless') {
			$this->storage->files[self::INBOX . "/{$name}"] = $content;
			$this->sync([]);
			unset($this->storage->files[self::INBOX . "/{$name}"]);
		} else {
			$this->storage->filesOfOthers[$who][self::INBOX . "/{$name}"] = $content;
			$this->sync([]);
			unset($this->storage->filesOfOthers[$who][self::INBOX . "/{$name}"]);
		}
		$this->paperless->uploadFailures = [];
	}

	/**
	 * Paperless splits the upload of the target user, task $other, into three parts and alice's,
	 * task $alices, into two, while it queued the target user's part 2 after alice's upload went
	 * up, so that it continues the numbering of her parts: its task t-2 is among the parts of both.
	 * The parts of alice's create 77 and 78, t-2 creates 79, and the target user's t-0 and t-1 80
	 * and 81.
	 */
	private function splitAroundAlicesUpload(string $other, string $alices, string $stem): void {
		$this->paperless->tasks[$other] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->parts[$other] = array_map(static fn (int $part): array => ['taskId' => "t-{$part}", 'fileName' => "{$stem}_document_{$part}.pdf", 'part' => $part], range(0, 2));
		$this->splitIntoParts($alices, $stem, 2);
		$this->paperless->parts[$alices][] = ['taskId' => 't-2', 'fileName' => "{$stem}_document_2.pdf", 'part' => 2];
		foreach (['part-0' => 77, 'part-1' => 78, 't-2' => 79, 't-0' => 80, 't-1' => 81] as $task => $id) {
			$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
		}
	}

	/** The line of the report of a split upload whose $count parts, named after $stem, can't be told apart from those of another upload. */
	private function untold(string $path, string $stem, int $count): string {
		$parts = implode(', ', array_map(static fn (int $part): string => "{$stem}_document_{$part}.pdf", range(0, $count - 1)));

		return "Import {$path}: Paperless split the upload by its barcodes, and its parts {$parts} can't be told apart from those of another upload of the same name, so they stay with the account of the app until someone in Paperless gives them their owner";
	}

	/** The line of the report of a split upload among whose parts Paperless listed the task of $part, whose document has another original name. */
	private function notAPart(string $path, string $part): string {
		return "Import {$path}: Paperless split the upload by its barcodes, but the document of {$part} has another original name, so it is no part of the upload and goes where the documents of the account of the app go";
	}

	/**
	 * Every upload of per-user ownership has a note with its task, also of the target user, who
	 * gets no record, under the name as Paperless cleans it; a refused upload leaves none, a
	 * dry-run keeps them, and a run ends them 30 days after their upload.
	 */
	public function testEveryUploadHasANoteUntil30DaysAfterIt(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->storage->files[self::INBOX . '/Brief?.pdf'] = '%PDF-target';
		$this->storage->files[self::INBOX . '/refused.pdf'] = '%PDF-refused';
		$this->paperless->uploadFailures['refused.pdf'] = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);

		$this->sync([]);

		self::assertSame([['paperless', 'Brief.pdf', 'task-1', TestClock::START], ['alice', 'scan.pdf', 'task-2', TestClock::START]], array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id'], $note['created_at']], $this->state->notes));
		$this->clock->advance(30 * 86400 - 1);
		$this->sync([]);
		self::assertCount(2, $this->state->notes);
		$this->clock->advance(1);

		$this->service->run(true);

		self::assertCount(2, $this->state->notes, 'A dry-run changes nothing.');
		$this->sync([]);
		self::assertSame([], $this->state->notes);
	}

	/**
	 * The runs in which the record without a task of alice's further upload, whose answer never
	 * came, finds the document of her first task by its content while that task doesn't name it:
	 * Paperless can't answer the search in the run in which the task names it, or can't answer for
	 * the task in the run in which the search finds it, or the run comes after Paperless created
	 * the document and before it marked the task as done. Each closure prepares the run, and
	 * returns what clears its failure afterwards.
	 *
	 * @return array<string, array{\Closure(self): \Closure(): void, bool}>
	 */
	public static function runsBeforeTheTaskNamesItsDocument(): array {
		$runs = [
			'a search that fails' => static function (self $test): \Closure {
				$test->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
				$test->paperless->findException = new RuntimeException('Paperless answered with HTTP 502');

				return static function () use ($test): void {
					$test->paperless->findException = null;
				};
			},
			'a question for the task that fails' => static function (self $test): \Closure {
				$test->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
				$test->paperless->taskException = new RuntimeException('Paperless answered with HTTP 502');

				return static function () use ($test): void {
					$test->paperless->taskException = null;
				};
			},
			'a task that Paperless has not marked as done' => static function (self $test): \Closure {
				$test->paperless->tasks['task-1'] = ['status' => 'STARTED', 'message' => ''];

				return static function () use ($test): void {
					$test->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
				};
			},
		];
		$cases = [];
		foreach ($runs as $name => $run) {
			$cases["{$name}, Paperless-ngx 2.x"] = [$run, false];
			$cases["{$name}, Paperless-ngx 3.x"] = [$run, true];
		}

		return $cases;
	}

	/**
	 * Alice's file waits for its first task more than a day, she moves it back from the error
	 * folder, and the answer of its second upload never comes. A run finds the document of the
	 * first task by its content while that task doesn't name it: the record without a task gives
	 * the document its owner, or finds it with her already, and takes its ID as its own while the
	 * record of the first task follows it, so that it looks on for its own document. Paperless-ngx
	 * 3.x imports the second upload as a second document, which gets her as its owner too, and the
	 * target user's archive never gets one. Paperless-ngx 2.x refuses it as a duplicate, so the
	 * record ends 30 days after the upload, with the line that names them.
	 *
	 * @param \Closure(self): \Closure(): void $run
	 */
	#[DataProvider('runsBeforeTheTaskNamesItsDocument')]
	public function testARecordWithoutATaskLooksOnWhileTheTaskOfItsContentFollowsADocument(\Closure $run, bool $second): void {
		$sha256 = hash('sha256', '%PDF-alice');
		$this->moveBackWithoutAnAnswer();
		$this->paperless->originals[$sha256] = 77;
		$clear = $run($this);
		$this->clock->advance(300);
		$actions = $this->sync([$this->document(77, self::ACCOUNT)])->actions;
		$clear();
		$this->clock->advance(300);
		$actions = [...$actions, ...$this->sync([$this->document(77, $this->ownerOf(77))])->actions];

		self::assertContains([77, self::ALICE], $this->paperless->ownerChanges);
		self::assertSame([''], $this->tasksOfAlicesRecords(), 'The record without a task looks on.');
		self::assertSame(77, $this->state->findUploads('alice', $sha256)[0]['known_id'] ?? null);
		if ($second) {
			$this->paperless->originals[$sha256] = [77, 78];
			$this->clock->advance(300);
			$actions = [...$actions, ...$this->sync([$this->document(77, self::ALICE), $this->document(78, self::ACCOUNT)])->actions];

			$this->assertTheDocumentsAreAlices([77, 78], $actions);
			self::assertSame([], $this->state->allUploads());
			self::assertSame(['scan.pdf', 'scan.pdf'], $this->paperless->uploadAttempts, 'The file never goes up a third time.');
			return;
		}
		$this->clock->advance(30 * 86400);

		$report = $this->sync([$this->document(77, self::ALICE)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
		self::assertNotContains('[paperless] EXPORT P77: ' . $this->path(77), [...$actions, ...$report->actions]);
	}

	/**
	 * Paperless runs alice's further upload, whose answer never came, before her first task, as
	 * with several workers: the record without a task finds its document by its content while the
	 * first task still waits, gives it its owner and looks on. The first task names its own
	 * document a run later, which gets her as its owner too. The record without a task can't tell
	 * that it found its own document already, so it looks on until 30 days after the upload and
	 * then ends with the line that names them, while both documents stay hers.
	 */
	public function testARecordWithoutATaskKeepsTheDocumentThatItFoundBeforeTheTaskOfItsContent(): void {
		$sha256 = hash('sha256', '%PDF-alice');
		$this->moveBackWithoutAnAnswer();
		$this->paperless->originals[$sha256] = 77;
		$this->clock->advance(300);
		$actions = $this->sync([$this->document(77, self::ACCOUNT)])->actions;
		self::assertSame(['task-1', ''], $this->tasksOfAlicesRecords());
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->paperless->originals[$sha256] = [77, 78];
		$this->clock->advance(300);
		$actions = [...$actions, ...$this->sync([$this->document(77, self::ALICE), $this->document(78, self::ACCOUNT)])->actions];

		$this->assertTheDocumentsAreAlices([77, 78], $actions);
		self::assertSame([''], $this->tasksOfAlicesRecords());
		$this->clock->advance(30 * 86400);

		$report = $this->sync([$this->document(77, self::ALICE), $this->document(78, self::ALICE)]);

		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it'], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/**
	 * Alice's file goes up, Paperless still queues its task a day later, so the file moves to the
	 * error folder; she moves it back, and the answer of its second upload never comes. Her record
	 * of the first task follows it, and her record without a task the content.
	 */
	private function moveBackWithoutAnAnswer(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(86400);
		$this->sync([]);
		unset($this->storage->filesOfOthers['alice']['Dokumente/Paperless/Fehler/scan.pdf']);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->clock->advance(3600);
		$this->sync([]);
		$this->paperless->uploadFailures = [];
		self::assertSame(['task-1', ''], $this->tasksOfAlicesRecords());
	}

	/** Single ownership keeps a note of every upload too, which its scheduled runs end as per-user ownership does. */
	public function testSingleOwnershipNotesItsUploadsToo(): void {
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::SINGLE], 'test-token');
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-scan';

		$this->sync([]);

		self::assertSame([['scan.pdf'], [['paperless', 'scan.pdf', 'task-1', TestClock::START]]], [$this->paperless->uploadAttempts, array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id'], $note['created_at']], $this->state->notes)]);
		$this->clock->advance(30 * 86400);
		$this->sync([]);
		self::assertSame([], $this->state->notes);
	}

	/** Paperless ends the task of the upload with the split by barcodes, and lists the tasks part-0, part-1 … of its parts. */
	private function splitIntoParts(string $taskId, string $stem, int $count): void {
		$this->paperless->tasks[$taskId] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->parts[$taskId] = array_map(static fn (int $part): array => ['taskId' => "part-{$part}", 'fileName' => "{$stem}_document_{$part}.pdf", 'part' => $part], range(0, $count - 1));
	}

	/**
	 * Alice's file goes up, Paperless still queues its task a day later, so the file moves to the
	 * error folder; she moves it back, and it goes up again an hour later with a task of its own.
	 *
	 * @return list<string> the actions of the runs
	 */
	private function moveBackWhileTheFirstTaskWaits(): array {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$actions = $this->sync([])->actions;
		$this->clock->advance(86400);
		$actions = [...$actions, ...$this->sync([])->actions];
		self::assertArrayHasKey('Dokumente/Paperless/Fehler/scan.pdf', $this->filesOf('alice'));
		unset($this->storage->filesOfOthers['alice']['Dokumente/Paperless/Fehler/scan.pdf']);
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		// The double names a task after the number of the names that it got, so the second upload gets one of its own.
		$this->paperless->uploads['another-upload.pdf'] = '';
		$this->clock->advance(3600);
		$actions = [...$actions, ...$this->sync([])->actions];
		self::assertSame(['scan.pdf', 'scan.pdf'], $this->paperless->uploadAttempts);
		self::assertSame(['task-1', 'task-2'], $this->tasksOfAlicesRecords(), 'The record still follows the first task.');

		return $actions;
	}

	/** @return list<string> the tasks that alice's records of %PDF-alice follow, '' for the content alone */
	private function tasksOfAlicesRecords(): array {
		return array_map(static fn (array $record): string => (string)($record['task_id'] ?? ''), $this->state->findUploads('alice', hash('sha256', '%PDF-alice')));
	}

	/**
	 * The documents got alice as their owner, and only her archive has them: no run exported them
	 * to the target user.
	 *
	 * @param list<int> $documents
	 * @param list<string> $actions the actions of every run
	 */
	private function assertTheDocumentsAreAlices(array $documents, array $actions): void {
		foreach ($documents as $id) {
			self::assertContains([$id, self::ALICE], $this->paperless->ownerChanges);
			self::assertContains("[alice] EXPORT P{$id}: " . $this->path($id), $actions);
			self::assertNotContains("[paperless] EXPORT P{$id}: " . $this->path($id), $actions);
			self::assertArrayNotHasKey($this->path($id), $this->storage->files, 'The archive of the target user never gets it.');
		}
	}

	/** The owner of a document as Paperless has it now: alice once a run gave it to her, else the account. */
	private function ownerOf(int $id): int {
		return in_array([$id, self::ALICE], $this->paperless->ownerChanges, true) ? self::ALICE : self::ACCOUNT;
	}

	/** The upload whose answer got lost, of alice's file scan.pdf with the content %PDF-alice: Paperless may have it. */
	private function lostAnswer(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->sync([]);
		$this->paperless->uploadFailures = [];
	}

	/** The document 77 of alice's upload got her as its owner, and only her archive has it. */
	private function assertTheDocumentIsAlices(SyncReport $report): void {
		self::assertContains([77, self::ALICE], $this->paperless->ownerChanges);
		self::assertContains('[alice] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertNotContains('[paperless] EXPORT P77: ' . $this->path(77), $report->actions);
		self::assertArrayNotHasKey($this->path(77), $this->storage->files, 'The archive of the target user never gets it.');
	}

	/** The owner of the document 77 as Paperless has it now: alice once a run gave it to her, else the account. */
	private function ownerOf77(): int {
		return in_array([77, self::ALICE], $this->paperless->ownerChanges, true) ? self::ALICE : self::ACCOUNT;
	}

	/** @return list<string> the errors of a user's part of the report */
	private function errorsOf(SyncReport $report, string $user): array {
		return array_values(array_map(static fn (string $action): string => substr($action, strlen("[{$user}] ERROR: ")), array_filter($report->actions, static fn (string $action): bool => str_starts_with($action, "[{$user}] ERROR: "))));
	}

	/**
	 * @param list<array<string, mixed>> $documents
	 */
	private function sync(array $documents): SyncReport {
		$this->paperless->documents = $documents;
		foreach ($documents as $document) {
			if (is_int($document['id'] ?? null)) {
				$this->paperless->contents[$document['id']] = '%PDF-content';
			}
		}

		return $this->service->run();
	}

	/**
	 * A document of Paperless, by default with the original name scan.pdf, which a run reads with
	 * the documents: Paperless keeps the name of the file of an upload as the original name of its
	 * document, and of the document of each part once it splits the upload by its barcodes.
	 *
	 * @return array<string, mixed>
	 */
	private function document(int $id, ?int $owner, string $original = 'scan.pdf'): array {
		return [
			'id' => $id,
			'title' => 'Strom August',
			'correspondent' => 4,
			'document_type' => 7,
			'storage_path' => null,
			'tags' => [],
			'created' => '2026-08-26',
			'added' => '2026-08-26T10:00:00+02:00',
			'modified' => '2026-08-26T10:00:00+02:00',
			'original_file_name' => $original,
			'archived_file_name' => 'archive.pdf',
			'mime_type' => 'application/pdf',
			'owner' => $owner,
		];
	}

	private function path(int $id): string {
		return self::ARCHIVE . "/Energie GmbH/Rechnung/2026/2026-08-26 - Strom August [P{$id}].pdf";
	}

	/** @return array<string, string> */
	private function filesOf(string $user): array {
		return $this->storage->filesOfOthers[$user] ?? [];
	}

	/** @return list<array<array-key, mixed>> the deletions of files of an archive, of every user */
	private function archiveDeletions(): array {
		return array_values(array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'delete' && str_starts_with((string)($call[2] ?? ''), self::ARCHIVE)));
	}

	/** @return array<string, int> the number of the files that the entry of each user's run names */
	private function changedFilesOfTheActivities(): array {
		$counts = [];
		foreach ($this->activities as $event) {
			$parameters = $event->getSubjectParameters();
			$counts[$event->getAffectedUser()] = count(is_array($parameters['files'] ?? null) ? $parameters['files'] : []);
		}

		return $counts;
	}
}
