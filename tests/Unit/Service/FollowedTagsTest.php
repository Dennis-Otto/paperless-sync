<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\FollowedTags;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\TestConfig;
use PHPUnit\Framework\TestCase;

/** The tags that the settings name, by their IDs through a rename in Paperless; SyncServiceTest and UserTagsTest have what the runs do with them. */
final class FollowedTagsTest extends TestCase {
	use InMemoryConfiguration;

	/** Each name takes the IDs of its tags, whatever its case, also of two tags of one name, such as of two owners; a name without a tag is missing among the excluded ones. */
	public function testTheNamesOfTheSettingsTakeTheIdsOfTheirTags(): void {
		$followed = $this->follow(['excludedTags' => 'private, Draft', 'includedTags' => 'Cloud', 'userTags' => "robin = Robin, Private\nno line"], [], ['3' => 'Private', '5' => 'PRIVATE', '7' => 'Cloud']);

		self::assertSame([
			FollowedTags::EXCLUDED => [3 => ['Private'], 5 => ['PRIVATE']],
			FollowedTags::INCLUDED => [7 => ['Cloud']],
			FollowedTags::USERS => [3 => ['Private'], 5 => ['PRIVATE']],
			FollowedTags::INBOX => [],
		], $followed->known);
		self::assertSame([['Draft'], [], 'private, Draft'], [$followed->missing, $followed->renamed, $followed->config->excludedTags]);
	}

	/** When one of two tags of a name is renamed, the setting names both; another case of a name is no rename. */
	public function testANameStaysForAnotherTagThatHasIt(): void {
		$known = [FollowedTags::EXCLUDED => [3 => ['Private'], 5 => ['Private'], 6 => ['Draft']]];

		$followed = $this->follow(['excludedTags' => 'Private, Draft'], $known, ['3' => 'Private', '5' => 'Secret', '6' => 'draft']);

		self::assertSame('Private, Secret, Draft', $followed->config->excludedTags);
		self::assertSame([3 => ['Private'], 5 => ['Secret', 'Private'], 6 => ['draft']], $followed->known[FollowedTags::EXCLUDED]);
		self::assertSame([['setting' => 'excluded_tags', 'from' => 'Private', 'to' => 'Secret', 'named' => true, 'stays' => true]], $followed->renamed);
	}

	/** Of two renamed tags of one name, the setting takes the new name that it can hold and keeps the former one for the other. */
	public function testANameStaysForATagThatTheSettingCantName(): void {
		$known = [FollowedTags::EXCLUDED => [3 => ['Private'], 5 => ['Private']]];

		$followed = $this->follow(['excludedTags' => 'Private'], $known, ['3' => 'a, b', '5' => 'Secret']);

		self::assertSame('Private, Secret', $followed->config->excludedTags);
		self::assertSame(['Private', 'Secret'], array_values($followed->names));
	}

	/** Only the names of the renamed tags change in the lines of the users; a line that is no such line stays as it is. */
	public function testARenameChangesOnlyItsNameInTheLinesOfTheUsers(): void {
		$rename = static fn (string $from, string $to): array => ['setting' => FollowedTags::USERS, 'from' => $from, 'to' => $to, 'named' => true, 'stays' => false];

		self::assertSame("robin = Robin 2026, Household\nno line\nbob = Taxes", FollowedTags::rename(FollowedTags::USERS, "robin=robin,Household\nno line\nbob = Taxes", [$rename('Robin', 'Robin 2026')]));
		self::assertSame('Robin', FollowedTags::rename(FollowedTags::EXCLUDED, 'Robin', [$rename('Robin', 'Robin 2026')]), 'Each setting has its own renames.');
	}

	/** A name that an administrator takes out of a setting is forgotten there, so that it counts anew once it is added again. */
	public function testANameThatLeavesASettingIsForgottenThere(): void {
		$known = [FollowedTags::EXCLUDED => [3 => ['Secret', 'Private']], FollowedTags::INCLUDED => [], FollowedTags::USERS => [3 => ['Secret', 'Private']]];

		self::assertSame(
			[FollowedTags::EXCLUDED => [3 => ['Secret', 'Private']], FollowedTags::INCLUDED => [], FollowedTags::USERS => [], FollowedTags::INBOX => []],
			FollowedTags::stillNamed(TestConfig::of(['excludedTags' => 'private']), $known),
		);
	}

	/**
	 * A tag for every import takes its new name as the others do. Once it is deleted, a new tag of its
	 * name takes its place, as the setting says nothing about the documents that Paperless has.
	 */
	public function testATagForEveryImportTakesItsNewNameAndItsSuccessor(): void {
		$known = [FollowedTags::INBOX => [5 => ['Scan'], 6 => ['Nextcloud']]];

		$followed = $this->follow(['inboxTags' => 'Scan, Nextcloud, Typo'], $known, ['5' => 'Scanned', '9' => 'Nextcloud']);

		self::assertSame('Scanned, Nextcloud, Typo', $followed->config->inboxTags);
		self::assertSame([[], []], [$followed->gone[FollowedTags::INBOX], $followed->missing]);
		self::assertSame([5 => ['Scanned', 'Scan'], 9 => ['Nextcloud']], $followed->known[FollowedTags::INBOX]);
		self::assertSame([6 => ['Nextcloud']], $this->follow(['inboxTags' => 'Nextcloud'], $known, [])->known[FollowedTags::INBOX], 'Until then, its ID stays, as the account may see it again.');
	}

	/**
	 * Another token may reach a Paperless that was installed anew and gives an ID to another tag:
	 * only the names count then. One that Paperless lists takes its new ID, and one that it doesn't
	 * list is gone, not renamed.
	 */
	public function testAnotherConnectionCountsTheNamesAlone(): void {
		$config = $this->saved();
		$config->save(['excluded_tags' => 'Private, Draft'], 'token', ['5' => 'Private', '6' => 'Draft']);
		$config->save([], 'other-token');

		$followed = FollowedTags::of($config->get(), $config->knownTags(), ['5' => 'Invoice', '9' => 'Draft']);

		self::assertSame([['Private'], []], [$followed->gone[FollowedTags::EXCLUDED], $followed->renamed]);
		self::assertSame([-5 => ['Private'], 9 => ['Draft']], $followed->known[FollowedTags::EXCLUDED]);
		self::assertSame(['Private'], FollowedTags::of($config->get(), $followed->known, ['5' => 'Invoice', '9' => 'Draft'])->gone[FollowedTags::EXCLUDED], 'It stays gone.');
	}

	/** A save keeps the IDs that its checklist read, and gives the settings the new names of renamed tags, without a change of anything else that was saved meanwhile. */
	public function testASaveKeepsTheIdsOfTheTags(): void {
		$config = $this->saved();
		$config->save(['excluded_tags' => 'Private'], 'token', ['5' => 'Private']);

		$saved = $config->save(['excluded_tags' => 'Private, Draft'], '', ['5' => 'Secret', '6' => 'Draft']);

		self::assertSame('Secret, Draft', $saved->excludedTags);
		self::assertSame('{"excluded_tags":{"5":{"0":"Secret","1":"Private"},"6":{"0":"Draft"}},"included_tags":{},"user_tags":{},"inbox_tags":{}}', $this->settings['known_tags']);
		$followed = FollowedTags::of($saved, $config->knownTags(), ['5' => 'Hidden', '6' => 'Draft']);
		$this->settings['excluded_tags'] = 'Secret, Letters';
		$config->keepTags($followed);
		self::assertSame('Hidden, Letters', $config->get()->excludedTags);
	}

	/** A value of the config of the app that is no list of tags counts as none. */
	public function testAListOfKnownTagsThatIsNoneCountsAsNone(): void {
		foreach (['', 'not json', '[1]', '{"excluded_tags": 5}', '{"excluded_tags": {"5": "Private", "6": [7]}}'] as $value) {
			$this->settings['known_tags'] = $value;
			self::assertSame([FollowedTags::EXCLUDED => [], FollowedTags::INCLUDED => [], FollowedTags::USERS => [], FollowedTags::INBOX => []], $this->configService()->knownTags(), $value);
		}
	}

	private function saved(): ConfigService {
		$config = $this->configService();
		$config->save(self::validSettings(), 'token');

		return $config;
	}

	/**
	 * @param array<string, string> $settings
	 * @param array<string, array<array-key, list<string>>> $known
	 * @param array<string, string> $listed
	 */
	private function follow(array $settings, array $known, array $listed): FollowedTags {
		return FollowedTags::of(TestConfig::of($settings), $known, $listed);
	}
}
