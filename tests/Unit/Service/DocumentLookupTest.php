<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\DocumentLine;
use OCA\PaperlessSync\Service\DocumentLookup;
use OCA\PaperlessSync\Service\InvalidSettingException;
use OCA\PaperlessSync\Tests\Doubles\LookedUpDocuments;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Where the copies of a document are, and why there is none, for the administrator whom someone asks for it. */
#[AllowMockObjectsWithoutExpectations]
final class DocumentLookupTest extends TestCase {
	use LookedUpDocuments;

	/** @return array<string, array{string, int|null}> */
	public static function ids(): array {
		return [
			'a number' => [' 123 ', 123],
			'as the reports write it' => ['P123', 123],
			'as the name of a copy has it' => ['[p123]', 123],
			'its address in Paperless' => ['https://paperless.example.com/documents/123/details', 123],
			'its address behind a path' => ['http://example.com/paperless/documents/7', 7],
			'zero' => ['0', null],
			'a name' => ['Letter', null],
			'another address' => ['https://paperless.example.com/tags/5', null],
			'nothing' => ['', null],
		];
	}

	#[DataProvider('ids')]
	public function testTheIdComesInEveryFormThatPeopleHave(string $text, ?int $id): void {
		self::assertSame($id, DocumentLookup::id($text));
	}

	/** Before the first copy, the next run writes it; then the lines name it, the change of a new title and the error of a run that could not write it. */
	public function testACopyFromBeforeItIsWrittenToItsNextChange(): void {
		$this->connect();
		$this->document(123);
		self::assertSame(['passed Paperless has it: P123, Letter', 'warning paperless has no copy yet, and the next run writes it: Paperless/Archive/Letter [P123].pdf'], $this->lines(123));
		self::assertSame([[], [], []], [$this->storage->files, $this->state->exports, $this->activities], 'A lookup changes nothing.');
		$this->service->run();

		self::assertSame(['passed Paperless has it: P123, Letter', 'passed Copy of paperless: Paperless/Archive/Letter [P123].pdf'], $this->lines(123));

		$this->service->forget([123]);
		self::assertSame('warning The next run writes the copy of paperless anew: Paperless/Archive/Letter [P123].pdf', $this->lines(123)[1]);
		$this->service->run();
		$this->state->saveExport('paperless', 123, ['last_error' => 'The storage is not available']);
		$this->paperless->documents[0] = ['title' => 'Invoice', 'modified' => '2026-08-27T10:00:00+02:00'] + $this->paperless->documents[0];
		self::assertSame('warning The next run moves the copy of paperless: Paperless/Archive/Invoice [P123].pdf', $this->lines(123)[1]);
		$this->configService->save(['enabled' => false, 'export_enabled' => false]);
		self::assertSame([
			'passed Paperless has it: P123, Invoice',
			'passed Copy of paperless: Paperless/Archive/Letter [P123].pdf',
			'failed The last run could not update this copy: The storage is not available',
			'warning The archive export is off, so changes from Paperless reach no copy.',
			'warning Scheduled synchronization is off, so changes from Paperless wait until it is on again.',
		], $this->lines(123));
	}

	/** @return array<string, array{array<string, bool|string>, list<int>, string, string}> the settings, the tags of the document, the line and the setting that it names */
	public static function reasons(): array {
		return [
			'an inbox tag' => [[], [7], 'It has the inbox tag New in Paperless, and "Skip Paperless inbox documents" keeps such a document out until someone takes the tag away.', 'skip_inbox'],
			'an excluded tag' => [['excluded_tags' => 'private'], [6, 5], 'It has the tag Private, which "Additional excluded Paperless tags" names, so it stays out.', 'excluded_tags'],
			'no tag to mirror' => [['included_tags' => 'Household'], [5], 'It has none of the tags that "Only mirror documents with these tags" names, so it stays out.', 'included_tags'],
		];
	}

	/**
	 * The setting that keeps a document out is named, and the copy that it still has goes with the next run.
	 *
	 * @param array<string, bool|string> $settings
	 * @param list<int> $tags
	 */
	#[DataProvider('reasons')]
	public function testTheSettingThatKeepsADocumentOutIsNamed(array $settings, array $tags, string $line, string $setting): void {
		$this->connect();
		$this->document(123);
		$this->service->run();
		$this->configService->save($settings);
		$this->paperless->documents[0]['tags'] = $tags;

		$lines = $this->lookup->of(123);

		self::assertSame(['passed Paperless has it: P123, Letter', 'warning ' . $line, 'warning The next run removes the copy of paperless: Paperless/Archive/Letter [P123].pdf'], $this->lines(123));
		self::assertSame($setting, $lines[1]->text->setting);
	}

	/** In per-user ownership, the lines name the owner and the user of each copy, and a document whose user isn't clear waits. */
	public function testTheLinesOfPerUserOwnershipNameItsOwner(): void {
		$this->connect(['ownership' => 'per-user']);
		$this->document(1, ['owner' => 1]);
		$this->document(2);
		$this->document(3, ['owner' => 77]);
		$this->document(4, ['owner' => 9]);

		self::assertSame(['passed Paperless has it: P1, Letter', 'passed Its owner in Paperless is alice.', 'warning alice has no copy yet, and the next run writes it: Paperless/Archive/Letter [P1].pdf'], $this->lines(1));
		self::assertSame('passed It has no owner in Paperless, so it goes to the target user.', $this->lines(2)[1]);
		self::assertSame('failed Paperless does not list its owner among its users, so it stays where its copies are.', $this->lines(3)[1]);
		$this->state->saveUpload('alice', 'aa', 'task-1', ['source' => 'inbox', 'path' => 'scan.pdf', 'last_attempt_at' => 1787911200, 'created_at' => 1787911200]);
		self::assertSame('warning It is not clear yet whose it is, as an upload of a user may have created it, so it stays where its copies are.', $this->lines(4)[2]);
	}

	/** A document that Paperless doesn't show is in its trash, or gone or hidden from the account; its copies are named all the same. */
	public function testADocumentThatPaperlessDoesNotShow(): void {
		$this->connect();
		$this->document(123);
		$this->service->run();
		$this->paperless->trash = [['id' => 'x'], ...$this->paperless->documents];
		$this->paperless->documents = [];

		self::assertSame(['warning It is in the trash of Paperless. "Paperless trash behavior" says what a run does with its copies.', 'passed Copy of paperless: Paperless/Archive/Letter [P123].pdf'], $this->lines(123));
		$this->configService->save(['enabled' => false]);
		self::assertSame('warning Scheduled synchronization is off, so changes from Paperless wait until it is on again.', $this->lines(123)[2] ?? null);
		self::assertSame(['failed Paperless shows the account of the app no document P5: it was deleted for good, or the account may not view it.'], $this->lines(5), 'Nothing of it waits for a run.');
	}

	/** What stops the run of the document is an error line, such as a tag to mirror that Paperless lacks or a folder that Nextcloud can't reach. */
	public function testWhatStopsTheRunIsALine(): void {
		$this->connect(['ownership' => 'per-user']);
		$this->document(1, ['owner' => 1]);
		$this->storage->testFailures['alice'] = new RuntimeException('The folder is read-only.');
		self::assertSame('failed Archive of alice: The folder is read-only. Its documents wait until Nextcloud can store them.', $this->lines(1)[2]);
		$this->settings['included_tags'] = 'Typo';

		self::assertStringStartsWith('failed Paperless has no tag named "Typo"', $this->lines(1)[2]);
	}

	public function testAnAppThatIsNotConnectedKnowsNoDocument(): void {
		$this->connect();
		$this->configService->reset();
		$this->expectException(InvalidSettingException::class);

		$this->lookup->of(123);
	}

	/** @return list<string> the lines with their states, in English */
	private function lines(int $id): array {
		return array_map(static fn (DocumentLine $line): string => $line->status . ' ' . $line->text->message(), $this->lookup->of($id));
	}
}
