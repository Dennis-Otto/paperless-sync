<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\OwnerlessUploads;
use OCA\PaperlessSync\Service\PaperlessOwnerException;
use OCA\PaperlessSync\Service\PaperlessRequestException;
use OCA\PaperlessSync\Service\PathTemplateService;
use OCA\PaperlessSync\Service\SendService;
use OCA\PaperlessSync\Service\SyncService;
use OCA\PaperlessSync\Service\UploadRecords;
use OCA\PaperlessSync\Service\UploadSettlement;
use OCA\PaperlessSync\Service\UserTimeZones;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\RecordedActivities;
use OCA\PaperlessSync\Tests\Doubles\RecordedNotifications;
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
use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * "No owner" as the owner of imported documents, through the runs and the rounds of Send to
 * Paperless: the document of an upload loses its owner, the account of the app, once Paperless
 * has made it, and no other document ever does, as everyone in Paperless who may view documents
 * sees it from then on.
 */
#[AllowMockObjectsWithoutExpectations]
final class OwnerlessUploadsTest extends TestCase {
	use InMemoryConfiguration;
	use RecordedActivities;
	use RecordedNotifications;

	private const INBOX = 'Dokumente/Paperless/Eingang';
	private const FILE = self::INBOX . '/scan.pdf';
	private const CONTENT = '%PDF-scan';
	private const DAY = 86400;
	/** The account of the app in Paperless, and another user there. */
	private const ACCOUNT = 9;
	private const OTHER = 2;
	private const REFUSED = 'Paperless did not take the owner from the document 77: HTTP 403: Insufficient permissions.';

	private TestClock $clock;
	private TestPaperlessClient $paperless;
	private TestStorage $storage;
	private TestStateRepository $state;
	private ConfigService $configService;
	private SyncService $service;
	private SendService $sendService;
	/** @var list<string> the warnings of the log, with their values */
	private array $warnings = [];

	protected function setUp(): void {
		$this->defaultLanguage = 'de';
		$this->usersOfNextcloud = ['paperless', 'alice'];
		$this->clock = new TestClock();
		$this->paperless = new TestPaperlessClient();
		$this->paperless->users = [(string)self::OTHER => 'paperless', (string)self::ACCOUNT => 'nextcloud-sync'];
		$this->paperless->accountId = self::ACCOUNT;
		$this->storage = new TestStorage();
		$this->storage->files[self::FILE] = self::CONTENT;
		$this->state = new TestStateRepository();
		$paths = new PathTemplateService();
		$this->configService = $this->configService($paths);
		$this->configure();
		$this->warnings = [];
		$logger = new class($this->warnings) extends AbstractLogger {
			/** @param list<string> $warnings */
			public function __construct(
				private array &$warnings,
			) {
			}

			public function log($level, string|\Stringable $message, array $context = []): void {
				if ($level === 'warning') {
					$this->warnings[] = strtr((string)$message, array_combine(array_map(static fn (int|string $key): string => '{' . $key . '}', array_keys($context)), array_map(static fn (mixed $value): string => is_scalar($value) ? (string)$value : '', $context)));
				}
			}
		};
		$status = $this->statusService($this->clock);
		$notifications = $this->notificationPublisher($status, $this->storage, $this->clock, $logger);
		$userConfig = $this->createStub(IUserConfig::class);
		$userConfig->method('getValueString')->willReturn('');
		$this->service = new SyncService(
			$this->configService,
			$this->paperless,
			$this->storage,
			$this->state,
			$paths,
			$status,
			$this->createStub(ILockingProvider::class),
			$logger,
			$this->clock,
			$this->activityPublisher($this->storage, $logger),
			new UserTimeZones($userConfig, new TestTimeZones()),
			$notifications,
			$this->systemTagService($this->storage),
			$this->ownerMapping(),
		);
		$this->sendService = new SendService($this->configService, $this->paperless, $this->state, $this->storage, $notifications, $this->clock, $logger, $this->ownerMapping());
	}

	/** The document that the task of an upload names loses its owner, the report says so, and nothing is left to follow. */
	public function testTheDocumentOfAFileOfTheInboxLosesItsOwner(): void {
		$submitted = $this->service->run();
		$this->imports(77);
		$ended = $this->service->run();

		self::assertSame(['IMPORT: ' . self::FILE . ', without an owner'], $submitted->actions);
		self::assertSame(['owner' => 'none'], $submitted->entries[0]['values'] ?? null);
		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77, without an owner'], $ended->actions);
		self::assertSame(['type' => SyncReport::TYPE_UPLOAD_SUCCEEDED, 'path' => self::FILE, 'document' => 77, 'values' => ['owner' => 'none']], $ended->entries[0]);
		self::assertSame([], $ended->errorMessages);
		self::assertSame([], $this->state->allUploads(), 'The record of the upload ends with it.');
		self::assertArrayNotHasKey(self::FILE, $this->storage->files);
	}

	/** An installation that never chose an owner leaves it to Paperless, as before, and saves no record. */
	public function testWithoutTheSettingTheAccountStaysTheOwner(): void {
		$this->configure(['upload_owner' => 'account']);

		$submitted = $this->service->run();
		$records = $this->state->allUploads();
		$this->imports(77);
		$ended = $this->service->run();

		self::assertSame([[], []], [$records, $this->paperless->ownerChanges]);
		self::assertSame([['IMPORT: ' . self::FILE], ['IMPORT SUCCESS: ' . self::FILE . ' -> P77']], [$submitted->actions, $ended->actions]);
		self::assertSame([], $this->paperless->documentReads, 'No owner is read either.');
	}

	/** In per-user ownership, the document gets its user, whatever the setting says. */
	public function testInPerUserOwnershipTheUserGetsTheDocument(): void {
		$this->configure(['ownership' => SyncConfig::PER_USER]);

		$this->service->run();
		$this->imports(77);
		$this->service->run();

		self::assertSame([[77, self::OTHER]], $this->paperless->ownerChanges);
	}

	/** The archives of users with tags leave the inbox of the target user as it is, with its documents without an owner. */
	public function testTheInboxBesideArchivesOfUsersWithTags(): void {
		$this->configure(['user_tags' => 'alice = Household']);

		$this->service->run();
		$this->imports(77);
		$this->service->run();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
	}

	/**
	 * A file that was on its way when an administrator chose "No owner" went to Paperless under the
	 * choice before: the account keeps its document, and in per-user ownership so does its user.
	 *
	 * @return array<string, array{array<string, string>}>
	 */
	public static function choicesBefore(): array {
		return [
			'the account of the app' => [['upload_owner' => 'account']],
			'per-user ownership' => [['ownership' => SyncConfig::PER_USER]],
		];
	}

	/** @param array<string, string> $before */
	#[DataProvider('choicesBefore')]
	public function testAnUploadFromBeforeTheSettingKeepsItsOwner(array $before): void {
		$this->configure($before);
		$this->service->run();
		$this->configure(['ownership' => SyncConfig::SINGLE]);
		$this->imports(77);

		$report = $this->service->run();
		$this->clock->time += 2 * self::DAY;
		$this->service->run();

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77'], $report->actions);
	}

	/** While Paperless works on the task, nothing changes, and a dry-run takes no owner away and keeps the record. */
	public function testTheOwnerGoesOnlyOncePaperlessHasTheDocumentAndNeverInADryRun(): void {
		$this->service->run();
		$this->service->run();
		self::assertSame([], $this->paperless->ownerChanges);
		$this->imports(77);

		$dryRun = $this->service->run(true);
		self::assertSame([], $this->paperless->ownerChanges);
		self::assertCount(1, $this->state->allUploads());
		$run = $this->service->run();

		self::assertSame($run->actions, $dryRun->actions, 'The dry-run reports what the run does.');
		self::assertSame([[77, null]], $this->paperless->ownerChanges);
	}

	/**
	 * Documents of an upload that keep their owner: one that someone in Paperless owns by now, such
	 * as by a workflow, and one that Paperless no longer shows the account.
	 *
	 * @return array<string, array{int|null}>
	 */
	public static function documentsThatKeepTheirOwner(): array {
		return ['a document of another user' => [self::OTHER], 'a document that is gone' => [null]];
	}

	#[DataProvider('documentsThatKeepTheirOwner')]
	public function testADocumentThatIsNoLongerTheAccountsKeepsItsOwner(?int $owner): void {
		$this->service->run();
		$this->imports(77, $owner);

		$report = $this->service->run();

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77'], $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/** A document that has no owner already, such as after a run that stopped right after it took it, needs no change. */
	public function testADocumentWithoutAnOwnerNeedsNoChange(): void {
		$this->service->run();
		$this->imports(77);
		$this->paperless->documents[0]['owner'] = null;

		$report = $this->service->run();

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77, without an owner'], $report->actions);
	}

	/** Paperless has the content already, in a document of the account: the file is imported, and the document is none of its uploads, so it keeps its owner. */
	public function testADocumentThatPaperlessHadAlreadyKeepsItsOwner(): void {
		$this->has(77);

		$report = $this->service->run();
		$this->service->run();

		self::assertSame([], $this->paperless->uploadAttempts);
		self::assertSame([], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77'], $report->actions);
	}

	/** A Paperless that fails for a moment leaves the file pending, and the next run takes the owner away. */
	public function testAFailureThatPassesLeavesTheFilePending(): void {
		$this->service->run();
		$this->imports(77);
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not take the owner from the document 77: HTTP 502.', 502);

		$failed = $this->service->run();
		self::assertSame(['Import task ' . self::FILE . ': Paperless did not take the owner from the document 77: HTTP 502.'], $failed->errorMessages);
		self::assertSame('pending', $this->state->imports[self::FILE]['status']);
		self::assertArrayHasKey(self::FILE, $this->storage->files);
		$this->paperless->ownerException = null;
		$report = $this->service->run();

		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77, without an owner'], $report->actions);
	}

	/** A refusal that repeats for good ends the import at once, and any other a day after the upload: the document is in Paperless, and the report says that it keeps its owner. */
	public function testARefusalForGoodEndsTheImport(): void {
		$this->service->run();
		$this->imports(77);
		$this->paperless->ownerException = new PaperlessOwnerException(self::REFUSED, 403);

		$report = $this->service->run();

		self::assertSame(['Import ' . self::FILE . ': Paperless refused to change the owner of the document 77, which keeps the owner that Paperless gave it: ' . self::REFUSED], $report->errorMessages);
		self::assertContains('IMPORT SUCCESS: ' . self::FILE . ' -> P77', $report->actions);
		self::assertSame(['The documents of the inbox file ' . self::FILE . ' keep the owner that Paperless gave them, as Paperless did not take it away: ' . self::REFUSED], $this->warnings);
		self::assertArrayNotHasKey(self::FILE, $this->storage->files);
	}

	/** Without its ID, the account can't tell its documents from those of others: nothing changes, and the report names the permission. */
	public function testWithoutTheIdOfTheAccountNoDocumentChanges(): void {
		$this->service->run();
		$this->imports(77);
		$this->paperless->accountId = null;
		$error = 'Paperless did not name the account of the app, so the document 77 keeps its owner: in Paperless, under Users & Groups, give the account the permission View for UI Settings.';

		$waiting = $this->service->run();
		$this->clock->time += self::DAY;
		$ended = $this->service->run();

		self::assertSame(['Import task ' . self::FILE . ': ' . $error], $waiting->errorMessages);
		self::assertContains('Import ' . self::FILE . ': Paperless refused to change the owner of the document 77, which keeps the owner that Paperless gave it: ' . $error, $ended->errorMessages);
		self::assertSame([], $this->paperless->ownerChanges);
	}

	/** The documents of the parts of an upload that Paperless split lose their owner, once each part has ended; the file waits until then. */
	public function testTheDocumentsOfASplitUploadLoseTheirOwner(): void {
		$this->service->run();
		$this->splits(['SUCCESS', 77], ['PENDING', null], ['FAILURE', null]);

		$waiting = $this->service->run();
		self::assertSame([[], [[77, null]]], [$waiting->actions, $this->paperless->ownerChanges]);
		self::assertSame('pending', $this->state->imports[self::FILE]['status']);
		$this->splits(['SUCCESS', 77], ['SUCCESS', 78], ['FAILURE', null]);
		$report = $this->service->run();

		self::assertSame([[77, null], [78, null]], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ', without an owner'], $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/** A part that a workflow gave another owner keeps it, and the report claims no more than there is. */
	public function testAPartOfAnotherUserKeepsItsOwner(): void {
		$this->service->run();
		$this->splits(['SUCCESS', 77], ['SUCCESS', 78]);
		$this->paperless->documents[1]['owner'] = self::OTHER;

		$report = $this->service->run();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE], $report->actions);
	}

	/** A part that takes longer than a day no longer holds the file, and its record takes the owner once the part ends. */
	public function testAPartThatTakesDaysLosesItsOwnerThroughTheRecord(): void {
		$this->service->run();
		$this->splits(['STARTED', null]);
		$this->service->run();
		$this->clock->time += self::DAY;

		$report = $this->service->run();
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE], $report->actions);
		$this->splits(['SUCCESS', 77]);
		$this->service->run();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame([], $this->state->allUploads());
	}

	/** A task that ends without a document and without parts leaves the owner as it is, which the report says; a refusal for the parts names the file alone. */
	public function testATaskThatNamesNoDocumentLeavesTheOwner(): void {
		$this->service->run();
		$this->splits();

		$report = $this->service->run();

		self::assertSame(['Import ' . self::FILE . ': Paperless did not name the document that the upload created, so its owner stays as Paperless has it'], $report->errorMessages);
		self::assertContains('IMPORT SUCCESS: ' . self::FILE, $report->actions);
	}

	public function testARefusalForAPartEndsTheImport(): void {
		$this->service->run();
		$this->splits(['SUCCESS', 77]);
		$this->paperless->ownerException = new PaperlessOwnerException(self::REFUSED, 403);

		$report = $this->service->run();

		self::assertSame(['Import ' . self::FILE . ': ' . self::REFUSED], $report->errorMessages);
	}

	/**
	 * An upload whose answer never came: its document, which the account owns with a higher ID than
	 * the one that had the content before, loses its owner in the next run, and the file, whose
	 * content Paperless has now, doesn't go up a second time.
	 */
	public function testTheDocumentOfAnUploadWithoutAnAnswerLosesItsOwner(): void {
		$this->losesTheAnswer();
		$this->has(77);

		$this->service->run();
		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame([], $this->state->allUploads());
		$this->clock->time += 900;
		$report = $this->service->run();

		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77'], $report->actions);
	}

	/** The file goes up again after the usual wait when Paperless has nothing of it, and each document loses its owner. */
	public function testAFileWhoseUploadNeverArrivedGoesUpAgain(): void {
		$this->losesTheAnswer();
		$this->clock->time += 900;

		$this->service->run();
		self::assertSame(['scan.pdf', 'scan.pdf'], $this->paperless->uploadAttempts);
		$this->has(77);
		$this->imports(77);
		$this->service->run();
		$this->service->run();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame([], $this->state->allUploads());
	}

	/** A document that had the content before the upload is never the upload's, whoever owns it. */
	public function testADocumentFromBeforeTheUploadKeepsItsOwner(): void {
		$this->losesTheAnswer();
		$this->state->saveUpload(TestStorage::USER, hash('sha256', self::CONTENT), '', ['known_id' => 77]);
		$this->has(77);

		$this->service->run();

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertCount(1, $this->state->allUploads());
	}

	/** A task that Paperless ends more than a day after the upload: the file waits in the error folder, and the document still loses its owner. */
	public function testADocumentThatComesDaysLaterLosesItsOwner(): void {
		$this->service->run();
		$this->clock->time += 2 * self::DAY;
		$this->service->run();
		self::assertArrayNotHasKey(self::FILE, $this->storage->files);
		self::assertCount(1, $this->state->allUploads());
		$this->imports(77);

		$this->service->run();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame([], $this->state->allUploads());
	}

	/** A task that never ends although its document is there, as after a worker that stopped: the file counts as imported a day later, and the record finds the document by its content. */
	public function testADocumentWhoseTaskNeverEndsLosesItsOwner(): void {
		$this->service->run();
		$this->has(77);
		$this->clock->time += self::DAY;

		$report = $this->service->run();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertSame(['IMPORT SUCCESS: ' . self::FILE . ' -> P77'], $report->actions);
		self::assertSame([], $this->state->allUploads());
	}

	/** A task that Paperless no longer lists, or that ended without naming its document, leaves its record to the content; a failed one ends it. */
	public function testARecordWhoseTaskNamesNoDocumentLooksForItsContent(): void {
		foreach ([['status' => 'PENDING', 'listed' => false], ['status' => 'SUCCESS']] as $task) {
			$this->record('task-9');
			$this->paperless->tasks['task-9'] = $task + ['message' => ''];
			$this->has(77);

			$this->service->run();

			self::assertSame([77, null], array_pop($this->paperless->ownerChanges));
			self::assertSame([], $this->state->allUploads());
			$this->paperless->documents = [];
		}
		$this->record('task-9');
		$this->paperless->tasks['task-9'] = ['status' => 'FAILURE', 'message' => 'Broken'];
		$this->service->run();
		self::assertSame([[], []], [$this->paperless->ownerChanges, $this->state->allUploads()]);
	}

	/** A record that a refusal for good ends, or that found nothing in 30 days, ends with an error and a line of the log; any other failure keeps it. */
	public function testARecordEndsWithAnErrorThatTheLogKeeps(): void {
		$this->record('task-9');
		$this->paperless->tasks['task-9'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->has(77);
		$this->paperless->ownerException = new RuntimeException('Not now');
		$kept = $this->service->run();
		self::assertSame([['Import scan.pdf: Not now'], 1], [$kept->errorMessages, count($this->state->allUploads())]);
		$this->paperless->ownerException = new PaperlessOwnerException(self::REFUSED, 403);
		$refused = $this->service->run();

		self::assertSame([['Import scan.pdf: ' . self::REFUSED], []], [$refused->errorMessages, $this->state->allUploads()]);
		$this->record('', UploadRecords::FOLLOW);
		$expired = $this->service->run();

		$error = 'Import scan.pdf: Paperless created no document of its upload within 30 days, so Paperless Sync no longer follows it';
		self::assertSame([[$error], []], [$expired->errorMessages, $this->state->allUploads()]);
		self::assertSame([
			'Paperless Sync no longer follows the upload of scan.pdf by paperless, whose document was to have no owner: Import scan.pdf: ' . self::REFUSED,
			'Paperless Sync no longer follows the upload of scan.pdf by paperless, whose document was to have no owner: ' . $error,
		], $this->warnings);
	}

	/** After a Paperless that can't be reached, the other records wait for the next run instead of holding this one up. */
	public function testAPaperlessThatCannotBeReachedIsAskedOnce(): void {
		$this->record('task-8');
		$this->record('task-9');
		$this->paperless->taskException = new PaperlessRequestException('cURL error 28: Operation timed out');
		$report = new SyncReport(false);

		(new OwnerlessUploads($this->paperless, $this->state, $this->createStub(\Psr\Log\LoggerInterface::class)))->settle($report, $this->clock->time);

		self::assertSame(['task-8'], $this->paperless->tasksAsked);
		self::assertCount(2, $this->state->allUploads());
		self::assertSame(['Import scan.pdf: cURL error 28: Operation timed out'], $report->errorMessages);
	}

	/** An upload that its user made in per-user ownership is no document for everyone, also once the settings say "No owner". */
	public function testARecordOfPerUserOwnershipKeepsItsOwner(): void {
		$this->record('task-9', 2 * self::DAY, UploadRecords::INBOX);
		$this->paperless->tasks['task-9'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 77];
		$this->has(77);

		$this->service->run();

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertCount(1, $this->state->allUploads());
	}

	/** A file sent from Files, and one of a rule of Flow, lose the owner of their document as well, and the sender hears of the import. */
	public function testTheDocumentOfASentFileLosesItsOwner(): void {
		foreach ([0, 7] as $rule) {
			$id = $this->send($rule);
			$this->sendService->process();
			self::assertSame(UploadRecords::NO_OWNER, $this->state->allUploads()[0]['source']);
			$this->imports(77);

			$this->sendService->process();

			self::assertSame([77, null], array_pop($this->paperless->ownerChanges));
			self::assertNull($this->state->findSend('alice', $id));
			self::assertSame([], $this->state->allUploads());
			$this->paperless->uploads = [];
		}
		self::assertCount(1, $this->notifications, 'The owner of a file of a rule hears only of what needs them.');
	}

	/** With the account as the owner, a sent file changes no document and saves no record. */
	public function testASentFileKeepsTheAccountWithoutTheSetting(): void {
		$this->configure(['upload_owner' => 'account']);
		$this->send();
		$this->sendService->process();
		self::assertSame([], $this->state->allUploads());
		$this->imports(77);

		$this->sendService->process();

		self::assertSame([], $this->paperless->ownerChanges);
	}

	/** A sent file waits for the parts of its split upload and for a failure that passes, which the log says once. */
	public function testASentFileWaitsForItsPartsAndForAFailureThatPasses(): void {
		$id = $this->send();
		$this->sendService->process();
		$this->splits(['STARTED', null]);
		$this->sendService->process();
		self::assertNotNull($this->state->findSend('alice', $id));
		$this->splits(['SUCCESS', 77]);
		$this->paperless->ownerException = new RuntimeException('HTTP 502');
		$this->sendService->process();
		$this->sendService->process();
		self::assertSame(['Paperless Sync could not take the owner from the documents of Scans/receipt.pdf, which alice sent to Paperless: HTTP 502'], $this->warnings);
		self::assertSame('HTTP 502', $this->state->findSend('alice', $id)['last_error'] ?? null);
		$this->paperless->ownerException = null;

		$this->paperless->ownerChanges = [];
		$this->sendService->process();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
		self::assertNull($this->state->findSend('alice', $id));
	}

	/** A refusal for good ends the send as imported, and the sender learns that the document keeps its owner; so does a task that names no document, for the log alone. */
	public function testASentFileWhoseOwnerStaysEndsAsImported(): void {
		$this->send();
		$this->sendService->process();
		$this->imports(77);
		$this->paperless->ownerException = new PaperlessOwnerException(self::REFUSED, 403);
		$this->sendService->process();

		self::assertSame([], $this->state->allSends());
		self::assertSame([self::REFUSED], array_map(static fn ($notification): mixed => $notification->getSubjectParameters()['reason'] ?? null, $this->notifications));
		$this->paperless->ownerException = null;
		$this->paperless->uploads = [];
		$this->send();
		$this->sendService->process();
		$this->splits();
		$this->sendService->process();

		self::assertSame([], $this->state->allSends());
		self::assertSame([
			'The documents of Scans/receipt.pdf, which alice sent to Paperless, keep the owner that Paperless gave them, as Paperless did not take it away: ' . self::REFUSED,
			'Paperless did not name the document of Scans/receipt.pdf, which alice sent to Paperless, so its owner stays as Paperless has it',
		], $this->warnings);
	}

	/** A part that takes longer than a day no longer holds the send, and the next round of sending settles its record, also while scheduled synchronization is off. */
	public function testARoundOfSendingSettlesTheRecordsAsWell(): void {
		$this->send();
		$this->sendService->process();
		$this->splits(['STARTED', null]);
		$this->clock->time += self::DAY;
		$this->sendService->process();
		self::assertSame([], $this->state->allSends());
		$this->splits(['SUCCESS', 77]);
		$this->storage->filesOfOthers['alice']['Scans/other.pdf'] = '%PDF-other';
		$this->state->saveSend('alice', $this->storage->fileId('Scans/other.pdf', 'alice'), ['path' => 'Scans/other.pdf', 'folder' => '', 'status' => SendService::QUEUED]);

		$this->sendService->process();

		self::assertSame([[77, null]], $this->paperless->ownerChanges);
	}

	/** @param array<string, bool|int|string> $settings */
	private function configure(array $settings = []): void {
		$this->configService->save($settings + ['upload_owner' => 'none', 'export_enabled' => false] + self::validSettings(), 'test-token');
	}

	/** Paperless ended the task of the last upload with this document, whose owner is the account unless it is another; null for a document that it no longer shows. */
	private function imports(int $document, ?int $owner = self::ACCOUNT): void {
		$this->paperless->tasks[$this->lastTask()] = ['status' => 'SUCCESS', 'message' => 'Success', 'documentId' => $document];
		$this->paperless->documents = $owner !== null ? [['id' => $document, 'owner' => $owner]] : [];
	}

	/** The task of the last upload that Paperless took. */
	private function lastTask(): string {
		return "task-{$this->paperless->accepted}";
	}

	/** Paperless has a document of the account with the content of the file. */
	private function has(int $document): void {
		$this->paperless->originals[hash('sha256', self::CONTENT)] = $document;
		$this->paperless->documents = [['id' => $document, 'owner' => self::ACCOUNT]];
	}

	/**
	 * Paperless split the last upload by its barcodes: the status and the document of each part. A
	 * document that lost its owner before stays without one.
	 *
	 * @param array{string, int|null} ...$parts
	 */
	private function splits(array ...$parts): void {
		$task = $this->lastTask();
		$this->paperless->tasks[$task] = ['status' => 'SUCCESS', 'message' => UploadSettlement::SPLIT];
		$this->paperless->parts[$task] = [];
		$before = array_column($this->paperless->documents, 'owner', 'id');
		$this->paperless->documents = [];
		foreach ($parts as $number => [$status, $document]) {
			$this->paperless->parts[$task][] = ['taskId' => "part-{$number}", 'fileName' => "scan_document_{$number}.pdf", 'part' => $number];
			$this->paperless->tasks["part-{$number}"] = ['status' => $status, 'message' => ''] + ($document !== null ? ['documentId' => $document] : []);
			if ($document !== null) {
				$this->paperless->documents[] = ['id' => $document, 'owner' => array_key_exists($document, $before) ? $before[$document] : self::ACCOUNT];
			}
		}
	}

	/** The file goes up, and the answer of Paperless never comes. */
	private function losesTheAnswer(): void {
		$this->paperless->uploadFailures['scan.pdf'] = new RuntimeException('Paperless did not answer in time');
		$this->service->run();
		$this->paperless->uploadFailures = [];
	}

	/** The record of an upload of the content of the file with this task, or without one, $age seconds ago, whose file has left the inbox. */
	private function record(string $taskId, int $age = 2 * self::DAY, string $source = UploadRecords::NO_OWNER): void {
		unset($this->storage->files[self::FILE]);
		$at = $this->clock->time - $age;
		$this->state->saveUpload(TestStorage::USER, hash('sha256', self::CONTENT), $taskId, ['source' => $source, 'path' => 'scan.pdf', 'md5' => hash('md5', self::CONTENT), 'last_attempt_at' => $at, 'created_at' => $at]);
	}

	/** A file that alice sent from Files, or that a rule of Flow sent for her. */
	private function send(int $rule = 0): int {
		$this->storage->filesOfOthers['alice']['Scans/receipt.pdf'] = '%PDF-receipt';
		$id = $this->storage->fileId('Scans/receipt.pdf', 'alice');
		$this->state->saveSend('alice', $id, ['path' => 'Scans/receipt.pdf', 'folder' => '', 'status' => SendService::QUEUED, 'rule_id' => $rule]);

		return $id;
	}
}
