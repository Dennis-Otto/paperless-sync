<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Service\MissingDocument;
use OCA\PaperlessSync\Tests\Doubles\LookedUpDocuments;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Why a document isn't there, for a user of Files, whom the answer must not tell of a document that the settings hide from them. */
#[AllowMockObjectsWithoutExpectations]
final class MissingDocumentTest extends TestCase {
	use LookedUpDocuments;

	private const UNKNOWN = 'You have no copy of this document here. Paperless may have no document with this number, the document may still be on its way, or the settings of Paperless Sync do not give it to you. An administrator can look it up.';
	private const PER_USER = ['ownership' => SyncConfig::PER_USER];
	private const SHARED = ['ownership' => SyncConfig::PER_USER_SHARED];

	/**
	 * What each of these users may not know has the same answer as a document that Paperless doesn't
	 * have, word for word, after the same requests to Paperless.
	 *
	 * @param array<string, bool|string> $settings
	 * @param array<string, mixed> $hidden the document that Paperless has and the user must not hear of
	 */
	#[DataProvider('hiddenDocuments')]
	public function testAHiddenDocumentHasTheAnswerOfOneThatDoesNotExist(array $settings, string $user, array $hidden): void {
		$this->connect($settings);
		$this->document(123, $hidden);
		$missing = $this->missingDocument();
		$this->paperless->savedViews = [3 => new SavedView(3, 'Taxes')];
		$requests = fn (): array => [$this->paperless->listsRead, count($this->paperless->documentReads), count($this->paperless->viewsAsked)];

		$none = $missing->of($user, 999);
		$before = $requests();
		$this->paperless->listsRead = $this->paperless->documentReads = $this->paperless->viewsAsked = [];

		self::assertSame([self::UNKNOWN, null], [$none['answer']->message(), $none['file']]);
		self::assertEquals($none, $missing->of($user, 123));
		self::assertSame($before, $requests(), 'The time of the answer tells nothing either.');
	}

	/** @return iterable<string, array{array<string, bool|string>, string, array<string, mixed>}> */
	public static function hiddenDocuments(): iterable {
		yield 'an excluded document, for the target user, who gets every other one' => [['excluded_tags' => 'Private'], 'paperless', ['tags' => [5]]];
		yield 'any document of single ownership' => [[], 'alice', ['owner' => 1]];
		yield 'the document of another user' => [self::PER_USER, 'alice', ['owner' => 2]];
		yield 'a document without an owner, for the target user' => [self::PER_USER + ['excluded_tags' => 'Private'], 'paperless', ['tags' => [5]]];
		yield 'a document of a user of Paperless without one of Nextcloud, for the target user' => [self::PER_USER + ['excluded_tags' => 'Private'], 'paperless', ['owner' => 9, 'tags' => [5]]];
		yield 'the document of another user, whose permissions Paperless names not' => [self::SHARED, 'alice', ['owner' => 2]];
		yield 'the document of another user, shared with a third one' => [self::SHARED, 'alice', ['owner' => 2, 'permissions' => ['view' => ['users' => [9], 'groups' => []]]]];
		yield 'a document that Paperless shares while the settings give everyone only their own' => [self::PER_USER, 'alice', ['owner' => 2, 'permissions' => ['view' => ['users' => [1], 'groups' => []]]]];
		yield 'a document without the tags that the user may see, also their own' => [self::PER_USER + ['user_tags' => 'alice = Household'], 'alice', ['owner' => 1, 'tags' => [5]]];
		yield 'a document outside the saved view, for the target user' => [self::PER_USER + ['saved_view' => 3], 'paperless', []];
		yield 'the document of another user outside the saved view' => [self::PER_USER + ['saved_view' => 3], 'alice', ['owner' => 2]];
		yield 'the document of another user while the view stops every run' => [self::PER_USER + ['saved_view' => 4], 'alice', ['owner' => 2]];
		yield 'a user outside the group that gets documents' => [self::PER_USER + ['user_group' => 'scanners'], 'alice', ['owner' => 1]];
	}

	/** A failure of the document alone, such as a refusal, would tell that there is one, so it has the same answer; when Paperless is down, the answer says so before it asks for a document. */
	public function testAFailureTellsNothingOfADocument(): void {
		$this->connect(self::PER_USER);
		$this->document(123, ['owner' => 1]);
		$this->paperless->documentException = new RuntimeException('HTTP 403');
		self::assertSame(self::UNKNOWN, $this->answer('alice', 123));

		$this->paperless->documentReads = [];
		$this->paperless->usersException = new RuntimeException('Connection refused');
		self::assertSame('Paperless does not answer at the moment, so it can not say anything about a document. Try again later.', $this->answer('alice', 123));
		self::assertSame([], $this->paperless->documentReads);
	}

	/**
	 * Whoever owns a document in Paperless, or may view it there when the settings share it, sees it
	 * there with its tags, so the answer gives the reason.
	 *
	 * @param array<string, bool|string> $settings
	 * @param array<string, mixed> $document
	 */
	#[DataProvider('reasons')]
	public function testTheOwnerHearsTheReason(array $settings, array $document, string $answer): void {
		$this->connect($settings);
		$this->document(123, $document);

		self::assertSame($answer, $this->answer('alice', 123));
	}

	/** @return iterable<string, array{array<string, bool|string>, array<string, mixed>, string}> */
	public static function reasons(): iterable {
		$next = 'Paperless has the document, and one of the next runs brings it here.';
		$off = 'Paperless has the document, but the runs that bring it here are off. An administrator can turn them on.';
		yield 'on its way' => [self::PER_USER, ['owner' => 1], $next];
		yield 'an owner whose ID comes as text' => [self::PER_USER, ['owner' => '1'], $next];
		yield 'in the inbox of Paperless' => [self::PER_USER, ['owner' => 1, 'tags' => [7]], 'The document is still in the inbox of Paperless, with the tag New. Once someone files it there and takes the tag away, the next run brings it here.'];
		yield 'an excluded tag' => [self::PER_USER + ['excluded_tags' => 'private'], ['owner' => 1, 'tags' => [5]], 'The document has the tag Private in Paperless, which keeps it out of Nextcloud.'];
		yield 'none of the tags to mirror, which the answer does not name' => [self::PER_USER + ['included_tags' => 'Household'], ['owner' => 1], 'The document has none of the tags that bring a document from Paperless to Nextcloud. An administrator knows them.'];
		yield 'a tag to mirror that Paperless lacks stops every run' => [self::PER_USER + ['included_tags' => 'Contracts'], ['owner' => 1], 'Paperless has the document, but the last run could not bring it here. An administrator sees the reason in the settings of Paperless Sync.'];
		yield 'the schedule is off' => [self::PER_USER + ['enabled' => false], ['owner' => 1], $off];
		yield 'the export is off' => [self::PER_USER + ['export_enabled' => false], ['owner' => 1], $off];
		yield 'shared with the user' => [self::SHARED, ['owner' => 2, 'permissions' => ['view' => ['users' => [1], 'groups' => []]]], $next];
	}

	/** The view that an archive mirrors is a setting, so the answer names it to nobody, and one that stops every run is for the administrators. */
	public function testTheOwnerHearsThatTheSavedViewLeavesTheDocumentOut(): void {
		$this->connect(self::PER_USER + ['saved_view' => 3]);
		$this->document(123, ['owner' => 1]);
		$this->paperless->savedViews = [3 => new SavedView(3, 'Taxes')];
		self::assertSame('Only the documents of one saved view of Paperless come to Nextcloud, and this one is not among them. An administrator knows the view.', $this->answer('alice', 123));

		$this->paperless->viewed = [3 => [123]];
		self::assertSame('Paperless has the document, and one of the next runs brings it here.', $this->answer('alice', 123));

		$this->paperless->savedViews = [];
		self::assertSame('Paperless has the document, but the last run could not bring it here. An administrator sees the reason in the settings of Paperless Sync.', $this->answer('alice', 123));
	}

	/** An error of the last run is for the administrators, as it may name files and other documents. */
	public function testAnErrorOfTheLastRunStaysWithTheAdministrators(): void {
		$this->connect(self::PER_USER);
		$this->document(123, ['owner' => 1]);
		$this->state->saveExport('alice', 123, ['last_error' => 'No space left for Paperless/Archive/Secret.pdf']);

		self::assertSame('Paperless has the document, but the last run could not bring it here. An administrator sees the reason in the settings of Paperless Sync.', $this->answer('alice', 123));
	}

	/** Whoever sees a copy gets its place, their own or one that the target user shares with them, without a request to Paperless; a copy that is gone from the files counts as none. */
	public function testACopyIsWhereTheUserSeesIt(): void {
		$this->connect();
		$this->document(123, ['title' => 'Letter']);
		$this->service->run();
		$path = 'Paperless/Archive/Letter [P123].pdf';
		$this->paperless->documentReads = [];

		$own = $this->missingDocument()->of('paperless', 123);
		self::assertSame(['Here is the copy of the document:', ['id' => $this->storage->findFileId('paperless', $path), 'path' => $path]], [$own['answer']->message(), $own['file']]);
		self::assertSame(self::UNKNOWN, $this->answer('alice', 123), 'Without a share, another user hears nothing of it.');
		$id = $this->storage->shareFile($path, 'alice', 'Shared/Letter [P123].pdf');
		self::assertSame(['id' => $id, 'path' => 'Shared/Letter [P123].pdf'], $this->missingDocument()->of('alice', 123)['file']);
		self::assertSame([], $this->paperless->documentReads);

		$this->storage->delete('paperless', $path);
		self::assertSame(self::UNKNOWN, $this->answer('paperless', 123));
	}

	public function testWithoutAConnectionTheAnswerIsTheSame(): void {
		$this->connect(self::PER_USER);
		$this->document(123, ['owner' => 1]);
		$this->configService->reset();

		self::assertSame(self::UNKNOWN, $this->answer('alice', 123));
	}

	private function answer(string $user, int $id): string {
		return $this->missingDocument()->of($user, $id)['answer']->message();
	}

	private function missingDocument(): MissingDocument {
		return new MissingDocument($this->configService, $this->paperless, $this->state, $this->storage, $this->ownerMapping());
	}
}
