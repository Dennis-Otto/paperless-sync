<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\DocumentMatch;
use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Service\PaperlessClientInterface;
use OCA\PaperlessSync\Service\UploadSettlement;
use OCA\PaperlessSync\Tests\Doubles\TestClock;
use OCA\PaperlessSync\Tests\Doubles\TestStateRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The records of the uploads of alice and bob while Paperless leaves some of the questions of a run
 * without an answer; PerUserOwnershipTest has how the runs settle them. The users of Paperless are
 * alice, bob and the account of the app, which owns every new document.
 */
final class UploadSettlementTest extends TestCase {
	private const ALICE = 1;
	private const BOB = 2;
	private const ACCOUNT = 9;

	private TestClock $clock;
	private TestStateRepository $state;
	/** @var array<string, array{status: string, message: string, documentId: int|null, listed: bool}|\Throwable> the answer for each task */
	private array $tasks = [];
	/** @var array<string, int> the seconds that Paperless takes for the question for a task */
	private array $delays = [];
	/** @var array<int, \Throwable> the failure of the change of the owner of a document */
	private array $ownerFailures = [];
	/** The seconds that a failed change of an owner takes. */
	private int $ownerDelay = 0;
	/** @var array<string, int> the document with a content, by its SHA-256 */
	private array $documents = [];
	/** @var list<string> the tasks that the run asked Paperless for */
	private array $asked = [];
	/** @var list<array{int, int}> the owners that the run gave documents */
	private array $given = [];
	private int $signsOfLife = 0;

	protected function setUp(): void {
		$this->clock = new TestClock();
		$this->state = new TestStateRepository();
	}

	/**
	 * A Paperless that hangs would keep the run for a minute with each upload: after the first
	 * question without an answer, the others wait for the next run, which the report says once, and
	 * the documents of the account stay where they are. Each record gives a sign of life.
	 */
	public function testAPaperlessThatHangsLeavesTheOtherRecordsForTheNextRun(): void {
		foreach (['a', 'b', 'c'] as $name) {
			$this->record('alice', $name, "task-{$name}");
			$this->tasks["task-{$name}"] = new RuntimeException('Operation timed out');
			$this->delays["task-{$name}"] = 60;
		}

		[$hold, $report] = $this->settle();

		self::assertTrue($hold);
		self::assertSame(['task-a'], $this->asked);
		self::assertSame(['Import Inbox/a.pdf: Operation timed out'], $report->errorMessages);
		self::assertCount(3, $this->state->uploads);
		self::assertSame(3, $this->signsOfLife);
	}

	/** A Paperless that answers with an error fails that record alone, so that a task with a lasting error holds up no other. */
	public function testATaskThatPaperlessAnswersWithAnErrorHoldsUpNoOther(): void {
		$this->record('alice', 'a', 'task-a');
		$this->record('bob', 'b', 'task-b');
		$this->tasks['task-a'] = new RuntimeException('HTTP 500');
		$this->tasks['task-b'] = self::created(78);

		[$hold] = $this->settle([$this->document(78)]);

		self::assertTrue($hold);
		self::assertSame(['task-a', 'task-b'], $this->asked);
		self::assertSame([[78, self::BOB]], $this->given);
	}

	/** The records that Paperless answered for before it hung get their owners, until a change of an owner hangs as well. */
	public function testARecordThatPaperlessAnsweredForGetsItsOwnerBeforeItHung(): void {
		foreach (['a' => 77, 'b' => 78, 'c' => 79] as $name => $document) {
			$this->record('alice', $name, "task-{$name}");
			$this->tasks["task-{$name}"] = self::created($document);
		}
		$this->record('bob', 'd', 'task-d');
		$this->tasks['task-d'] = new RuntimeException('Operation timed out');
		$this->delays['task-d'] = 60;
		$this->ownerFailures[78] = new RuntimeException('Operation timed out');
		$this->ownerDelay = 60;

		[$hold, $report] = $this->settle([$this->document(77), $this->document(78), $this->document(79)]);

		self::assertTrue($hold);
		self::assertSame([[77, self::ALICE]], $this->given, 'P79 waits for the next run.');
		self::assertSame(['Import Inbox/d.pdf: Operation timed out', 'Import Inbox/b.pdf: Operation timed out'], $report->errorMessages);
		self::assertSame(['task-b', 'task-c', 'task-d'], array_column($this->state->uploads, 'task_id'));
	}

	/**
	 * Alice's upload got no answer, and a document has its content. While Paperless doesn't answer for
	 * bob's upload of the same content, the document may be his, so alice doesn't get it; once
	 * Paperless names it as his, he does.
	 */
	public function testADocumentWaitsWhilePaperlessDoesNotAnswerForAnotherUsersUploadOfItsContent(): void {
		$this->record('alice', 'same', '');
		$this->record('bob', 'same', 'task-b');
		$this->documents[hash('sha256', 'same')] = 77;
		$this->tasks['task-b'] = new RuntimeException('HTTP 500');

		[$hold] = $this->settle([$this->document(77)]);

		self::assertTrue($hold);
		self::assertSame([], $this->given);
		$this->tasks['task-b'] = self::created(77);

		$this->settle([$this->document(77)]);

		self::assertSame([[77, self::BOB]], $this->given);
	}

	/** @return array{status: string, message: string, documentId: int|null, listed: bool} */
	private static function created(int $document): array {
		return ['status' => 'SUCCESS', 'message' => '', 'documentId' => $document, 'listed' => true];
	}

	/** @return array<string, mixed> a document that the account of the app owns */
	private function document(int $id): array {
		return ['id' => $id, 'owner' => self::ACCOUNT];
	}

	private function record(string $user, string $content, string $taskId): void {
		$this->state->saveUpload($user, hash('sha256', $content), $taskId, [
			'source' => 'inbox',
			'path' => "Inbox/{$content}.pdf",
			'md5' => hash('md5', $content),
			'known_id' => 1,
			'last_attempt_at' => TestClock::START,
			'created_at' => TestClock::START,
		]);
	}

	/**
	 * @param list<array<string, mixed>> $documents
	 * @return array{bool, SyncReport}
	 */
	private function settle(array $documents = []): array {
		$paperless = $this->createStub(PaperlessClientInterface::class);
		$paperless->method('accountId')->willReturn(self::ACCOUNT);
		$paperless->method('taskStatus')->willReturnCallback(function (string $taskId): array {
			$this->asked[] = $taskId;
			$this->clock->advance($this->delays[$taskId] ?? 0);
			$answer = $this->tasks[$taskId];

			return $answer instanceof \Throwable ? throw $answer : $answer;
		});
		$paperless->method('setOwner')->willReturnCallback(function (int $document, int $owner): void {
			if (isset($this->ownerFailures[$document])) {
				$this->clock->advance($this->ownerDelay);
				throw $this->ownerFailures[$document];
			}
			$this->given[] = [$document, $owner];
		});
		$paperless->method('findDocument')->willReturnCallback(fn (DocumentFingerprint $content): ?DocumentMatch => isset($this->documents[$content->sha256]) ? new DocumentMatch($this->documents[$content->sha256], true) : null);
		$route = static fn (int $id, string $name): array => ['id' => $id, 'name' => $name, 'user' => $name, 'reason' => Owners::NAME, 'detail' => ''];
		$owners = new Owners('paperless', [self::ALICE => $route(self::ALICE, 'alice'), self::BOB => $route(self::BOB, 'bob')]);
		$report = new SyncReport(false);
		$settlement = new UploadSettlement($paperless, $this->state, $owners, $this->createStub(LoggerInterface::class), $this->clock, function (): void {
			++$this->signsOfLife;
		}, false);

		return [$settlement->settle($report, [], $documents), $report];
	}
}
