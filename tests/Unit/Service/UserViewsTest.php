<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\ConnectionCheck;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Service\AccountPermissions;
use OCA\PaperlessSync\Service\ConnectionChecklist;
use OCA\PaperlessSync\Service\PaperlessRequestException;
use OCA\PaperlessSync\Service\PathTemplateService;
use OCA\PaperlessSync\Service\TagShares;
use OCA\PaperlessSync\Service\UnsavedSettingException;
use OCA\PaperlessSync\Service\UserTags;
use OCA\PaperlessSync\Tests\Doubles\LookedUpDocuments;
use OCP\IGroupManager;
use OCP\Share\IManager;
use OCP\Teams\ITeamManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A saved view of Paperless for one user, in their line of "Tags that a user may see": the target
 * user keeps the complete archive, and alice, an accountant, gets the documents of the view Taxes,
 * and never one that neither a view nor a tag of hers gives her.
 */
#[AllowMockObjectsWithoutExpectations]
final class UserViewsTest extends TestCase {
	use LookedUpDocuments;

	private const LETTERS = ['Paperless/Archive/Letter [P1].pdf', 'Paperless/Archive/Letter [P2].pdf', 'Paperless/Archive/Letter [P3].pdf'];
	private const PRIVATE = 5;
	private const HOUSEHOLD = 6;

	/** The documents of the view reach her, beside the complete archive of the target user, and follow the view. */
	public function testAUserGetsTheDocumentsOfAViewBesideTheCompleteArchive(): void {
		$this->accountant([1, 3]);

		$report = $this->service->run();

		self::assertSame([self::LETTERS[0], self::LETTERS[2]], $this->hers());
		self::assertSame(self::LETTERS, $this->sorted(array_keys($this->storage->files)));
		self::assertSame([3, 2], [$report->users['paperless']['exported'], $report->users['alice']['exported']]);
		self::assertSame([], $report->errorMessages);

		$this->paperless->viewed[3] = [2, 3];
		$report = $this->service->run();
		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->hers());
		self::assertSame(['[alice] EXPORT P2: ' . self::LETTERS[1], '[alice] REMOVE REASSIGNED P1: ' . self::LETTERS[0]], $report->actions);
		self::assertCount(3, $this->storage->files, 'The target user keeps every document.');
	}

	/** A line may name tags and views, and each of them gives her its documents. */
	public function testTheTagsAndTheViewsOfALineAddUp(): void {
		$this->accountant([1], 'Household, view:3, VIEW:4');
		$this->paperless->savedViews[4] = new SavedView(4, 'Contracts');
		$this->paperless->viewed[4] = [2];
		$this->document(4, ['tags' => [self::HOUSEHOLD]]);
		$this->document(5);

		$this->service->run();

		self::assertSame('alice = Household, view:3, view:4', $this->configService->get()->userTags);
		self::assertSame([self::LETTERS[0], self::LETTERS[1], 'Paperless/Archive/Letter [P4].pdf'], $this->hers());
	}

	/** An excluded tag and the inbox of Paperless keep a document from everyone, whatever a view shows, and take a copy away also while the view shows nothing. */
	public function testWhatKeepsADocumentOutOfTheArchiveWinsOverHerView(): void {
		$this->accountant([1, 2, 3]);
		$this->service->run();
		self::assertCount(3, $this->hers());
		$this->configService->save(['excluded_tags' => 'Private']);
		$this->paperless->documents[0]['tags'] = [self::PRIVATE];
		$this->paperless->viewed[3] = [];

		$this->service->run();

		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->hers());
	}

	/** @return array<string, array{\Closure(self): void, string, int}> how an answer of Paperless leaves out documents that the view may show, why the copies stay, and how many do */
	public static function unsureAnswers(): array {
		return [
			'an empty view' => [static function (self $test): void {
				$test->paperless->viewed[3] = [];
			}, 'empty', 2],
			'an incomplete list' => [static function (self $test): void {
				$test->paperless->viewed[3] = [1];
				$test->paperless->viewedListed = 2;
			}, 'incomplete', 1],
			'a search whose index lost the document' => [static function (self $test): void {
				$test->paperless->viewed[3] = [1, 2];
				$test->paperless->unindexed = [2];
			}, 'search', 1],
		];
	}

	/**
	 * Her copies stay while the answer about her view isn't sure, as those of an archive that mirrors a
	 * view, and her report says why; the archive of the target user goes on meanwhile.
	 *
	 * @param \Closure(self): void $change
	 */
	#[DataProvider('unsureAnswers')]
	public function testAnUnsureAnswerTakesNothingFromHer(\Closure $change, string $reason, int $count): void {
		$this->accountant([1, 2], rules: [[20, 'rent']]);
		$this->service->run();
		$change($this);
		$this->document(4);

		foreach ([true, false] as $dryRun) {
			$report = $this->service->run($dryRun);
			$notices = array_values(array_filter($report->entries, static fn (array $entry): bool => $entry['type'] === SyncReport::TYPE_VIEW_COPIES_STAY));
			self::assertSame([['type' => SyncReport::TYPE_VIEW_COPIES_STAY, 'values' => ['name' => 'Taxes', 'count' => $count, 'reason' => $reason], 'user' => 'alice']], $notices);
		}

		self::assertSame([self::LETTERS[0], self::LETTERS[1]], $this->hers());
		self::assertCount(4, $this->storage->files);
	}

	/** When Paperless fails as the run asks whether the answer is sure, every copy of hers stays, and the run goes on with an error. */
	public function testAFailureOfTheQuestionTakesNothingFromHer(): void {
		$this->accountant([1, 2], rules: [[20, 'rent']]);
		$this->service->run();
		$this->paperless->viewed[3] = [1];
		$this->paperless->searchableException = new PaperlessRequestException('HTTP 500', status: 500);

		$report = $this->service->run();

		self::assertSame(['[alice] Archive of alice: HTTP 500'], $report->errorMessages);
		self::assertSame([self::LETTERS[0], self::LETTERS[1]], $this->hers());
	}

	/** @return array<string, array{\Closure(self): void, string}> what someone does in Paperless, and why the runs can't follow the view */
	public static function stops(): array {
		return [
			'the view is deleted' => [static function (self $test): void {
				$test->paperless->savedViews = [];
			}, 'Paperless does not show the account of the app the saved view Taxes, whose documents'],
			'the tag of the view is deleted' => [static function (self $test): void {
				unset($test->paperless->tagInfo['names']['6']);
			}, 'The saved view Taxes filters by a tag,'],
			'the view gets a rule that the app does not know' => [static function (self $test): void {
				$test->paperless->savedViews[3] = new SavedView(3, 'Taxes', [['type' => 99, 'value' => '1']]);
			}, 'The saved view Taxes has a filter that Paperless Sync does not know'],
			'the account loses the permission' => [static function (self $test): void {
				$test->paperless->savedViewsException = new PaperlessRequestException('HTTP 403', null, 403);
			}, 'Paperless did not show the saved view that the archive mirrors;'],
			'Paperless fails for the view alone' => [static function (self $test): void {
				$test->paperless->savedViewsException = new PaperlessRequestException('HTTP 500', status: 500);
			}, 'HTTP 500'],
		];
	}

	/**
	 * A view that the run can't follow holds her archive alone: her copies stay, she gets nothing new,
	 * and every other archive goes on, in a scheduled run and in that of one document.
	 *
	 * @param \Closure(self): void $change
	 */
	#[DataProvider('stops')]
	public function testAViewThatIsNotClearHoldsHerArchiveAlone(\Closure $change, string $reason): void {
		$this->accountant([1], rules: [[6, '6']]);
		$this->service->run();
		$change($this);
		$this->paperless->viewed[3] = [2, 4];
		$this->document(4);

		$report = $this->service->run();
		$single = $this->service->syncDocument(2);

		self::assertStringContainsString("Archive of alice: {$reason}", $report->errorMessages[0]);
		self::assertStringContainsString("Archive of alice: {$reason}", $single->errorMessages[0]);
		self::assertSame('user_tags', $report->errorRecords[0]->parameters[1]->setting ?? '');
		self::assertSame([self::LETTERS[0]], $this->hers());
		self::assertCount(4, $this->storage->files, 'The target user gets the new document.');
	}

	/** Another token may reach another Paperless, whose view with the ID is another one: she gets none of its documents until someone saves the settings with it. */
	public function testTheViewOfAnotherPaperlessGivesHerNothing(): void {
		$this->accountant([1]);
		$this->service->run();
		self::assertSame([3 => ['id' => 3, 'name' => 'Taxes', 'other' => false]], $this->configService->knownUserViews());
		$this->configService->save([], 'another-token');
		$this->paperless->savedViews[3] = new SavedView(3, 'Diary');
		$this->paperless->viewed[3] = [2, 3];

		$report = $this->service->run();

		self::assertStringContainsString('Archive of alice: The connection to Paperless changed since the saved view Taxes was chosen, and the view with its ID is Diary there', $report->errorMessages[0]);
		self::assertSame([self::LETTERS[0]], $this->hers());

		$this->configService->save(['user_tags' => 'alice = view:3']);
		$this->service->run();
		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->hers());
	}

	/** The same view under a new token goes on, with its new name, which the settings keep, and a dry-run keeps nothing. */
	public function testARenamedViewGoesOn(): void {
		$this->accountant([1]);
		$this->service->run();
		$this->paperless->savedViews[3] = new SavedView(3, 'Taxes 2026');

		$this->service->run(true);
		self::assertSame('Taxes', $this->configService->knownUserViews()[3]['name']);
		self::assertSame([], $this->service->run()->actions);
		self::assertSame('Taxes 2026', $this->configService->knownUserViews()[3]['name']);

		$this->configService->save(['user_tags' => '']);
		self::assertSame([], $this->configService->knownUserViews(), 'Without the line, the app keeps nothing of the view.');
		$this->configService->keepUserViews([3 => new SavedView(3, 'Taxes')]);
		self::assertSame([], $this->configService->knownUserViews(), 'Nor does a run that read the line before.');
	}

	/** Once her line is gone, the next run takes every copy of hers, into her trash bin. */
	public function testHerCopiesGoWithHerLine(): void {
		$this->accountant([1, 2]);
		$this->service->run();
		$this->configService->save(['user_tags' => '']);

		$this->service->run();

		self::assertSame([], $this->hers());
		self::assertCount(3, $this->storage->files);
	}

	/** The run of one document, which a webhook asks for, brings it to her and takes it again as a scheduled run does. */
	public function testTheRunOfOneDocumentFollowsHerView(): void {
		$this->accountant([1]);

		$this->service->syncDocument(1);
		$this->service->syncDocument(2);
		self::assertSame([self::LETTERS[0]], $this->hers());

		$this->paperless->viewed[3] = [];
		$this->service->syncDocument(1);
		self::assertSame([self::LETTERS[0]], $this->hers(), 'An empty view takes nothing.');

		$this->paperless->viewed[3] = [2];
		$this->service->syncDocument(1);
		self::assertSame([], $this->hers());
	}

	/** In per-user ownership, her view decides also for the documents that she owns; one that it doesn't show goes to the target user, and waits while the run can't follow the view. */
	public function testHerViewDecidesForHerOwnDocumentsAsWell(): void {
		$this->accountant([1], settings: ['ownership' => 'per-user']);
		$this->paperless->documents[0]['owner'] = 2;
		$this->paperless->documents[1]['owner'] = 1;

		$this->service->run();
		self::assertSame([self::LETTERS[0]], $this->hers());
		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->sorted(array_keys($this->storage->files)));

		$this->paperless->savedViews = [];
		$this->document(4, ['owner' => 1]);
		$this->service->run();
		self::assertCount(2, $this->storage->files, 'Whether it is hers is unknown, so it waits.');
	}

	/** Only a name of the form view:3 is a view; a tag that gets such a name in Paperless doesn't become one. */
	public function testATagNeverBecomesAView(): void {
		self::assertSame([3, 3, null, null, null, null], array_map(UserTags::viewOf(...), ['view:3', ' View:3 ', 'view:0', 'view:', 'view:3 a', 'Taxes']));
		$this->accountant([1], 'Household');
		$this->document(4, ['tags' => [self::HOUSEHOLD]]);
		$this->service->run();
		$this->paperless->tagInfo['names'][(string)self::HOUSEHOLD] = 'view:3';

		$this->service->run();

		self::assertSame('alice = Household', $this->configService->get()->userTags);
		self::assertSame(['Paperless/Archive/Letter [P4].pdf'], $this->hers());
	}

	/** Which user gets a view decides which archives a run reaches, so a dry-run asks for a save first, as for the tags. */
	public function testADryRunTakesNoUnsavedView(): void {
		$this->accountant([1]);
		$this->configService->validateForDryRun(['user_tags' => 'ALICE=VIEW:3']);

		$this->expectException(UnsavedSettingException::class);
		$this->configService->validateForDryRun(['user_tags' => 'alice = view:4']);
	}

	/** The checklist names each view with its number of documents, or why the runs leave an archive as it is; the save keeps the names that it read. */
	public function testTheChecklistReadsTheViewsOfUsers(): void {
		$this->accountant([1, 2]);
		$checklist = new ConnectionChecklist($this->paperless, $this->storage, $this->ownerMapping(), new TagShares($this->createStub(IManager::class), $this->createStub(IGroupManager::class), $this->createStub(ITeamManager::class)));
		$lines = function () use ($checklist): array {
			$checks = $checklist->checks($this->configService->get(), 'token', knownUserViews: $this->configService->knownUserViews());

			return array_values(array_map(
				static fn (ConnectionCheck $check): array => [$check->status, $check->message, $check->setting],
				array_filter($checks, static fn (ConnectionCheck $check): bool => $check->id === ConnectionCheck::USER_TAGS),
			));
		};

		self::assertSame([[ConnectionCheck::PASSED, 'Documents in the saved view %1$s: %2$s', '']], $lines(), 'Without tags, there is no line about them.');
		self::assertSame('Taxes', $checklist->listedUserViews[3]->name);
		$this->configService->save([], listedUserViews: $checklist->listedUserViews);
		self::assertSame('Taxes', $this->configService->knownUserViews()[3]['name']);

		$this->paperless->savedViews = [];
		self::assertSame([[ConnectionCheck::WARNING, 'Archive of %1$s: %2$s', 'user_tags']], $lines());
		self::assertSame([], $checklist->listedUserViews);

		$this->configService->save(['export_enabled' => false]);
		self::assertSame([], $lines(), 'Without the archive, no view matters.');
	}

	/** The account of the app needs to see the saved views once a user may see one. */
	public function testAViewOfAUserNeedsItsPermission(): void {
		$this->accountant([1], 'Household');
		$permissions = new AccountPermissions(new PathTemplateService());
		self::assertNotContains(AccountPermissions::VIEW_SAVED_VIEW, $permissions->of($this->configService->get()));

		$this->configService->save(['user_tags' => 'alice = view:3']);
		self::assertContains(AccountPermissions::VIEW_SAVED_VIEW, $permissions->of($this->configService->get()));
	}

	/**
	 * An archive of the documents P1 to P3, in which alice has the line $line, and the view Taxes.
	 *
	 * @param list<int> $shown
	 * @param list<array{int, string}> $rules
	 * @param array<string, bool|int|string> $settings
	 */
	private function accountant(array $shown, string $line = 'view:3', array $rules = [], array $settings = []): void {
		$this->connect($settings + ['user_tags' => "alice = {$line}"]);
		foreach ([1, 2, 3] as $id) {
			$this->document($id);
		}
		$this->paperless->savedViews = [3 => new SavedView(3, 'Taxes', array_map(static fn (array $rule): array => ['type' => $rule[0], 'value' => $rule[1]], $rules))];
		$this->paperless->viewed = [3 => $shown];
	}

	/** @return list<string> the copies in the files of alice */
	private function hers(): array {
		return $this->sorted(array_keys($this->storage->filesOfOthers['alice'] ?? []));
	}

	/**
	 * @param array<array-key, string> $values
	 * @return list<string>
	 */
	private function sorted(array $values): array {
		sort($values);

		return $values;
	}
}
