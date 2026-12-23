<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Notification\NotificationPublisher;
use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\ImportExecutor;
use OCA\PaperlessSync\Service\NextcloudStorageInterface;
use OCA\PaperlessSync\Service\PaperlessClientFactoryInterface;
use OCA\PaperlessSync\Service\PaperlessClientInterface;
use OCA\PaperlessSync\Service\PaperlessNotFoundException;
use OCA\PaperlessSync\Service\PaperlessOwnerException;
use OCA\PaperlessSync\Service\PaperlessRequestException;
use OCA\PaperlessSync\Service\PaperlessUploadException;
use OCA\PaperlessSync\Service\SendService;
use OCA\PaperlessSync\Service\UploadRecords;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\RecordedNotifications;
use OCA\PaperlessSync\Tests\Doubles\TestClock;
use OCA\PaperlessSync\Tests\Doubles\TestNotification;
use OCA\PaperlessSync\Tests\Doubles\TestPaperlessClient;
use OCA\PaperlessSync\Tests\Doubles\TestStateRepository;
use OCA\PaperlessSync\Tests\Doubles\TestStorage;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
final class SendServiceTest extends TestCase {
	use InMemoryConfiguration;
	use RecordedNotifications;

	private const SENDER = 'alice';

	private ConfigService $configService;
	private TestClock $clock;
	private TestStorage $storage;
	private TestStateRepository $state;
	private TestPaperlessClient $paperless;
	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;
	private SendService $service;

	protected function setUp(): void {
		$this->configService = $this->configService();
		$this->configService->save(['send_group' => 'scanners'] + self::validSettings(), 'secret-token');
		$this->clock = new TestClock();
		$this->storage = new TestStorage();
		$this->state = new TestStateRepository();
		$this->paperless = new TestPaperlessClient();
		$this->logger = $this->createMock(LoggerInterface::class);
		$publisher = $this->notificationPublisher($this->statusService($this->clock), $this->storage, $this->clock, $this->createStub(LoggerInterface::class));
		$this->service = new SendService($this->configService, $this->paperless, $this->state, $this->storage, $publisher, $this->clock, $this->logger, $this->ownerMapping());
	}

	/** Whatever comes of a sent file, it stays where it is and as it is: a round of sending changes no file of anyone, in every test here; what the user does with it is byTheUser(). */
	protected function assertPostConditions(): void {
		self::assertSame([], array_values(array_intersect($this->storage->methods(), ['prepare', 'writeStream', 'writeText', 'move', 'delete', 'pruneEmptyParents'])));
	}

	public function testNothingSentNeedsNoPaperless(): void {
		$this->service->process();

		self::assertSame([], $this->paperless->connects);
	}

	/**
	 * A round of sending in single ownership ends the notes of the uploads that no record counts
	 * any more, as a synchronization does, since sending runs while scheduled synchronization is
	 * off and notes its uploads: without a record, a note lives for UploadRecords::FOLLOW.
	 */
	public function testARoundOfSendingEndsTheNotesThatNoRecordCounts(): void {
		$this->state->addUploadNote(self::SENDER, 'old.pdf', TestClock::START - UploadRecords::FOLLOW);
		$this->state->addUploadNote(self::SENDER, 'recent.pdf', TestClock::START - UploadRecords::FOLLOW + 1);

		$this->service->process();

		self::assertSame(['recent.pdf'], array_column($this->state->allUploadNotes(), 'name'));
	}

	/**
	 * A round of sending in per-user ownership ends no note: there, a note ends only after a
	 * scheduled run that kept a row for every document of the account that it catches.
	 */
	public function testARoundOfSendingInPerUserOwnershipEndsNoNote(): void {
		$this->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
		$this->state->addUploadNote(self::SENDER, 'old.pdf', TestClock::START - 2 * UploadRecords::FOLLOW);

		$this->service->process();

		self::assertSame(['old.pdf'], array_column($this->state->allUploadNotes(), 'name'));
	}

	/** Without the token, the files wait until the app is connected again. */
	public function testTheFilesWaitWhileTheAppIsNotConnected(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->configService->reset();

		$this->service->process();

		self::assertSame([], $this->paperless->connects);
		self::assertSame(SendService::QUEUED, $this->send($id)['status']);
	}

	public function testAFileGoesToPaperlessWithItsNameAndStaysWhereItIs(): void {
		$id = $this->queue('Scans/receipt.pdf');

		$this->service->process();

		self::assertSame(['receipt.pdf' => 'Synthetic content of Scans/receipt.pdf'], $this->paperless->uploads);
		self::assertSame(['task_id' => 'task-1', 'status' => SendService::PENDING, 'submitted_at' => TestClock::START], array_intersect_key($this->send($id), ['status' => 0, 'task_id' => 0, 'submitted_at' => 0]));
		self::assertArrayHasKey('Scans/receipt.pdf', $this->storage->filesOfOthers[self::SENDER]);
		self::assertSame([], $this->notifications);
		self::assertCount(2, $this->storage->openedStreams, 'One read for the checksums, one for the upload.');
		foreach ($this->storage->openedStreams as $stream) {
			self::assertFalse(is_resource($stream), 'Every stream is closed.');
		}
	}

	/** A sent file follows the tags of the inbox: those for every import, and those of its subfolders below the sent folder. */
	public function testAFileGetsTheTagsForEveryImportAndOfItsSubfolders(): void {
		$this->configService->save(['inbox_tags' => 'Scanned', 'inbox_folder_tags' => true, 'send_group' => 'scanners'] + self::validSettings());
		$this->paperless->tagInfo = ['names' => ['3' => 'Scanned', '7' => '2026'], 'inbox' => []];
		$this->queue('Taxes/2026/receipt.pdf', '2026');

		$this->service->process();

		self::assertSame([3, 7], $this->paperless->uploadTags['receipt.pdf']);
	}

	/** A subfolder of a sent folder names the document type of its files as one of the inbox does, and the sender hears of a name that Paperless doesn't have. */
	public function testASubfolderSetsTheDocumentType(): void {
		$this->configService->save(['inbox_folder_tags' => true, 'send_group' => 'scanners'] + self::validSettings());
		$this->paperless->documentTypes = ['7' => 'Invoice'];
		$this->paperless->customFields = ['3' => ['name' => 'Project', 'type' => 'string', 'options' => []]];
		$this->queue('Scans/Type=Invoice/a.pdf', 'Type=Invoice/Project=House');
		$this->queue('Scans/Correspondent=Nobody/b.pdf', 'Correspondent=Nobody');

		$this->service->process();

		self::assertSame(['a.pdf' => ['correspondent' => null, 'documentType' => 7], 'b.pdf' => ['correspondent' => null, 'documentType' => null]], $this->paperless->uploadFields);
		self::assertSame(['a.pdf' => [3 => 'House'], 'b.pdf' => []], $this->paperless->uploadValues);
		self::assertSame([['tags' => 'Correspondent=Nobody', 'files' => 'b.pdf']], array_map(static fn (TestNotification $notification): array => $notification->getSubjectParameters(), $this->notifications));
	}

	/** A rule of Flow and a folder keep the name of a tag that someone renamed in Paperless, and go on giving it, which the log says once. */
	public function testARenamedTagGoesOnReachingTheFilesOfARuleAndOfAFolder(): void {
		$this->configService->save(['inbox_folder_tags' => true, 'send_group' => 'scanners'] + self::validSettings());
		$this->paperless->tagInfo = ['names' => ['5' => 'Family'], 'inbox' => []];
		$this->queueByRule('Scans/a.pdf', 'family');
		$this->service->process();
		$this->paperless->tagInfo['names']['5'] = 'Household';
		$this->queueByRule('Scans/b.pdf', 'family');
		$this->queue('Family/c.pdf', 'Family');
		$this->logger->expects(self::once())->method('warning')->with('Paperless renamed the tag {from} to {to}. The folder or the rule of Flow that names it {from} goes on giving it to the files that go to Paperless.', ['from' => 'family', 'to' => 'Household']);

		$this->service->process();
		$this->queueByRule('Scans/d.pdf', 'family');
		$this->service->process();

		self::assertSame(['a.pdf' => [5], 'b.pdf' => [5], 'c.pdf' => [5], 'd.pdf' => [5]], $this->paperless->uploadTags);
		self::assertSame([], $this->notifications);
	}

	/** The files of a user wait while it isn't clear whether their user of Paperless is still theirs, since Paperless gave it the name of another user of Nextcloud. */
	public function testAFileWaitsWhileTheUserOfPaperlessOfItsSenderIsNotClear(): void {
		$this->perUser();
		$this->configService->keepUsers('', $this->ownerMapping()->owners($this->configService->get(), $this->paperless->users));
		$this->paperless->users = ['5' => 'bob', '9' => 'paperless-sync'];
		$id = $this->queue('Scans/receipt.pdf');

		$this->service->process();

		self::assertSame([[], SendService::RETRY, 0], [$this->paperless->uploads, $this->send($id)['status'], (int)($this->send($id)['attempts'] ?? 0)]);
		$this->configService->save(['user_map' => 'bob = alice']);
		$this->clock->time += ImportExecutor::RETRY_DELAY;
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status']);
	}

	/**
	 * A file of a rule of Flow gets the tags of the rule besides those for every import, each once:
	 * with "Create missing tags", Paperless gets a tag that it lacks, and else the file goes without it.
	 */
	public function testAFileOfARuleGetsTheTagsOfTheRule(): void {
		$this->configService->save(['inbox_tags' => 'Scanned', 'inbox_create_tags' => true, 'send_group' => 'scanners'] + self::validSettings());
		$this->paperless->tagInfo = ['names' => ['3' => 'Scanned', '5' => 'Family'], 'inbox' => []];
		$this->queueByRule('Scans/receipt.pdf', 'family,Scanned,Taxes');
		$this->queueByRule('Scans/letter.pdf', '');

		$this->service->process();

		self::assertSame([3, 5, 100], $this->paperless->uploadTags['receipt.pdf']);
		self::assertSame([3], $this->paperless->uploadTags['letter.pdf']);
		self::assertSame(['Taxes'], $this->paperless->createdTags);
	}

	/**
	 * A tag that Paperless lacks is left out, and named, as for the inbox: once in the log, and to
	 * the sender, also the owner of the files of a rule, who would else never learn of it (#453).
	 */
	public function testATagOfARuleThatPaperlessLacksIsLeftOutWithoutCreatingTags(): void {
		$this->paperless->tagInfo = ['names' => ['5' => 'Family'], 'inbox' => []];
		$this->queueByRule('Scans/receipt.pdf', 'Family,Taxes');
		$this->queueByRule('Scans/letter.pdf', 'taxes,Bank');
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('went without them'), self::identicalTo(['names' => 'Taxes, Bank']));

		$this->service->process();

		self::assertSame([5], $this->paperless->uploadTags['receipt.pdf']);
		self::assertSame([], $this->paperless->uploadTags['letter.pdf']);
		self::assertSame([], $this->paperless->createdTags);
		self::assertCount(1, $this->notifications, 'One notification for the round, not one for each file.');
		$notification = $this->notifications[0];
		self::assertSame([self::SENDER, NotificationPublisher::SUBJECT_SENT_WITHOUT_TAGS, NotificationPublisher::OBJECT_SENT_WITHOUT_TAGS, self::SENDER], [$notification->getUser(), $notification->getSubject(), $notification->getObjectType(), $notification->getObjectId()]);
		self::assertSame(['tags' => 'Taxes, Bank', 'files' => 'receipt.pdf, letter.pdf'], $notification->getSubjectParameters());
	}

	/** A file sent from Files goes without such a tag as well, and the notification of a later round replaces that of an earlier one. */
	public function testTheNotificationOfTagsThatPaperlessLacksReplacesTheEarlierOne(): void {
		$this->configService->save(['inbox_tags' => 'Scanned', 'send_group' => 'scanners'] + self::validSettings());
		$this->queue('Scans/a.pdf');
		$this->service->process();
		$this->queue('Scans/b.pdf');

		$this->service->process();

		self::assertSame([], $this->paperless->uploadTags['b.pdf']);
		self::assertCount(1, $this->notifications);
		self::assertSame(['tags' => 'Scanned', 'files' => 'b.pdf'], $this->notifications[0]->getSubjectParameters());
	}

	/** A file whose content Paperless has already went nowhere, so it went without no tag. */
	public function testAFileThatPaperlessHasAlreadyNamesNoTag(): void {
		$this->configService->save(['inbox_tags' => 'Scanned', 'send_group' => 'scanners'] + self::validSettings());
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 123;
		$this->logger->expects(self::never())->method('warning');

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_KNOWN, $id, 'Scans/receipt.pdf', 123);
	}

	/** A file moved after the click still goes, from its new place. */
	public function testAMovedFileGoesFromItsNewPlace(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->storage->byTheUser(static fn (TestStorage $files) => $files->move(self::SENDER, 'Scans/receipt.pdf', 'Archive/receipt.pdf', 'replace'));

		$this->service->process();

		self::assertSame('Archive/receipt.pdf', $this->send($id)['path']);
		self::assertSame(['receipt.pdf'], array_keys($this->paperless->uploads));
	}

	/** A moved file whose upload fails waits for its next attempt at its new place. */
	public function testAMovedFileWhoseUploadFailsWaitsAtItsNewPlace(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->storage->byTheUser(static fn (TestStorage $files) => $files->move(self::SENDER, 'Scans/receipt.pdf', 'Archive/receipt.pdf', 'replace'));
		$this->paperless->uploadFailures['receipt.pdf'] = new PaperlessUploadException('Paperless answered HTTP 503.', false, 503);

		$this->service->process();

		self::assertSame(['path' => 'Archive/receipt.pdf', 'status' => SendService::RETRY], array_intersect_key($this->send($id), ['path' => 0, 'status' => 0]));
	}

	/** Paperless-ngx 3.x would import the same content a second time: the sender learns the document that has it. */
	public function testAFileThatPaperlessHasIsNotUploadedAgain(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;

		$this->service->process();

		self::assertSame([], $this->paperless->uploads);
		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_KNOWN, $id, 'Scans/receipt.pdf', 77);
		self::assertSame([], $this->paperless->downloadRequests, 'A document that the SHA-256 found has the content of the file.');
	}

	/** On Paperless-ngx 2.x, the MD5 alone finds the document, whose original then has the SHA-256 of the file. */
	public function testASentFileWhoseContentADocumentFoundByTheMd5AloneHasEndsAsKnown(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->originals[hash('md5', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->paperless->contents[77] = 'Synthetic content of Scans/receipt.pdf';

		$this->service->process();

		self::assertSame([], $this->paperless->uploads);
		self::assertSame([[77, true]], $this->paperless->downloadRequests);
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_KNOWN, $id, 'Scans/receipt.pdf', 77);
	}

	/**
	 * A document that only shares the MD5 of a sent file is another document, whoever owns it, so
	 * the file goes up, and Paperless decides; a file of a rule of Flow too, whose owner then hears
	 * of a refusal as of any other.
	 *
	 * @return array<string, array{\Closure(self): int}>
	 */
	public static function filesWhoseMd5AloneMatches(): array {
		return [
			'a file sent from Files' => [static fn (self $test): int => $test->queue('Scans/receipt.pdf')],
			'a file of a rule of Flow' => [static fn (self $test): int => $test->queueByRule('Scans/receipt.pdf', '')],
			'a file of a sender whose own document has other content' => [static function (self $test): int {
				$test->perUser();
				$test->paperless->documents[] = ['id' => 77, 'owner' => 5];

				return $test->queue('Scans/receipt.pdf');
			}],
		];
	}

	/** @param \Closure(self): int $queue */
	#[DataProvider('filesWhoseMd5AloneMatches')]
	public function testASentFileWhoseMd5AloneMatchesIsUploaded(\Closure $queue): void {
		$id = $queue($this);
		$this->paperless->originals[hash('md5', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->paperless->contents[77] = '%PDF-other';

		$this->service->process();

		self::assertSame([[77, true]], $this->paperless->downloadRequests);
		self::assertSame(['receipt.pdf' => 'Synthetic content of Scans/receipt.pdf'], $this->paperless->uploads);
		self::assertSame(SendService::PENDING, $this->send($id)['status']);
		self::assertSame([], $this->notifications, 'The sender hears of the end of the import, not of a document of other content.');
	}

	/**
	 * In per-user ownership, the account of the app sees the documents of every user, so a sent
	 * file counts as one that Paperless has only for a document of its sender: with the content of
	 * another user's document, a file from Files or of a rule of Flow goes up, without a download,
	 * and Paperless decides. When Paperless-ngx 2.x refuses it as a duplicate, the sender hears the
	 * reason with the document named by its ID alone.
	 *
	 * @return array<string, array{\Closure(self): int}>
	 */
	public static function sentFiles(): array {
		return [
			'a file sent from Files' => [static fn (self $test): int => $test->queue('Scans/receipt.pdf')],
			'a file of a rule of Flow' => [static fn (self $test): int => $test->queueByRule('Scans/receipt.pdf', '')],
		];
	}

	/** @param \Closure(self): int $queue */
	#[DataProvider('sentFiles')]
	public function testASentFileWithTheContentOfAnotherUsersDocumentGoesUp(\Closure $queue): void {
		$this->perUser();
		$this->paperless->documents[] = ['id' => 77, 'owner' => 4, 'added' => '2026-08-28T11:00:00+00:00'];
		$this->paperless->originals[hash('md5', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$id = $queue($this);

		$this->service->process();

		self::assertSame(['receipt.pdf' => 'Synthetic content of Scans/receipt.pdf'], $this->paperless->uploads);
		self::assertSame(SendService::PENDING, $this->send($id)['status']);
		self::assertSame([[], [], []], [$this->notifications, $this->paperless->ownerChanges, $this->paperless->downloadRequests]);
		$this->paperless->tasks['task-1'] = ['status' => 'FAILURE', 'message' => 'Not consuming receipt.pdf: It is a duplicate of Vertrag (#77).'];

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_FAILED, $id, 'Scans/receipt.pdf', null, 'Not consuming receipt.pdf: It is a duplicate of document #77');
		self::assertSame([], $this->paperless->ownerChanges);
	}

	/**
	 * A document of the account of the app counts for the sender only as their own upload whose
	 * answer never came: without a record of an upload of the file, the file goes up, and its
	 * record keeps the ID of that document, which is no newer document of the upload.
	 */
	public function testASentFileWithTheContentOfADocumentOfTheAccountGoesUpWithoutARecord(): void {
		$this->perUser();
		$this->paperless->documents[] = ['id' => 77, 'owner' => 9, 'added' => '2026-08-28T09:00:00+00:00'];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$id = $this->queue('Scans/receipt.pdf');
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::RETRY, 'attempts' => 1]);

		$this->service->process();

		self::assertSame(['receipt.pdf'], $this->paperless->uploadAttempts);
		self::assertSame([[], []], [$this->notifications, $this->paperless->ownerChanges]);
		self::assertSame(
			['source' => UploadRecords::SEND, 'path' => 'Scans/receipt.pdf', 'known_id' => 77, 'task_id' => 'task-1'],
			array_intersect_key($this->record('Scans/receipt.pdf'), array_flip(['source', 'path', 'known_id', 'task_id'])),
		);
	}

	/** A document of the sender's own user of Paperless is one that Paperless has: the file ends as known, and the document keeps its owner. */
	public function testASentFileWithTheContentOfItsSendersDocumentEndsAsKnown(): void {
		$this->perUser();
		$this->paperless->documents[] = ['id' => 77, 'owner' => 5];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$id = $this->queue('Scans/receipt.pdf');

		$this->service->process();

		self::assertSame([[], []], [$this->paperless->uploadAttempts, $this->paperless->ownerChanges]);
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_KNOWN, $id, 'Scans/receipt.pdf', 77);
	}

	/**
	 * Paperless refuses a sent file, so its upload created nothing: the record that the upload
	 * started ends with it, and the record of an earlier upload whose answer never came stays.
	 */
	public function testARefusedSendEndsOnlyTheRecordThatItStarted(): void {
		$this->perUser();
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->uploadException = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);

		$this->service->process();

		self::assertSame([], $this->state->uploads);
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_REFUSED, $id, 'Scans/receipt.pdf', null, 'File type application/octet-stream not supported');
		$this->paperless->uploadException = new RuntimeException('Paperless did not answer in time');
		$this->queue('Scans/receipt.pdf');
		$this->service->process();
		$this->paperless->uploadException = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);
		$this->clock->advance(86400);

		$this->service->process();

		self::assertSame(['known_id' => 0, 'last_attempt_at' => TestClock::START + 86400, 'created_at' => TestClock::START], array_intersect_key($this->record('Scans/receipt.pdf'), array_flip(['known_id', 'last_attempt_at', 'created_at'])));
	}

	/**
	 * An upload whose answer never came keeps its record; Paperless gave its document a higher ID
	 * than the record's, so the next round ends the file as imported, and the document gets the
	 * sender's user of Paperless as its owner, as the document of a task does.
	 */
	public function testASentFileWhoseUploadsAnswerNeverCameEndsAsImported(): void {
		$this->perUser();
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->uploadException = new RuntimeException('Paperless did not answer in time');

		$this->service->process();

		self::assertSame(SendService::RETRY, $this->send($id)['status']);
		self::assertSame(['known_id' => 0, 'task_id' => '', 'last_attempt_at' => TestClock::START], array_intersect_key($this->record('Scans/receipt.pdf'), array_flip(['known_id', 'task_id', 'last_attempt_at'])));
		$this->paperless->uploadException = null;
		$this->paperless->documents[] = ['id' => 77, 'owner' => 9, 'added' => '2026-08-28T10:00:30+00:00'];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->clock->advance(900);

		$this->service->process();

		self::assertSame([], $this->paperless->uploads);
		self::assertSame([[77, 5]], $this->paperless->ownerChanges);
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 77);
	}

	/**
	 * When Paperless refuses for good to give that document its owner, the file ends as imported all
	 * the same, with the reason, as it does after a task: the document is in Paperless, so it is no
	 * failed import, which it became after its last attempt. A refusal that may pass waits.
	 */
	public function testASentFileWhoseUploadsAnswerNeverCameEndsAsImportedWithoutItsOwner(): void {
		$this->perUser();
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->uploadException = new RuntimeException('Paperless did not answer in time');
		$this->service->process();
		$this->paperless->documents[] = ['id' => 77, 'owner' => 9, 'added' => '2026-08-28T10:00:30+00:00'];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not make the user 5 the owner of the document 77: HTTP 503.', 503);
		$this->clock->advance(900);

		$this->service->process();

		self::assertSame(['status' => SendService::RETRY, 'attempts' => 2], array_intersect_key($this->send($id), ['status' => 0, 'attempts' => 0]));
		self::assertSame([], $this->notifications);
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not make the user 5 the owner of the document 77: HTTP 403.', 403);
		$this->clock->advance(1800);

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 77, 'Paperless did not make the user 5 the owner of the document 77: HTTP 403.');
	}

	/**
	 * A sender without a user of Paperless saves no record, as the documents of their uploads stay
	 * with the account of the app anyway: nothing proves a lost upload of theirs, so the file goes
	 * up again, and the document of the account keeps its owner.
	 */
	public function testASenderWithoutAUserOfPaperlessSavesNoRecord(): void {
		$this->perUser();
		$this->paperless->users = ['4' => 'bob', '9' => 'paperless-sync'];
		$this->paperless->documents[] = ['id' => 77, 'owner' => 9, 'added' => '2026-08-28T10:00:30+00:00'];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$id = $this->queue('Scans/receipt.pdf');
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::RETRY, 'attempts' => 1]);

		$this->service->process();

		self::assertSame([['receipt.pdf'], []], [$this->paperless->uploadAttempts, $this->paperless->ownerChanges]);
		self::assertSame([], $this->state->uploads);
	}

	/**
	 * Every sent file of per-user ownership has a note of its upload, under its name as Paperless
	 * cleans it and with its task, also of a sender without a user of Paperless, who gets no
	 * record; a refusal of Paperless ends the note of its upload alone.
	 */
	public function testASentFileHasANoteOfItsUploadUntilPaperlessRefusesIt(): void {
		$this->perUser();
		$this->paperless->users = ['4' => 'bob', '9' => 'paperless-sync'];
		$this->queue('Scans/receipt?.pdf');

		$this->service->process();

		self::assertSame([[self::SENDER, 'receipt.pdf', 'task-1', TestClock::START]], array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id'], $note['created_at']], $this->state->notes));
		$this->queue('Scans/refused.pdf');
		$this->paperless->uploadException = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);

		$this->service->process();

		self::assertSame(['receipt.pdf'], array_column($this->state->notes, 'name'));
	}

	/** Single ownership keeps a note of the upload of a sent file too, so that a split upload after a switch to per-user ownership counts it. */
	public function testASentFileOfSingleOwnershipHasANoteToo(): void {
		$this->queue('Scans/receipt.pdf');

		$this->service->process();

		self::assertSame([['receipt.pdf'], [[self::SENDER, 'receipt.pdf', 'task-1']]], [$this->paperless->uploadAttempts, array_map(static fn (array $note): array => [$note['user_id'], $note['name'], $note['task_id']], $this->state->notes)]);
	}

	/**
	 * While an upload of another user waits for its owner, a document of the account may be that
	 * upload's: the file waits, and is neither uploaded nor ended. An upload of the round holds the
	 * documents of the account for the files after it as well.
	 */
	public function testASentFileWithTheContentOfAHeldDocumentWaits(): void {
		$this->perUser();
		$this->paperless->documents[] = ['id' => 77, 'owner' => 9, 'added' => '2026-08-28T09:00:00+00:00'];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->storage->filesOfOthers['bob']['Scans/scan.pdf'] = 'Synthetic content of Scans/scan.pdf';
		$bobs = $this->storage->fileId('Scans/scan.pdf', 'bob');
		$this->state->saveSend('bob', $bobs, ['path' => 'Scans/scan.pdf', 'status' => SendService::QUEUED]);
		$id = $this->queue('Scans/receipt.pdf');

		$this->service->process();

		self::assertSame(['scan.pdf'], $this->paperless->uploadAttempts, 'Only the file of bob goes up.');
		self::assertSame(['status' => SendService::RETRY, 'attempts' => 0], array_intersect_key($this->send($id), ['status' => 0, 'attempts' => 0]), 'The wait uses up no attempt.');
		self::assertSame([[], []], [$this->notifications, $this->paperless->ownerChanges]);
	}

	/** A hold that lasts longer than the attempts of a send never ends the send as failed: nothing failed. */
	public function testAHoldLongerThanTheAttemptsOfASendDoesNotEndItAsFailed(): void {
		$this->perUser();
		$this->paperless->documents[] = ['id' => 77, 'owner' => 9, 'added' => '2026-08-28T09:00:00+00:00'];
		$this->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->storage->filesOfOthers['bob']['Scans/scan.pdf'] = 'Synthetic content of Scans/scan.pdf';
		$bobs = $this->storage->fileId('Scans/scan.pdf', 'bob');
		$this->state->saveSend('bob', $bobs, ['path' => 'Scans/scan.pdf', 'status' => SendService::QUEUED]);
		$id = $this->queue('Scans/receipt.pdf');
		$this->state->saveSend(self::SENDER, $id, ['attempts' => SendService::MAX_ATTEMPTS - 1]);

		$this->service->process();

		self::assertSame(['status' => SendService::RETRY, 'attempts' => SendService::MAX_ATTEMPTS - 1], array_intersect_key($this->send($id), ['status' => 0, 'attempts' => 0]));
		self::assertSame([], $this->notifications);
	}

	/** Without the original, the app can't tell whether Paperless has the content of the file, so it tries again later. */
	public function testASentFileWaitsWhenTheOriginalCannotBeDownloadedToConfirmIt(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->originals[hash('md5', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->paperless->downloadException = new RuntimeException('Paperless answered with HTTP 500');

		$this->service->process();

		self::assertSame([], $this->paperless->uploads);
		self::assertSame(SendService::RETRY, $this->send($id)['status']);
		self::assertSame([], $this->notifications);
	}

	/** An original that Paperless doesn't have (HTTP 404) confirms nothing: the file goes up and Paperless decides, rather than retrying for good. */
	public function testASentFileIsUploadedWhenPaperlessHasNoOriginalToConfirmIt(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->originals[hash('md5', 'Synthetic content of Scans/receipt.pdf')] = 77;
		$this->paperless->downloadException = new PaperlessNotFoundException('Client error: 404 Not Found');

		$this->service->process();

		self::assertSame([[77, true]], $this->paperless->downloadRequests);
		self::assertSame(['receipt.pdf' => 'Synthetic content of Scans/receipt.pdf'], $this->paperless->uploads);
		self::assertSame(SendService::PENDING, $this->send($id)['status']);
	}

	/** @return array<string, array{\Closure(TestStorage, int): void}> */
	public static function goneFiles(): array {
		return [
			'deleted' => [static function (TestStorage $storage): void {
				$storage->byTheUser(static fn (TestStorage $files) => $files->delete(self::SENDER, 'Scans/receipt.pdf'));
			}],
			'no longer readable' => [static function (TestStorage $storage): void {
				$storage->unreadable[] = 'Scans/receipt.pdf';
			}],
		];
	}

	/** @param \Closure(TestStorage, int): void $change */
	#[DataProvider('goneFiles')]
	public function testAFileThatIsGoneBeforeItsUploadEndsItsImport(\Closure $change): void {
		$id = $this->queue('Scans/receipt.pdf');
		$change($this->storage, $id);

		$this->service->process();

		self::assertSame([], $this->paperless->uploadAttempts);
		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_GONE, $id, 'Scans/receipt.pdf');
	}

	/** The ID of a file that became a folder, as after a restore of another backup, is no file to upload. */
	public function testAFolderIsNoFileToUpload(): void {
		$id = $this->storage->folderId('Scans', self::SENDER);
		$this->state->saveSend(self::SENDER, $id, ['path' => 'Scans', 'status' => SendService::QUEUED]);

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_GONE, $id, 'Scans');
	}

	/** A sender whose account was deleted has no files left: the storage finds none of theirs. */
	public function testTheFilesOfAUserThatIsGoneAreGone(): void {
		$this->state->saveSend(self::SENDER, 5, ['path' => 'Scans/receipt.pdf', 'status' => SendService::QUEUED]);

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, 5));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_GONE, 5, 'Scans/receipt.pdf');
	}

	/**
	 * A lookup of the file that fails, such as while the user backend of the sender can't answer,
	 * says nothing about the file: it waits for its next attempt, as after a failed upload, and the
	 * sender hears nothing yet (#440).
	 */
	public function testAFailedLookupOfTheFileWaitsForItsNextAttempt(): void {
		$storage = $this->createStub(NextcloudStorageInterface::class);
		$storage->method('nodeById')->willThrowException(new RuntimeException('Backends provided no user object for alice'));
		$publisher = $this->notificationPublisher($this->statusService($this->clock), $this->storage, $this->clock, $this->createStub(LoggerInterface::class));
		$this->state->saveSend(self::SENDER, 5, ['path' => 'Scans/receipt.pdf', 'status' => SendService::QUEUED]);
		$this->state->saveSend(self::SENDER, 6, ['path' => 'Scans/letter.pdf', 'status' => SendService::QUEUED]);

		(new SendService($this->configService, $this->paperless, $this->state, $storage, $publisher, $this->clock, $this->logger, $this->ownerMapping()))->process();

		self::assertSame(
			['path' => 'Scans/receipt.pdf', 'status' => SendService::RETRY, 'attempts' => 1, 'retry_at' => TestClock::START + 900, 'last_error' => 'Backends provided no user object for alice'],
			array_intersect_key($this->send(5), ['path' => 0, 'status' => 0, 'attempts' => 0, 'retry_at' => 0, 'last_error' => 0]),
		);
		self::assertSame(SendService::RETRY, $this->send(6)['status'], 'A failure of the storage is no failure of Paperless, so the round goes on.');
		self::assertSame([], $this->notifications);
		self::assertSame([], $this->paperless->uploadAttempts);
	}

	public function testAFileThatPaperlessRefusesIsNotUploadedAgain(): void {
		$id = $this->queue('Scans/notes.bin');
		$this->paperless->uploadFailures['notes.bin'] = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_REFUSED, $id, 'Scans/notes.bin', null, 'File type application/octet-stream not supported');
	}

	/**
	 * A file whose import ends before or with its upload, as it is gone, Paperless has its content
	 * or refuses it, says nothing about Paperless: the next file of the round goes.
	 *
	 * @return array<string, array{\Closure(self): void}>
	 */
	public static function endsOfAnUpload(): array {
		return [
			'a file that is gone' => [static function (self $test): void {
				$test->storage->byTheUser(static fn (TestStorage $files) => $files->delete(self::SENDER, 'Scans/a.pdf'));
			}],
			'a content that Paperless has' => [static function (self $test): void {
				$test->paperless->originals[hash('sha256', 'Synthetic content of Scans/a.pdf')] = 77;
			}],
			'a file that Paperless refuses' => [static function (self $test): void {
				$test->paperless->uploadFailures['a.pdf'] = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);
			}],
		];
	}

	/** @param \Closure(self): void $end */
	#[DataProvider('endsOfAnUpload')]
	public function testAFileWhoseImportEndsLetsTheNextFileGo(\Closure $end): void {
		$first = $this->queue('Scans/a.pdf');
		$next = $this->queue('Scans/b.pdf');
		$end($this);

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $first));
		self::assertSame(SendService::PENDING, $this->send($next)['status']);
	}

	/**
	 * A file that someone saves between the search for its content and its upload, or that its
	 * storage gives only in part then, doesn't go to Paperless: it waits for its next attempt, whose
	 * search is for the content that goes up, and the other files of the round go on.
	 */
	public function testAFileThatChangesWhileTheRoundReadsItWaitsForItsNextAttempt(): void {
		$this->perUser();
		$changed = $this->queue('Scans/a.pdf');
		$next = $this->queue('Scans/b.pdf');
		$this->storage->nextReads['Scans/a.pdf'] = ['Synthetic content of Scans/a.pdf', 'Synthetic con'];

		$this->service->process();

		self::assertSame(['b.pdf' => 'Synthetic content of Scans/b.pdf'], $this->paperless->uploads);
		self::assertSame(['status' => SendService::RETRY, 'attempts' => 1, 'retry_at' => TestClock::START + 900], array_intersect_key($this->send($changed), ['status' => 0, 'attempts' => 0, 'retry_at' => 0]));
		self::assertSame(SendService::PENDING, $this->send($next)['status']);
		self::assertSame(['Scans/b.pdf'], array_column($this->state->uploads, 'path'), 'Nothing went to Paperless, so no answer is missing.');
		self::assertSame(['b.pdf'], array_column($this->state->notes, 'name'));

		$this->clock->advance(900);
		$this->service->process();

		self::assertSame('Synthetic content of Scans/a.pdf', $this->paperless->uploads['a.pdf']);
		self::assertSame(SendService::PENDING, $this->send($changed)['status']);
	}

	/** @return array<string, array{PaperlessUploadException, bool}> the failure of an upload, and whether Paperless may have taken the file all the same */
	public static function failedUploads(): array {
		return [
			'a token without the permission' => [new PaperlessUploadException('Paperless answered the upload with HTTP 403.', false, 403), false],
			'too many requests' => [new PaperlessUploadException('Paperless answered the upload with HTTP 429.', false, 429), false],
			'an error of the server' => [new PaperlessUploadException('Paperless answered the upload with HTTP 502.', false, 502), true],
			'no answer' => [new PaperlessUploadException('Paperless could not be reached for the upload: cURL error 28', false), true],
		];
	}

	/**
	 * In per-user ownership, a file waits for up to a day after an answer that never came, as
	 * Paperless may still create its document. An answer that says that Paperless didn't take the
	 * file is no such one: the file goes again as soon as its next attempt is due, and nothing holds
	 * the documents of the account for the others meanwhile.
	 */
	#[DataProvider('failedUploads')]
	public function testOnlyAnUploadWithoutAnAnswerWaitsForItsDocument(PaperlessUploadException $failure, bool $open): void {
		$this->perUser();
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->uploadException = $failure;

		$this->service->process();

		self::assertSame(SendService::RETRY, $this->send($id)['status']);
		self::assertCount($open ? 1 : 0, $this->state->uploads);
		self::assertCount($open ? 1 : 0, $this->state->notes);
		$this->paperless->uploadException = null;
		$this->clock->advance(900);

		$this->service->process();

		self::assertSame($open ? [] : ['receipt.pdf'], array_keys($this->paperless->uploads));
	}

	/** An upload that fails closes the file all the same. */
	public function testAFailedUploadClosesTheFile(): void {
		$this->queue('Scans/a.pdf');
		$this->paperless->uploadFailures['a.pdf'] = new RuntimeException('The storage is not available.');

		$this->service->process();

		self::assertCount(2, $this->storage->openedStreams, 'One read for the checksums, one for the upload.');
		foreach ($this->storage->openedStreams as $stream) {
			self::assertFalse(is_resource($stream), 'Every stream is closed.');
		}
	}

	/** After a failure that may pass, the file waits, and so do the other files of the round, as they would meet it as well. */
	public function testAFailedUploadWaitsLongerEachTimeAndHoldsBackTheOthers(): void {
		$first = $this->queue('Scans/a.pdf');
		$second = $this->queue('Scans/b.pdf');
		$this->paperless->uploadFailures['a.pdf'] = new PaperlessUploadException('Paperless answered HTTP 503.', false, 503);
		$this->logger->expects(self::once())->method('log')->with(LogLevel::WARNING, self::stringContains('the next attempt follows in {minutes} minutes'), self::callback(
			static fn (array $context): bool => $context === ['path' => 'Scans/a.pdf', 'user' => self::SENDER, 'attempts' => 1, 'minutes' => 15, 'error' => 'Paperless answered HTTP 503.'],
		));

		$this->service->process();

		self::assertSame(['status' => SendService::RETRY, 'attempts' => 1, 'retry_at' => TestClock::START + 900, 'last_error' => 'Paperless answered HTTP 503.'], array_intersect_key($this->send($first), ['status' => 0, 'attempts' => 0, 'retry_at' => 0, 'last_error' => 0]));
		self::assertSame(SendService::QUEUED, $this->send($second)['status']);
		self::assertSame(['a.pdf'], $this->paperless->uploadAttempts);
	}

	public function testAFileWaitsForItsNextAttempt(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::RETRY, 'attempts' => 2, 'retry_at' => TestClock::START + 60]);

		$this->service->process();
		self::assertSame([], $this->paperless->uploadAttempts);

		$this->clock->advance(60);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status']);
	}

	/** @return array<string, array{int, int}> the failed uploads of a file before, and the wait after the next one in minutes */
	public static function waits(): array {
		return [
			'after the first failure' => [0, 15],
			'after the third' => [2, 60],
			'after the fifth' => [4, 240],
		];
	}

	/** The wait for the next attempt doubles with each failure. */
	#[DataProvider('waits')]
	public function testTheWaitDoublesWithEachFailure(int $attempts, int $minutes): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::RETRY, 'attempts' => $attempts, 'retry_at' => 0]);
		$this->paperless->uploadException = new PaperlessUploadException('Paperless answered HTTP 503.', false, 503);
		$this->logger->expects(self::once())->method('log')->with(self::anything(), self::anything(), self::callback(static fn (array $context): bool => $context['minutes'] === $minutes));

		$this->service->process();

		self::assertSame(['attempts' => $attempts + 1, 'retry_at' => TestClock::START + 60 * $minutes], array_intersect_key($this->send($id), ['attempts' => 0, 'retry_at' => 0]));
	}

	/** @return array<string, array{\Closure(self, string): int}> a failure with the error, and the file that meets it */
	public static function longErrors(): array {
		return [
			'of an upload' => [static function (self $test, string $error): int {
				$test->paperless->uploadFailures['receipt.pdf'] = new PaperlessUploadException($error, false, 503);

				return $test->queue('Scans/receipt.pdf');
			}],
			'of the task of an upload' => [static function (self $test, string $error): int {
				$test->paperless->taskException = new PaperlessRequestException($error);

				return $test->pending('Scans/receipt.pdf');
			}],
			'of the owner of a document' => [static function (self $test, string $error): int {
				$test->usersOfNextcloud = ['paperless', 'alice'];
				$test->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
				$test->paperless->users = ['5' => 'alice'];
				$test->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];
				$test->paperless->ownerException = new RuntimeException($error);

				return $test->pending('Scans/receipt.pdf');
			}],
		];
	}

	/** The state keeps the first 4,000 characters of a long error, also of one beyond ASCII. */
	#[DataProvider('longErrors')]
	public function testTheStateKeepsTheBeginningOfALongError(\Closure $failure): void {
		$id = $failure($this, str_repeat('ü', 4001));

		$this->service->process();

		self::assertSame(str_repeat('ü', 4000), $this->send($id)['last_error']);
	}

	/** The attempts after the first are information in the log, and the last ends the import. */
	public function testTheLastFailedAttemptEndsTheImport(): void {
		$id = $this->queue('Scans/receipt.pdf');
		$this->paperless->uploadException = new PaperlessUploadException('Paperless answered HTTP 502.', false, 502);
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::RETRY, 'attempts' => 1]);
		$this->logger->expects(self::once())->method('log')->with(LogLevel::INFO, self::anything(), self::callback(static fn (array $context): bool => $context['attempts'] === 2 && $context['minutes'] === 30));
		$this->service->process();

		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::RETRY, 'attempts' => SendService::MAX_ATTEMPTS - 1, 'retry_at' => 0]);
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('gave up sending {path}'), self::identicalTo(['path' => 'Scans/receipt.pdf', 'user' => self::SENDER, 'attempts' => SendService::MAX_ATTEMPTS, 'error' => 'Paperless answered HTTP 502.']));
		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_FAILED, $id, 'Scans/receipt.pdf', null, 'Paperless answered HTTP 502.');
	}

	/** A failure of one file alone, such as of its storage, leaves the other files of the round alone. */
	public function testAFailureOfOneFileLetsTheOthersGo(): void {
		$first = $this->queue('Scans/a.pdf');
		$this->queue('Scans/b.pdf');
		$this->paperless->uploadFailures['a.pdf'] = new RuntimeException('The storage is not available.');

		$this->service->process();

		self::assertSame(SendService::RETRY, $this->send($first)['status']);
		self::assertSame(['a.pdf', 'b.pdf'], $this->paperless->uploadAttempts);
	}

	/** @return array<string, array{\Closure(TestPaperlessClient): void}> */
	public static function failuresOfPaperless(): array {
		return [
			'the tags can\'t be listed' => [static function (TestPaperlessClient $paperless): void {
				$paperless->tagsException = new RuntimeException('Paperless answered HTTP 500.');
			}],
			'Paperless can\'t be reached' => [static function (TestPaperlessClient $paperless): void {
				$paperless->findException = new PaperlessRequestException('cURL error 7: Failed to connect to paperless.example.test');
			}],
		];
	}

	/** @param \Closure(TestPaperlessClient): void $failure */
	#[DataProvider('failuresOfPaperless')]
	public function testAFailureOfPaperlessHoldsBackTheOtherFiles(\Closure $failure): void {
		$this->configService->save(['inbox_tags' => 'Scanned', 'send_group' => 'scanners'] + self::validSettings());
		$first = $this->queue('Scans/a.pdf');
		$second = $this->queue('Scans/b.pdf');
		$failure($this->paperless);

		$this->service->process();

		self::assertSame(SendService::RETRY, $this->send($first)['status']);
		self::assertSame(SendService::QUEUED, $this->send($second)['status']);
	}

	/** A round follows the task of an earlier upload and uploads the files after it. */
	public function testARoundFollowsATaskAndUploadsTheFilesAfterIt(): void {
		$pending = $this->pending('Scans/a.pdf');
		$queued = $this->queue('Scans/b.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $pending));
		self::assertSame(['b.pdf'], $this->paperless->uploadAttempts);
		self::assertSame(SendService::PENDING, $this->send($queued)['status']);
	}

	/**
	 * A file that waits for its next attempt, or for the next round once the batch is full, leaves
	 * the round to the files after it, and the round follows the tasks of the earlier uploads all the same.
	 */
	public function testARoundGoesPastTheFilesThatWait(): void {
		$this->configService->save(['batch_size' => 1, 'send_group' => 'scanners'] + self::validSettings());
		$waiting = $this->queue('Scans/a.pdf');
		$this->state->saveSend(self::SENDER, $waiting, ['status' => SendService::RETRY, 'attempts' => 1, 'retry_at' => TestClock::START + 60]);
		$first = $this->queue('Scans/b.pdf');
		$second = $this->queue('Scans/c.pdf');
		$pending = $this->queue('Scans/d.pdf');
		$this->state->saveSend(self::SENDER, $pending, ['status' => SendService::PENDING, 'task_id' => 'task-9', 'submitted_at' => TestClock::START]);
		$this->paperless->tasks['task-9'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];

		$this->service->process();

		self::assertSame(['b.pdf'], $this->paperless->uploadAttempts);
		self::assertSame([SendService::RETRY, SendService::PENDING, SendService::QUEUED], [$this->send($waiting)['status'], $this->send($first)['status'], $this->send($second)['status']]);
		self::assertNull($this->state->findSend(self::SENDER, $pending), 'The import of the earlier upload ended.');
	}

	public function testARoundUploadsAtMostABatch(): void {
		$this->configService->save(['batch_size' => 1, 'send_group' => 'scanners'] + self::validSettings());
		$first = $this->queue('Scans/a.pdf');
		$second = $this->queue('Scans/b.pdf');

		$this->service->process();

		self::assertSame([SendService::PENDING, SendService::QUEUED], [$this->send($first)['status'], $this->send($second)['status']]);
	}

	public function testAnImportedFileNotifiesItsSenderWithItsDocument(): void {
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 123 created', 'documentId' => 123];

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 123);
	}

	/** The notification links to the address of Paperless in the browser, not to one that only the server knows (#446). */
	public function testTheNotificationLinksToTheAddressOfPaperlessInTheBrowser(): void {
		$this->configService->save(['send_group' => 'scanners', 'paperless_public_url' => 'https://paperless.example.com/'] + self::validSettings());
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 123 created', 'documentId' => 123];

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 123, url: 'https://paperless.example.com');
	}

	/** In per-user ownership, the document of a sent file becomes that of the user of Paperless of its sender. */
	public function testTheDocumentOfASentFileGetsTheUserOfPaperlessOfItsSender(): void {
		$this->usersOfNextcloud = ['paperless', 'alice'];
		$this->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
		$this->paperless->users = ['5' => 'alice'];
		$first = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 123 created', 'documentId' => 123];

		$this->service->process();

		self::assertSame([[123, 5]], $this->paperless->ownerChanges);
		self::assertNull($this->state->findSend(self::SENDER, $first));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $first, 'Scans/receipt.pdf', 123);
	}

	/** The round reads the users of Paperless once, for every document that gets its owner. */
	public function testARoundReadsTheUsersOfPaperlessOnce(): void {
		$this->usersOfNextcloud = ['paperless', 'alice'];
		$this->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
		$this->paperless->users = ['5' => 'alice'];
		$this->pending('Scans/a.pdf');
		$second = $this->queue('Scans/b.pdf');
		$this->state->saveSend(self::SENDER, $second, ['status' => SendService::PENDING, 'task_id' => 'task-2', 'submitted_at' => TestClock::START]);
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];
		$this->paperless->tasks['task-2'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 124];

		$this->service->process();

		self::assertSame([[123, 5], [124, 5]], $this->paperless->ownerChanges);
		self::assertSame(['users'], array_values(array_filter($this->paperless->listsRead, static fn (string $list): bool => $list === 'users')));
	}

	/** With one target user for every document, the document of a sent file keeps its owner, and the round reads no users of Paperless. */
	public function testTheDocumentOfASentFileKeepsItsOwnerWithOneTargetUser(): void {
		$this->usersOfNextcloud = ['paperless', 'alice'];
		$this->paperless->users = ['5' => 'alice'];
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];

		$this->service->process();

		self::assertSame([], $this->paperless->ownerChanges);
		self::assertNotContains('users', $this->paperless->listsRead);
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 123);
	}

	/** A sender without a user of Paperless leaves the document to the account of the app. */
	public function testTheDocumentOfASenderWithoutAUserOfPaperlessKeepsItsOwner(): void {
		$this->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
		$this->paperless->users = ['5' => 'bob'];
		$this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];

		$this->service->process();

		self::assertSame([], $this->paperless->ownerChanges);
	}

	/**
	 * While Paperless refuses the owner for a reason that may pass, the import stays pending, the log
	 * says so once, and the next round asks again, which ends the import once Paperless takes it.
	 */
	public function testAnOwnerThatPaperlessRefusesKeepsTheImportPending(): void {
		$id = $this->sentWithOwner();
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not make the user 5 the owner of the document 123: HTTP 503.', 503);
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('its owner'), self::identicalTo(['document' => 123, 'path' => 'Scans/receipt.pdf', 'user' => self::SENDER, 'error' => 'Paperless did not make the user 5 the owner of the document 123: HTTP 503.']));

		$this->service->process();
		$this->service->process();

		self::assertSame(SendService::PENDING, $this->send($id)['status']);
		self::assertSame('Paperless did not make the user 5 the owner of the document 123: HTTP 503.', $this->send($id)['last_error']);
		self::assertCount(2, $this->paperless->ownerChanges);
		self::assertSame([], $this->notifications);

		$this->paperless->ownerException = null;
		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 123);
	}

	/**
	 * A refusal of the owner that repeats for good, such as 403 for an account that may no longer
	 * change the document, ends the import at once: the document is in Paperless, so the sender
	 * hears that it is, with the reason why it keeps its owner, and may send the file again (#439).
	 */
	public function testAnOwnerThatPaperlessRefusesForGoodEndsTheImport(): void {
		$id = $this->sentWithOwner();
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not make the user 5 the owner of the document 123: HTTP 403: Insufficient permissions.', 403);
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('keeps the owner that Paperless gave it'), self::identicalTo(['document' => 123, 'path' => 'Scans/receipt.pdf', 'user' => self::SENDER, 'error' => 'Paperless did not make the user 5 the owner of the document 123: HTTP 403: Insufficient permissions.']));

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id), 'The file may be sent again.');
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 123, 'Paperless did not make the user 5 the owner of the document 123: HTTP 403: Insufficient permissions.');
	}

	/** A refusal that may pass but never does ends the import a day after the upload, as a task that never ends does (#439). */
	public function testAnOwnerThatPaperlessKeepsRefusingEndsTheImportADayAfterTheUpload(): void {
		$id = $this->sentWithOwner();
		$this->paperless->ownerException = new PaperlessOwnerException('Paperless did not make the user 5 the owner of the document 123: HTTP 503.', 503);

		$this->clock->advance(86399);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status']);

		$this->clock->advance(1);
		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 123, 'Paperless did not make the user 5 the owner of the document 123: HTTP 503.');
	}

	/** In per-user ownership, a file of the sender, whose upload created the document 123, which goes to the user 5 of Paperless. */
	private function sentWithOwner(): int {
		$this->usersOfNextcloud = ['paperless', 'alice'];
		$this->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
		$this->paperless->users = ['5' => 'alice'];
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => '', 'documentId' => 123];

		return $id;
	}

	/**
	 * A rule may send many files, so its owner doesn't hear of every import that worked, nor of a
	 * file that they deleted themselves before its upload; the log keeps them.
	 *
	 * @return array<string, array{\Closure(self, int): void, string}>
	 */
	public static function quietEnds(): array {
		return [
			'an import' => [static function (self $test): void {
				$test->paperless->tasks['task-1'] = ['status' => 'SUCCESS', 'message' => 'Success. New document id 123 created', 'documentId' => 123];
			}, NotificationPublisher::SUBJECT_SEND_IMPORTED],
			'a content that Paperless has' => [static function (self $test, int $id): void {
				$test->state->saveSend(self::SENDER, $id, ['status' => SendService::QUEUED]);
				$test->paperless->originals[hash('sha256', 'Synthetic content of Scans/receipt.pdf')] = 77;
			}, NotificationPublisher::SUBJECT_SEND_KNOWN],
			'a file that is gone' => [static function (self $test, int $id): void {
				$test->state->saveSend(self::SENDER, $id, ['status' => SendService::QUEUED]);
				$test->storage->byTheUser(static fn (TestStorage $files) => $files->delete(self::SENDER, 'Scans/receipt.pdf'));
			}, NotificationPublisher::SUBJECT_SEND_GONE],
		];
	}

	/** @param \Closure(self, int): void $end */
	#[DataProvider('quietEnds')]
	public function testTheOwnerOfAFileOfARuleHearsOfNoImportThatWorked(\Closure $end, string $subject): void {
		$id = $this->queueByRule('Scans/receipt.pdf', '');
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::PENDING, 'task_id' => 'task-1', 'submitted_at' => TestClock::START]);
		$end($this, $id);
		$this->logger->expects(self::once())->method('info')->with(
			'The import of {path} of {user}, which the rule {rule} of Flow sent to Paperless, ended: {subject}, document {document}.',
			self::callback(static fn (array $context): bool => $context['path'] === 'Scans/receipt.pdf' && $context['user'] === self::SENDER && $context['rule'] === 7 && $context['subject'] === $subject),
		);

		$this->service->process();

		self::assertNull($this->state->findSend(self::SENDER, $id));
		self::assertSame([], $this->notifications);
	}

	/** An import that Paperless refused or that failed needs its owner, whoever sent it. */
	public function testTheOwnerOfAFileOfARuleHearsOfAFailedImport(): void {
		$id = $this->queueByRule('Scans/notes.bin', '');
		$this->paperless->uploadFailures['notes.bin'] = new PaperlessUploadException('File type application/octet-stream not supported', true, 400);

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_REFUSED, $id, 'Scans/notes.bin', null, 'File type application/octet-stream not supported');
	}

	/** @return array<string, array{array{status: string, message: string}, string}> */
	public static function failedTasks(): array {
		return [
			'a failure with its reason' => [['status' => 'FAILURE', 'message' => 'Not consuming receipt.pdf: It is a duplicate of Receipt (#12).'], 'Not consuming receipt.pdf: It is a duplicate of Receipt (#12).'],
			'a cancelled task' => [['status' => 'REVOKED', 'message' => ''], 'Paperless cancelled the task before it finished (REVOKED), so it created no document.'],
		];
	}

	/** @param array{status: string, message: string} $task */
	#[DataProvider('failedTasks')]
	public function testAFailedImportNotifiesItsSenderWithTheReason(array $task, string $reason): void {
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = $task;

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_FAILED, $id, 'Scans/receipt.pdf', null, $reason);
	}

	/** Paperless may still create the document, so the file is not uploaded again. */
	public function testATaskThatIsNotFinishedADayAfterTheUploadEndsTheImport(): void {
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->tasks['task-1'] = ['status' => 'STARTED', 'message' => 'Consuming'];

		$this->clock->advance(86399);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status']);

		$this->clock->advance(1);
		$this->service->process();
		self::assertSame([], $this->paperless->uploadAttempts);
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_FAILED, $id, 'Scans/receipt.pdf', null, 'Paperless has not finished the import a day after the upload (STARTED: Consuming), so it may still create the document.');
	}

	/**
	 * A day after the upload, a document of Paperless with the content of the file ends the import as
	 * imported, whatever its task says: that it is still running, or nothing, as Paperless doesn't
	 * list it, doesn't show it to the account of the app, or fails to answer for it.
	 *
	 * @return array<string, array{array{status: string, message: string, listed?: bool}|\Throwable}>
	 */
	public static function tasksThatTellNothing(): array {
		return [
			'unfinished' => [['status' => 'STARTED', 'message' => 'Consuming']],
			'not listed' => [['status' => 'PENDING', 'message' => '', 'listed' => false]],
			'not shown' => [new PaperlessRequestException('HTTP 403', status: 403)],
			'not answered' => [new PaperlessRequestException('HTTP 500', status: 500)],
		];
	}

	/** @param array{status: string, message: string, listed?: bool}|\Throwable $task */
	#[DataProvider('tasksThatTellNothing')]
	public function testAnImportWhoseTaskTellsNothingEndsWithTheDocumentOfItsContent(array|\Throwable $task): void {
		$id = $this->sent('Scans/receipt.pdf', $task);
		$this->paperless->originals = [hash('sha256', 'Synthetic content of Scans/receipt.pdf') => 77];
		$this->clock->advance(86399);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status'], 'Its task has a day.');
		$this->clock->advance(1);

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 77);
		self::assertCount(1, $this->paperless->uploads);
	}

	/**
	 * A Paperless that answers every question but the one for the task, such as with an error of its
	 * own for a task that it can't read, would keep the file on its way for good: after a week, its
	 * sender hears of it, once Paperless has said that it has no document with the content.
	 */
	public function testAnImportWhoseTaskPaperlessNeverAnswersForEndsAfterAWeek(): void {
		$id = $this->sent('Scans/receipt.pdf', new PaperlessRequestException('Paperless answered with HTTP 500.', status: 500));
		$this->clock->advance(7 * 86400 - 1);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status'], 'Its task has a week.');
		$this->clock->advance(1);
		$this->paperless->findException = new RuntimeException('Paperless could not search its documents.');
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status'], 'A Paperless that is down ends no import, however long.');
		$this->paperless->findException = null;

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_FAILED, $id, 'Scans/receipt.pdf', null, 'Paperless has not said for a week how the import ended (Paperless answered with HTTP 500.), so look for the document there before you send the file again.');
		self::assertCount(1, $this->paperless->uploads);
	}

	/** Without such a document, an import that Paperless doesn't let the account of the app follow ends too, and its sender hears what to do; one that Paperless fails to answer for waits on. */
	public function testAnImportThatNobodyCanFollowEndsADayAfterTheUpload(): void {
		$id = $this->sent('Scans/receipt.pdf', new PaperlessRequestException('HTTP 500', status: 500));
		$this->clock->advance(86400);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status'], 'A Paperless that is down for a weekend ends no import.');
		$this->paperless->taskException = new PaperlessRequestException('HTTP 403', status: 403);
		$this->paperless->findException = new RuntimeException('Paperless could not search its documents.');
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status'], 'Only once Paperless answered the search.');
		$this->paperless->findException = null;

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_UNFOLLOWED, $id, 'Scans/receipt.pdf');
	}

	/** In per-user ownership, the document that the content finds is the sender's own upload, which gets its owner; it waits while Paperless refuses that for a while. */
	public function testTheDocumentOfTheContentGetsItsOwner(): void {
		$this->perUser();
		$id = $this->sent('Scans/receipt.pdf', new PaperlessRequestException('HTTP 403', status: 403));
		$this->paperless->originals = [hash('sha256', 'Synthetic content of Scans/receipt.pdf') => 77];
		$this->paperless->documents = [['id' => 77, 'owner' => 9]];
		$this->paperless->ownerException = new PaperlessOwnerException('HTTP 503', 503);
		$this->clock->advance(86400);
		$this->service->process();
		self::assertSame(SendService::PENDING, $this->send($id)['status']);
		$this->paperless->ownerException = null;

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_IMPORTED, $id, 'Scans/receipt.pdf', 77);
		self::assertSame([77, 5], $this->paperless->ownerChanges[1]);
	}

	/**
	 * A second file with the content of one that Paperless still imports waits, whoever sent the
	 * first, from Files or through the inbox, and ends with its document; so no content goes up twice.
	 */
	public function testAFileWithAContentOnItsWayWaitsForTheFirst(): void {
		$content = 'Synthetic content of Scans/receipt.pdf';
		$this->state->saveImport(TestStateRepository::OWNER, 'Inbox/receipt.pdf', ['status' => 'pending', 'submitted_at' => TestClock::START, 'task_id' => 'task-9', 'sha256' => hash('sha256', $content)]);
		$id = $this->queue('Scans/receipt.pdf');
		$first = $this->queue('Scans/letter.pdf');
		$this->storage->filesOfOthers[self::SENDER]['Scans/copy.pdf'] = 'Synthetic content of Scans/letter.pdf';
		$copy = $this->storage->fileId('Scans/copy.pdf', self::SENDER);
		$this->state->saveSend(self::SENDER, $copy, ['path' => 'Scans/copy.pdf', 'status' => SendService::QUEUED]);

		$this->service->process();

		self::assertSame(['letter.pdf'], array_keys($this->paperless->uploads));
		self::assertSame([SendService::RETRY, SendService::PENDING, SendService::RETRY], [$this->send($id)['status'], $this->send($first)['status'], $this->send($copy)['status']]);
		self::assertSame('Paperless still imports another file with the same content.', $this->send($id)['last_error']);
		$this->clock->advance(ImportExecutor::RETRY_DELAY);
		$this->paperless->originals = [hash('sha256', $content) => 77];
		$this->service->process();
		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_KNOWN, $id, 'Scans/receipt.pdf', 77);
		self::assertCount(1, $this->paperless->uploads);
	}

	/** In per-user ownership, the same content of another user is a document of its own, so it doesn't wait for theirs. */
	public function testAContentOfAnotherUserHoldsNoFileUpInPerUserOwnership(): void {
		$this->perUser();
		$this->state->saveSend('bob', 99, ['path' => 'receipt.pdf', 'status' => SendService::PENDING, 'task_id' => 'task-9', 'submitted_at' => TestClock::START, 'sha256' => hash('sha256', 'Synthetic content of Scans/receipt.pdf')]);
		$id = $this->queue('Scans/receipt.pdf');

		$this->service->process();

		self::assertSame(SendService::PENDING, $this->send($id)['status']);
	}

	public function testATaskWithoutAMessageNamesItsStatus(): void {
		$id = $this->pending('Scans/receipt.pdf');
		$this->clock->advance(86400);

		$this->service->process();

		$this->assertNotified(NotificationPublisher::SUBJECT_SEND_FAILED, $id, 'Scans/receipt.pdf', null, 'Paperless has not finished the import a day after the upload (PENDING), so it may still create the document.');
	}

	/** While Paperless can't answer, the task waits, and the log tells of each new error once. */
	public function testATaskThatPaperlessCannotReportWaits(): void {
		$id = $this->pending('Scans/receipt.pdf');
		$this->paperless->taskException = new PaperlessRequestException('cURL error 7: Failed to connect to paperless.example.test');
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('could not check the import of {path}'), self::callback(
			static fn (array $context): bool => $context === ['path' => 'Scans/receipt.pdf', 'user' => self::SENDER, 'error' => 'cURL error 7: Failed to connect to paperless.example.test'],
		));

		$this->service->process();
		$this->service->process();

		self::assertSame(['status' => SendService::PENDING, 'last_error' => 'cURL error 7: Failed to connect to paperless.example.test'], array_intersect_key($this->send($id), ['status' => 0, 'last_error' => 0]));
		self::assertSame([], $this->notifications);
	}

	/**
	 * A Paperless that leaves the question for a task without an answer holds the job for a minute,
	 * so the round ends there, and the tasks and files after it wait for the next one; one that
	 * answers with an error at once holds up nothing else.
	 */
	public function testAPaperlessThatHangsLeavesTheRestForTheNextRound(): void {
		foreach (['a', 'b'] as $name) {
			$id = $this->queue("Scans/{$name}.pdf");
			$this->state->saveSend(self::SENDER, $id, ['status' => SendService::PENDING, 'task_id' => "task-{$name}", 'submitted_at' => TestClock::START]);
		}
		$this->queue('Scans/c.pdf');
		$seconds = 60;
		$asked = [];
		$paperless = $this->createStub(PaperlessClientInterface::class);
		$paperless->method('taskStatus')->willReturnCallback(function (string $taskId) use (&$seconds, &$asked): never {
			$asked[] = $taskId;
			$this->clock->advance($seconds);
			throw new PaperlessRequestException('cURL error 28: Operation timed out');
		});
		$paperless->method('uploadDocument')->willReturnCallback(static function ($source, string $name) use (&$asked): string {
			$asked[] = $name;

			return 'task-c';
		});
		$clients = $this->createStub(PaperlessClientFactoryInterface::class);
		$clients->method('connect')->willReturn($paperless);
		$publisher = $this->notificationPublisher($this->statusService($this->clock), $this->storage, $this->clock, $this->createStub(LoggerInterface::class));
		$service = new SendService($this->configService, $clients, $this->state, $this->storage, $publisher, $this->clock, $this->logger, $this->ownerMapping());

		$service->process();
		self::assertSame(['task-a'], $asked);

		$asked = [];
		$seconds = 1;
		$service->process();
		self::assertSame(['task-a', 'task-b', 'c.pdf'], $asked);
	}

	/**
	 * Per-user ownership, with alice as the user 5 of Paperless, bob as the user 4, and the account
	 * of the app, the user 9, which Nextcloud doesn't know.
	 */
	private function perUser(): void {
		$this->usersOfNextcloud = ['paperless', 'alice', 'bob'];
		$this->configService->save(['send_group' => 'scanners', 'ownership' => 'per-user'] + self::validSettings());
		$this->paperless->users = ['5' => 'alice', '4' => 'bob', '9' => 'paperless-sync'];
		$this->paperless->accountId = 9;
	}

	/** A file of the sender, queued as a click queues it, and its ID. */
	private function queue(string $path, string $folder = ''): int {
		$this->storage->filesOfOthers[self::SENDER][$path] = 'Synthetic content of ' . $path;
		$id = $this->storage->fileId($path, self::SENDER);
		$this->state->saveSend(self::SENDER, $id, ['path' => $path, 'folder' => $folder, 'status' => SendService::QUEUED]);

		return $id;
	}

	/** A file that the rule 7 of Flow queued, with the names of its tags. */
	private function queueByRule(string $path, string $tags): int {
		$id = $this->queue($path);
		$this->state->saveSend(self::SENDER, $id, ['tags' => $tags, 'rule_id' => 7]);

		return $id;
	}

	/**
	 * A file that a round sent to Paperless, whose task then tells $task.
	 *
	 * @param array{status: string, message: string, listed?: bool}|\Throwable $task
	 */
	private function sent(string $path, array|\Throwable $task): int {
		$id = $this->queue($path);
		$this->service->process();
		if ($task instanceof \Throwable) {
			$this->paperless->taskException = $task;
		} else {
			$this->paperless->tasks['task-1'] = $task;
		}

		return $id;
	}

	/** A file whose upload is the task task-1 of Paperless. */
	private function pending(string $path): int {
		$id = $this->queue($path);
		$this->state->saveSend(self::SENDER, $id, ['status' => SendService::PENDING, 'task_id' => 'task-1', 'submitted_at' => TestClock::START]);

		return $id;
	}

	/**
	 * The record of the sender's upload of the file at $path, with its synthetic content.
	 *
	 * @return array<string, int|string|null>
	 */
	private function record(string $path): array {
		$record = $this->state->findUploads(self::SENDER, hash('sha256', 'Synthetic content of ' . $path))[0] ?? null;
		self::assertNotNull($record, "The upload of {$path} has no record.");

		return $record;
	}

	/** @return array<string, int|string|null> */
	private function send(int $id): array {
		$send = $this->state->findSend(self::SENDER, $id);
		self::assertNotNull($send, "The file {$id} is no longer sent.");

		return $send;
	}

	private function assertNotified(string $subject, int $id, string $path, ?int $document = null, string $reason = '', string $url = 'https://paperless.example.test'): void {
		self::assertCount(1, $this->notifications);
		$notification = $this->notifications[0];
		self::assertInstanceOf(TestNotification::class, $notification);
		self::assertSame([self::SENDER, $subject, NotificationPublisher::OBJECT_SEND, (string)$id], [$notification->getUser(), $notification->getSubject(), $notification->getObjectType(), $notification->getObjectId()]);
		self::assertSame([
			'file' => ['id' => $id, 'path' => $path],
			'document' => $document,
			'url' => $url,
			'reason' => $reason,
		], $notification->getSubjectParameters());
	}
}
