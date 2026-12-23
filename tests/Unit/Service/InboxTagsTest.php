<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Service\InboxTags;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\TestPaperlessClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The tags of the files of the inbox in one run, which the tests of the synchronization use
 * through whole runs.
 */
final class InboxTagsTest extends TestCase {
	use InMemoryConfiguration;

	private TestPaperlessClient $paperless;

	protected function setUp(): void {
		$this->paperless = new TestPaperlessClient();
	}

	/** @return array<string, array{string, list<string>}> a list as an administrator writes it, and its names */
	public static function lists(): array {
		return [
			'empty' => ['', []],
			'commas and lines' => ["Scanned,Steuer\nPost\r\n", ['Scanned', 'Steuer', 'Post']],
			'spaces and empty names' => ['  Scanned ,, , Steuer ', ['Scanned', 'Steuer']],
			'a name twice, in another case' => ['Scanned, scanned, SCANNED, Steuer', ['Scanned', 'Steuer']],
			'names of digits alone' => ['2026, 2025, 2026', ['2026', '2025']],
		];
	}

	/** @param list<string> $names */
	#[DataProvider('lists')]
	public function testTheNamesOfAListAreEachThereOnce(string $list, array $names): void {
		self::assertSame($names, InboxTags::names($list));
	}

	/** @return array<string, array{array<string, mixed>, bool}> */
	public static function settings(): array {
		return [
			'neither' => [['inbox_create_tags' => true], false],
			'subfolders become tags' => [['inbox_folder_tags' => true], true],
			'tags for every import' => [['inbox_tags' => 'Scanned'], true],
		];
	}

	/** @param array<string, mixed> $settings */
	#[DataProvider('settings')]
	public function testTheFilesGetTagsOnlyWithASettingThatGivesThem(array $settings, bool $enabled): void {
		self::assertSame($enabled, $this->tags($settings)->enabled());
	}

	public function testAFileInTheInboxItselfNeedsNoListOfTheTags(): void {
		$tags = $this->tags(['inbox_folder_tags' => true]);

		self::assertSame(self::fileTags(), $tags->forFolder(''));
		self::assertSame(0, $this->paperless->tagReads);
	}

	/** A list of the tags that Paperless didn't give fails every file that needs it, with one request. */
	public function testAListOfTheTagsThatFailedFailsEveryFileThatNeedsIt(): void {
		$failure = new RuntimeException('Paperless could not read /api/tags/: HTTP 403.');
		$this->paperless->tagsException = $failure;
		$tags = $this->tags(['inbox_folder_tags' => true]);
		self::assertFalse($tags->unavailable());
		self::assertFalse($tags->unavailableFor('Steuer'));

		foreach (['Steuer', 'Post'] as $folder) {
			try {
				$tags->forFolder($folder);
				self::fail('A file that needs a tag must wait for it.');
			} catch (RuntimeException $exception) {
				self::assertSame($failure, $exception);
			}
		}

		self::assertSame(1, $this->paperless->tagReads);
		self::assertTrue($tags->unavailable());
		self::assertTrue($tags->unavailableFor('Steuer'));
		self::assertFalse($tags->unavailableFor(''), 'A file in the inbox itself gets no tag.');
	}

	/** The tags for every import reach each file, so none can go without the list of the tags; with them alone, a folder is no tag. */
	public function testEveryFileNeedsTheListForTheTagsOfEveryImport(): void {
		$this->paperless->tagsException = new RuntimeException('Paperless could not read /api/tags/: HTTP 403.');
		$tags = $this->tags(['inbox_folder_tags' => false, 'inbox_tags' => 'Scan']);
		try {
			$tags->forFolder('');
			self::fail('A file that needs a tag must wait for it.');
		} catch (RuntimeException) {
		}

		self::assertTrue($tags->unavailableFor(''));
	}

	public function testANameWithoutATagIsReportedOnceAsItWasWrittenFirst(): void {
		$tags = $this->tags(['inbox_folder_tags' => true]);

		self::assertSame(self::fileTags(['missing' => ['Steuer', '2026']]), $tags->forFolder('Steuer/2026'));
		self::assertSame(self::fileTags(['missing' => ['steuer']]), $tags->forFolder('steuer'));

		self::assertSame(['Steuer', '2026'], $tags->unknown());
	}

	/** @return iterable<string, array{string, array<string, mixed>}> the folder of a file and what the file gets */
	public static function fields(): iterable {
		$invoice = ['id' => 7, 'name' => 'Invoice'];
		$example = ['id' => 4, 'name' => 'Example GmbH'];
		yield 'a document type' => ['Type=Invoice', ['documentType' => $invoice]];
		yield 'a correspondent' => ['Correspondent=Example GmbH', ['correspondent' => $example]];
		yield 'both, and a tag' => ['Steuer/Type=Invoice/Correspondent=Example GmbH', ['ids' => [5], 'names' => ['Steuer'], 'correspondent' => $example, 'documentType' => $invoice]];
		yield 'in German, in another case and with spaces' => [' dokumenttyp = invoice /KORRESPONDENT=example gmbh', ['correspondent' => $example, 'documentType' => $invoice]];
		yield 'in Spanish, French and Dutch' => ['Tipo=Invoice/Correspondant=Example GmbH', ['correspondent' => $example, 'documentType' => $invoice]];
		yield 'in Chinese, with the sign of its keyboard' => ['文档类型＝Invoice/聯絡人＝Example GmbH', ['correspondent' => $example, 'documentType' => $invoice]];
		yield 'the deeper of two' => ['Type=Letter/Type=Invoice', ['documentType' => $invoice]];
		yield 'a name with an equals sign' => ['Type=A=B', ['documentType' => ['id' => 9, 'name' => 'A=B']]];
		yield 'one that Paperless does not have' => ['Type=Invoce', ['missing' => ['Type=Invoce']]];
		yield 'no name' => ['Type=', ['missing' => ['Type=']]];
		yield 'another word, which is a tag' => ['Year=2026', ['missing' => ['Year=2026']]];
	}

	/** @param array<string, mixed> $expected */
	#[DataProvider('fields')]
	public function testAFolderMayNameTheDocumentTypeOrTheCorrespondent(string $folder, array $expected): void {
		$this->paperless->tagInfo = ['names' => ['5' => 'Steuer'], 'inbox' => []];
		$this->paperless->documentTypes = ['7' => 'Invoice', '8' => 'Letter', '9' => 'A=B'];
		$this->paperless->correspondents = ['4' => 'Example GmbH'];

		self::assertSame(self::fileTags($expected), $this->tags(['inbox_folder_tags' => true])->forFolder($folder));
		self::assertSame(self::fileTags(), $this->tags(['inbox_folder_tags' => false])->forFolder($folder), 'Without "Subfolders become tags", a folder is a folder.');
	}

	/** @return iterable<string, array{string, array<string, mixed>}> the folder of a file and what the file gets */
	public static function customFields(): iterable {
		$house = [3 => ['name' => 'Project', 'text' => 'House', 'value' => 'House']];
		yield 'a value' => ['Project=House', ['customFields' => $house]];
		yield 'whatever its case, with a tag and a type' => ['Steuer/project = House/Type=Invoice', ['ids' => [5], 'names' => ['Steuer'], 'documentType' => ['id' => 7, 'name' => 'Invoice'], 'customFields' => $house]];
		yield 'two fields' => ['Project=House/Priority=high', ['customFields' => $house + [4 => ['name' => 'Priority', 'text' => 'high', 'value' => 'aB3']]]];
		yield 'the deeper of two values' => ['Project=Garden/Project=House', ['customFields' => $house]];
		yield 'a value that the field can not have' => ['Priority=Highest', ['missing' => ['Priority=Highest']]];
		yield 'a word that both Paperless and the app know is a document type' => ['Typ=Invoice', ['documentType' => ['id' => 7, 'name' => 'Invoice']]];
		yield 'no field of that name, which is a tag' => ['Year=2026', ['ids' => [6], 'names' => ['Year=2026']]];
		yield 'no value, which is a tag' => ['Project=', ['missing' => ['Project=']]];
	}

	/** @param array<string, mixed> $expected */
	#[DataProvider('customFields')]
	public function testAFolderMaySetACustomField(string $folder, array $expected): void {
		$this->paperless->tagInfo = ['names' => ['5' => 'Steuer', '6' => 'Year=2026'], 'inbox' => []];
		$this->paperless->documentTypes = ['7' => 'Invoice'];
		$this->paperless->customFields = ['3' => ['name' => 'Project', 'type' => 'string', 'options' => []], '4' => ['name' => 'Priority', 'type' => 'select', 'options' => ['aB3' => 'High']], '5' => ['name' => 'Typ', 'type' => 'string', 'options' => []]];

		self::assertSame(self::fileTags($expected), $this->tags(['inbox_folder_tags' => true])->forFolder($folder));
		self::assertSame(self::fileTags(), $this->tags(['inbox_folder_tags' => false])->forFolder($folder));
	}

	/** Only a folder with an equals sign that names neither a type nor a correspondent asks Paperless for its custom fields, once; a list that fails holds the files that may need it, before a tag of theirs is created. */
	public function testAListOfTheCustomFieldsThatFailedHoldsOnlyTheFilesThatMayNeedIt(): void {
		$this->paperless->customFieldsException = new RuntimeException('Paperless could not read /api/custom_fields/: HTTP 500.');
		$tags = $this->tags(['inbox_folder_tags' => true, 'inbox_create_tags' => true]);
		$tags->forFolder('Steuer/Type=Invoice');
		self::assertSame([], $this->paperless->listsRead);
		self::assertFalse($tags->unavailable());

		foreach (['Post/Project=House', 'Year=2026'] as $folder) {
			self::assertSame($folder === 'Year=2026', $tags->unavailableFor($folder), 'The list is known to fail once a file needed it.');
			try {
				$tags->forFolder($folder);
				self::fail('A file whose folder may name a custom field must wait for the list.');
			} catch (RuntimeException $exception) {
				self::assertSame($this->paperless->customFieldsException, $exception);
			}
		}

		self::assertSame(['custom fields'], $this->paperless->listsRead);
		self::assertSame(['Steuer'], $this->paperless->createdTags);
		self::assertTrue($tags->unavailable());
		self::assertFalse($tags->unavailableFor('Steuer/Type=Invoice'));
	}

	/** Each folder that names something Paperless doesn't have, once; "Create missing tags" makes no type or correspondent. */
	public function testAnUnknownDocumentTypeIsReportedOnce(): void {
		$tags = $this->tags(['inbox_folder_tags' => true, 'inbox_create_tags' => true]);

		$tags->forFolder('Type=Invoce');
		$tags->forFolder('type=invoce/Correspondent=Nobody');

		self::assertSame(['Type=Invoce', 'Correspondent=Nobody'], $tags->unknownFields());
		self::assertSame([], $tags->unknown());
		self::assertSame([], $this->paperless->createdTags);
	}

	/** Without the list of the document types, only the files that need it wait. */
	public function testAListOfTheDocumentTypesThatFailedHoldsOnlyTheFilesThatNeedIt(): void {
		$failure = $this->paperless->documentTypesException = new RuntimeException('Paperless could not read /api/document_types/: HTTP 403.');
		$tags = $this->tags(['inbox_folder_tags' => true]);
		try {
			$tags->forFolder('Type=Invoice');
			self::fail('A file that needs a document type must wait for it.');
		} catch (RuntimeException $exception) {
			self::assertSame($failure, $exception);
		}

		self::assertTrue($tags->unavailable());
		self::assertTrue($tags->unavailableFor('Type=Letter'));
		self::assertFalse($tags->unavailableFor('Correspondent=Example GmbH'));
		self::assertFalse($tags->unavailableFor('Steuer'));
	}

	/**
	 * What a file gets, nothing but $values.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private static function fileTags(array $values = []): array {
		return array_replace(['ids' => [], 'names' => [], 'missing' => [], 'correspondent' => null, 'documentType' => null, 'customFields' => []], $values);
	}

	/** @param array<string, mixed> $settings */
	private function tags(array $settings): InboxTags {
		$config = $this->configService()->validate($settings + self::validSettings(), 'secret-token');

		return new InboxTags($this->paperless, $config, new SyncReport(false));
	}
}
