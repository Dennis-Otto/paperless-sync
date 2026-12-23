<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Migration\Version000250Date20261130120000;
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
use OCA\PaperlessSync\Service\WebhookService;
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
use PHPUnit\Framework\Attributes\TestWith;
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
	/** The line of a run that needs the ID of the account, which Paperless didn't name. */
	private const ACCOUNT_UNKNOWN = 'Paperless did not name its account, which per-user ownership needs while an upload or a document of the account waits for its owner, so the export waits until it has it: in Paperless, under Users & Groups, give the account the permission View for UI Settings.';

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

	/** The signs of life of a run count the files of every archive, whose reports the run takes over at its end only. */
	public function testTheProgressOfARunCountsEveryArchive(): void {
		$this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB), $this->document(4, null)]);
		$this->clock->advance(StatusService::HEARTBEAT_INTERVAL);
		$signOfLife = $this->paperless->signOfLife;
		self::assertNotNull($signOfLife);

		$signOfLife();

		self::assertSame(3, $this->settings['status_progress']);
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
	}

	/** The folders of a user's own inbox stay as those of the target user do, while they give their files a tag. */
	public function testTheFoldersOfAUsersInboxStayWhileTheyGiveATag(): void {
		$this->configService->save(['inbox_folder_tags' => true]);
		$this->paperless->tagInfo = ['names' => ['5' => 'Rechnung'], 'inbox' => []];
		$this->storage->filesOfOthers['alice'][self::INBOX . '/Rechnung/scan.pdf'] = '%PDF-scan';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([1, 0], [$report->importsSucceeded, $report->foldersPruned]);
		self::assertSame([[], []], [array_filter(array_keys($this->filesOf('alice')), static fn (string $path): bool => str_starts_with($path, self::INBOX)), $this->storage->prunes]);
	}

	/** @return array<string, array{string, string, string, string}> the table, the new name of alice in Paperless, the table after it, and the user of Nextcloud */
	public static function renamedUsers(): array {
		return [
			'the same ID before' => ['', 'alice.smith', 'alice.smith = alice', 'alice'],
			'the same ID before, beside another line' => ['dave = bob', 'alice.smith', "dave = bob\nalice.smith = alice", 'alice'],
			'a line of the table' => ["Alice = carol\ndave = bob", 'alice.smith', "alice.smith = carol\ndave = bob", 'carol'],
			'the ID of Nextcloud now' => ['alice = carol', 'carol', 'carol = carol', 'carol'],
		];
	}

	/**
	 * A user whom Paperless renames keeps their archive, as the app knows them by their ID: the table
	 * takes the new name, which the report and the log say, and no copy moves. A dry-run says the same
	 * and changes nothing.
	 */
	#[DataProvider('renamedUsers')]
	public function testAUserWithANewNameInPaperlessKeepsTheirArchive(string $table, string $name, string $after, string $user): void {
		$this->usersOfNextcloud[] = 'carol';
		$this->paperless->users = [(string)self::ALICE => 'alice', (string)self::DAVE => 'dave'];
		$this->configService->save(['user_map' => $table]);
		$document = [$this->document(1, self::ALICE)];
		$this->sync($document);
		$this->paperless->users[(string)self::ALICE] = $name;
		$line = "USER RENAMED: Paperless renamed the user alice to {$name}, whose documents go to {$user} as before. \"Paperless users with another Nextcloud ID\" names them by the new name.";

		self::assertSame([[$line], $table], [$this->service->run(true)->actions, $this->settings['user_map']]);
		$report = $this->sync($document);

		self::assertSame([$line], $report->actions);
		self::assertSame([['type' => 'user-renamed', 'values' => ['from' => 'alice', 'to' => $name, 'user' => $user]]], $report->entries);
		self::assertSame($after, $this->settings['user_map']);
		self::assertSame(["Paperless renamed the user alice to {$name}, so Paperless Sync names them by their new name in \"Paperless users with another Nextcloud ID\", and their documents go to {$user} as before."], $this->loggedWarnings);
		self::assertSame([], $this->sync($document)->actions);
		self::assertSame([[$this->path(1)], []], [array_keys($this->filesOf($user)), $this->storage->files]);
	}

	/** A user whose line an administrator removed before the run that finds the new name gets no line back: the documents go to the target user, as the settings say now. */
	public function testAUserWhoseLineIsGoneGetsNoneBack(): void {
		$this->paperless->users = [(string)self::DAVE => 'dave'];
		$this->configService->save(['user_map' => 'dave = bob']);
		$this->sync([$this->document(1, self::DAVE)]);
		$this->paperless->users[(string)self::DAVE] = 'david';
		$this->configService->save(['user_map' => '']);

		$this->sync([$this->document(1, self::DAVE)]);

		self::assertSame('', $this->settings['user_map']);
		self::assertSame([[], [$this->path(1)]], [$this->filesOf('bob'), array_keys($this->storage->files)]);
	}

	/**
	 * When a new user of Paperless took the former name, that name and the archive so far say one
	 * user of Nextcloud for both, so neither gets it: no document of the one reaches the other.
	 */
	#[TestWith(['', 'alice'])]
	#[TestWith(['alice = bob', 'bob'])]
	public function testANewUserWithTheFormerNameGetsNothingOfTheRenamedOne(string $table, string $user): void {
		$this->paperless->users = [(string)self::ALICE => 'alice'];
		$this->configService->save(['user_map' => $table]);
		$this->sync([$this->document(1, self::ALICE)]);
		$this->paperless->users = [(string)self::ALICE => 'alice.smith', '12' => 'alice'];

		$this->sync([$this->document(1, self::ALICE), $this->document(2, 12)]);

		self::assertSame([[$this->path(1)], []], [array_keys($this->filesOf($user)), $this->storage->files]);
		self::assertSame(trim("{$table}\nalice.smith = {$user}"), $this->settings['user_map']);
	}

	/** A user whom the table names by the new name already gets what it says, and so does one whose user of Nextcloud is gone: neither needs a line. */
	public function testAUserWithANewNameThatTheSettingsKnowNeedsNoLine(): void {
		$this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB)]);
		$this->configService->save(['user_map' => 'alice.smith = alice']);
		$this->paperless->users = [(string)self::ALICE => 'alice.smith', (string)self::BOB => 'robert'];
		$this->usersOfNextcloud = ['paperless', 'alice'];

		$report = $this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB)]);

		self::assertSame('alice.smith = alice', $this->settings['user_map']);
		self::assertSame([], array_filter($report->entries, static fn (array $entry): bool => $entry['type'] === 'user-renamed'));
		self::assertSame([$this->path(1)], array_keys($this->filesOf('alice')));
	}

	/** A user who had another name of their own ID of Nextcloud before needs no line for it either. */
	public function testAUserWhoseNewNameIsTheirIdOfNextcloudNeedsNoLine(): void {
		$this->configService->save(['user_map' => 'al = alice']);
		$this->paperless->users = [(string)self::ALICE => 'al'];
		$this->sync([$this->document(1, self::ALICE)]);
		$this->paperless->users = [(string)self::ALICE => 'Alice', (string)self::DAVE => 'al'];
		$this->configService->save(['user_map' => '']);

		self::assertSame([], $this->sync([$this->document(1, self::ALICE)])->actions);
		self::assertSame('', $this->settings['user_map']);
	}

	/**
	 * A user of Paperless whose new name is that of another user of Nextcloud may be either: the
	 * documents stay where their copies are, new ones wait, and the inbox of the user waits too, which
	 * each run says as an error until a line of the table decides.
	 */
	public function testAUserWithTheNameOfAnotherUserWaitsForALine(): void {
		$this->usersOfNextcloud[] = 'carol';
		$this->sync([$this->document(1, self::ALICE)]);
		$this->paperless->users[(string)self::ALICE] = 'Carol';
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-scan';
		$documents = [$this->document(1, self::ALICE), $this->document(2, self::ALICE)];
		$error = 'ERROR: Paperless renamed its user alice to Carol. Their documents went to alice so far, and Nextcloud has another user Carol, so a run can\'t tell whose they are now. They stay where their copies are until a line of "Paperless users with another Nextcloud ID" says it, such as Carol = alice.';

		foreach ([1, 2] as $run) {
			self::assertSame([$error], $this->sync($documents)->actions, "Run {$run}");
		}

		self::assertSame([$this->path(1), self::INBOX . '/scan.pdf'], array_keys($this->filesOf('alice')));
		self::assertSame([[], [], []], [$this->filesOf('carol'), $this->storage->files, $this->paperless->uploads]);
		$checks = $this->ownerMapping()->checks($this->configService->get(), $this->paperless, $this->storage, $this->configService->knownUsers());
		self::assertStringStartsWith('Carol → nobody, as Paperless renamed this user, alice before, and Nextcloud has another user with the new name', vsprintf($checks[1]->message, $checks[1]->parameters));
		$this->configService->save(['user_map' => 'Carol = Carol']);

		$report = $this->sync($documents);

		self::assertSame([1, 2], [$report->users['alice']['removedReassigned'], $report->users['carol']['exported']]);
		self::assertSame(0, $report->errors);
	}

	/** A document that an upload of such a user creates meanwhile stays with the account of the app and reaches nobody, until a line of the table decides. */
	public function testTheUploadOfAUserWithTheNameOfAnotherUserWaitsAsWell(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-scan';
		$this->sync([]);
		self::assertCount(1, $this->paperless->uploads);
		$this->usersOfNextcloud[] = 'carol';
		$this->paperless->users[(string)self::ALICE] = 'carol';
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$documents = [$this->document(77, self::ACCOUNT)];

		$this->sync($documents);

		self::assertSame([[], [], []], [$this->storage->files, $this->filesOf('carol'), $this->paperless->ownerChanges]);
		$this->configService->save(['user_map' => 'carol = alice']);
		$this->sync($documents);
		self::assertSame([[77, self::ALICE]], $this->paperless->ownerChanges);
	}

	/** The app forgets whose user of Paperless someone was once the settings give their documents to the target user, once Nextcloud deleted them, and with another token. */
	public function testTheAppForgetsAUserWhomTheSettingsDoNotName(): void {
		$this->configService->save(['user_map' => 'dave = bob']);
		$this->paperless->users = [(string)self::ALICE => 'alice', (string)self::DAVE => 'dave'];
		$this->sync([$this->document(1, self::DAVE)]);
		self::assertSame([self::ALICE => ['name' => 'alice', 'user' => 'alice'], self::DAVE => ['name' => 'dave', 'user' => 'bob']], $this->configService->knownUsers());
		$this->configService->save(['user_map' => '']);
		$this->sync([$this->document(1, self::DAVE)]);
		$this->paperless->users[(string)self::DAVE] = 'david';

		$this->sync([$this->document(1, self::DAVE)]);

		self::assertSame('', $this->settings['user_map']);
		self::assertSame([$this->path(1)], array_keys($this->storage->files));
		$this->configService->forgetUser('Alice');
		self::assertSame([], $this->configService->knownUsers());
		foreach (['5', '{"1": "alice"}', '{"1": {"name": "alice"}}', '{"1": {"name": "alice", "user": 5}}'] as $value) {
			$this->settings['known_users'] = $value;
			self::assertSame([], $this->configService->knownUsers(), $value);
		}
		$this->settings['known_users'] = '{"1": {"name": "alice", "user": "alice"}}';
		$this->configService->save([], 'another-token');
		self::assertSame([], $this->configService->knownUsers());
	}

	/** A table that an administrator saved since the run read it stays as it is: the next run follows the users with it. */
	public function testATableThatChangedDuringARunStays(): void {
		$this->sync([$this->document(1, self::ALICE)]);
		$this->paperless->users[(string)self::ALICE] = 'alice.smith';
		$owners = $this->ownerMapping()->owners($this->configService->get(), $this->paperless->users, known: $this->configService->knownUsers());
		$known = $this->settings['known_users'];
		$this->configService->save(['user_map' => 'dave = bob']);

		$this->configService->keepUsers('', $owners);

		self::assertSame(['dave = bob', $known], [$this->settings['user_map'], $this->settings['known_users']]);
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

	/**
	 * An inbox that Nextcloud can't read, such as one with an external storage in it that is off, is
	 * an error of the run: the files of the other inboxes go to Paperless, and every archive gets its
	 * documents, also that of the user of the inbox.
	 */
	public function testAnInboxThatNextcloudCannotListLeavesTheOtherUsersAlone(): void {
		$this->storage->listFailures['alice'] = new RuntimeException('The scanner is off.');
		$this->storage->filesOfOthers['bob'][self::INBOX . '/scan.pdf'] = '%PDF-bob';

		$report = $this->sync([$this->document(1, self::ALICE), $this->document(2, self::BOB)]);

		self::assertSame(['[alice] Import ' . self::INBOX . ': The scanner is off.'], $report->errorMessages);
		self::assertSame(['scan.pdf' => '%PDF-bob'], $this->paperless->uploads);
		self::assertSame([[$this->path(1)], [self::INBOX . '/scan.pdf', $this->path(2)]], [array_keys($this->filesOf('alice')), array_keys($this->filesOf('bob'))]);
		self::assertSame('completed-with-errors', $this->status->get()['state']);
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
		self::assertSame([self::ACCOUNT_UNKNOWN], $report->errorMessages);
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

		$report = $this->sync([$this->document(5, self::ACCOUNT, 'other.pdf')]);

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

		$report = $this->sync([$this->document(77, self::ACCOUNT), $this->document(5, self::ACCOUNT, 'other.pdf')]);

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame([], array_filter($report->actions, static fn (string $action): bool => str_contains($action, 'EXPORT')), 'The documents of the account stay where they are.');
		$error = 'Paperless created the document 77 with its content after the uploads of more than one user, so it stays with the account of the app until someone in Paperless gives it its owner';
		self::assertContains('Import ' . self::INBOX . "/scan.pdf: {$error}", $this->errorsOf($report, 'alice'));
		self::assertContains('Import ' . self::INBOX . "/scan.pdf: {$error}", $this->errorsOf($report, 'bob'));
		$this->clock->advance(300);

		// Someone in Paperless gives the document to alice: both records end, and nothing waits any more.
		$report = $this->sync([$this->document(77, self::ALICE), $this->document(5, self::ACCOUNT, 'other.pdf')]);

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

		$report = $this->sync([$this->document(5, self::ACCOUNT, 'other.pdf')]);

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

		$held = $this->sync([$this->document(5, self::ACCOUNT, 'other.pdf')]);

		self::assertNotContains('[paperless] EXPORT P5: ' . $this->path(5), $held->actions);
		$this->clock->advance(1);

		self::assertContains('[paperless] EXPORT P5: ' . $this->path(5), $this->sync([$this->document(5, self::ACCOUNT, 'other.pdf')])->actions);
	}

	/**
	 * A document of the account that Paperless had with the content before the upload is no
	 * document of the upload: it keeps its owner. It has the name of alice's file, so it waits until
	 * someone in Paperless gives it its owner, as every document of the account of that name does
	 * while her upload is less than 30 days old.
	 */
	public function testARecordDoesNotTakeADocumentThatPaperlessHadBeforeTheUpload(): void {
		$this->paperless->originals[hash('sha256', '%PDF-alice')] = 77;
		$this->lostAnswer();
		unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		$this->clock->advance(2 * 86400);

		$report = $this->sync([$this->document(77, self::ACCOUNT)]);

		self::assertSame([[], 77], [$this->paperless->ownerChanges, $this->state->findUploads('alice', hash('sha256', '%PDF-alice'))[0]['known_id'] ?? null]);
		self::assertSame([[], [$this->waitingError(77, 'scan.pdf')]], [$this->exportsOf([77], $report), $this->errorsOf($report, 'alice')]);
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
	 * Paperless splits alice's upload by its barcodes, and lists the task of every part: the parts
	 * get no owner from the app. Her report says that Paperless split the upload, names each part
	 * once as an error and then in a notice of every run, also a month later, after her note has
	 * ended; no archive gets them. Once someone in Paperless gives 77 to alice, it goes to her
	 * alone; once 78 has no owner, it goes to the target user, and nothing holds either any more.
	 */
	#[DataProvider('namesOfSplitUploads')]
	public function testThePartsOfASplitUploadWaitUntilSomeoneInPaperlessGivesThemTheirOwner(string $file, string $original, string $task): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . "/{$file}"] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', UploadNotes::stem($task), 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfTheAccount([77, 78], $original));

		self::assertSame([], $this->exportsOf([77, 78], $report));
		self::assertContains('[alice] ' . $this->splitLine(self::INBOX . "/{$file}", 2), $report->actions);
		self::assertContains(['type' => 'import-success', 'path' => self::INBOX . "/{$file}", 'values' => ['parts' => 2], 'user' => 'alice'], $report->entries);
		self::assertSame([$this->waitingError(77, $original), $this->waitingError(78, $original)], $this->errorsOf($report, 'alice'));
		self::assertSame([[], []], [$this->paperless->ownerChanges, $this->state->allUploads()]);
		self::assertSame([[77, 'alice'], [78, 'alice']], $this->heldDocuments());
		$this->clock->advance(31 * 86400);

		$later = $this->sync($this->documentsOfTheAccount([77, 78], $original));

		self::assertSame([[], [], []], [$this->exportsOf([77, 78], $later), $this->errorsOf($later, 'alice'), $this->state->notes]);
		self::assertContains('[alice] ' . $this->waitingNotice('alice', 'P77, P78'), $later->actions);
		self::assertContains(['type' => SyncReport::TYPE_DOCUMENTS_WAITING, 'values' => ['user' => 'alice', 'documents' => 'P77, P78', 'count' => 2], 'user' => 'alice'], $later->entries);

		$assigned = $this->sync([$this->document(77, self::ALICE, $original), $this->document(78, null, $original)]);

		self::assertSame(['[paperless] EXPORT P78: ' . $this->path(78), '[alice] EXPORT P77: ' . $this->path(77)], $this->exportsOf([77, 78], $assigned));
		self::assertSame([], $this->heldDocuments());
		self::assertSame([[], []], [$this->paperless->ownerChanges, array_values(array_filter($assigned->actions, static fn (string $action): bool => str_contains($action, 'DOCUMENTS WAITING')))]);
	}

	/**
	 * The names of a file that Paperless splits by its barcodes, the original name that the
	 * document of each part keeps, and the name of the task of the upload, after whose stem
	 * Paperless names the parts, as Paperless-ngx 2.x and 3.x give them and tests/e2e/contract.py
	 * checks: the note of the upload catches each original name.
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
			'a name longer than the 255 bytes of the name of a file' => [str_repeat('Rechnung ', 30) . '.pdf', str_repeat('Rechnung ', 30) . '.pdf', mb_strcut(str_repeat('Rechnung ', 30) . '.pdf', 0, 255, 'UTF-8')],
		];
	}

	/**
	 * However the app learns of a split upload of alice, or doesn't, the documents of the account
	 * with the original name of her file wait: no run gives them an owner or an archive, also a
	 * month later; her report names each once as an error, and then in a notice of every run.
	 *
	 * @param \Closure(self): list<int> $arrange the way, which gives the documents of the account that Paperless made of her file
	 */
	#[DataProvider('waysOfASplitUpload')]
	public function testTheDocumentsOfASplitUploadWaitHoweverTheAppLearnsOfIt(\Closure $arrange): void {
		$ids = $arrange($this);
		$reports = [];
		foreach ([300, 86400, 86400, 31 * 86400] as $step) {
			$this->clock->advance($step);
			$reports[] = $this->sync($this->documentsOfTheAccount($ids));
		}

		$this->assertTheyWait($ids, $reports, 'scan.pdf');
	}

	/**
	 * @return array<string, array{\Closure(self): list<int>}>
	 */
	public static function waysOfASplitUpload(): array {
		$split = static function (self $test, string $task, array $documents): void {
			$test->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
			foreach ($documents as $part => $id) {
				$test->paperless->parts[$task][] = ['taskId' => "{$task}-part-{$part}", 'fileName' => "scan_document_{$part}.pdf", 'part' => $part];
				$test->paperless->tasks["{$task}-part-{$part}"] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => $id];
			}
		};

		return [
			'Paperless lists the task of every part' => [static function (self $test) use ($split): array {
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$split($test, 'task-1', [77, 78]);
				return [77, 78];
			}],
			'Paperless no longer lists the task of a part' => [static function (self $test) use ($split): array {
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$split($test, 'task-1', [77, 78]);
				$test->paperless->tasks['task-1-part-1'] = ['status' => 'PENDING', 'message' => '', 'listed' => false];
				return [77, 78];
			}],
			'Paperless no longer lists the task of the split upload' => [static function (self $test): array {
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				unset($test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
				$test->paperless->tasks['task-1'] = ['status' => 'PENDING', 'message' => '', 'listed' => false];
				return [77, 78];
			}],
			'the split fails after Paperless queued a part' => [static function (self $test): array {
				$test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
				$test->sync([]);
				$test->paperless->tasks['task-1'] = ['status' => 'FAILURE', 'message' => 'scan.pdf: No space left on device'];
				return [77];
			}],
			'the answer of the upload never came' => [static function (self $test): array {
				$test->lostAnswer();
				unset($test->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
				return [77, 78];
			}],
			'the answer of a file sent from Files never came' => [static function (self $test): array {
				$test->queueSend('Scans/scan.pdf', '%PDF-alice');
				$test->paperless->uploadException = new RuntimeException('Paperless did not answer in time');
				$test->sendService()->process();
				$test->paperless->uploadException = null;
				return [77, 78];
			}],
			'a file sent from Files' => [static function (self $test) use ($split): array {
				$test->queueSend('Scans/scan.pdf', '%PDF-alice');
				$test->sendService()->process();
				$split($test, 'task-1', [77, 78]);
				// Paperless Sync ends the send once its task has ended.
				$test->sendService()->process();
				return [77, 78];
			}],
		];
	}

	/**
	 * The answer of alice's upload never came, Paperless split the file anyway, and a day later the
	 * file goes up again, without a record that follows its task, and Paperless splits it again:
	 * none of the four parts reaches an archive, and her report names each.
	 */
	public function testThePartsOfAnUploadWithoutAnAnswerAndOfItsNextUploadWait(): void {
		$this->lostAnswer();
		$this->clock->advance(300);
		$reports = [$this->sync($this->documentsOfTheAccount([77, 78]))];
		$this->clock->advance(86400);
		$reports[] = $this->sync($this->documentsOfTheAccount([77, 78]));
		self::assertSame(['scan.pdf', 'scan.pdf'], $this->paperless->uploadAttempts, 'The file went up again a day later.');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->parts['task-1'] = [
			['taskId' => 'q-0', 'fileName' => 'scan_document_0.pdf', 'part' => 0],
			['taskId' => 'q-1', 'fileName' => 'scan_document_1.pdf', 'part' => 1],
		];
		$this->paperless->tasks['q-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 79];
		$this->paperless->tasks['q-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 80];
		foreach ([300, 86400, 31 * 86400] as $step) {
			$this->clock->advance($step);
			$reports[] = $this->sync($this->documentsOfTheAccount([77, 78, 79, 80]));
		}

		$this->assertTheyWait([77, 78, 79, 80], $reports, 'scan.pdf');
	}

	/**
	 * Paperless lists no part of alice's split upload: the line of the split has no number, and
	 * the documents of the account with the name of her file wait all the same.
	 */
	public function testASplitUploadWhosePartsPaperlessDoesNotListEndsWithALineWithoutTheirNumber(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfTheAccount([77]));

		self::assertContains('[alice] ' . $this->splitLine(self::INBOX . '/scan.pdf', 0), $report->actions);
		self::assertContains(['type' => 'import-success', 'path' => self::INBOX . '/scan.pdf', 'values' => ['parts' => 0], 'user' => 'alice'], $report->entries);
		self::assertSame([[], [$this->waitingError(77, 'scan.pdf')]], [$this->exportsOf([77], $report), $this->errorsOf($report, 'alice')]);
		self::assertSame([], $this->state->allUploads());
	}

	/** Paperless can't list the tasks of a split upload: the record waits for the next run, and so do the documents of the account. */
	public function testASplitUploadWaitsWhilePaperlessCantListItsTasks(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->partsException = new PaperlessRequestException('Paperless did not answer in time');
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfTheAccount([77, 5], 'other.pdf'));

		self::assertSame([[], ['task-1']], [$this->exportsOf([77, 5], $report), $this->tasksOfAlicesRecords()]);
		self::assertSame(['Import ' . self::INBOX . '/scan.pdf: Paperless did not answer in time'], $this->errorsOf($report, 'alice'));
		$this->paperless->partsException = null;
		$this->clock->advance(300);

		$next = $this->sync($this->documentsOfTheAccount([5], 'other.pdf'));

		self::assertSame([[], ['[paperless] EXPORT P5: ' . $this->path(5)]], [$this->state->allUploads(), $this->exportsOf([5], $next)]);
		self::assertContains('[alice] ' . $this->splitLine(self::INBOX . '/scan.pdf', 2), $next->actions);
	}

	/**
	 * A dry-run shows the line of a split upload and ends nothing: the record, which it keeps, holds
	 * the documents of the account, so it writes no row and adds no line for them.
	 */
	public function testADryRunShowsTheWaitingPartsAndKeepsNoHold(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 1);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);
		$this->paperless->documents = $this->documentsOfTheAccount([77]);
		$this->paperless->contents[77] = '%PDF-content';

		$report = $this->service->run(true);

		self::assertContains('[alice] ' . $this->splitLine(self::INBOX . '/scan.pdf', 1), $report->actions);
		self::assertSame([[], []], [$this->exportsOf([77], $report), $this->errorsOf($report, 'alice')]);
		self::assertSame([['task-1'], []], [$this->tasksOfAlicesRecords(), $this->heldDocuments()]);
	}

	/**
	 * Without the ID of the account, the run can't tell a document of the account from another
	 * while a note of alice's split upload may catch one: every run has the line and exports
	 * nothing. Once Paperless names its account, the parts wait by the name of her file.
	 */
	#[DataProvider('splitUploadsWithoutTheAccount')]
	public function testWithoutTheIdOfTheAccountTheExportWaitsWhileANoteMayCatchADocument(bool $lost): void {
		$this->paperless->accountId = null;
		if ($lost) {
			$this->lostAnswer();
			unset($this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf']);
		} else {
			$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
			$this->sync([]);
			$this->splitIntoParts('task-1', 'scan', 2);
			$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
			$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		}
		$documents = [...$this->documentsOfTheAccount([77, 78]), $this->document(2, self::BOB)];
		foreach ([300, 86400, 86400] as $step) {
			$this->clock->advance($step);

			$report = $this->sync($documents);

			self::assertSame([0, []], [$report->exported, $this->paperless->ownerChanges]);
			self::assertContains(self::ACCOUNT_UNKNOWN, $report->errorMessages);
		}
		$this->paperless->accountId = self::ACCOUNT;
		$this->clock->advance(300);

		$report = $this->sync($documents);

		self::assertSame([[], ['[bob] EXPORT P2: ' . $this->path(2)]], [$this->exportsOf([77, 78], $report), $this->exportsOf([2], $report)]);
		self::assertSame([$this->waitingError(77, 'scan.pdf'), $this->waitingError(78, 'scan.pdf')], $this->errorsOf($report, 'alice'));
	}

	/** @return array<string, array{bool}> */
	public static function splitUploadsWithoutTheAccount(): array {
		return [
			'every task listed' => [false],
			'an answer that never came' => [true],
		];
	}

	/**
	 * Without a note of a user who gets their documents and without a row, the run needs no ID of
	 * the account: the note of the target user, who has no user of Paperless, catches nothing, and
	 * the export goes on.
	 */
	public function testANoteOfAUserWithoutAUserOfPaperlessNeedsNoAccount(): void {
		$this->paperless->accountId = null;
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-target';
		$this->sync([]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 5];
		$this->clock->advance(300);

		$report = $this->sync([$this->document(5, self::ACCOUNT), $this->document(2, self::BOB)]);

		self::assertSame(['[paperless] EXPORT P5: ' . $this->path(5), '[bob] EXPORT P2: ' . $this->path(2)], $this->exportsOf([5, 2], $report));
		self::assertSame([[], 0], [$report->errorMessages, $this->paperless->accountReads]);
	}

	/**
	 * A row holds its document also without a note, as after the note ended: without the ID of the
	 * account, the export waits for it as well.
	 */
	public function testARowWithoutTheIdOfTheAccountMakesTheExportWait(): void {
		$this->state->holdDocument(77, 'alice', TestClock::START);
		$this->paperless->accountId = null;

		$report = $this->sync([...$this->documentsOfTheAccount([77]), $this->document(2, self::BOB)]);

		self::assertSame([0, [self::ACCOUNT_UNKNOWN]], [$report->exported, $report->errorMessages]);
	}

	/**
	 * A document of the account whose original name may be that of an upload of alice in the last
	 * 30 days waits like a part, also one without an original name; one of another name goes to
	 * the target user, and so does one of the name of an upload of the target user, who has no
	 * user of Paperless, or of the user of the account.
	 */
	public function testOnlyTheNoteOfAUserWhoGetsTheirDocumentsCatchesADocumentOfTheAccount(): void {
		$this->usersOfNextcloud[] = 'paperless-sync';
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->state->addUploadNote('paperless', 'brief.pdf', TestClock::START);
		$this->state->addUploadNote('paperless-sync', 'mail.pdf', TestClock::START);
		$this->clock->advance(29 * 86400);

		$report = $this->sync([
			$this->document(77, self::ACCOUNT, 'scan.pdf'),
			$this->document(78, self::ACCOUNT, ''),
			$this->document(79, self::ACCOUNT, 'other.pdf'),
			$this->document(80, self::ACCOUNT, 'brief.pdf'),
			$this->document(81, self::ACCOUNT, 'mail.pdf'),
		]);

		self::assertSame([$this->waitingError(77, 'scan.pdf'), $this->waitingError(78, 'Strom August')], $this->errorsOf($report, 'alice'));
		self::assertEqualsCanonicalizing([
			'[paperless-sync] EXPORT P79: ' . $this->path(79),
			'[paperless-sync] EXPORT P80: ' . $this->path(80),
			'[paperless-sync] EXPORT P81: ' . $this->path(81),
		], $this->exportsOf([77, 78, 79, 80, 81], $report));
		self::assertSame([], $this->errorsOf($report, 'paperless'));
	}

	/** Two users may have uploaded a document of the account of one name: both reports name it, and it waits for both. */
	public function testADocumentThatTheNotesOfTwoUsersNameWaitsForBoth(): void {
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->state->addUploadNote('bob', 'scan.pdf', TestClock::START);

		$report = $this->sync($this->documentsOfTheAccount([77]));
		$later = $this->sync($this->documentsOfTheAccount([77]));

		self::assertSame([[$this->waitingError(77, 'scan.pdf')], [$this->waitingError(77, 'scan.pdf')], []], [$this->errorsOf($report, 'alice'), $this->errorsOf($report, 'bob'), $this->exportsOf([77], $report)]);
		self::assertSame([[77, 'alice'], [77, 'bob']], $this->heldDocuments());
		self::assertContains('[bob] ' . $this->waitingNotice('bob', 'P77'), $later->actions);
		self::assertContains('[alice] ' . $this->waitingNotice('alice', 'P77'), $later->actions);
	}

	/**
	 * A user whom Nextcloud deleted takes their notes along, but the rows of their documents stay,
	 * which the report of the run names, so that no document of theirs reaches the target user.
	 */
	public function testTheRowsOfADeletedUserStayAndTheReportNamesThem(): void {
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->sync($this->documentsOfTheAccount([77]));
		$this->state->deleteOwner('alice');
		$this->usersOfNextcloud = ['paperless', 'bob'];

		$report = $this->sync($this->documentsOfTheAccount([77]));

		self::assertSame([[], [[77, 'alice']]], [$this->exportsOf([77], $report), $this->heldDocuments()]);
		self::assertContains($this->waitingNotice('alice', 'P77'), $report->actions);
	}

	/**
	 * A row goes once a full run no longer lists its document, as after its deletion, but not with
	 * the run of another document, nor while the list of documents is incomplete.
	 */
	public function testARowGoesOnceAFullRunNoLongerListsItsDocument(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->state->holdDocument(77, 'alice', TestClock::START);
		$this->paperless->documents = [$this->document(5, self::BOB)];
		$this->paperless->contents[5] = '%PDF-content';

		$this->service->syncDocument(5);

		self::assertSame([[77, 'alice']], $this->heldDocuments(), 'The run of one document lists no other.');
		$this->paperless->documentsListed = 2;

		$this->sync([$this->document(5, self::BOB)]);

		self::assertSame([[77, 'alice']], $this->heldDocuments(), 'An incomplete list of documents keeps the row.');
		$this->paperless->documentsListed = null;

		$this->sync([$this->document(5, self::BOB)]);

		self::assertSame([], $this->heldDocuments());
	}

	/**
	 * A complete scheduled run that lists the document of a row without its owner, as an answer
	 * without permissions does, keeps the row: Paperless still lists the document.
	 */
	public function testARowStaysWhileAFullRunListsItsDocumentWithoutAnOwner(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->state->holdDocument(77, 'alice', TestClock::START);
		$document = $this->document(77, self::ACCOUNT);
		unset($document['owner']);

		$report = $this->sync([$document]);

		self::assertSame([[], [[77, 'alice']]], [$this->exportsOf([77], $report), $this->heldDocuments()]);
	}

	/**
	 * The webhook calls for a new document of the account that a note of alice catches: it goes to
	 * no archive, and the call writes no row and adds no line, which the next scheduled run does in
	 * her report. Once someone gave it to her, the call for it brings it to her alone, and the next
	 * scheduled run ends its row.
	 */
	public function testTheWebhookHoldsADocumentOfTheAccountThatANoteCatches(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$this->paperless->documents = $this->documentsOfTheAccount([77]);
		$this->paperless->contents[77] = '%PDF-content';

		$report = $this->service->syncDocument(77);

		self::assertSame([[], [], []], [$report->actions, $report->errorMessages, $this->heldDocuments()]);
		self::assertSame('waiting', WebhookService::result($report), 'Paperless shows the document, so it is not missing.');

		$scheduled = $this->sync($this->documentsOfTheAccount([77]));

		self::assertSame([[], [$this->waitingError(77, 'scan.pdf')], [[77, 'alice']]], [$this->exportsOf([77], $scheduled), $this->errorsOf($scheduled, 'alice'), $this->heldDocuments()]);
		$this->paperless->documents = [$this->document(77, self::ALICE)];

		$given = $this->service->syncDocument(77);

		self::assertSame([['[alice] EXPORT P77: ' . $this->path(77)], [[77, 'alice']]], [$this->exportsOf([77], $given), $this->heldDocuments()]);
		$this->sync([$this->document(77, self::ALICE)]);
		self::assertSame([], $this->heldDocuments());
	}

	/** A waiting document goes to no user who may view it, nor to a user with tags whose tag it has. */
	public function testAWaitingDocumentGoesToNoViewerAndNoUserWithTags(): void {
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::PER_USER_SHARED, 'user_tags' => 'bob = Rechnung'], 'test-token');
		$this->paperless->tagInfo['names']['12'] = 'Rechnung';
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
		$document = ['tags' => [12], 'permissions' => ['view' => ['users' => [self::BOB], 'groups' => []], 'change' => ['users' => [], 'groups' => []]]] + $this->document(77, self::ACCOUNT);

		$report = $this->sync([$document]);

		self::assertSame([[], [$this->waitingError(77, 'scan.pdf')]], [$this->exportsOf([77], $report), $this->errorsOf($report, 'alice')]);
	}

	/**
	 * While an upload of alice waits, the hold of the uploads holds every document of the account
	 * already: a note writes no row and adds no line, also in the run of the webhook.
	 */
	public function testANoteAddsNothingWhileAnUploadHoldsTheDocumentsOfTheAccount(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfTheAccount([77]));

		self::assertSame([[], [], []], [$this->exportsOf([77], $report), $this->errorsOf($report, 'alice'), $this->heldDocuments()]);
	}

	/**
	 * Without the ID of the account, the export waits, also once alice's upload is more than 30
	 * days old: her note stays. Once Paperless names the account, the run holds her parts with
	 * rows, and only then ends the note.
	 */
	public function testWithoutTheIdOfTheAccountThePartsOfASplitUploadWaitAlsoAfter30Days(): void {
		$this->paperless->accountId = null;
		$this->aliceSplitsHerScan();

		$reports = $this->runs([300, 31 * 86400]);

		foreach ($reports as $report) {
			self::assertContains(self::ACCOUNT_UNKNOWN, $report->errorMessages);
		}
		self::assertSame([[], 1], [$this->heldDocuments(), count($this->state->notes)]);
		$this->paperless->accountId = self::ACCOUNT;

		$this->assertTheyWait([77, 78], [...$reports, ...$this->runs([300, 300])], 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
	}

	/**
	 * While bob's upload waits, the hold of the uploads holds every document of the account and
	 * writes no row, also past the 30 days of alice's note, which stays: the first run after bob's
	 * record has ended holds her parts with rows, and only then ends the note.
	 */
	public function testANoteOutlastsAnUploadThatHoldsTheDocumentsOfTheAccount(): void {
		$this->storage->filesOfOthers['bob'][self::INBOX . '/letter.pdf'] = '%PDF-bob';
		$this->aliceSplitsHerScan();
		self::assertSame(['scan.pdf', 'letter.pdf'], $this->paperless->uploadAttempts);
		$this->paperless->tasks['task-2'] = ['status' => 'STARTED', 'message' => ''];

		$reports = $this->runs([300, 86400, 10 * 86400, 10 * 86400, 9 * 86400 - 600]);

		self::assertSame([[], ['alice', 'bob']], [$this->heldDocuments(), array_column($this->state->notes, 'user_id')]);

		$this->assertTheyWait([77, 78], [...$reports, ...$this->runs([900, 300])], 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
	}

	/**
	 * A send of bob that waits for its answer holds every document of the account, also 31 days
	 * after alice's upload, without a record that keeps her note: the note stays while the send
	 * waits, and the first run after it holds her parts with rows.
	 */
	public function testANoteOutlastsASendThatHoldsTheDocumentsOfTheAccount(): void {
		$this->aliceSplitsHerScan();
		$this->state->saveSend('bob', 5, ['path' => 'Scans/letter.pdf', 'status' => SendService::PENDING]);

		$reports = $this->runs([31 * 86400]);

		self::assertSame([[], 1], [$this->heldDocuments(), count($this->state->notes)]);
		$this->state->sends = [];

		$this->assertTheyWait([77, 78], [...$reports, ...$this->runs([300, 300])], 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
	}

	/**
	 * While the export is off, no run holds a document with a row, so alice's note stays, also
	 * 90 days after her upload; the first run with the export holds her parts with rows.
	 */
	public function testANoteStaysWhileTheExportIsOff(): void {
		$this->configService->save(['export_enabled' => false, 'ownership' => SyncConfig::PER_USER] + self::validSettings(), 'test-token');
		$this->aliceSplitsHerScan();

		$this->runs([300, 30 * 86400, 30 * 86400, 30 * 86400]);

		self::assertSame([[], 1], [$this->heldDocuments(), count($this->state->notes)]);
		$this->configService->save(['ownership' => SyncConfig::PER_USER] + self::validSettings(), 'test-token');

		$this->assertTheyWait([77, 78], $this->runs([300, 300]), 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
	}

	/**
	 * No run comes for 31 days after alice's upload, as while the cron of Nextcloud stops. The
	 * run of the webhook and a dry-run end no note and write no row; the first scheduled run holds
	 * her parts with rows, and only then ends the note.
	 */
	public function testThePartsOfASplitUploadWaitWhenNoRunCameWithinThe30Days(): void {
		$this->configService->save(['enabled' => true] + self::validSettings() + ['ownership' => SyncConfig::PER_USER]);
		$this->aliceSplitsHerScan();
		$this->clock->advance(31 * 86400);
		$this->paperless->documents = $this->documentsOfTheAccount([77, 78]);
		$this->paperless->contents = [77 => '%PDF-content', 78 => '%PDF-content'];

		$webhook = $this->service->syncDocument(77);
		$dryRun = $this->service->run(true);

		self::assertSame([[], [], [], 1], [$this->exportsOf([77, 78], $webhook), $this->exportsOf([77, 78], $dryRun), $this->heldDocuments(), count($this->state->notes)]);

		$this->assertTheyWait([77, 78], $this->runs([0, 300]), 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
	}

	/**
	 * A run whose lists are incomplete may have left out a part, so it ends no note: alice's note
	 * stays past its 30 days until a run with complete lists holds what it catches.
	 */
	public function testANoteOutlastsTheRunsWhoseListsAreIncomplete(): void {
		$this->aliceSplitsHerScan();
		$this->paperless->trashListed = 1;

		$reports = $this->runs([31 * 86400]);

		self::assertSame([[[77, 'alice'], [78, 'alice']], 1], [$this->heldDocuments(), count($this->state->notes)]);
		$this->paperless->trashListed = null;

		$this->assertTheyWait([77, 78], [...$reports, ...$this->runs([300, 300])], 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
	}

	/**
	 * A waiting part that someone moves into the trash of Paperless keeps its row there, and names
	 * itself in the notice; restored after the note of its upload has ended, it still waits. A part
	 * that Paperless lists neither among its documents nor in its trash ends its row.
	 */
	public function testAWaitingPartKeepsItsRowInTheTrash(): void {
		$this->aliceSplitsHerScan();
		$reports = $this->runs([300]);
		$this->paperless->trash = $this->documentsOfTheAccount([77]);
		$this->clock->advance(86400);

		$trashed = $this->sync($this->documentsOfTheAccount([78]));

		self::assertSame([[[77, 'alice'], [78, 'alice']], 1], [$this->heldDocuments(), count($this->state->notes)]);
		self::assertContains('[alice] ' . $this->waitingNotice('alice', 'P77, P78'), $trashed->actions);
		$this->paperless->trash = [];

		$this->assertTheyWait([77, 78], [...$reports, $trashed, ...$this->runs([30 * 86400, 300])], 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);

		$this->sync($this->documentsOfTheAccount([78]));

		self::assertSame([[78, 'alice']], $this->heldDocuments());
	}

	/**
	 * A part that is in the trash of Paperless from the first run after the split gets its row and
	 * its line in that run, as the other part does: restored after the note has ended, it waits.
	 */
	public function testAPartInTheTrashGetsItsRowInTheFirstRun(): void {
		$this->aliceSplitsHerScan();
		$this->paperless->trash = $this->documentsOfTheAccount([77]);
		$this->clock->advance(300);

		$first = $this->sync($this->documentsOfTheAccount([78]));

		self::assertSame([$this->waitingError(78, 'scan.pdf'), $this->waitingError(77, 'scan.pdf')], $this->errorsOf($first, 'alice'));
		self::assertSame([[78, 'alice'], [77, 'alice']], $this->heldDocuments());
		$later = [];
		foreach ([10 * 86400, 10 * 86400, 11 * 86400] as $step) {
			$this->clock->advance($step);
			$later[] = $this->sync($this->documentsOfTheAccount([78]));
		}
		self::assertSame([], $this->state->notes);
		$this->paperless->trash = [];

		$this->assertTheyWait([78, 77], [$first, ...$later, ...$this->runs([86400])], 'scan.pdf');
	}

	/**
	 * A run that lists a part without its owner field can't tell whether the account owns it, so
	 * it writes no row for it and ends no note that may name it: alice's note stays past its 30
	 * days until a run lists the owner and holds the parts with rows. A document without its owner
	 * field whose name no note gives, or that a row holds already, keeps no note.
	 */
	public function testANoteOutlastsTheRunsThatListItsPartsWithoutTheirOwner(): void {
		$this->aliceSplitsHerScan();
		$withoutOwner = array_map(static function (array $document): array {
			unset($document['owner']);

			return $document;
		}, [...$this->documentsOfTheAccount([77, 78]), ...$this->documentsOfTheAccount([79], 'letter.pdf')]);

		$reports = $this->runs([300, 10 * 86400, 10 * 86400, 11 * 86400], $withoutOwner);

		self::assertSame([[], 1], [$this->heldDocuments(), count($this->state->notes)]);

		$this->assertTheyWait([77, 78], [...$reports, ...$this->runs([900, 300])], 'scan.pdf');
		self::assertSame([[[77, 'alice'], [78, 'alice']], []], [$this->heldDocuments(), $this->state->notes]);
		$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);

		$this->sync([$withoutOwner[0], $withoutOwner[2], $this->document(78, self::ACCOUNT)]);

		self::assertSame([], $this->state->notes);
	}

	/**
	 * Alice's scan goes up from her inbox, with a note, and Paperless splits it by its barcodes
	 * into the parts 77 and 78, which keep the account as their owner.
	 */
	private function aliceSplitsHerScan(): void {
		$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 2);
		$this->paperless->tasks['part-0'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->paperless->tasks['part-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
	}

	/**
	 * The scheduled runs after each of the $steps in seconds, which list $documents, by default
	 * the parts 77 and 78 of alice's scan.
	 *
	 * @param list<int> $steps
	 * @param list<array<string, mixed>>|null $documents
	 * @return list<SyncReport>
	 */
	private function runs(array $steps, ?array $documents = null): array {
		$reports = [];
		foreach ($steps as $step) {
			$this->clock->advance($step);
			$reports[] = $this->sync($documents ?? $this->documentsOfTheAccount([77, 78]));
		}

		return $reports;
	}

	/** Single ownership catches nothing by a name and keeps no row: the parts of a split upload go to the target user, as ever. */
	public function testSingleOwnershipHoldsNoDocumentByItsName(): void {
		$this->configService->save(self::validSettings() + ['ownership' => SyncConfig::SINGLE], 'test-token');
		$this->storage->files[self::INBOX . '/scan.pdf'] = '%PDF-scan';
		$this->sync([]);
		$this->splitIntoParts('task-1', 'scan', 1);
		$this->clock->advance(300);

		$report = $this->sync($this->documentsOfTheAccount([77]));

		self::assertSame([['EXPORT P77: ' . $this->path(77)], [], 0], [$this->exportsOf([77], $report), $this->heldDocuments(), $this->paperless->accountReads]);
	}

	/**
	 * The update ends the records of the parts that 1.10.6 to 1.10.11 made, and of an upload of
	 * 1.10.5, which has no note, and leaves notes of their names: their documents wait, and none
	 * gets an owner. The record of a held split, whose task a note names, ends with the line of
	 * the split in the next run.
	 *
	 * @param array<string, int|string> $values the record of 1.10.6 to 1.10.11 beside the defaults
	 */
	#[DataProvider('recordsBeforeTheUpdate')]
	public function testAfterTheUpdateTheDocumentsOfTheRecordsOfPartsWait(string $task, array $values, bool $noted): void {
		if ($noted) {
			$this->state->addUploadNote('alice', 'scan.pdf', TestClock::START);
			$this->state->nameUploadNoteTask('alice', 'scan.pdf', 'task-1');
		}
		$this->state->saveUpload('alice', hash('sha256', '%PDF-alice'), $task, $values + ['source' => 'inbox', 'path' => self::INBOX . '/scan.pdf', 'md5' => md5('%PDF-alice'), 'created_at' => TestClock::START, 'last_attempt_at' => TestClock::START]);
		$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 78];
		$this->splitIntoParts('task-1', 'scan', 2);

		Version000250Date20261130120000::endTheRecordsOfParts($this->state);
		$this->clock->advance(300);
		$report = $this->sync($this->documentsOfTheAccount([77, 78]));

		self::assertSame([[], []], [$this->exportsOf([77, 78], $report), $this->paperless->ownerChanges]);
		self::assertSame([$this->waitingError(77, 'scan.pdf'), $this->waitingError(78, 'scan.pdf')], $this->errorsOf($report, 'alice'));
		self::assertSame([], $this->state->allUploads());
	}

	/** @return array<string, array{string, array<string, int|string>, bool}> */
	public static function recordsBeforeTheUpdate(): array {
		return [
			'a part of 1.10.10 or 1.10.11, with its names' => ['part-1', ['split_name' => 'scan.pdf', 'part_name' => 'scan_document_1.pdf'], true],
			'a part of 1.10.6 to 1.10.9, without names' => ['part-1', [], true],
			'a part of an upload of 1.10.5, without a note' => ['part-1', [], false],
			'an upload of 1.10.5 that Paperless split, without a note' => ['task-1', [], false],
			'a split that a run held, whose task a note names' => ['task-1', ['held_at' => TestClock::START + 60], true],
		];
	}

	/**
	 * An upload of 1.10.5 that Paperless still queues at the update loses its record, which has no
	 * note, but still gets its owner from the pending import of the inbox, or the pending send.
	 */
	#[DataProvider('queuedUploadsOf1105')]
	public function testAQueuedUploadOf1105StillGetsItsOwnerAfterTheUpdate(bool $sent): void {
		if ($sent) {
			$this->queueSend('Scans/scan.pdf', '%PDF-alice');
			$this->sendService()->process();
		} else {
			$this->storage->filesOfOthers['alice'][self::INBOX . '/scan.pdf'] = '%PDF-alice';
			$this->sync([]);
		}
		// 1.10.5 kept no note of the upload.
		$this->state->notes = [];

		Version000250Date20261130120000::endTheRecordsOfParts($this->state);

		self::assertSame([[], [['alice', 'scan.pdf', '', TestClock::START]]], [$this->state->allUploads(), array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id'], $note['created_at']], $this->state->notes)]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->clock->advance(300);
		if ($sent) {
			$this->sendService()->process();
		}

		// The send gives the owner in Paperless before the run reads the documents, the inbox in the run.
		$report = $this->sync([$this->document(77, $sent ? self::ALICE : self::ACCOUNT)]);

		self::assertSame([[[77, self::ALICE]], ['[alice] EXPORT P77: ' . $this->path(77)], []], [$this->paperless->ownerChanges, $this->exportsOf([77], $report), $this->heldDocuments()]);
	}

	/** @return array<string, array{bool}> */
	public static function queuedUploadsOf1105(): array {
		return [
			'the inbox' => [false],
			'a file sent from Files' => [true],
		];
	}

	/**
	 * Across the runs $reports, no archive got one of the documents $ids, and no run gave one an
	 * owner; alice's report named each once as an error, of the original name $name, and the last
	 * run named them all in her notice.
	 *
	 * @param list<int> $ids
	 * @param list<SyncReport> $reports
	 */
	private function assertTheyWait(array $ids, array $reports, string $name): void {
		$errors = [];
		foreach ($reports as $report) {
			self::assertSame([], $this->exportsOf($ids, $report));
			$errors = [...$errors, ...array_values(array_filter($this->errorsOf($report, 'alice'), static fn (string $error): bool => str_starts_with($error, 'Document ')))];
		}
		self::assertSame([], array_values(array_filter($this->paperless->ownerChanges, static fn (array $change): bool => in_array($change[0], $ids, true))));
		self::assertEqualsCanonicalizing(array_map(fn (int $id): string => $this->waitingError($id, $name), $ids), $errors);
		$last = $reports[count($reports) - 1];
		self::assertContains('[alice] ' . $this->waitingNotice('alice', implode(', ', array_map(static fn (int $id): string => "P{$id}", $ids))), $last->actions);
	}

	/**
	 * The documents of the account $ids, each with the original name $original.
	 *
	 * @param list<int> $ids
	 * @return list<array<string, mixed>>
	 */
	private function documentsOfTheAccount(array $ids, string $original = 'scan.pdf'): array {
		return array_map(fn (int $id): array => $this->document($id, self::ACCOUNT, $original), $ids);
	}

	/**
	 * The exports of the documents $ids in a report, of every user.
	 *
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private function exportsOf(array $ids, SyncReport $report): array {
		return array_values(array_filter($report->actions, static fn (string $action): bool => preg_match('/^(?:\[[^\]]+\] )?EXPORT P(\d+): /', $action, $match) === 1 && in_array((int)$match[1], $ids, true)));
	}

	/** @return list<array{int, string}> the documents that wait for their owner, with their users */
	private function heldDocuments(): array {
		return array_map(static fn (array $row): array => [$row['document_id'], $row['user_id']], $this->state->held);
	}

	/** The line of a file that Paperless split by its barcodes into $parts documents, 0 for parts that Paperless doesn't list. */
	private function splitLine(string $path, int $parts): string {
		return "IMPORT SUCCESS: {$path}: split by its barcodes into " . ($parts > 0 ? "{$parts} " : '') . 'documents, which stay with the account of the app until someone in Paperless gives them their owner';
	}

	/** The error of the run that first holds a document of the account that may come from an upload of the user. */
	private function waitingError(int $id, string $name): string {
		return "Document {$id} ({$name}): the account of the app owns it, and it may come from an upload of yours, so no archive gets it until someone in Paperless gives it its owner";
	}

	/** The notice of the documents of the account that wait for the user's uploads, in every later run. */
	private function waitingNotice(string $user, string $documents): string {
		return "DOCUMENTS WAITING: no archive gets the documents of the account of the app that may come from uploads of {$user} until someone in Paperless gives them their owner: {$documents}.";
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

	/** @return list<array{string, string, list<string>}> the deletions of files of an archive, of every user */
	private function archiveDeletions(): array {
		return array_values(array_filter($this->storage->calls, static fn (array $call): bool => $call[0] === 'delete' && str_starts_with($call[2][0], self::ARCHIVE)));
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
