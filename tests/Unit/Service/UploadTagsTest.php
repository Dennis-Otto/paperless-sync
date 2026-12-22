<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Service\FollowedTags;
use OCA\PaperlessSync\Service\UploadTags;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\TestPaperlessClient;
use PHPUnit\Framework\TestCase;

/** The tags that uploads find by the names of folders and rules, through a rename in Paperless; SyncServiceTest and SendServiceTest have what the runs do with them. */
final class UploadTagsTest extends TestCase {
	use InMemoryConfiguration;

	/** A name finds the tag that has it, whatever its case, and once that tag has another name, still that tag; the first run that finds it so says it. */
	public function testANameFindsItsTagAlsoOnceTheTagHasAnotherName(): void {
		$tags = self::tags(['5' => 'Taxes', '6' => 'Private']);

		self::assertSame(['id' => 5, 'name' => 'Taxes', 'renamed' => false], $tags->find('taxes'));
		self::assertNull($tags->find('Rent'));
		self::assertSame([5 => ['Taxes']], $tags->kept(), 'Only what an upload named is kept.');

		$renamed = self::tags(['5' => 'Taxes 2026', '6' => 'Private'], $tags->kept());

		self::assertSame(['id' => 5, 'name' => 'Taxes 2026', 'renamed' => true], $renamed->find('taxes'));
		self::assertSame(['id' => 5, 'name' => 'Taxes 2026', 'renamed' => false], $renamed->find('Taxes'), 'Once is enough.');
		self::assertSame([5 => ['Taxes 2026', 'Taxes']], $renamed->kept());
		self::assertSame(['id' => 5, 'name' => 'Taxes 2026', 'renamed' => false], self::tags(['5' => 'Taxes 2026'], $renamed->kept())->find('Taxes'));
		self::assertNull(self::tags(['6' => 'Private'], $renamed->kept())->find('Taxes'), 'A deleted tag is gone.');
	}

	/** A tag that has the name now goes before one that had it, also once it has another name itself. */
	public function testATagThatHasTheNameGoesBeforeOneThatHadIt(): void {
		$tags = self::tags(['5' => 'Taxes 2025', '9' => 'Taxes'], [5 => ['Taxes 2025', 'Taxes'], 7 => ['taxes']]);

		self::assertSame(9, self::idOf($tags, 'Taxes'));
		self::assertSame([5 => ['Taxes 2025'], 9 => ['Taxes']], $tags->kept());
		self::assertSame(9, self::idOf(self::tags(['5' => 'Taxes 2025', '9' => 'Taxes 2026'], $tags->kept()), 'Taxes'));
	}

	/** A tag that a setting names counts for a folder that no upload used before; of two that had the name, the oldest. */
	public function testATagThatASettingNamesCountsToo(): void {
		$known = [FollowedTags::EXCLUDED => ['-3' => ['Private'], '8' => ['Personal', 'Private'], '6' => ['Hidden', 'Private']], FollowedTags::INBOX => []];

		$tags = new UploadTags(self::paperless(['3' => 'Invoice', '6' => 'Hidden', '8' => 'Personal']), [], $known);

		self::assertSame(['id' => 6, 'name' => 'Hidden', 'renamed' => true], $tags->find('private'), 'The ID 3 is of another connection.');
	}

	/** A tag that a run created counts for the next file, and is kept by its ID; one that a dry-run would create has none. */
	public function testATagThatARunCreatedIsKept(): void {
		$tags = self::tags([]);
		self::assertNull($tags->find('Taxes'));
		$tags->add('Taxes', 100);
		$tags->add('Rent', null);

		self::assertSame(100, self::idOf($tags, 'taxes'));
		self::assertSame(['id' => null, 'name' => 'Rent', 'renamed' => false], $tags->find('rent'));
		self::assertSame([100 => ['Taxes']], $tags->kept());
	}

	/** The config of the app keeps the tags; a value that is no such list counts as none, and another token forgets them, as it may reach another Paperless. */
	public function testTheConfigOfTheAppKeepsTheTags(): void {
		$config = $this->configService();
		$config->save(self::validSettings(), 'token');
		$tags = self::tags(['5' => 'Taxes']);
		$config->keepUploadTags($tags);
		self::assertArrayNotHasKey('upload_tags', $this->settings, 'Nothing to keep.');
		$tags->find('Taxes');

		$config->keepUploadTags($tags);

		self::assertSame('{"5":{"0":"Taxes"}}', $this->settings['upload_tags']);
		self::assertSame([5 => ['Taxes']], $config->uploadTags());
		$config->save([], 'other-token');
		self::assertSame([], $config->uploadTags());
		foreach (['', '5', '{"5": 7}', '{"5": [7]}'] as $value) {
			$this->settings['upload_tags'] = $value;
			self::assertSame([], $config->uploadTags(), $value);
		}
	}

	private static function idOf(UploadTags $tags, string $name): ?int {
		return $tags->find($name)['id'] ?? null;
	}

	/**
	 * @param array<string, string> $names
	 * @param array<int, list<string>> $kept
	 */
	private static function tags(array $names, array $kept = []): UploadTags {
		return new UploadTags(self::paperless($names), $kept);
	}

	/** @param array<string, string> $names */
	private static function paperless(array $names): TestPaperlessClient {
		$paperless = new TestPaperlessClient();
		$paperless->tagInfo = ['names' => $names, 'inbox' => []];

		return $paperless;
	}
}
