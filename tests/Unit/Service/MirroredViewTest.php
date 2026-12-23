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
use OCA\PaperlessSync\Service\ConnectionChecklist;
use OCA\PaperlessSync\Service\InvalidSettingException;
use OCA\PaperlessSync\Service\PaperlessRequestException;
use OCA\PaperlessSync\Service\RunException;
use OCA\PaperlessSync\Service\TagShares;
use OCA\PaperlessSync\Tests\Doubles\LookedUpDocuments;
use OCP\IGroupManager;
use OCP\Share\IManager;
use OCP\Teams\ITeamManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The runs of an archive that mirrors a saved view of Paperless: what they bring, what they remove, and what they leave alone when the answer of Paperless isn't sure. */
#[AllowMockObjectsWithoutExpectations]
final class MirroredViewTest extends TestCase {
	use LookedUpDocuments;

	private const LETTERS = ['Paperless/Archive/Letter [P1].pdf', 'Paperless/Archive/Letter [P2].pdf', 'Paperless/Archive/Letter [P3].pdf'];

	/** The archive holds what Paperless shows in the view, and follows it when documents enter and leave it. */
	public function testTheArchiveHoldsTheDocumentsOfTheView(): void {
		$this->mirror([[6, '6']], [1, 3]);

		$first = $this->service->run();

		self::assertSame([self::LETTERS[0], self::LETTERS[2]], $this->copies());
		self::assertSame([2, 1], [$first->exported, $first->skipped]);
		self::assertSame([], $this->paperless->searchesAsked, 'A view that filters asks no search index.');

		$this->paperless->viewed[3] = [2, 3];
		$second = $this->service->run();

		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->copies());
		self::assertSame([1, 1], [$second->exported, $second->removedExcluded]);
	}

	/** An excluded tag, the inbox of Paperless and the tags to mirror still leave a document of the view out. */
	public function testEveryOtherSettingWinsOverTheView(): void {
		$this->mirror([[6, '6']], [1, 2, 3], ['excluded_tags' => 'Private']);
		$this->paperless->documents[0]['tags'] = [5, 6];
		$this->paperless->documents[1]['tags'] = [7, 6];
		$this->paperless->documents[2]['tags'] = [6];

		$this->service->run();
		self::assertSame([self::LETTERS[2]], $this->copies());

		$this->configService->save(['included_tags' => 'New']);
		$this->service->run();
		self::assertSame([], $this->copies(), 'A document needs a tag to mirror and the view.');
	}

	/** Every way in which an answer leaves out documents that the view may show; their copies stay, a document without a copy waits, and the report says why. */
	public function testAnEmptyViewNeverEmptiesTheArchive(): void {
		$this->mirror([[6, '6']], [1, 2]);
		$this->service->run();
		$this->paperless->viewed[3] = [];

		foreach ([true, false] as $dryRun) {
			$report = $this->service->run($dryRun);

			self::assertSame([self::LETTERS[0], self::LETTERS[1]], $this->copies());
			self::assertSame([0, 0, 3], [$report->removedExcluded, $report->errors, $report->skipped]);
			self::assertSame([['type' => SyncReport::TYPE_VIEW_COPIES_STAY, 'values' => ['name' => 'Taxes', 'count' => 2, 'reason' => 'empty']]], $report->entries);
			self::assertSame('COPIES STAY (2): the saved view Taxes shows no document at all, and an empty view never empties the archive.', $report->actions[0]);
		}

		// An excluded tag still removes a copy at once.
		$this->paperless->documents[0]['tags'] = [5];
		$this->configService->save(['excluded_tags' => 'Private']);
		$this->service->run();
		self::assertSame([self::LETTERS[1]], $this->copies());

		$this->paperless->viewed[3] = [3];
		$this->service->run();
		self::assertSame([self::LETTERS[2]], $this->copies(), 'Once the view shows a document again, the others go.');
	}

	/** A view that leaves out more copies than one run removes says how many go, already in the dry-run before it is saved. */
	public function testADryRunSaysHowManyCopiesAViewTakesAway(): void {
		$this->mirror([[6, '6']], [3], ['saved_view' => 0]);
		$this->service->run();
		$settings = $this->configService->validateForDryRun(['saved_view' => '3', 'batch_size' => 1]);

		$report = $this->service->run(true, $settings);

		self::assertSame(["COPIES GO: the archive has copies of 2 documents that the saved view Taxes doesn't show. They go to the trash bin of their user in Nextcloud, at most 1 in each run.", 'REMOVE EXCLUDED P2: ' . self::LETTERS[1]], $report->actions);
		self::assertSame(['type' => SyncReport::TYPE_VIEW_COPIES_GO, 'values' => ['name' => 'Taxes', 'count' => 2, 'limit' => 1]], $report->entries[0]);
		self::assertSame(self::LETTERS, $this->copies());
		self::assertCount(2, $this->service->run(true, $this->configService->validateForDryRun(['saved_view' => 3, 'batch_size' => 2]))->entries, 'Two lines say it themselves.');
	}

	/** Without a copy there is nothing to keep, so an empty view is no notice. */
	public function testAnEmptyViewOfANewArchiveIsQuiet(): void {
		$this->mirror([[6, '6']], []);

		self::assertSame([[], 3], [($report = $this->service->run())->actions, $report->skipped]);
	}

	/** A list whose pages shifted may lack documents that the view shows. */
	public function testAnIncompleteListRemovesNoCopy(): void {
		$this->mirror([[6, '6']], [1, 2]);
		$this->service->run();
		$this->paperless->viewed[3] = [1];
		$this->paperless->viewedListed = 2;

		$report = $this->service->run();

		self::assertSame([self::LETTERS[0], self::LETTERS[1]], $this->copies());
		self::assertSame(['name' => 'Taxes', 'count' => 1, 'reason' => 'incomplete'], $report->entries[0]['values'] ?? null);
		self::assertSame('COPIES STAY (1): the list of the saved view Taxes came back incomplete or changed while the run read it.', $report->actions[0]);
	}

	/**
	 * While Paperless builds its search index anew, or after it began an empty one, a search lists
	 * what the index has, without a word: a copy goes only once the search knows its document.
	 */
	public function testASearchThatKnowsNotEveryDocumentRemovesNoCopy(): void {
		$this->mirror([[20, 'rent']], [1, 2]);
		$this->service->run();
		// P1 has left the view, and the index has lost P2, as when only new documents reached it since.
		$this->paperless->viewed[3] = [2, 3];
		$this->paperless->unindexed = [2];

		$report = $this->service->run();

		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->copies());
		self::assertSame([[1, 2]], $this->paperless->searchesAsked);
		self::assertSame(['name' => 'Taxes', 'count' => 1, 'reason' => 'search'], $report->entries[0]['values'] ?? null);
		self::assertSame("COPIES STAY (1): the saved view Taxes doesn't show their documents, but the search of Paperless doesn't find them at all, as while Paperless builds its search index anew. If this lasts, run document_index reindex in Paperless.", $report->actions[0]);

		$this->paperless->unindexed = [];
		self::assertSame([], $this->service->run()->actions);
	}

	/** The index is asked for a hundred documents at once. */
	public function testAsksTheSearchIndexInPortions(): void {
		$this->mirror([[20, 'rent']], range(1, 151), documents: 151);
		$this->configService->save(['batch_size' => 1000]);
		$this->service->run();
		$this->paperless->viewed[3] = [151];

		$report = $this->service->run();

		self::assertSame([100, 50], array_map(count(...), $this->paperless->searchesAsked));
		self::assertSame(150, $report->removedExcluded);
	}

	/** The run of one document, which a webhook asks for, reads the view for that document alone, and for the whole of it only before a copy would go. */
	public function testTheRunOfOneDocumentFollowsTheView(): void {
		$this->mirror([[6, '6']], [1]);

		self::assertSame(1, $this->service->syncDocument(1)->exported);
		self::assertSame(1, $this->service->syncDocument(2)->skipped);
		self::assertSame([[1], [2]], $this->paperless->viewsAsked);

		$this->paperless->viewed[3] = [];
		self::assertSame('empty', $this->service->syncDocument(1)->entries[0]['values']['reason'] ?? null);
		self::assertSame([self::LETTERS[0]], $this->copies());

		$this->paperless->viewed[3] = [2];
		self::assertSame(1, $this->service->syncDocument(1)->removedExcluded);
		self::assertSame([], $this->copies());
	}

	/** In per-user ownership, the view decides for every archive, and nobody gets a document of the view that isn't theirs. */
	public function testTheViewDecidesForEveryUser(): void {
		$this->mirror([[6, '6']], [1, 2], ['ownership' => 'per-user']);
		$this->paperless->documents[0]['owner'] = 1;
		$this->paperless->documents[2]['owner'] = 1;

		$this->service->run();

		self::assertSame(['alice', 'paperless'], self::sorted($this->state->exportOwners()));
		self::assertNotNull($this->state->findExport('alice', 1));
		self::assertNull($this->state->findExport('alice', 3), 'Theirs, but not in the view.');
		self::assertNull($this->state->findExport('alice', 2), 'In the view, but not theirs.');

		$this->paperless->viewed[3] = [];
		$report = $this->service->run();
		self::assertSame([0, 0], [$report->removedExcluded, $report->removedReassigned]);
		self::assertNotNull($this->state->findExport('alice', 1));
	}

	/** The settings hold the ID of the view, so a new name changes nothing; the report says it once, and a dry-run keeps nothing. */
	public function testARenamedViewGoesOn(): void {
		$this->mirror([[6, '6']], [1]);
		$this->service->run();
		self::assertSame(['id' => 3, 'name' => 'Taxes', 'other' => false], $this->configService->knownView());
		$this->paperless->savedViews[3] = new SavedView(3, 'Taxes 2026', $this->paperless->savedViews[3]->rules);
		$renamed = ['SAVED VIEW RENAMED: Paperless renamed the saved view Taxes to Taxes 2026, whose documents the archive mirrors as before.'];

		self::assertSame($renamed, $this->service->run(true)->actions);
		$report = $this->service->run();
		self::assertSame($renamed, $report->actions);
		self::assertSame([['type' => SyncReport::TYPE_VIEW_RENAMED, 'values' => ['from' => 'Taxes', 'to' => 'Taxes 2026']]], $report->entries);
		self::assertSame([], $this->service->run()->actions);
		self::assertSame([self::LETTERS[0]], $this->copies());
	}

	/** @return iterable<string, array{\Closure(self): void, string, class-string<\Throwable>}> what someone does in Paperless, and why every run stops */
	public static function stops(): iterable {
		yield 'the view is deleted' => [static function (self $test): void {
			$test->paperless->savedViews = [];
		}, 'Paperless does not show the account of the app the saved view Taxes, whose documents the archive mirrors, so every copy stays as it is. If the view was deleted, choose another one and save; if not, share it with the account.', InvalidSettingException::class];
		yield 'the tag of the view is deleted, so that the view shows nothing or too much' => [static function (self $test): void {
			unset($test->paperless->tagInfo['names']['6']);
		}, 'The saved view Taxes filters by a tag, a correspondent, a document type or a storage path that Paperless does not show the account of the app (ID 6), so a run could remove copies that should stay. Every copy stays as it is. If it was deleted, change the view in Paperless; if not, share it with the account.', InvalidSettingException::class];
		yield 'the view gets a rule that the app does not know' => [static function (self $test): void {
			$test->paperless->savedViews[3] = new SavedView(3, 'Taxes', [['type' => 99, 'value' => '1']]);
		}, 'The saved view Taxes has a filter that Paperless Sync does not know (rule 99 of Paperless), so a run can\'t tell which documents it shows. Every copy stays as it is. Update Paperless Sync, or choose a view without that filter.', InvalidSettingException::class];
		yield 'the account loses the permission' => [static function (self $test): void {
			$test->paperless->savedViewsException = new PaperlessRequestException('HTTP 403', null, 403);
		}, 'Paperless did not show the saved view that the archive mirrors; the user of the API token needs the permission to view saved views: HTTP 403', RunException::class];
		yield 'Paperless is down' => [static function (self $test): void {
			$test->paperless->savedViewsException = new PaperlessRequestException('Connection refused');
		}, 'Connection refused', PaperlessRequestException::class];
	}

	/**
	 * @param \Closure(self): void $change
	 * @param class-string<\Throwable> $class
	 */
	#[DataProvider('stops')]
	public function testAViewThatIsNotClearStopsTheRunBeforeACopyChanges(\Closure $change, string $message, string $class): void {
		$this->mirror([[6, '6']], [1, 2]);
		$this->service->run();
		$change($this);
		$this->paperless->viewed[3] = [3];

		foreach ([fn (): SyncReport => $this->service->run(), fn (): SyncReport => $this->service->syncDocument(1)] as $run) {
			try {
				$run();
				self::fail('The run must stop.');
			} catch (\Throwable $exception) {
				self::assertSame([$message, $class], [$exception->getMessage(), $exception::class]);
			}
		}

		self::assertSame([self::LETTERS[0], self::LETTERS[1]], $this->copies());
	}

	/** Another token may reach another Paperless, whose view with the ID is another one: the archive doesn't change to it until someone saves the settings with it. */
	public function testAnotherPaperlessDoesNotReplaceTheArchive(): void {
		$this->mirror([[6, '6']], [1]);
		$this->service->run();
		$this->configService->save([], 'another-token');
		self::assertSame(['id' => 3, 'name' => 'Taxes', 'other' => true], $this->configService->knownView());
		$this->paperless->savedViews[3] = new SavedView(3, 'Holidays');
		$this->paperless->viewed[3] = [2, 3];

		try {
			$this->service->run();
			self::fail('The run must stop.');
		} catch (InvalidSettingException $exception) {
			self::assertSame('The connection to Paperless changed since the saved view Taxes was chosen, and the view with its ID is Holidays there, so every copy stays as it is. Check the saved view in the settings and save them.', $exception->getMessage());
		}
		self::assertSame([self::LETTERS[0]], $this->copies());

		$this->configService->save(['saved_view' => 3]);
		$this->service->run();
		self::assertSame([self::LETTERS[1], self::LETTERS[2]], $this->copies());
	}

	/** A token that was only renewed reaches the same view, which goes on. */
	public function testANewTokenOfTheSamePaperlessGoesOn(): void {
		$this->mirror([[6, '6']], [1]);
		$this->service->run();
		$this->configService->save([], 'another-token');

		$this->service->run();

		self::assertSame([self::LETTERS[0]], $this->copies());
		self::assertSame(['id' => 3, 'name' => 'Taxes', 'other' => false], $this->configService->knownView());
	}

	/** An administrator who chooses another view during a run keeps that choice. */
	public function testARunKeepsNothingOfAViewThatIsNoLongerChosen(): void {
		$this->mirror([[6, '6']], [1]);
		$this->configService->save(['saved_view' => 4]);

		$this->configService->keepView(new SavedView(3, 'Taxes'));

		self::assertSame(['id' => 4, 'name' => '', 'other' => false], $this->configService->knownView());
	}

	/** The preview marks the documents that the view leaves out, as a run does. */
	public function testThePreviewSkipsWhatTheViewDoesNotShow(): void {
		$this->mirror([[6, '6']], [1]);

		$preview = $this->service->previewPaths($this->configService->get(), 5);

		self::assertSame([1 => false, 2 => true, 3 => true], array_column($preview['paths'], 'skipped', 'id'));
	}

	/** The checklist says how many documents the view shows, or why no run changes a copy; a save keeps the view that it read. */
	public function testTheChecklistReadsTheView(): void {
		$this->mirror([[6, '6']], [1, 2]);
		$checklist = $this->checklist();

		self::assertSame([ConnectionCheck::PASSED, 'Documents in the saved view %1$s: %2$s', ['Taxes', '2'], ''], $this->line($checklist));
		self::assertSame('Taxes', $checklist->listedView?->name);

		$this->paperless->viewed[3] = [];
		self::assertSame([ConnectionCheck::WARNING, 'Documents in the saved view %1$s: %2$s', ['Taxes', '0'], 'While the view shows no document, none comes to Nextcloud, and copies that are there already stay.'], $this->line($checklist));

		$this->paperless->savedViews = [];
		$line = $this->line($checklist);
		self::assertSame([ConnectionCheck::FAILED, 'No run changes a copy: %s', ''], [$line[0], $line[1], $line[3]]);
		self::assertNull($checklist->listedView);

		$this->paperless->savedViewsException = new PaperlessRequestException('HTTP 403', null, 403);
		self::assertSame('In Paperless, under Users & Groups, give the account the permission View for Saved Views.', $this->line($checklist)[3]);

		$this->configService->save(['export_enabled' => false]);
		self::assertNull($this->line($checklist), 'Without the archive, no view matters.');
		$this->configService->save(['export_enabled' => true, 'saved_view' => 0]);
		self::assertNull($this->line($checklist));
	}

	/** The lookup names the view that keeps a document out, and says that a copy stays while the answer isn't sure. */
	public function testTheLookupNamesTheView(): void {
		$this->mirror([[6, '6']], [2]);
		$out = 'warning The saved view Taxes of Paperless, whose documents the archive mirrors, does not show it, so it stays out.';
		self::assertSame(['passed Paperless has it: P1, Letter', $out], $this->lines(1));
		self::assertSame('saved_view', $this->lookup->of(1)[1]->text->setting);

		$this->service->run();
		$this->paperless->viewed[3] = [];
		self::assertSame([
			'passed Paperless has it: P2, Letter',
			str_replace('P1', 'P2', $out),
			'warning Its copy stays for now, as the answer of Paperless about the saved view is not sure enough to remove it.',
		], array_slice($this->lines(2), 0, 3));
	}

	/**
	 * An archive of the documents P1 to P3, or of as many as $documents, that mirrors the view Taxes.
	 *
	 * @param list<array{int, string}> $rules
	 * @param list<int> $shown
	 * @param array<string, bool|int|string> $settings
	 */
	private function mirror(array $rules, array $shown, array $settings = [], int $documents = 3): void {
		$this->connect($settings + ['saved_view' => 3]);
		for ($id = 1; $id <= $documents; ++$id) {
			$this->document($id);
		}
		$this->paperless->savedViews = [3 => new SavedView(3, 'Taxes', array_map(static fn (array $rule): array => ['type' => $rule[0], 'value' => $rule[1]], $rules))];
		$this->paperless->viewed = [3 => $shown];
	}

	/** @return list<string> the copies in the files of the target user */
	private function copies(): array {
		return self::sorted(array_keys($this->storage->files));
	}

	/**
	 * @param array<array-key, string> $values
	 * @return list<string>
	 */
	private static function sorted(array $values): array {
		sort($values);

		return $values;
	}

	private function checklist(): ConnectionChecklist {
		return new ConnectionChecklist($this->paperless, $this->storage, $this->ownerMapping(), new TagShares($this->createStub(IManager::class), $this->createStub(IGroupManager::class), $this->createStub(ITeamManager::class)));
	}

	/** @return array{string, string, list<string>, string}|null the line of the saved view */
	private function line(ConnectionChecklist $checklist): ?array {
		foreach ($checklist->checks($this->configService->get(), 'token', [], [], $this->configService->knownView()) as $check) {
			if ($check->id === ConnectionCheck::SAVED_VIEW) {
				self::assertFalse($check->blocks(), 'The settings can be saved all the same.');

				return [$check->status, $check->message, array_filter($check->parameters, is_string(...)), $check->hint];
			}
		}

		return null;
	}

	/** @return list<string> */
	private function lines(int $documentId): array {
		return array_map(static fn ($line): string => $line->status . ' ' . $line->text->message(), $this->lookup->of($documentId));
	}
}
