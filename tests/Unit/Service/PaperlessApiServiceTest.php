<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use Closure;
use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Model\ConnectionCheck;
use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\DocumentPermissions;
use OCA\PaperlessSync\Model\PaperlessConnection;
use OCA\PaperlessSync\Model\PaperlessScan;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SplitUpload;
use OCA\PaperlessSync\Notification\NotificationPublisher;
use OCA\PaperlessSync\Service\ChangedFileException;
use OCA\PaperlessSync\Service\FileVersions;
use OCA\PaperlessSync\Service\InvalidSettingException;
use OCA\PaperlessSync\Service\PaperlessApiService;
use OCA\PaperlessSync\Service\PaperlessClientFactory;
use OCA\PaperlessSync\Service\PaperlessClientInterface;
use OCA\PaperlessSync\Service\PaperlessHostException;
use OCA\PaperlessSync\Service\PaperlessLocalNetworkException;
use OCA\PaperlessSync\Service\PaperlessNotFoundException;
use OCA\PaperlessSync\Service\PaperlessOwnerException;
use OCA\PaperlessSync\Service\PaperlessRequestException;
use OCA\PaperlessSync\Service\PaperlessUploadException;
use OCA\PaperlessSync\Service\PaperlessVersionException;
use OCA\PaperlessSync\Service\UploadSettlement;
use OCA\PaperlessSync\Tests\Doubles\GermanTranslations;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\UnsizedStream;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\ITempManager;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

/**
 * The Paperless-ngx client against recorded HTTP exchanges.
 */
final class PaperlessApiServiceTest extends TestCase {
	use GermanTranslations;
	use InMemoryConfiguration;

	private const URL = 'https://paperless.example.test';
	/** What the checklist says of a trash that lists only the documents of the account, when it can't count those of others. */
	private const TRASH_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account in its trash only its own documents and those without an owner, so the copy of a deleted document of another owner moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Optional: make the account of the app the owner of the documents to mirror, and deletions arrive with the next run. This does not go together with per-user ownership.';
	/** The same, when Paperless refuses to name the account without the permission View for UI Settings. */
	private const TRASH_UNKNOWN_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account in its trash only its own documents and those without an owner, so the copy of a deleted document of another owner moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Optional: make the account of the app the owner of the documents to mirror, and deletions arrive with the next run. This does not go together with per-user ownership. Give the account the permission View for UI Settings, so that this checklist can check the owners.';
	/** What the checklist says of the visible documents of other owners. */
	private const FOREIGN_DOCUMENTS_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account in its trash only its own documents and those without an owner, and the account sees documents of other owners: %s. When one of them is deleted, its copy moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.';
	/** What the checklist says of the trash in per-user ownership, whose documents belong to their users. */
	private const PER_USER_TRASH_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account that is no superuser in its trash only its own documents and those without an owner, and in per-user ownership the documents belong to their users. When one of them is deleted, its copy moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Leave the owners as they are: per-user ownership gives each document to the user who owns it.';
	/** What the checklist says of the token of a superuser. */
	private const SUPERUSER_HINT = 'Synchronization works, and deletions in Paperless arrive with the next run, because a superuser sees the trash of every owner. But the token of a superuser controls all of Paperless, so use an account that is no superuser.';
	/** What the inbox needs, when Paperless refuses to name the account without the permission View for UI Settings. */
	private const UI_SETTINGS_HINT = 'In Paperless, under Users & Groups, give the account the permission View for UI Settings, so that this checklist can read its permissions. The inbox needs Add for Documents and View for Paperless Tasks.';
	/** The query of the documents that the account sees and another account owns, for the account of self::account(). */
	private const FOREIGN_QUERY = ['page' => 1, 'page_size' => 1, 'owner__isnull' => 0, 'owner__id__none' => 3];
	/** What the checklist says when no Paperless answers at the URL. */
	private const NO_API_HINT = 'Check the URL: when Paperless runs under a path, such as https://example.com/paperless, the URL needs that path, and a proxy in front of Paperless may answer with its login page.';
	/** What the checklist says when Paperless answers with an error of its own. */
	private const STATUS_HINT = 'Check that Paperless runs, and the log of Paperless or of the proxy in front of it.';
	/** Django's plain page for HTTP 400, with which Paperless-ngx 3.5.0 answers a host name that it doesn't allow: 143 bytes. */
	private const REFUSED_HOST_PAGE = "\n<!doctype html>\n<html lang=\"en\">\n<head>\n  <title>Bad Request (400)</title>\n</head>\n<body>\n  <h1>Bad Request (400)</h1><p></p>\n</body>\n</html>\n";
	/** What the checklist says to do when Paperless refuses the host name of its URL. */
	private const REFUSED_HOST_HINT = 'Add the host name of the Paperless URL to PAPERLESS_ALLOWED_HOSTS of Paperless and restart Paperless, or enter the URL with the host name of PAPERLESS_URL when the Nextcloud server reaches Paperless under it. The log of Paperless names the host name that it refused.';
	/** What a run says when Paperless refuses the host name of its URL. */
	private const REFUSED_HOST_RUN = 'Paperless does not accept the host name of its URL (HTTP 400). Add it to PAPERLESS_ALLOWED_HOSTS of Paperless and restart it, or use the host name of PAPERLESS_URL. The log of Paperless names it.';
	/** What the checklist says of a certificate that Nextcloud doesn't trust. */
	private const CERTIFICATE_HINT = 'Nextcloud does not trust the certificate of Paperless. Use a certificate of a public certificate authority, or import your own with occ security:certificates:import.';
	/** What a Paperless that doesn't serve version 9 of its API answers to every request. */
	private const VERSION_REQUIRED = 'Paperless does not serve version 9 of its API, which Paperless Sync uses (HTTP 406 Not Acceptable). Paperless Sync needs Paperless-ngx 2.16 or newer; with a newer Paperless-ngx, update Paperless Sync.';

	/** @var list<array{method: string, url: string, options: array<string, mixed>}> */
	private array $requests = [];
	/** @var list<array{int, mixed}|array{int, mixed, array<string, string>}|Closure> the status, the body and the headers of each response, or a closure that returns them */
	private array $responses = [];
	/** @var ITempManager&MockObject */
	private ITempManager $tempManager;
	/** @var list<string> */
	private array $temporaryFiles = [];
	private IClientService $clientService;
	private IRemoteHostValidator $remoteHostValidator;
	/** The client of the Paperless of the tests, at self::URL with the token secret-token. */
	private PaperlessClientInterface $service;

	protected function setUp(): void {
		$client = $this->createStub(IClient::class);
		$client->method('get')->willReturnCallback(fn (string $url, array $options): IResponse => $this->respond('GET', $url, $options));
		$client->method('post')->willReturnCallback(fn (string $url, array $options): IResponse => $this->respond('POST', $url, $options));
		$client->method('patch')->willReturnCallback(fn (string $url, array $options): IResponse => $this->respond('PATCH', $url, $options));
		$this->clientService = $this->createStub(IClientService::class);
		$this->clientService->method('newClient')->willReturn($client);
		$this->tempManager = $this->createStub(ITempManager::class);
		$this->tempManager->method('getTemporaryFile')->willReturnCallback(function (): string {
			$path = tempnam(sys_get_temp_dir(), 'paperless-sync-test-');
			self::assertIsString($path);
			$this->temporaryFiles[] = $path;

			return $path;
		});
		// Nextcloud's check of an address against the local network, for two of its addresses.
		$this->remoteHostValidator = $this->createStub(IRemoteHostValidator::class);
		$this->remoteHostValidator->method('isValid')->willReturnCallback(static fn (string $host): bool => !in_array($host, ['paperless', '192.168.1.20'], true));
		$this->service = $this->client();
	}

	/**
	 * A client of the connection with $url, $token and $localNetwork, as PaperlessClientFactory
	 * makes it for a run, by default that of the Paperless of the tests.
	 */
	private function client(string $url = self::URL, string $token = 'secret-token', bool $localNetwork = false, ?\Closure $signOfLife = null): PaperlessClientInterface {
		return (new PaperlessClientFactory($this->clientService, $this->tempManager, $this->remoteHostValidator))
			->connect(new PaperlessConnection($url, $token, $localNetwork), $signOfLife);
	}

	protected function tearDown(): void {
		foreach ($this->temporaryFiles as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}
	}

	public function testConnectionTestRequestsOneDocumentWithTheGivenCredentials(): void {
		$this->responses[] = [200, ['count' => 0, 'results' => []], ['X-Version' => '3.3.0', 'X-Api-Version' => '10']];

		$server = $this->client('https://other.example.test/', 'other-token')->testConnection();

		self::assertSame('https://other.example.test/api/documents/', $this->requests[0]['url']);
		self::assertSame(['page' => 1, 'page_size' => 1], $this->requests[0]['options']['query']);
		self::assertSame([
			'Authorization' => 'Token other-token',
			'User-Agent' => AppConstants::USER_AGENT,
			'Accept' => 'application/json; version=9',
		], $this->requests[0]['options']['headers']);
		self::assertSame(60, $this->requests[0]['options']['timeout']);
		self::assertSame(['version' => '3.3.0', 'apiVersion' => '9'], $server, 'The app speaks API version 9, also with a Paperless that offers 10.');
	}

	/** @return array<string, array{string, string}> the header X-Version of Paperless, and the version that the app keeps of it */
	public static function versionHeaders(): array {
		return [
			'Paperless-ngx 2.20' => ['2.20.15', '2.20.15'],
			'a prerelease' => ['3.4.0-beta.1', '3.4.0-beta.1'],
			'with a v and spaces' => [' v3.3.1 ', '3.3.1'],
			'none, as behind a proxy that drops it' => ['', ''],
			'no version' => ['latest', ''],
			'markup' => ['<b>3.3.0</b>', ''],
			'too long' => ['3.' . str_repeat('1', 40), ''],
		];
	}

	/** Paperless names its version in the header X-Version of every answer to a request with a token. */
	#[DataProvider('versionHeaders')]
	public function testConnectionTestNamesTheVersionOfPaperless(string $header, string $version): void {
		$this->responses[] = [200, ['count' => 0, 'results' => []], ['X-Version' => $header]];

		self::assertSame(['version' => $version, 'apiVersion' => '9'], $this->service->testConnection());
	}

	/** @return array<string, array{string, string}> the URL and the token of a connection that is not complete */
	public static function incompleteConnections(): array {
		return [
			'without a token' => [self::URL, ''],
			'without a URL' => ['', 'secret-token'],
		];
	}

	#[DataProvider('incompleteConnections')]
	public function testConnectionTestNeedsAUrlAndAToken(string $url, string $token): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Paperless is not configured.');
		$this->client($url, $token)->testConnection();
	}

	/**
	 * Each client goes to the Paperless of its own connection, with its token, whatever another
	 * client of the same factory does, and whatever the settings say meanwhile.
	 */
	public function testEveryClientKeepsToItsConnection(): void {
		$this->responses[] = [200, self::page(0)];
		$this->responses[] = [200, self::page(0)];
		$other = $this->client('https://other.example.test', 'other-token');

		$this->service->tags();
		$other->tags();

		self::assertSame([self::URL . '/api/tags/', 'https://other.example.test/api/tags/'], array_column($this->requests, 'url'));
		self::assertSame(['Token secret-token', 'Token other-token'], array_map(static fn (array $request): mixed => $request['options']['headers']['Authorization'] ?? null, $this->requests));
	}

	public function testDocumentsAreReadFromEveryPageInTheOrderOfTheirIds(): void {
		$this->responses[] = [200, ['count' => 2001, 'results' => self::entries(1, 1000)]];
		$this->responses[] = [200, ['count' => 2001, 'results' => self::entries(1001, 2000)]];
		$this->responses[] = [200, ['count' => 2001, 'results' => self::entries(2001, 2001)]];

		$scan = $this->service->documents();

		self::assertSame(self::entries(1, 2001), $scan->documents);
		self::assertTrue($scan->complete);
		self::assertSame(2001, $scan->listed);
		$fields = 'id,title,correspondent,document_type,storage_path,created,added,modified,tags,original_file_name,archived_file_name,mime_type,owner,archive_serial_number,page_count,custom_fields,versions';
		self::assertSame([
			['ordering' => 'id', 'fields' => $fields, 'truncate_content' => 'true', 'page' => 1, 'page_size' => 1000],
			['ordering' => 'id', 'fields' => $fields, 'truncate_content' => 'true', 'page' => 2, 'page_size' => 1000],
			['ordering' => 'id', 'fields' => $fields, 'truncate_content' => 'true', 'page' => 3, 'page_size' => 1000],
		], array_map(static fn (array $request): mixed => $request['options']['query'], $this->requests), 'Ordered by ID, a document added during the scan joins the last page.');
		self::assertSame(self::URL . '/api/documents/', $this->requests[2]['url']);
		self::assertSame('Token secret-token', $this->requests[0]['options']['headers']['Authorization']);
	}

	/**
	 * A run asks Paperless only for the fields that it reads, so a field that the code reads from
	 * a document and the list leaves out would be empty in every run: the path template would put
	 * every document into the folder of an empty value. The text of the documents stays at home.
	 */
	public function testTheDocumentsCarryEveryFieldThatTheAppReadsAndNoText(): void {
		$read = [];
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/lib', \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
				preg_match_all('/\$document\[\'([a-z_]+)\'\]/', (string)file_get_contents($file->getPathname()), $matches);
				$read = [...$read, ...$matches[1]];
			}
		}
		// The trash is read whole: Paperless ignores the list of fields there. The notes are asked for
		// only for the metadata next to the archive, see testTheMetadataNextToTheArchiveAsksForTheNotes(),
		// and the permissions only for the documents that Paperless shares, see
		// testTheDocumentsThatPaperlessSharesAskForThePermissions().
		$read = array_values(array_diff(array_unique($read), ['deleted_at', 'notes', 'permissions']));

		self::assertNotEmpty($read);
		self::assertSame([], array_values(array_diff($read, PaperlessApiService::DOCUMENT_FIELDS)), 'Every field that the app reads from a document is asked for.');
		self::assertNotContains('content', PaperlessApiService::DOCUMENT_FIELDS);
		self::assertNotContains('notes', PaperlessApiService::DOCUMENT_FIELDS);
		self::assertNotContains('permissions', PaperlessApiService::DOCUMENT_FIELDS);
	}

	/** @return array<string, array{list<array{int, int, int}>}> the count, the first and the last ID of each page; no IDs when the last is lower */
	public static function incompleteScans(): array {
		return [
			'a short page before the last' => [[[1500, 1, 999], [1500, 1001, 1500]]],
			'an empty page' => [[[1500, 1, 1000], [1500, 1, 0]]],
			'a short last page' => [[[1500, 1, 1000], [1500, 1001, 1499]]],
			'a single short page' => [[[3, 1, 2]]],
			'a document deleted during the scan' => [[[1500, 1, 1000], [1499, 1002, 1500]]],
			'a document added during the scan' => [[[1500, 1, 1000], [1501, 1001, 1501]]],
			'a document read twice' => [[[1500, 1, 1000], [1500, 1000, 1499]]],
		];
	}

	/** @param list<array{int, int, int}> $pages */
	#[DataProvider('incompleteScans')]
	public function testScanThatMayHaveMissedDocumentsIsIncomplete(array $pages): void {
		$documents = [];
		foreach ($pages as [$count, $first, $last]) {
			$results = $last < $first ? [] : self::entries($first, $last);
			$this->responses[] = [200, ['count' => $count, 'results' => $results]];
			array_push($documents, ...$results);
		}

		$scan = $this->service->documents();

		self::assertFalse($scan->complete);
		self::assertSame($documents, $scan->documents, 'The documents that came back are still synchronized.');
		self::assertSame(end($pages)[0], $scan->listed);
		self::assertSame([], $this->responses, 'The pages follow from the count of the first one.');
	}

	public function testDocumentWithoutAnIdLeavesTheScanIncomplete(): void {
		$this->responses[] = [200, ['count' => 2, 'results' => [['id' => 1], ['title' => 'without an ID']]]];

		self::assertFalse($this->service->documents()->complete);
	}

	public function testTrashIsReadFromItsEndpoint(): void {
		$this->responses[] = [200, ['count' => 1, 'results' => [['id' => 4, 'deleted_at' => '2026-08-27T08:00:00+02:00']]]];

		$scan = $this->service->trash();

		self::assertSame([['id' => 4, 'deleted_at' => '2026-08-27T08:00:00+02:00']], $scan->documents);
		self::assertTrue($scan->complete);
		self::assertSame(self::URL . '/api/trash/', $this->requests[0]['url']);
		self::assertSame(['page' => 1, 'page_size' => 1000], $this->requests[0]['options']['query'], 'Paperless orders its trash on its own.');
	}

	public function testScanOfTheTrashIsCheckedToo(): void {
		$this->responses[] = [200, ['count' => 2, 'results' => [['id' => 4]]]];

		self::assertFalse($this->service->trash()->complete);
	}

	public function testResultsWithoutAnEnvelopeAreReadButLeaveTheScanIncomplete(): void {
		$this->responses[] = [200, [['id' => 1, 0 => 'dropped'], 'not an object', ['id' => 2]]];

		$scan = $this->service->documents();

		self::assertSame([['id' => 1], ['id' => 2]], $scan->documents);
		self::assertFalse($scan->complete, 'Without the count of Paperless, the run cannot tell whether it has every document.');
	}

	public function testAnObjectWithoutResultsHasNoDocumentsAndLeavesTheScanIncomplete(): void {
		$this->responses[] = [200, ['detail' => 'Nothing here']];

		$scan = $this->service->documents();

		self::assertSame([], $scan->documents);
		self::assertFalse($scan->complete, 'An answer without a list must not make every document look deleted.');
	}

	public function testEmptyListIsACompleteScan(): void {
		$this->responses[] = [200, ['count' => 0, 'next' => null, 'previous' => null, 'results' => []]];

		$scan = $this->service->documents();

		self::assertSame([], $scan->documents);
		self::assertTrue($scan->complete);
	}

	public function testNamesOfCorrespondentsDocumentTypesAndStoragePaths(): void {
		$entries = ['count' => 3, 'results' => [['id' => 4, 'name' => 'Energie GmbH'], ['id' => 5], ['id' => '6', 'name' => ['not a name']]]];
		$this->responses = [[200, $entries], [200, $entries], [200, $entries]];

		self::assertSame(['4' => 'Energie GmbH'], $this->service->correspondents());
		self::assertSame(['4' => 'Energie GmbH'], $this->service->documentTypes());
		self::assertSame(['names' => ['4' => 'Energie GmbH'], 'templates' => []], $this->service->storagePaths());
		self::assertSame(
			[self::URL . '/api/correspondents/', self::URL . '/api/document_types/', self::URL . '/api/storage_paths/'],
			array_column($this->requests, 'url'),
		);
	}

	/** A storage path gives its template in its field path; an entry without a name or a template lacks it there. */
	public function testStoragePathsWithTheirNamesAndTemplates(): void {
		$this->responses[] = [200, ['count' => 4, 'results' => [
			['id' => 3, 'name' => 'Haushalt', 'path' => '{{ created_year }}/{{ title }}'],
			['id' => 4, 'name' => 'Ohne Vorlage'],
			['id' => 5, 'path' => '{{ title }}'],
			['id' => 6, 'name' => 'Kaputt', 'path' => ['{{ title }}']],
		]]];

		self::assertSame([
			'names' => ['3' => 'Haushalt', '4' => 'Ohne Vorlage', '6' => 'Kaputt'],
			'templates' => ['3' => '{{ created_year }}/{{ title }}', '5' => '{{ title }}'],
		], $this->service->storagePaths());
	}

	public function testTagsWithTheirNamesAndInboxFlags(): void {
		$this->responses[] = [200, ['count' => 3, 'results' => [
			['id' => 9, 'name' => 'Inbox', 'is_inbox_tag' => true],
			['id' => 10, 'name' => 'Steuer', 'is_inbox_tag' => false],
			['id' => 11, 'is_inbox_tag' => 'yes'],
		]]];

		self::assertSame([
			'names' => ['9' => 'Inbox', '10' => 'Steuer', '11' => '11'],
			'inbox' => ['9'],
		], $this->service->tags());
	}

	public function testUsersByTheirUsernames(): void {
		$this->responses[] = [200, ['count' => 3, 'results' => [
			['id' => 3, 'username' => 'dennis', 'first_name' => 'Dennis'],
			['id' => 4, 'username' => 'paperless-sync'],
			['id' => 5, 'username' => null],
		]]];

		self::assertSame(['3' => 'dennis', '4' => 'paperless-sync'], $this->service->users());
		self::assertSame(self::URL . '/api/users/', $this->requests[0]['url']);
	}

	/**
	 * Each choice of a select field has an ID, which a document holds, and a label; a choice
	 * of another shape has neither and is left out.
	 */
	public function testCustomFieldsWithTheirTypesAndTheChoicesOfSelectFields(): void {
		$this->responses[] = [200, ['count' => 5, 'results' => [
			['id' => 1, 'name' => 'Invoice number', 'data_type' => 'string', 'extra_data' => ['select_options' => null]],
			['id' => 2, 'name' => 'Status', 'data_type' => 'select', 'extra_data' => ['select_options' => [
				['id' => 'oP1', 'label' => 'Open'],
				['id' => 'pA2', 'label' => 'Paid'],
			]]],
			['id' => 3, 'name' => 'Priority', 'data_type' => 'select', 'extra_data' => ['select_options' => [
				['id' => 'aB3', 'label' => 'High'],
				['id' => 'cD4', 'label' => null],
				['label' => 'Medium'],
				'Low',
			]]],
			['id' => 4, 'name' => 'Paid', 'data_type' => true],
			['id' => 5, 'data_type' => 'string'],
		]]];

		self::assertSame([
			'1' => ['name' => 'Invoice number', 'type' => 'string', 'options' => []],
			'2' => ['name' => 'Status', 'type' => 'select', 'options' => ['oP1' => 'Open', 'pA2' => 'Paid']],
			'3' => ['name' => 'Priority', 'type' => 'select', 'options' => ['aB3' => 'High']],
			'4' => ['name' => 'Paid', 'type' => '', 'options' => []],
		], $this->service->customFields());
		self::assertSame(self::URL . '/api/custom_fields/', $this->requests[0]['url']);
	}

	public function testNewestDocumentsAreOnePageOrderedByWhenTheyWereAdded(): void {
		// A Paperless that ignores page_size, as a proxy might, still yields only the documents asked for.
		$this->responses[] = [200, ['count' => 7, 'results' => self::entries(1, 7)]];

		self::assertSame(self::entries(1, 5), $this->service->newestDocuments(5));
		self::assertSame(self::URL . '/api/documents/', $this->requests[0]['url']);
		self::assertSame([
			'page' => 1,
			'page_size' => 5,
			'ordering' => '-added',
			'fields' => implode(',', PaperlessApiService::DOCUMENT_FIELDS),
			'truncate_content' => 'true',
		], $this->requests[0]['options']['query']);
		self::assertSame('Token secret-token', $this->requests[0]['options']['headers']['Authorization']);
	}

	/** @return array<string, array{string, string}> */
	public static function smallLists(): array {
		return [
			'tags' => ['tags', '/api/tags/'],
			'correspondents' => ['correspondents', '/api/correspondents/'],
			'document types' => ['documentTypes', '/api/document_types/'],
			'storage paths' => ['storagePaths', '/api/storage_paths/'],
			'users' => ['users', '/api/users/'],
			'custom fields' => ['customFields', '/api/custom_fields/'],
		];
	}

	/**
	 * Without every tag, a document with an excluded tag would be exported; without every
	 * correspondent, document type or storage path, documents would move to other paths.
	 */
	#[DataProvider('smallLists')]
	public function testIncompleteListOfNamesFailsTheRun(string $method, string $path): void {
		$this->responses[] = [200, ['count' => 2, 'results' => [['id' => 9, 'name' => 'Privat']]]];

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage("Paperless's list {$path} came back incomplete or changed while the run read it (1 of 2 received).");
		$this->service->{$method}();
	}

	#[DataProvider('smallLists')]
	public function testListOfNamesWithoutTheCountOfPaperlessFailsTheRun(string $method, string $path): void {
		$this->responses[] = [200, [['id' => 9, 'name' => 'Privat']]];

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage("Paperless's list {$path} came back incomplete or changed while the run read it (1 of 1 received).");
		$this->service->{$method}();
	}

	public function testDownloadHandsTheTemporaryFileWithItsChecksumsToTheWriteAndRemovesIt(): void {
		$this->responses[] = function (array $options): array {
			file_put_contents($options['sink'], '%PDF-original');
			return [200, null];
		};
		$received = [];

		$fingerprint = $this->service->downloadDocument(123, true, static function ($download) use (&$received): void {
			$received = [stream_get_meta_data($download)['uri'], stream_get_contents($download)];
		});

		$request = $this->requests[0];
		self::assertSame([$request['options']['sink'], '%PDF-original'], $received, 'The write reads the temporary file itself, from its start, instead of a copy.');
		self::assertSame(hash('sha256', '%PDF-original'), $fingerprint->sha256);
		self::assertSame(hash('md5', '%PDF-original'), $fingerprint->md5);
		self::assertSame(self::URL . '/api/documents/123/download/', $request['url']);
		self::assertSame(['original' => 'true'], $request['options']['query']);
		self::assertTransferLimits($request['options']);
		$redirects = $request['options']['allow_redirects'];
		self::assertIsArray($redirects);
		self::assertIsCallable($redirects['on_redirect'], 'Without the setting, every redirect is checked against the local network.');
		unset($redirects['on_redirect']);
		self::assertSame(['max' => 3, 'strict' => true, 'referer' => false, 'protocols' => ['http', 'https']], $redirects);
		self::assertFileDoesNotExist($request['options']['sink']);
	}

	/**
	 * Before, the download was copied into a stream of PHP and then read into a string for its
	 * checksum, so that a document larger than the free memory of PHP ended the run with a fatal
	 * error, and every run after it on the same document.
	 */
	public function testDownloadOfALargeDocumentNeverHoldsItInMemory(): void {
		$size = 16 * 1024 * 1024;
		$content = str_repeat('%PDF-large', intdiv($size, 10));
		$this->responses[] = static function (array $options) use ($content): array {
			file_put_contents($options['sink'], $content);
			return [200, null];
		};
		$written = hash_init('sha256');
		memory_reset_peak_usage();
		$before = memory_get_usage();

		$fingerprint = $this->service->downloadDocument(123, true, static function ($download) use ($written): void {
			hash_update_stream($written, $download);
		});

		self::assertLessThan($size / 2, memory_get_peak_usage() - $before, 'The download must be hashed and written in chunks.');
		self::assertSame(hash('sha256', $content), $fingerprint->sha256);
		self::assertSame(hash('md5', $content), $fingerprint->md5);
		self::assertSame(hash('sha256', $content), hash_final($written), 'The write receives the whole document.');
	}

	/** Nextcloud may close the stream that it writes. */
	public function testWriteMayCloseTheDownload(): void {
		$this->responses[] = function (array $options): array {
			file_put_contents($options['sink'], '%PDF-original');
			return [200, null];
		};

		$fingerprint = $this->service->downloadDocument(123, true, static function ($download): void {
			fclose($download);
		});

		self::assertSame(hash('md5', '%PDF-original'), $fingerprint->md5);
		self::assertFileDoesNotExist($this->requests[0]['options']['sink']);
	}

	public function testFailedWriteRemovesTheTemporaryFile(): void {
		$this->responses[] = function (array $options): array {
			file_put_contents($options['sink'], '%PDF-original');
			return [200, null];
		};
		$opened = null;

		try {
			$this->service->downloadDocument(123, true, static function ($download) use (&$opened): void {
				$opened = $download;
				throw new RuntimeException('Nextcloud refused the write.');
			});
			self::fail('A failed write must be reported.');
		} catch (RuntimeException $exception) {
			self::assertSame('Nextcloud refused the write.', $exception->getMessage());
		}
		self::assertFalse(is_resource($opened), 'The download is closed.');
		self::assertFileDoesNotExist($this->requests[0]['options']['sink']);
	}

	/**
	 * The redirects of a download replace the check of Nextcloud's HTTP client against the local
	 * network, so the app checks every one itself. Without that, Paperless could redirect a download
	 * into the network of the server whenever an administrator turned off Nextcloud's dns_pinning.
	 */
	public function testDownloadRefusesARedirectIntoTheLocalNetwork(): void {
		$this->responses[] = static function (array $options): array {
			$redirect = $options['allow_redirects']['on_redirect'];
			$redirect(null, null, self::uri('https://files.example.test/123.pdf'));
			$redirect(null, null, self::uri('http://192.168.1.20:8000/123.pdf'));
			self::fail('A redirect into the local network must be refused.');
		};

		try {
			$this->service->downloadDocument(123, true, self::noWrite());
			self::fail('A refused redirect must be reported.');
		} catch (PaperlessLocalNetworkException $exception) {
			self::assertSame('192.168.1.20', $exception->host);
			self::assertFalse($exception->withoutDnsRecord);
		}
	}

	/** With the setting, Nextcloud allows the local network for the redirects of a download too. */
	public function testDownloadInTheLocalNetworkLeavesItsRedirectsToNextcloud(): void {
		$this->responses[] = [200, null];

		$this->client(localNetwork: true)->downloadDocument(123, true, self::discard());

		self::assertSame(['max' => 3, 'strict' => true, 'referer' => false, 'protocols' => ['http', 'https']], $this->requests[0]['options']['allow_redirects']);
		self::assertSame(['allow_local_address' => true], $this->requests[0]['options']['nextcloud']);
	}

	public function testDownloadOfTheArchiveVersion(): void {
		$this->responses[] = function (array $options): array {
			file_put_contents($options['sink'], '%PDF-archive');
			return [200, null];
		};
		$content = null;

		$fingerprint = $this->service->downloadDocument(123, false, static function ($download) use (&$content): void {
			$content = stream_get_contents($download);
		});

		self::assertSame(['original' => 'false'], $this->requests[0]['options']['query']);
		self::assertSame('%PDF-archive', $content);
		self::assertSame(hash('sha256', '%PDF-archive'), $fingerprint->sha256);
	}

	public function testDownloadNeedsATemporaryFile(): void {
		$tempManager = $this->createStub(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn(false);
		$clientService = $this->createStub(IClientService::class);
		$clientService->method('newClient')->willReturn($this->createStub(IClient::class));
		$service = new PaperlessApiService(new PaperlessConnection(self::URL, 'secret-token', false), $clientService, $tempManager, $this->createStub(IRemoteHostValidator::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not create a temporary Paperless download file.');
		$service->downloadDocument(123, true, self::noWrite());
	}

	public function testFailedDownloadRemovesTheTemporaryFile(): void {
		$this->responses[] = [404, '{"detail": "Not found."}'];

		try {
			$this->service->downloadDocument(123, true, self::noWrite());
			self::fail('A failed download must be reported.');
		} catch (PaperlessNotFoundException $exception) {
			self::assertStringStartsWith('Paperless no longer has this document (HTTP 404)', $exception->runError()->message());
		}
		self::assertFileDoesNotExist($this->requests[0]['options']['sink']);
	}

	public function testDownloadThatVanishedBeforeItWasReadIsReported(): void {
		$this->responses[] = function (array $options): array {
			unlink($options['sink']);
			return [200, null];
		};
		$warnings = [];
		set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		}, E_WARNING);

		try {
			$this->service->downloadDocument(123, true, self::noWrite());
			self::fail('A missing download must be reported.');
		} catch (RuntimeException $exception) {
			self::assertSame('Could not open the temporary Paperless download.', $exception->getMessage());
		} finally {
			restore_error_handler();
		}
		self::assertCount(1, $warnings);
		self::assertStringContainsString('Failed to open stream', $warnings[0]);
	}

	/** The run of one document reads it with the fields of the scan of a run, so that it takes the same path. */
	public function testOneDocumentIsReadWithTheFieldsOfARun(): void {
		$document = ['id' => 123, 'title' => 'Strom August', 'tags' => [2], 'custom_fields' => []];
		$this->responses[] = [200, $document];

		self::assertSame($document, $this->service->document(123));
		self::assertSame(self::URL . '/api/documents/123/', $this->requests[0]['url']);
		self::assertSame(['fields' => implode(',', PaperlessApiService::DOCUMENT_FIELDS), 'truncate_content' => 'true'], $this->requests[0]['options']['query']);
		self::assertSame('Token secret-token', $this->requests[0]['options']['headers']['Authorization']);
	}

	/**
	 * The notes of a document, which may be long, reach Nextcloud only for the metadata next to the
	 * archive: then the scan of a run and the read of one document ask for them as well.
	 */
	public function testTheMetadataNextToTheArchiveAsksForTheNotes(): void {
		$this->responses[] = [200, ['count' => 1, 'results' => self::entries(1, 1)]];
		$this->responses[] = [200, ['id' => 123, 'title' => 'Strom August', 'notes' => []]];

		$this->service->documents(true);
		$this->service->document(123, true);

		$fields = implode(',', [...PaperlessApiService::DOCUMENT_FIELDS, 'notes']);
		self::assertSame(['ordering' => 'id', 'fields' => $fields, 'truncate_content' => 'true', 'page' => 1, 'page_size' => 1000], $this->requests[0]['options']['query']);
		self::assertSame(['fields' => $fields, 'truncate_content' => 'true'], $this->requests[1]['options']['query']);
	}

	/**
	 * Who may view a document reaches Nextcloud only for the documents that Paperless shares: then
	 * the scan of a run and the read of one document ask for them, with the parameter without which
	 * Paperless leaves them out whatever the fields name, also beside the notes.
	 */
	public function testTheDocumentsThatPaperlessSharesAskForThePermissions(): void {
		$this->responses[] = [200, ['count' => 1, 'results' => self::entries(1, 1)]];
		$this->responses[] = [200, ['id' => 123, 'title' => 'Strom August']];
		$this->responses[] = [200, ['count' => 1, 'results' => self::entries(1, 1)]];

		$this->service->documents(false, true);
		$this->service->document(123, false, true);
		$this->service->documents(true, true);

		$fields = implode(',', [...PaperlessApiService::DOCUMENT_FIELDS, 'permissions']);
		self::assertSame(['ordering' => 'id', 'fields' => $fields, 'truncate_content' => 'true', 'full_perms' => 'true', 'page' => 1, 'page_size' => 1000], $this->requests[0]['options']['query']);
		self::assertSame(['fields' => $fields, 'truncate_content' => 'true', 'full_perms' => 'true'], $this->requests[1]['options']['query']);
		self::assertSame(implode(',', [...PaperlessApiService::DOCUMENT_FIELDS, 'notes', 'permissions']), $this->requests[2]['options']['query']['fields']);
	}

	/** The answers of a real Paperless for the documents that it shares, for a request as the app makes it, in the list as for one document by its ID. */
	#[DataProvider('paperlessLines')]
	public function testPaperlessSendsWhoMayViewADocument(string $line): void {
		$this->responses[] = self::recorded($line, 'documents-shared');
		$this->responses[] = self::recorded($line, 'document-shared');

		$scan = $this->service->documents(false, true);
		$document = $this->service->document((int)self::recording($line, 'document-shared')['body']['id'], false, true);

		self::assertSame(self::recordedQuery($line, 'documents-shared'), self::sentQuery($this->requests[0]));
		self::assertSame(self::recordedQuery($line, 'document-shared'), self::sentQuery($this->requests[1]));
		self::assertCount(1, $scan->documents);
		self::assertIsArray($document);
		self::assertSame($scan->documents[0]['permissions'], $document['permissions']);
		self::assertNotNull(DocumentPermissions::of($document));
	}

	/**
	 * The users of each group, by its ID: from the list of the groups, a group without users too,
	 * and the groups of each user, whose IDs may be digits. A group that the list of the groups
	 * doesn't name, which the account may not see, has no line, so that its documents say nothing.
	 */
	public function testTheMembersOfTheGroups(): void {
		$this->responses[] = [200, ['count' => 2, 'results' => [['id' => 8, 'name' => 'household'], ['id' => 9, 'name' => 'nobody']]]];
		$this->responses[] = [200, ['count' => 3, 'results' => [
			['id' => 3, 'username' => 'dennis', 'groups' => [8, 77, 'household']],
			['id' => 4, 'username' => 'sarah', 'groups' => ['8']],
			['id' => 5, 'username' => 'paperless-sync', 'groups' => []],
		]]];

		self::assertSame([8 => [3, 4], 9 => []], $this->service->groupMembers());
		self::assertSame([self::URL . '/api/groups/', self::URL . '/api/users/'], array_column($this->requests, 'url'));
	}

	/** The answers of a real Paperless for the groups and the groups of a user. */
	#[DataProvider('paperlessLines')]
	public function testPaperlessListsTheMembersOfItsGroups(string $line): void {
		$this->responses[] = self::recorded($line, 'groups');
		$this->responses[] = self::recorded($line, 'user-in-group');
		$member = self::recording($line, 'user-in-group')['body']['results'][0]['id'];

		self::assertSame([1 => [$member]], $this->service->groupMembers());
	}

	/** A user without the field would look as if they had left every group, and their copies would go. */
	public function testAUserWithoutTheFieldOfTheGroupsFailsTheList(): void {
		$this->responses[] = [200, ['count' => 1, 'results' => [['id' => 8, 'name' => 'household']]]];
		$this->responses[] = [200, ['count' => 1, 'results' => [['id' => 3, 'username' => 'dennis']]]];

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Paperless named no groups for a user of its list /api/users/.');

		$this->service->groupMembers();
	}

	/** The answer of a real Paperless for one document: the fields of a run, as a scan reads them. */
	#[DataProvider('paperlessLines')]
	public function testPaperlessSendsOneDocumentWithTheFieldsOfARun(string $line): void {
		$this->responses[] = self::recorded($line, 'document');

		$document = $this->service->document((int)self::recording($line, 'document')['body']['id']);

		self::assertNotNull($document);
		$received = array_keys($document);
		sort($received);
		self::assertSame(self::fieldsOf($line), $received);
	}

	/**
	 * The answers of a real Paperless while a run writes the metadata next to the archive: the
	 * fields of a run and the notes, each with the name of its author, in the list as for one
	 * document by its ID.
	 */
	#[DataProvider('paperlessLines')]
	public function testPaperlessSendsTheNotesWithTheirAuthors(string $line): void {
		$this->responses[] = self::recorded($line, 'documents-notes');
		$this->responses[] = self::recorded($line, 'document-notes');

		$scan = $this->service->documents(true);
		$document = $this->service->document((int)self::recording($line, 'document-notes')['body']['id'], true);

		$fields = self::fieldsOf($line, 'notes');
		self::assertCount(3, $scan->documents);
		foreach ([...$scan->documents, $document] as $received) {
			self::assertIsArray($received);
			$keys = array_keys($received);
			sort($keys);
			self::assertSame($fields, $keys);
			self::assertIsList($received['notes']);
		}
		self::assertNotNull($document);
		self::assertIsArray($document['notes'][0]);
		self::assertSame('contract-admin', $document['notes'][0]['user']['username']);
		self::assertSame(self::recordedQuery($line, 'documents-notes'), self::sentQuery($this->requests[0]), 'The contract tests ask Paperless as the app does.');
		self::assertSame(self::recordedQuery($line, 'document-notes'), self::sentQuery($this->requests[1]));
	}

	/** A real Paperless answers 404 for a document in its trash, which a call then leaves to the runs. */
	#[DataProvider('paperlessLines')]
	public function testPaperlessShowsNoDocumentInItsTrash(string $line): void {
		$this->responses[] = self::recorded($line, 'document-trashed');

		self::assertNull($this->service->document(1));
	}

	/** Paperless answers 404 for a document in its trash, a deleted one and one that the account may not view. */
	public function testADocumentThatPaperlessDoesNotShowIsNone(): void {
		$this->responses[] = [404, ['detail' => 'No Document matches the given query.']];

		self::assertNull($this->service->document(123));
	}

	/** @return array<string, array{int, mixed, string}> */
	public static function invalidDocumentAnswers(): array {
		return [
			'a redirect without an address' => [302, null, 'Paperless could not query document 123: HTTP 302.'],
			'another document' => [200, ['id' => 124, 'title' => 'Wasser'], 'Paperless returned no document 123.'],
			'a list' => [200, [['id' => 123]], 'Paperless returned no document 123.'],
			'text' => [200, '"document"', 'Paperless returned no document 123.'],
			'no ID' => [200, ['title' => 'Strom August'], 'Paperless returned no document 123.'],
		];
	}

	#[DataProvider('invalidDocumentAnswers')]
	public function testAnInvalidAnswerForOneDocumentFailsTheRun(int $status, mixed $body, string $message): void {
		$this->responses[] = [$status, $body];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);
		$this->service->document(123);
	}

	/** @return array<string, array{int, string, string}> the answer of Paperless and the start of what the run says of it */
	public static function failedDocumentRequests(): array {
		return [
			'an error of Paperless' => [500, '<h1>Server Error (500)</h1>', 'Paperless, or the proxy in front of it, failed with HTTP 500.'],
			'a token that Paperless refuses' => [401, '{"detail": "Invalid token."}', 'Paperless refused the API token (HTTP 401).'],
			'a permission that the account lacks' => [403, '{"detail": "You do not have permission to perform this action."}', 'Paperless refused the request (HTTP 403): the account of the API token lacks a permission.'],
			'a refused host name' => [400, self::REFUSED_HOST_PAGE, 'Paperless does not accept the host name of its URL (HTTP 400).'],
		];
	}

	/** The run of one document says why Paperless gave none and what to do, as every other request does (#447). */
	#[DataProvider('failedDocumentRequests')]
	public function testAFailedRequestForOneDocumentSaysWhatHappenedAndWhatToDo(int $status, string $body, string $explanation): void {
		$this->responses[] = [$status, $body];

		try {
			$this->service->document(123);
			self::fail('A document that Paperless did not give must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertStringStartsWith($explanation, RunError::of($exception)->message());
			self::assertStringStartsNotWith($explanation, RunError::of($exception)->translated($this->germanL10n()));
		}
	}

	public function testChecksumOfTheOriginalAndTheArchiveVersion(): void {
		$metadata = ['original_checksum' => 'aaa', 'archive_checksum' => 'bbb'];
		$this->responses = [[200, $metadata], [200, $metadata]];

		self::assertSame('aaa', $this->service->documentChecksum(123, true));
		self::assertSame('bbb', $this->service->documentChecksum(123, false));
		self::assertSame(self::URL . '/api/documents/123/metadata/', $this->requests[0]['url']);
	}

	/** @return array<string, array{mixed, string}> */
	public static function invalidMetadata(): array {
		return [
			'text instead of an object' => ['"metadata"', 'Paperless returned invalid document metadata.'],
			'missing checksum' => [['archive_checksum' => 'bbb'], 'Paperless did not return original_checksum.'],
			'empty checksum' => [['original_checksum' => ''], 'Paperless did not return original_checksum.'],
		];
	}

	#[DataProvider('invalidMetadata')]
	public function testInvalidMetadataIsRejected(mixed $body, string $message): void {
		$this->responses[] = [200, $body];

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage($message);
		$this->service->documentChecksum(123, true);
	}

	/**
	 * The answers of a real Paperless-ngx 3.x for a scan with two newer versions: the document
	 * lists them, the newest first, and its metadata describes the newest, which FileVersions
	 * gives the copy. A born-digital PDF has no archived version, and a text is of another type.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function recordedVersions(): array {
		return [
			'a PDF without an archived version' => ['version', 'digital.pdf', 'application/pdf'],
			'a text, a file of another type' => ['version-text', 'notes.txt', 'text/plain'],
		];
	}

	#[DataProvider('recordedVersions')]
	public function testTheMetadataOfANewVersionNamesItsFile(string $name, string $original, string $type): void {
		$this->responses[] = self::recorded('3', "document-{$name}");
		$this->responses[] = self::recorded('3', "metadata-{$name}");
		$recorded = self::recording('3', "document-{$name}")['body'];
		$metadata = self::recording('3', "metadata-{$name}")['body'];

		$document = $this->service->document((int)$recorded['id']);
		self::assertNotNull($document);
		$file = $this->service->documentFile((int)$recorded['id']);

		self::assertSame($recorded['versions'][0]['id'], FileVersions::newest($document));
		self::assertIsString($document['archived_file_name'], 'The fields of the document describe its first file, a scan with an archived version.');
		self::assertSame($original, $file->originalFileName);
		self::assertSame($type, $file->mimeType);
		self::assertNull($file->archiveFileName);
		self::assertNull($file->checksum(false));
		self::assertSame($metadata['original_checksum'], $file->checksum(true));
		self::assertSame($recorded['versions'][0]['checksum'], $file->checksum(true), 'The list of the versions names the checksum of each original.');
		self::assertSame(self::URL . "/api/documents/{$recorded['id']}/metadata/", $this->requests[1]['url']);
	}

	/** A document of a single file: its metadata names its archived version, with the checksums of both. */
	#[DataProvider('paperlessLines')]
	public function testTheMetadataOfADocumentNamesItsArchivedVersion(string $line): void {
		$this->responses[] = self::recorded($line, 'metadata');
		$metadata = self::recording($line, 'metadata')['body'];

		$file = $this->service->documentFile(1);

		self::assertSame(['invoice.pdf', '0000001.pdf', 'application/pdf'], [$file->originalFileName, $file->archiveFileName, $file->mimeType]);
		self::assertSame([$metadata['original_checksum'], $metadata['archive_checksum']], [$file->checksum(true), $file->checksum(false)]);
	}

	/** @return array<string, array{array<string, mixed>, string|null, string|null}> the metadata, the name of the archived version and its checksum */
	public static function archivedVersions(): array {
		return [
			'in the folder of a storage path' => [['has_archive_version' => true, 'archive_media_filename' => 'Example GmbH/2026/Letter.pdf', 'archive_checksum' => 'bbb'], 'Letter.pdf', 'bbb'],
			'without a name' => [['has_archive_version' => true, 'archive_media_filename' => null, 'archive_checksum' => 'bbb'], null, null],
			'without one' => [['has_archive_version' => false, 'archive_media_filename' => null, 'archive_checksum' => null], null, null],
		];
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('archivedVersions')]
	public function testTheArchivedVersionOfTheNewestFileIsNamedWithoutItsFolders(array $metadata, ?string $name, ?string $checksum): void {
		$this->responses[] = [200, $metadata + ['original_filename' => '', 'original_mime_type' => 'application/pdf', 'original_checksum' => 'aaa']];

		$file = $this->service->documentFile(1);

		self::assertSame([$name, $checksum, null], [$file->archiveFileName, $file->checksum(false), $file->originalFileName]);
	}

	/** @return array<string, array{mixed, string}> */
	public static function invalidFileMetadata(): array {
		return [
			'text instead of an object' => ['"metadata"', 'Paperless returned invalid document metadata.'],
			'no word on the archived version' => [['original_checksum' => 'aaa'], 'Paperless did not return has_archive_version.'],
		];
	}

	#[DataProvider('invalidFileMetadata')]
	public function testMetadataWithoutTheFileIsRejected(mixed $body, string $message): void {
		$this->responses[] = [200, $body];

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage($message);
		$this->service->documentFile(123);
	}

	public function testUploadSendsTheFileAndReturnsTheTask(): void {
		$sent = [];
		$this->responses[] = function (array $options) use (&$sent): array {
			$sent = $this->uploadedFile($options);
			return [200, '"4f1e0f9a-task"'];
		};

		self::assertSame('4f1e0f9a-task', $this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf'));

		$request = $this->requests[0];
		self::assertSame('POST', $request['method']);
		self::assertSame(self::URL . '/api/documents/post_document/', $request['url']);
		self::assertSame(['name' => 'document', 'filename' => 'police.pdf', 'content' => '%PDF-inbox', 'size' => 10], $sent);
		self::assertCount(1, $request['options']['multipart'], 'Without tags, the file is the only part.');
		self::assertSame('application/json; version=9', $request['options']['headers']['Accept']);
		self::assertTransferLimits($request['options']);
		self::assertFalse($request['options']['http_errors'], 'Errors must come back as responses, with the reason in their body.');
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'), 'The copy of the file must be removed.');
	}

	/**
	 * Names of files and the name that the upload sends: without its quotation marks, which
	 * Django's parser of the header would end the name at, so that what follows one can't cut the
	 * name or add a filename; a name without one goes as it is.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function namesOfUploads(): array {
		return [
			'a quotation mark before a semicolon' => ['scan_document_2.pdf";x.pdf', 'scan_document_2.pdf;x.pdf'],
			'a second filename' => ['a"; filename="scan_document_2.pdf', 'a; filename=scan_document_2.pdf'],
			'an extended filename' => ['x"; filename*=utf-8\'\'scan_document_2.pdf', 'x; filename*=utf-8\'\'scan_document_2.pdf'],
			'a quotation mark' => ['a"b.pdf', 'ab.pdf'],
			'a semicolon' => ['a;b.pdf', 'a;b.pdf'],
			'an apostrophe and letters of other scripts' => ['Müller\'s 収据.pdf', 'Müller\'s 収据.pdf'],
		];
	}

	#[DataProvider('namesOfUploads')]
	public function testAnUploadSendsTheNameOfItsFileWithoutQuotationMarks(string $name, string $sent): void {
		$this->responses[] = function (array $options) use (&$file): array {
			$file = $this->uploadedFile($options);
			return [200, '"4f1e0f9a-task"'];
		};

		$this->service->uploadDocument($this->source('%PDF-inbox'), $name);

		self::assertIsArray($file);
		self::assertSame($sent, $file['filename']);
	}

	/** Paperless takes the tags of a new document as one field tags for each, after the file. */
	public function testUploadSendsEachTagAsAPartOfItsOwn(): void {
		$sent = [];
		$this->responses[] = function (array $options) use (&$sent): array {
			$sent = $this->uploadedFile($options);
			return [200, '"task"'];
		};

		self::assertSame('task', $this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf', [12, 7]));

		$parts = $this->requests[0]['options']['multipart'];
		self::assertSame('%PDF-inbox', $sent['content']);
		self::assertSame(['name' => 'tags', 'contents' => '12'], $parts[1]);
		self::assertSame(['name' => 'tags', 'contents' => '7'], $parts[2]);
		self::assertCount(3, $parts);
	}

	/** The correspondent and the document type that a folder of the inbox names go with the file, after its tags. */
	public function testUploadSendsTheCorrespondentAndTheDocumentType(): void {
		$this->responses = [[200, '"task"'], [200, '"task"']];

		$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf', [12], null, 4, 7);
		$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf', [], null, null, 7);

		$parts = array_map(static fn (array $request): array => array_slice($request['options']['multipart'], 1), $this->requests);
		self::assertSame([['name' => 'tags', 'contents' => '12'], ['name' => 'correspondent', 'contents' => '4'], ['name' => 'document_type', 'contents' => '7']], $parts[0]);
		self::assertSame([['name' => 'document_type', 'contents' => '7']], $parts[1]);
	}

	/** The values of the custom fields that a folder of the inbox names go with the file as one JSON object, by the IDs of the fields. */
	public function testUploadSendsTheValuesOfCustomFields(): void {
		$this->responses = [[200, '"task"']];

		$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf', [12], null, null, null, [3 => 'Größe/Haus', 1 => 12, 4 => true]);

		self::assertSame([['name' => 'tags', 'contents' => '12'], ['name' => 'custom_fields', 'contents' => '{"3":"Größe\\/Haus","1":12,"4":true}']], array_slice($this->requests[0]['options']['multipart'], 1));
	}

	/** @return array<string, array{array<string, string>, bool}> the header of the answer, and whether an upload may set the fields */
	public static function uploadVersions(): array {
		return [
			'2.18.4, which refuses a file with values' => [['X-Version' => '2.18.4'], false],
			'2.19.0' => [['X-Version' => '2.19.0'], true],
			'3.6.3' => [['X-Version' => '3.6.3'], true],
			'an answer without its version' => [[], false],
		];
	}

	/** @param array<string, string> $headers */
	#[DataProvider('uploadVersions')]
	public function testAnUploadSetsCustomFieldsOnlyWherePaperlessTakesThem(array $headers, bool $taken): void {
		$this->responses = [[200, ['count' => 1, 'results' => [['id' => 3, 'name' => 'Project', 'data_type' => 'string']]], $headers]];

		self::assertSame($taken ? ['3' => ['name' => 'Project', 'type' => 'string', 'options' => []]] : [], $this->service->uploadFields());
	}

	/** An account without the permission for custom fields sends its files as before; any other failure holds those that may need the list. */
	public function testAnAccountThatMayNotListTheCustomFieldsSetsNone(): void {
		$this->responses = [[403, ['detail' => 'You do not have permission to perform this action.']], [500, 'Server Error']];

		self::assertSame([], $this->service->uploadFields());
		$this->expectException(PaperlessRequestException::class);
		$this->service->uploadFields();
	}

	/** The saved views by their names, and one with its rules, as Paperless-ngx 2.x and 3.x answer. */
	public function testReadsTheSavedViews(): void {
		$view = ['id' => 3, 'name' => 'Taxes', 'show_on_dashboard' => false, 'sort_field' => 'created', 'filter_rules' => [['rule_type' => 6, 'value' => '5'], ['rule_type' => 4, 'value' => null]], 'owner' => 3];
		$this->responses = [[200, ['count' => 1, 'results' => [$view]]], [200, $view, ['X-Version' => '3.6.3']]];

		self::assertSame(['3' => 'Taxes'], $this->service->savedViews());
		$read = $this->service->savedView(3);

		self::assertSame([self::URL . '/api/saved_views/', self::URL . '/api/saved_views/3/'], array_column($this->requests, 'url'));
		self::assertEquals(new SavedView(3, 'Taxes', [['type' => 6, 'value' => '5'], ['type' => 4, 'value' => null]], '3.6.3'), $read);
	}

	/** Paperless answers 404 for a deleted view and for one of another user alike. */
	public function testAViewThatPaperlessDoesNotShowIsNone(): void {
		$this->responses[] = static fn (): never => throw new RuntimeException('404 Not Found', 404);

		self::assertNull($this->service->savedView(3));
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function brokenViews(): array {
		return [
			'without its rules, which would show every document' => [['id' => 3, 'name' => 'Taxes'], 'Paperless returned no saved view 3.'],
			'another view' => [['id' => 4, 'name' => 'Taxes', 'filter_rules' => []], 'Paperless returned no saved view 3.'],
			'a rule without its type' => [['id' => 3, 'name' => 'Taxes', 'filter_rules' => [['value' => '5']]], 'Paperless returned a rule without its type for the saved view 3.'],
			'a rule that is none' => [['id' => 3, 'name' => 'Taxes', 'filter_rules' => ['tags']], 'Paperless returned a rule without its type for the saved view 3.'],
		];
	}

	/** @param array<string, mixed> $answer */
	#[DataProvider('brokenViews')]
	public function testAViewWithoutItsRulesIsAFailure(array $answer, string $message): void {
		$this->responses[] = [200, $answer];
		$this->expectExceptionMessage($message);

		$this->service->savedView(3);
	}

	/** The documents of a view come by the filters of its rules, with their IDs alone, all of them or those of a list. */
	public function testReadsTheDocumentsOfAView(): void {
		$page = static fn (int ...$ids): array => [200, ['count' => count($ids), 'results' => array_map(static fn (int $id): array => ['id' => $id], $ids)]];
		$this->responses = [$page(1, 5), $page(5), $page(1)];
		$view = new SavedView(3, 'Taxes', [['type' => 6, 'value' => '5'], ['type' => 20, 'value' => 'rent']], '3.6.3');

		self::assertEquals(new PaperlessScan([['id' => 1], ['id' => 5]], true, 2), $this->service->viewedDocuments($view));
		self::assertEquals(new PaperlessScan([['id' => 5]], true, 1), $this->service->viewedDocuments($view, [5, 7]));
		self::assertEquals(new PaperlessScan([['id' => 1]], true, 1), $this->service->searchableDocuments([1, 5]));

		$asked = ['ordering' => 'id', 'fields' => 'id', 'truncate_content' => 'true'];
		$pages = ['page' => 1, 'page_size' => 1000];
		self::assertSame([self::URL . '/api/documents/'], array_values(array_unique(array_column($this->requests, 'url'))));
		self::assertEquals([
			$asked + ['tags__id__all' => '5', 'query' => 'rent'] + $pages,
			$asked + ['id__in' => '5,7', 'tags__id__all' => '5', 'query' => 'rent'] + $pages,
			$asked + ['id__in' => '1,5', 'query' => 'added:[19700101 to 21000101]'] + $pages,
		], array_map(static fn (array $request): mixed => $request['options']['query'], $this->requests));
	}

	/** Per-user ownership gives a document its owner, and changes nothing else of it. */
	public function testGivesADocumentItsOwner(): void {
		$this->responses[] = [200, ['id' => 77, 'owner' => 5]];

		$this->service->setOwner(77, 5);

		$request = $this->requests[0];
		self::assertSame(['PATCH', self::URL . '/api/documents/77/', ['owner' => 5]], [$request['method'], $request['url'], $request['options']['json']]);
		self::assertSame('Token secret-token', $request['options']['headers']['Authorization']);
		self::assertFalse($request['options']['http_errors'], 'Errors must come back as responses, with the reason in their body.');
	}

	/** "No owner" of the imported documents sends null, not 0 or an empty text, which Paperless refuses. */
	public function testTakesTheOwnerFromADocument(): void {
		$this->responses[] = [200, ['id' => 77, 'owner' => null]];
		$this->responses[] = [403, ['detail' => 'Insufficient permissions.']];

		$this->service->setOwner(77, null);
		self::assertSame(['owner' => null], $this->requests[0]['options']['json']);

		$this->expectException(PaperlessOwnerException::class);
		$this->expectExceptionMessage('Paperless did not take the owner from the document 77: HTTP 403: Insufficient permissions.');
		$this->service->setOwner(77, null);
	}

	/**
	 * Paperless-ngx 2.x and 3.x take the owner from a document as the app asks for it, and answer
	 * with the document, which the account still sees.
	 */
	#[DataProvider('paperlessLines')]
	public function testPaperlessTakesTheOwnerAway(string $line): void {
		$recording = self::recording($line, 'clear-owner');
		$this->responses[] = [$recording['status'], $recording['body']];

		$this->service->setOwner(77, null);

		self::assertSame([200, null], [$recording['status'], $recording['body']['owner']]);
		self::assertStringStartsWith('PATCH /api/documents/', $recording['request']);
	}

	/**
	 * Paperless-ngx 2.x saves the owner, then reads the document again as the account, which no
	 * longer sees a document that it gave away without the permission View: the 404 is a success.
	 */
	public function testADocumentThatTheAccountNoLongerSeesHasItsOwner(): void {
		$this->responses[] = [404, ['detail' => 'No Document matches the given query.']];

		$this->service->setOwner(77, 5);

		self::assertCount(1, $this->requests);
	}

	/** The ID of the account, which per-user ownership needs to tell the uploads of the app from the documents of the users. */
	public function testNamesTheIdOfTheAccount(): void {
		$this->responses[] = [200, ['user' => ['id' => 9, 'is_superuser' => false], 'permissions' => ['view_document']]];
		$this->responses[] = [403, ['detail' => 'You do not have permission to perform this action.']];

		self::assertSame([9, null], [$this->service->accountId(), $this->service->accountId()]);
		self::assertSame(self::URL . '/api/ui_settings/', $this->requests[0]['url']);
	}

	/** @return array<string, array{int, mixed, string, bool}> the answer of Paperless, the message of the failure and whether it repeats for good */
	public static function refusedOwners(): array {
		return [
			'an account that may not change the document' => [403, ['detail' => 'Insufficient permissions.'], 'Paperless did not make the user 5 the owner of the document 77: HTTP 403: Insufficient permissions.', true],
			'an owner that Paperless does not take' => [400, ['owner' => ['Invalid pk "5" - object does not exist.']], 'Paperless did not make the user 5 the owner of the document 77: HTTP 400: owner: Invalid pk "5" - object does not exist.', true],
			'an answer without a reason' => [502, '', 'Paperless did not make the user 5 the owner of the document 77: HTTP 502.', false],
		];
	}

	/** A Paperless that refuses the host name of its URL says nothing about the owner, although 400 is a refusal that repeats. */
	public function testARefusedHostNameIsNoRefusalOfAnOwnerOrATag(): void {
		$this->responses[] = [400, self::REFUSED_HOST_PAGE];
		$this->responses[] = [400, self::REFUSED_HOST_PAGE];

		foreach ([fn () => $this->service->setOwner(77, 5), fn () => $this->service->createTag('Steuer')] as $change) {
			try {
				$change();
				self::fail('A refused host name must be reported.');
			} catch (PaperlessHostException $exception) {
				self::assertSame(self::REFUSED_HOST_RUN, $exception->getMessage());
			}
		}
	}

	/** A refusal that repeats for the same document, such as 403, tells itself from one that may pass, such as 502 (#439). */
	#[DataProvider('refusedOwners')]
	public function testAnOwnerThatPaperlessRefusesIsReportedWithItsReason(int $status, mixed $body, string $message, bool $permanent): void {
		$this->responses[] = [$status, $body];

		try {
			$this->service->setOwner(77, 5);
			self::fail('The refusal must throw.');
		} catch (PaperlessOwnerException $exception) {
			self::assertSame([$message, $status, $permanent], [$exception->getMessage(), $exception->statusCode, $exception->permanent()]);
		}
	}

	/**
	 * The setup of the account finds its user by the filter of the username, and compares the
	 * username itself, as Django does, case and all: a Paperless that ignores the filter lists
	 * every user.
	 */
	public function testFindsAUserByItsUsername(): void {
		$this->responses[] = [200, ['count' => 3, 'next' => null, 'previous' => null, 'results' => [
			['id' => 3, 'username' => 'Nextcloud-Sync', 'is_superuser' => false],
			['id' => 'x', 'username' => 'nextcloud-sync'],
			['id' => 4, 'username' => 'nextcloud-sync', 'is_superuser' => false],
		]]];
		$this->responses[] = [200, self::page(0)];

		self::assertSame(['id' => 4, 'superuser' => false], $this->service->user('nextcloud-sync'));
		self::assertNull($this->service->user('nobody'));
		self::assertSame(['GET', self::URL . '/api/users/'], [$this->requests[0]['method'], $this->requests[0]['url']]);
		self::assertSame(['page' => 1, 'page_size' => 1000, 'username__iexact' => 'nextcloud-sync'], $this->requests[0]['options']['query']);
		self::assertFalse($this->requests[0]['options']['http_errors']);
	}

	/**
	 * The setup of the account against the answers of Paperless-ngx 2.x and 3.x that the contract
	 * tests recorded: no user of the name, the user that it created, which the filter finds, a
	 * second user of the same name, which Paperless refuses, and the update.
	 */
	#[DataProvider('paperlessLines')]
	public function testTheSetupOfTheAccountReadsTheAnswersOfPaperless(string $line): void {
		$created = self::recording($line, 'user-created')['body'];
		self::assertIsArray($created);
		self::assertIsInt($created['id']);
		$this->responses[] = self::recorded($line, 'user-missing');
		$this->responses[] = self::recorded($line, 'user-created');
		$this->responses[] = self::recorded($line, 'user-found');
		$this->responses[] = self::recorded($line, 'user-exists');
		$this->responses[] = self::recorded($line, 'user-updated');

		self::assertNull($this->service->user('contract-setup'));
		$this->service->createUser('contract-setup', 'random-password', ['view_document', 'view_uisettings']);
		self::assertSame(['id' => $created['id'], 'superuser' => false], $this->service->user('contract-setup'));
		try {
			$this->service->createUser('contract-setup', 'random-password', ['view_document']);
			self::fail('Paperless refused a second user of the same name, but the client says it created one.');
		} catch (InvalidSettingException $exception) {
			self::assertSame('Paperless did not create the user contract-setup: username: A user with that username already exists.', $exception->getMessage());
		}
		$this->service->updateUser($created['id'], 'random-password', ['view_document', 'add_document']);
		self::assertSame(self::recordedQuery($line, 'user-missing'), self::sentQuery($this->requests[0]));
	}

	/** A superuser, as Paperless-ngx 2.x and 3.x list it, which the setup never takes over. */
	#[DataProvider('paperlessLines')]
	public function testNamesASuperuserAsPaperlessListsIt(string $line): void {
		$this->responses[] = self::recorded($line, 'users');

		$user = $this->service->user('contract-admin');

		self::assertNotNull($user);
		self::assertTrue($user['superuser']);
	}

	/** @return array<string, array{int, mixed, class-string<\Throwable>, string}> the answer, the failure and its message */
	public static function refusedUserLists(): array {
		return [
			'a token that Paperless doesn\'t know' => [401, ['detail' => 'Invalid token.'], InvalidSettingException::class, 'Paperless refused this token (HTTP 401). Copy the token of a superuser of Paperless, under My Profile in the menu of its account.'],
			'a token of no superuser' => [403, ['detail' => 'You do not have permission to perform this action.'], InvalidSettingException::class, 'Paperless does not let the account of this token manage users (HTTP 403). Use the token of a superuser of Paperless.'],
			'an error of Paperless' => [500, '<h1>Server Error (500)</h1>', RuntimeException::class, 'Paperless did not list its users: HTTP 500.'],
			'no list' => [200, ['detail' => 'Not a list.'], RuntimeException::class, 'Paperless did not list its users: HTTP 200.'],
		];
	}

	/** @param class-string<\Throwable> $failure */
	#[DataProvider('refusedUserLists')]
	public function testAUserListThatPaperlessRefusesSaysWhy(int $status, mixed $body, string $failure, string $message): void {
		$this->responses[] = [$status, $body];

		try {
			$this->service->user('nextcloud-sync');
			self::fail('Paperless answered no list of users, but the client found one.');
		} catch (\Throwable $exception) {
			self::assertInstanceOf($failure, $exception);
			self::assertSame($message, $exception->getMessage());
			if ($exception instanceof InvalidSettingException) {
				self::assertSame('account_token', $exception->setting, 'The page moves the focus to the token of the superuser.');
			}
		}
	}

	/** A new user that is no superuser, with exactly the permissions of the app, by their codenames. */
	public function testCreatesAUser(): void {
		$this->responses[] = [201, ['id' => 12, 'username' => 'nextcloud-sync', 'password' => '**********', 'is_superuser' => false]];

		$this->service->createUser('nextcloud-sync', 'random-password', ['view_document', 'view_uisettings']);

		$request = $this->requests[0];
		self::assertSame(['POST', self::URL . '/api/users/'], [$request['method'], $request['url']]);
		self::assertSame([
			'username' => 'nextcloud-sync',
			'password' => 'random-password',
			'is_active' => true,
			'is_staff' => false,
			'is_superuser' => false,
			'user_permissions' => ['view_document', 'view_uisettings'],
		], $request['options']['json']);
		self::assertSame('Token secret-token', $request['options']['headers']['Authorization']);
		self::assertFalse($request['options']['http_errors'], 'Errors must come back as responses, with the reason in their body.');
	}

	/** @return array<string, array{int, mixed, class-string<\Throwable>, string, string}> the answer, the failure, its message and its setting */
	public static function refusedUsers(): array {
		return [
			'a username that exists' => [400, ['username' => ['A user with that username already exists.']], InvalidSettingException::class, 'Paperless did not create the user nextcloud-sync: username: A user with that username already exists.', 'account_username'],
			'a token of no superuser' => [403, ['detail' => 'You do not have permission to perform this action.'], InvalidSettingException::class, 'Paperless does not let the account of this token manage users (HTTP 403). Use the token of a superuser of Paperless.', 'account_token'],
			'an error of Paperless' => [500, ['detail' => 'Database is locked.'], RuntimeException::class, 'Paperless did not create the user nextcloud-sync: HTTP 500: Database is locked.', ''],
		];
	}

	/** @param class-string<\Throwable> $failure */
	#[DataProvider('refusedUsers')]
	public function testAUserThatPaperlessDoesntCreateIsReportedWithItsReason(int $status, mixed $body, string $failure, string $message, string $setting): void {
		$this->responses[] = [$status, $body];

		try {
			$this->service->createUser('nextcloud-sync', 'random-password', ['view_document']);
			self::fail('Paperless created no user, but the client says it did.');
		} catch (\Throwable $exception) {
			self::assertInstanceOf($failure, $exception);
			self::assertSame($message, $exception->getMessage());
			self::assertSame($setting, $exception instanceof InvalidSettingException ? $exception->setting : '');
			self::assertStringNotContainsString('random-password', $exception->getMessage());
		}
	}

	/** An update gives the user exactly the permissions and a new password, makes it active, and takes Admin away. */
	public function testUpdatesAUser(): void {
		$this->responses[] = [200, ['id' => 7, 'username' => 'nextcloud-sync', 'password' => '**********']];

		$this->service->updateUser(7, 'random-password', ['view_document']);

		$request = $this->requests[0];
		self::assertSame(['PATCH', self::URL . '/api/users/7/'], [$request['method'], $request['url']]);
		self::assertSame(['password' => 'random-password', 'is_active' => true, 'is_staff' => false, 'user_permissions' => ['view_document']], $request['options']['json']);
	}

	/** @return array<string, array{int, mixed, class-string<\Throwable>, string}> the answer, the failure and its message */
	public static function refusedUpdates(): array {
		return [
			'a token that Paperless doesn\'t know' => [401, ['detail' => 'Invalid token.'], InvalidSettingException::class, 'Paperless refused this token (HTTP 401). Copy the token of a superuser of Paperless, under My Profile in the menu of its account.'],
			'a user that is gone' => [404, ['detail' => 'No User matches the given query.'], RuntimeException::class, 'Paperless did not change the user 7: HTTP 404: No User matches the given query.'],
			'an answer without a reason' => [502, '', RuntimeException::class, 'Paperless did not change the user 7: HTTP 502.'],
		];
	}

	/** @param class-string<\Throwable> $failure */
	#[DataProvider('refusedUpdates')]
	public function testAnUpdateThatPaperlessRefusesIsReportedWithItsReason(int $status, mixed $body, string $failure, string $message): void {
		$this->responses[] = [$status, $body];

		$this->expectException($failure);
		$this->expectExceptionMessage($message);

		$this->service->updateUser(7, 'random-password', ['view_document']);
	}

	/** Paperless gives the token of a user for its username and password, as a stream too. */
	public function testGetsTheTokenOfAUser(): void {
		$body = fopen('php://memory', 'r+');
		self::assertIsResource($body);
		fwrite($body, '{"token": " token-of-the-app "}');
		rewind($body);
		$this->responses[] = [200, $body];

		self::assertSame('token-of-the-app', $this->service->userToken('nextcloud-sync', 'random-password'));

		$request = $this->requests[0];
		self::assertSame(['POST', self::URL . '/api/token/'], [$request['method'], $request['url']]);
		self::assertSame(['username' => 'nextcloud-sync', 'password' => 'random-password'], $request['options']['json']);
	}

	/** @return array<string, array{int, mixed, string}> the answer and the message of the failure */
	public static function refusedTokens(): array {
		return [
			'a wrong password' => [400, ['non_field_errors' => ['Unable to log in with provided credentials.']], 'Paperless did not give the token of the user nextcloud-sync: HTTP 400: Unable to log in with provided credentials.'],
			'an answer without a token' => [200, ['token' => ' '], 'Paperless did not give the token of the user nextcloud-sync: HTTP 200.'],
		];
	}

	#[DataProvider('refusedTokens')]
	public function testATokenThatPaperlessDoesntGiveIsReportedWithItsReason(int $status, mixed $body, string $message): void {
		$this->responses[] = [$status, $body];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);

		$this->service->userToken('nextcloud-sync', 'random-password');
	}

	/** The connection checklist counts the documents of each user of Paperless, and those without an owner. */
	public function testCountsTheDocumentsOfAnOwner(): void {
		$this->responses[] = [200, self::page(12)];
		$this->responses[] = [200, self::page(3)];

		self::assertSame([12, 3], [$this->service->ownedDocuments(5), $this->service->ownedDocuments(null)]);
		self::assertSame([
			['page' => 1, 'page_size' => 1, 'owner__id' => 5],
			['page' => 1, 'page_size' => 1, 'owner__isnull' => 1],
		], array_map(static fn (array $request): mixed => $request['options']['query'], $this->requests));
	}

	/**
	 * In per-user ownership, the documents of the users are theirs, not the account's: a superuser
	 * sees their trash, any other account gets the note about the trash of other owners.
	 *
	 * @return array<string, array{array{0: int, 1: mixed}, ConnectionCheck}>
	 */
	public static function perUserAccounts(): array {
		$hint = self::PER_USER_TRASH_HINT;

		return [
			'a superuser' => [[200, self::account(true, [])], ConnectionCheck::passed('trash', 'Visible to the account: %s', ['1'])],
			'another account' => [[200, self::account(false, [])], ConnectionCheck::warning('trash', 'Visible to the account: %s', ['1'], $hint)],
			'an account without View for UI Settings' => [[403, ['detail' => 'You do not have permission to perform this action.']], ConnectionCheck::warning('trash', 'Visible to the account: %s', ['1'], $hint)],
		];
	}

	/** @param array{0: int, 1: mixed} $account */
	#[DataProvider('perUserAccounts')]
	public function testTheLineOfTheTrashKnowsPerUserOwnership(array $account, ConnectionCheck $trash): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = $account;
		for ($list = 0; $list < 5; ++$list) {
			$this->responses[] = [200, self::page(1)];
		}

		$checks = $this->preflight(['ownership' => 'per-user', 'inbox_enabled' => false, 'send_group' => '']);

		self::assertEquals($trash, $checks[2]);
	}

	/**
	 * What each note of the trash has to get across, in English and in German, which is what an
	 * administrator reads it for.
	 *
	 * @return array<string, array{string, string, string, string, string}>
	 */
	public static function notesOfTheTrash(): array {
		$optional = ['Optional: make the account of the app', 'This does not go together with per-user ownership.'];
		$optionalGerman = ['Optional: Mach das Konto der App', 'Das geht nicht zusammen mit Eigentum je Benutzer.'];

		return [
			'the owners are unknown' => [self::TRASH_HINT, ...$optional, ...$optionalGerman],
			'the account is unknown' => [self::TRASH_UNKNOWN_HINT, ...$optional, ...$optionalGerman],
			'the account sees documents of others' => [self::FOREIGN_DOCUMENTS_HINT, ...$optional, ...$optionalGerman],
			'per-user ownership' => [self::PER_USER_TRASH_HINT, 'Leave the owners as they are:', 'per-user ownership gives each document', 'Lass die Eigentümer, wie sie sind:', 'Das Eigentum je Benutzer gibt jedes Dokument'],
		];
	}

	/** Synchronization works, only deletions come late, why, and that the account of the app need not own anything. */
	#[DataProvider('notesOfTheTrash')]
	public function testANoteOfTheTrashSaysPlainlyWhatItMeansInBothLanguages(string $note, string $owner, string $ownership, string $germanOwner, string $germanOwnership): void {
		$root = __DIR__ . '/../../..';
		$catalog = json_decode((string)file_get_contents("{$root}/l10n/de.json"), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($catalog);
		self::assertIsArray($catalog['translations']);
		$setting = 'Required consecutive missing scans';
		$direct = 'Also delete copies of documents that disappeared without passing the Paperless trash';
		self::assertStringContainsString("t('{$direct}')", (string)file_get_contents("{$root}/templates/settings.php"), 'The note names this setting of the page.');
		self::assertStringContainsString("t('{$setting}')", (string)file_get_contents("{$root}/templates/settings.php"), 'The note names this setting of the page.');
		$german = $catalog['translations'][$note] ?? null;
		self::assertIsString($german);
		$germanSetting = $catalog['translations'][$setting] ?? null;
		self::assertIsString($germanSetting);
		$germanDirect = $catalog['translations'][$direct] ?? null;
		self::assertIsString($germanDirect);

		foreach (['Synchronization works despite this note; only deletions in Paperless arrive later.', 'in its trash only its own documents and those without an owner', '"' . $setting . '"', 'Keep "' . $direct . '" off, so that such a copy is not deleted.', $owner, $ownership] as $words) {
			self::assertStringContainsString($words, $note);
		}
		foreach (['Die Synchronisation funktioniert trotz dieses Hinweises, nur Löschungen in Paperless kommen später an.', 'im Papierkorb nur seine eigenen Dokumente und die ohne Eigentümer', '„' . $germanSetting . '“', 'Lass „' . $germanDirect . '“ aus, damit so eine Kopie nicht gelöscht wird.', $germanOwner, $germanOwnership] as $words) {
			self::assertStringContainsString($words, $german);
		}
	}

	/** A new tag that Paperless assigns to no other document on its own: its matching algorithm is None. */
	public function testCreatesATagWithoutAMatch(): void {
		$this->responses[] = [201, ['id' => 41, 'name' => 'Steuer', 'matching_algorithm' => 0]];

		self::assertSame(41, $this->service->createTag('Steuer'));

		$request = $this->requests[0];
		self::assertSame('POST', $request['method']);
		self::assertSame(self::URL . '/api/tags/', $request['url']);
		self::assertSame(['name' => 'Steuer', 'matching_algorithm' => 0, 'owner' => null], $request['options']['json'], 'The new tag has no match and no owner.');
		self::assertSame('application/json; version=9', $request['options']['headers']['Accept']);
		self::assertSame('Token secret-token', $request['options']['headers']['Authorization']);
		self::assertFalse($request['options']['http_errors'], 'Errors must come back as responses, with the reason in their body.');
		self::assertSame(60, $request['options']['timeout']);
		self::assertArrayNotHasKey('nextcloud', $request['options'], 'The local network stays closed unless the setting opens it.');
	}

	public function testCreatesATagAlsoInAPaperlessOfTheLocalNetwork(): void {
		$this->responses[] = [201, ['id' => '42']];

		self::assertSame(42, $this->client(localNetwork: true)->createTag('2026'));

		self::assertSame(['allow_local_address' => true], $this->requests[0]['options']['nextcloud']);
	}

	/** @return array<string, array{int, mixed, string}> the answer of Paperless and the message of the failure */
	public static function failedTagCreations(): array {
		return [
			'an account without Add for Tags' => [403, ['detail' => 'You do not have permission to perform this action.'], 'Paperless could not create the tag Steuer: HTTP 403: You do not have permission to perform this action.'],
			'a name that is too long' => [400, ['name' => ['Ensure this field has no more than 128 characters.']], 'Paperless could not create the tag Steuer: HTTP 400: name: Ensure this field has no more than 128 characters.'],
			'an answer without a reason' => [502, '', 'Paperless could not create the tag Steuer: HTTP 502.'],
		];
	}

	#[DataProvider('failedTagCreations')]
	public function testATagThatPaperlessDoesNotCreateIsReportedWithItsReason(int $status, mixed $body, string $message): void {
		$this->responses[] = [$status, $body];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);

		$this->service->createTag('Steuer');
	}

	/** @return array<string, array{mixed}> answers to the creation of a tag that name no tag */
	public static function answersWithoutATag(): array {
		return [
			'no ID' => [['name' => 'Steuer']],
			'an ID of zero' => [['id' => 0]],
			'a text' => ['"created"'],
		];
	}

	#[DataProvider('answersWithoutATag')]
	public function testATagWithoutAnIdIsRejected(mixed $body): void {
		$this->responses[] = [201, $body];

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Paperless did not return the ID of the new tag Steuer.');

		$this->service->createTag('Steuer');
	}

	public function testFileWithoutASizeIsSentWithOne(): void {
		$sent = [];
		$this->responses[] = function (array $options) use (&$sent): array {
			$sent = $this->uploadedFile($options);
			return [200, '"task"'];
		};
		$source = UnsizedStream::open('%PDF-on-object-storage');
		self::assertFalse(fstat($source), 'A file on object storage has no size.');

		$this->service->uploadDocument($source, 'police.pdf');

		self::assertSame('%PDF-on-object-storage', $sent['content']);
		self::assertSame(22, $sent['size'], 'Without a size the request has no Content-Length, and Paperless sees no file.');
	}

	/** @return array<string, array{string}> what the storage gives for the file "%PDF-inbox" */
	public static function otherContents(): array {
		return [
			'a file that someone saved meanwhile' => ['%PDF-other'],
			'the part before a storage broke off' => ['%PDF-in'],
			'nothing of it' => [''],
		];
	}

	/**
	 * The app looks for the content of a file in Paperless and then reads the file again for its
	 * upload, and the file leaves the inbox once Paperless has it: any other content than the one
	 * that the app looked for stays, and nothing goes to Paperless.
	 */
	#[DataProvider('otherContents')]
	public function testAnUploadSendsOnlyTheContentThatTheAppLookedFor(string $content): void {
		$expected = DocumentFingerprint::of($this->source('%PDF-inbox'));

		try {
			$this->service->uploadDocument($this->source($content), 'police.pdf', [], $expected);
			self::fail('Another content must not go to Paperless.');
		} catch (ChangedFileException $exception) {
			self::assertSame('The file changed while it was read, or its storage gave only a part of it, so it did not go to Paperless', $exception->getMessage());
		}
		self::assertSame([], $this->requests);
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));

		$sent = [];
		$this->responses[] = function (array $options) use (&$sent): array {
			$sent = $this->uploadedFile($options);
			return [200, '"4f1e0f9a-task"'];
		};
		self::assertSame('4f1e0f9a-task', $this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf', [], $expected));
		self::assertSame('%PDF-inbox', $sent['content']);
	}

	public function testEmptyFileIsRefusedWithoutARequest(): void {
		try {
			$this->service->uploadDocument($this->source(''), 'empty.pdf');
			self::fail('An empty file must be refused.');
		} catch (PaperlessUploadException $exception) {
			self::assertSame('The file is empty.', $exception->getMessage());
			self::assertTrue($exception->permanent);
		}
		self::assertSame([], $this->requests);
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));
	}

	public function testUploadNeedsATemporaryFile(): void {
		$tempManager = $this->createStub(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn(false);
		$clientService = $this->createStub(IClientService::class);
		$clientService->method('newClient')->willReturn($this->createStub(IClient::class));
		$service = new PaperlessApiService(new PaperlessConnection(self::URL, 'secret-token', false), $clientService, $tempManager, $this->createStub(IRemoteHostValidator::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not create a temporary Paperless upload file.');
		$service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
	}

	public function testUploadThatCannotBeCopiedIsReported(): void {
		$directory = sys_get_temp_dir() . '/paperless-sync-test-' . bin2hex(random_bytes(4));
		mkdir($directory);
		$tempManager = $this->createStub(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn($directory);
		$clientService = $this->createStub(IClientService::class);
		$clientService->method('newClient')->willReturn($this->createStub(IClient::class));
		$service = new PaperlessApiService(new PaperlessConnection(self::URL, 'secret-token', false), $clientService, $tempManager, $this->createStub(IRemoteHostValidator::class));
		$warnings = [];
		set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		}, E_WARNING);

		try {
			$service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('A file that cannot be copied must be reported.');
		} catch (RuntimeException $exception) {
			self::assertNotInstanceOf(PaperlessUploadException::class, $exception);
			self::assertSame('Could not copy the file for the Paperless upload.', $exception->getMessage());
		} finally {
			restore_error_handler();
			rmdir($directory);
		}
		self::assertCount(1, $warnings);
	}

	/** @return array<string, array{mixed, string}> */
	public static function uploadTasks(): array {
		return [
			'task ID' => [['task_id' => 'abc', 'id' => 'other'], 'abc'],
			'numeric ID' => [['id' => 17], '17'],
			'data field' => [['task_id' => ['nested'], 'data' => 'def'], 'def'],
		];
	}

	#[DataProvider('uploadTasks')]
	public function testUploadAcceptsTheTaskInAnObject(mixed $body, string $task): void {
		$this->responses[] = [200, $body];

		self::assertSame($task, $this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf'));
	}

	public function testUploadWithoutATaskIsRejected(): void {
		$this->responses[] = [200, ['detail' => 'Accepted']];

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Paperless returned an invalid upload task response.');
		$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
	}

	public function testUploadRequiresASource(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('A readable upload stream is required.');
		$this->service->uploadDocument('not a stream', 'police.pdf');
	}

	/** @return array<string, array{int, mixed, string, bool}> */
	public static function refusedUploads(): array {
		$long = str_repeat('x', 400);
		return [
			'file without Content-Length' => [400, ['document' => ['No file was submitted.']], 'Paperless answered the upload with HTTP 400: document: No file was submitted.', true],
			'unsupported type' => [400, ['document' => ['File type application/octet-stream not supported']], 'Paperless answered the upload with HTTP 400: document: File type application/octet-stream not supported', true],
			'several fields' => [400, ['document' => ['a', ['b' => 'c']], 'title' => 'd', 'code' => [5, null]], 'Paperless answered the upload with HTTP 400: document: a c; title: d; code: 5', true],
			'errors of the whole form' => [400, ['non_field_errors' => ['Invalid data.']], 'Paperless answered the upload with HTTP 400: Invalid data.', true],
			'the 400 page of a proxy' => [400, "<html>\n<head><title>400 Bad Request</title></head>\n<body><center><h1>400 Bad Request</h1></center><hr><center>nginx</center></body>\n</html>", 'Paperless answered the upload with HTTP 400: 400 Bad Request', true],
			'too large for the proxy' => [413, "<html>\n<head><title>413 Request Entity Too Large</title></head>\n<body><center><h1>413</h1></center><hr><center>cloudflare</center></body>\n</html>", 'Paperless answered the upload with HTTP 413: 413 Request Entity Too Large', true],
			'unsupported media type' => [415, ['detail' => 'Unsupported media type.'], 'Paperless answered the upload with HTTP 415: Unsupported media type.', true],
			'unprocessable' => [422, '"Cannot process"', 'Paperless answered the upload with HTTP 422: Cannot process', true],
			'long reason' => [400, ['detail' => $long], 'Paperless answered the upload with HTTP 400: ' . str_repeat('x', 300), true],
			'invalid token' => [401, ['detail' => 'Invalid token.'], 'Paperless answered the upload with HTTP 401: Invalid token.', false],
			'missing permission' => [403, ['detail' => 'You do not have permission to perform this action.'], 'Paperless answered the upload with HTTP 403: You do not have permission to perform this action.', false],
			'too many requests' => [429, ['Request was throttled.'], 'Paperless answered the upload with HTTP 429: Request was throttled.', false],
			'server error' => [500, '<h1>Server Error (500)</h1>', 'Paperless answered the upload with HTTP 500: Server Error (500)', false],
			'bad gateway' => [502, "<html><body>Bad &amp; broken\n gateway</body></html>", 'Paperless answered the upload with HTTP 502: Bad & broken gateway', false],
			'unavailable without a body' => [503, '', 'Paperless answered the upload with HTTP 503.', false],
			'no body' => [504, null, 'Paperless answered the upload with HTTP 504.', false],
			'redirect' => [302, null, 'Paperless answered the upload with HTTP 302.', false],
		];
	}

	#[DataProvider('refusedUploads')]
	public function testRefusedUploadNamesTheReasonOfPaperless(int $status, mixed $body, string $message, bool $permanent): void {
		$this->responses[] = [$status, $body];

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('A refused upload must be reported.');
		} catch (PaperlessUploadException $exception) {
			self::assertSame($message, $exception->getMessage());
			self::assertSame($permanent, $exception->permanent, 'Only a refusal of the file itself repeats as long as the file stays the same.');
			self::assertSame($status, $exception->statusCode);
			self::assertSame($status < 500, $exception->createdNothing(), 'After an error of the server or of a proxy, Paperless may have the file all the same.');
		}
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));
	}

	public function testReasonMayComeAsAStream(): void {
		$body = fopen('php://temp', 'w+b');
		self::assertIsResource($body);
		fwrite($body, '{"document": ["The submitted file is empty."]}');
		rewind($body);
		$this->responses[] = [400, $body];

		$this->expectException(PaperlessUploadException::class);
		$this->expectExceptionMessage('Paperless answered the upload with HTTP 400: document: The submitted file is empty.');
		$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
	}

	public function testUnreachablePaperlessMayPass(): void {
		$timeout = new RuntimeException('cURL error 28: Connection timed out after 10001 milliseconds');
		$this->responses[] = static function () use ($timeout): array {
			throw $timeout;
		};

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('An unreachable Paperless must be reported.');
		} catch (PaperlessUploadException $exception) {
			self::assertSame('Paperless could not be reached for the upload: cURL error 28: Connection timed out after 10001 milliseconds', $exception->getMessage());
			self::assertFalse($exception->permanent);
			self::assertSame(0, $exception->statusCode);
			self::assertFalse($exception->createdNothing(), 'Paperless may have taken the file before the connection broke.');
			self::assertStringStartsWith('Paperless did not answer in time (cURL error 28).', RunError::of($exception)->message(), 'The report explains it as the failure of any other request.');
			self::assertStringStartsWith('Paperless hat nicht rechtzeitig geantwortet (cURL-Fehler 28).', RunError::of($exception)->translated($this->germanL10n()));
			self::assertNull($exception->getPrevious(), 'The trace of the failure of the HTTP client holds the token.');
		}
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));
	}

	/** @return array<string, array{string}> the two ways in which cURL stops a transfer that took too long */
	public static function transfersThatTookTooLong(): array {
		return [
			'one that stalled' => ['cURL error 28: Operation too slow. Less than 1024 bytes/sec transferred the last 60 seconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://paperless.example.test/api/documents/123/download/?original=true'],
			'one that reached the upper bound' => ['cURL error 28: Operation timed out after 3600001 milliseconds with 7 out of 9000000 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://paperless.example.test/api/documents/123/download/?original=true'],
		];
	}

	/**
	 * A download that took too long names the document and what arrived of it, in the words of the
	 * app, and keeps the message of cURL as its detail; a large file over a slow line is no longer
	 * cut off after three minutes, only one that stalls (#459).
	 */
	#[DataProvider('transfersThatTookTooLong')]
	public function testADownloadThatTookTooLongNamesTheDocumentAndWhatArrived(string $failure): void {
		$this->responses[] = static function (array $options) use ($failure): array {
			file_put_contents($options['sink'], '%PDF-or');
			throw new RuntimeException($failure);
		};

		try {
			$this->service->downloadDocument(123, true, self::discard());
			self::fail('A download that took too long must be reported.');
		} catch (PaperlessRequestException $exception) {
			$detail = $exception->getMessage();
			self::assertStringNotContainsString('?', $detail, 'The detail leaves out the query of the URL.');
			$explanation = 'The download of the document P123 took too long and stopped after 7 bytes. A transfer stops after a minute below 1 KB a second, or after an hour. Check the network to Paperless, such as a VPN.';
			$error = RunError::of($exception);
			self::assertSame("{$explanation} Details: {$detail}", $error->message());
			self::assertLessThanOrEqual(NotificationPublisher::ERROR_LIMIT, mb_strlen($explanation), 'The notification of a failing row, which cuts the error at its limit, keeps the whole explanation.');
			$german = $error->translated($this->germanL10n());
			self::assertStringStartsWith('Das Herunterladen des Dokuments P123 hat zu lange gedauert', $german, 'A German settings page shows the explanation in German.');
			self::assertStringEndsWith(" Details: {$detail}", $german, 'The message of the HTTP client stays as it came.');
			self::assertNull($exception->getPrevious(), 'The trace of the failure of the HTTP client holds the token.');
		}
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'), 'The part that arrived is removed.');
	}

	/** A connection to Paperless that took too long is no transfer that took too long: it keeps the explanation of a Paperless that did not answer. */
	public function testADownloadWhoseConnectionTookTooLongKeepsItsExplanation(): void {
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 28: Connection timed out after 10001 milliseconds');
		};

		try {
			$this->service->downloadDocument(123, true, self::discard());
			self::fail('A download that did not connect must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertStringStartsWith('Paperless did not answer in time (cURL error 28).', RunError::of($exception)->message());
		}
	}

	/** An upload that took too long names the file and its size, and may pass the next time (#459). */
	#[DataProvider('transfersThatTookTooLong')]
	public function testAnUploadThatTookTooLongNamesTheFileAndItsSize(string $failure): void {
		$this->responses[] = static function () use ($failure): array {
			throw new RuntimeException($failure);
		};

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('An upload that took too long must be reported.');
		} catch (PaperlessUploadException $exception) {
			self::assertStringStartsWith('The upload of police.pdf (10 bytes) took too long and stopped. A transfer stops after a minute below 1 KB a second, or after an hour. Check the network to Paperless, such as a VPN. Details: cURL error 28: Operation ', $exception->getMessage());
			self::assertStringNotContainsString('?', $exception->getMessage(), 'The detail leaves out the query of the URL.');
			self::assertFalse($exception->permanent, 'The upload is tried again.');
			self::assertNull($exception->getPrevious(), 'The trace of the failure of the HTTP client holds the token.');
		}
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));
	}

	/** @return array<string, array{string, int}> the message of the HTTP client and the code of its exception */
	public static function pagesThatTookTooLong(): array {
		return [
			'longer than the request waits' => ['cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received', 0],
			'longer than the proxy in front of Paperless waits' => ['Server error: `GET ' . self::URL . '/api/documents/` resulted in a `504 Gateway Time-out` response', 504],
		];
	}

	/**
	 * A Paperless that is too slow for a thousand documents in one answer gets smaller pages, for
	 * the other lists of the run as well: before, every run of a large archive on a small computer
	 * failed at the list of the documents.
	 */
	#[DataProvider('pagesThatTookTooLong')]
	public function testAPageThatTakesTooLongMakesThePagesSmaller(string $failure, int $code): void {
		$this->responses[] = [200, ['count' => 1300, 'results' => self::entries(1, 1000)]];
		$this->responses[] = static function () use ($failure, $code): array {
			throw new RuntimeException($failure, $code);
		};
		for ($page = 0; $page < 7; ++$page) {
			$this->responses[] = [200, ['count' => 1300, 'results' => self::entries($page * 200 + 1, min(1300, ($page + 1) * 200))]];
		}
		$this->responses[] = [200, self::page(1)];

		$scan = $this->service->documents();
		$this->service->tags();

		self::assertTrue($scan->complete);
		self::assertSame(self::entries(1, 1300), $scan->documents, 'The list starts anew, so no document of the first page counts twice.');
		self::assertSame([[1, 1000], [2, 1000], [1, 200], [2, 200], [3, 200], [4, 200], [5, 200], [6, 200], [7, 200], [1, 200]], array_map(static fn (array $request): array => [$request['options']['query']['page'], $request['options']['query']['page_size']], $this->requests));
	}

	/** A Paperless that doesn't even answer with a small page fails the run, and so does one that nobody can connect to, at once. */
	public function testAPaperlessThatNeverAnswersFailsTheList(): void {
		foreach (['Operation timed out after 60001 milliseconds with 0 bytes received' => [1000, 200, 40], 'Connection timed out after 10001 milliseconds' => [1000]] as $failure => $sizes) {
			$this->requests = [];
			$this->responses = array_fill(0, 3, static function () use ($failure): array {
				throw new RuntimeException('cURL error 28: ' . $failure);
			});
			try {
				$this->client()->documents();
				self::fail('A list without an answer must be reported.');
			} catch (PaperlessRequestException $exception) {
				self::assertStringStartsWith('Paperless did not answer in time (cURL error 28).', RunError::of($exception)->message());
			}
			self::assertSame($sizes, array_map(static fn (array $request): mixed => $request['options']['query']['page_size'], $this->requests));
		}
	}

	/** The lists of a large archive have many pages, each of which may take many seconds: each is a sign of life of the run. */
	public function testEachPageOfAListOfARunIsASignOfLife(): void {
		$signs = [];
		$service = $this->client(signOfLife: function () use (&$signs): void {
			$signs[] = count($this->requests);
		});
		$this->responses[] = [200, ['count' => 2001, 'results' => self::entries(1, 1000)]];
		$this->responses[] = [200, ['count' => 2001, 'results' => self::entries(1001, 2000)]];
		$this->responses[] = [200, ['count' => 2001, 'results' => self::entries(2001, 2001)]];

		$service->documents();

		self::assertSame([1, 2, 3], $signs);
	}

	/**
	 * A download or an upload may last longer than the grace of the signs of life of a run, so the
	 * client of a run gives a sign of life while a document moves.
	 */
	public function testTheTransfersOfARunGiveASignOfLife(): void {
		$signs = 0;
		$service = $this->client(signOfLife: static function () use (&$signs): void {
			++$signs;
		});
		$this->responses[] = static function (array $options): array {
			file_put_contents($options['sink'], '%PDF-original');
			return [200, null];
		};
		$this->responses[] = static fn (): array => [200, '"4f1e0f9a-task"'];

		$service->downloadDocument(123, true, static function (): void {
		});
		$service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');

		foreach ($this->requests as $request) {
			$progress = $request['options']['progress'];
			self::assertIsCallable($progress);
			// Guzzle passes the bytes of the transfer: the total and the moved ones of each direction.
			$progress(100, 50, 0, 0);
		}
		self::assertCount(2, $this->requests);
		self::assertSame(2, $signs, 'The progress of each transfer reaches the sign of life of the run.');
	}

	/**
	 * The transfer of a document stops when it stalls, not after a fixed time, and after an hour in
	 * any case, against a Paperless that only trickles (#459).
	 *
	 * @param array<array-key, mixed> $options
	 */
	private static function assertTransferLimits(array $options): void {
		self::assertSame(10, $options['connect_timeout']);
		self::assertSame(3600, $options['timeout'], 'An hour is the upper bound of a transfer.');
		self::assertSame([\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_2TLS, \CURLOPT_LOW_SPEED_LIMIT => 1024, \CURLOPT_LOW_SPEED_TIME => 60], $options['curl'], 'A transfer stops after a minute below 1 KB a second, and keeps the HTTP version of Nextcloud (#542).');
		self::assertArrayNotHasKey('progress', $options, 'A client without a run gives no sign of life.');
	}

	/** @return array<string, array{string}> every operation that sends the token to Paperless */
	public static function requestsWithTheToken(): array {
		return [
			'connection test' => ['testConnection'],
			'documents' => ['documents'],
			'trash' => ['trash'],
			'one document' => ['document'],
			'tags' => ['tags'],
			'download' => ['downloadDocument'],
			'checksum' => ['documentChecksum'],
			'document by its checksums' => ['findDocument'],
			'upload' => ['uploadDocument'],
			'creation of a tag' => ['createTag'],
			'task' => ['taskStatus'],
		];
	}

	/**
	 * Nextcloud's log writes an exception with the arguments of every frame of its trace, and
	 * those of the exceptions before it, as PHP records them unless zend.exception_ignore_args is
	 * on. A run that can't reach Paperless, the most common failure, must not put the token there.
	 */
	#[DataProvider('requestsWithTheToken')]
	public function testFailedRequestKeepsTheTokenOutOfTheLog(string $operation): void {
		$ignoreArgs = ini_set('zend.exception_ignore_args', '0');
		$failure = null;
		$this->responses[] = static function (array $options) use (&$failure): array {
			// The failure of the HTTP client, with the options of the request in its trace.
			$failure = new RuntimeException('cURL error 6: Could not resolve host: paperless.example.test');
			throw $failure;
		};

		try {
			$this->call($operation);
			self::fail('A request that failed must be reported.');
		} catch (\Throwable $exception) {
			self::assertInstanceOf(RuntimeException::class, $failure);
			self::assertStringContainsString('secret-token', self::logged($failure), 'Without the protection, the log would hold the token.');
			self::assertStringNotContainsString('secret-token', self::logged($exception));
			self::assertStringContainsString('Could not resolve host: paperless.example.test', $exception->getMessage());
		} finally {
			ini_set('zend.exception_ignore_args', (string)$ignoreArgs);
		}
	}

	/** @return array<string, array{string, string}> the message of the HTTP client and the one that the app keeps */
	public static function failureMessages(): array {
		return [
			'the query of a URL' => [
				'cURL error 6: Could not resolve host: paperless.example.test (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://paperless.example.test/api/documents/?page=1&page_size=1',
				'cURL error 6: Could not resolve host: paperless.example.test (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://paperless.example.test/api/documents/',
			],
			'a URL in quotes' => [
				"Client error: `GET https://paperless.example.test/api/tasks/?task_id=abc&page_size=10` resulted in a `401 Unauthorized` response:\n{\"detail\":\"Invalid token.\"}",
				"Client error: `GET https://paperless.example.test/api/tasks/` resulted in a `401 Unauthorized` response:\n{\"detail\":\"Invalid token.\"}",
			],
			'a token that the server repeats' => [
				'Server error: GET https://paperless.example.test/api/documents/ rejected "Token secret-token" and secret-token',
				'Server error: GET https://paperless.example.test/api/documents/ rejected "Token [redacted]" and [redacted]',
			],
		];
	}

	#[DataProvider('failureMessages')]
	public function testFailedRequestNamesItsReasonWithoutQueryAndToken(string $failure, string $message): void {
		$this->responses[] = static function () use ($failure): array {
			throw new RuntimeException($failure);
		};

		try {
			$this->service->documents();
			self::fail('A request that failed must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertSame($message, $exception->getMessage());
			self::assertNull($exception->getPrevious());
		}
	}

	/**
	 * The failures of a request that the table "Messages and their fixes" of the troubleshooting
	 * page explains, as Nextcloud's HTTP client throws them: an answer with an error with its
	 * status as the code, and an error of cURL with the code 0 (#447).
	 *
	 * @return array<string, array{string, int, string, string}> the operation, the code, the message of the HTTP client and the explanation in English
	 */
	public static function explainedFailures(): array {
		return [
			'a token that Paperless refuses' => [
				'documents',
				401,
				"Client error: `GET https://paperless.example.test/api/documents/?page=1` resulted in a `401 Unauthorized` response:\n{\"detail\":\"Invalid token.\"}",
				'Paperless refused the API token (HTTP 401). Copy a new token from My Profile in Paperless, enter it in the settings of Paperless Sync, and check that the account is active.',
			],
			'a permission that the account lacks' => [
				'tags',
				403,
				'Client error: `GET https://paperless.example.test/api/tags/` resulted in a `403 Forbidden` response',
				'Paperless refused the request (HTTP 403): the account of the API token lacks a permission. Click "Test connection" in the settings of Paperless Sync: its checklist names it.',
			],
			'a document that went away during the run' => [
				'downloadDocument',
				404,
				'Client error: `GET https://paperless.example.test/api/documents/123/download/?original=true` resulted in a `404 Not Found` response: {"detail": "Not found"}',
				'Paperless no longer has this document (HTTP 404): it was deleted during the run, or the account of the API token may no longer view it. Nothing to do: the next run follows the change.',
			],
			'a URL without the path of Paperless' => [
				'documents',
				404,
				'Client error: `GET https://paperless.example.test/api/documents/` resulted in a `404 Not Found` response',
				'Paperless did not find the address of the request (HTTP 404). Check the URL of Paperless: when Paperless runs under a path, such as https://example.com/paperless, the URL needs that path.',
			],
			'an error of Paperless' => [
				'documents',
				500,
				'Server error: `GET https://paperless.example.test/api/documents/` resulted in a `500 Internal Server Error` response',
				'Paperless, or the proxy in front of it, failed with HTTP 500. Check that Paperless runs, and the log of Paperless or of the proxy.',
			],
			'a proxy without a Paperless behind it' => [
				'tags',
				502,
				'Server error: `GET https://paperless.example.test/api/tags/` resulted in a `502 Bad Gateway` response',
				'Paperless, or the proxy in front of it, failed with HTTP 502. Check that Paperless runs, and the log of Paperless or of the proxy.',
			],
			'a name without an address' => [
				'documents',
				0,
				'cURL error 6: Could not resolve host: paperless.example.test (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://paperless.example.test/api/documents/',
				'Nextcloud could not resolve the name of Paperless (cURL error 6). Enter the URL under which the Nextcloud server, not your browser, reaches Paperless.',
			],
			'a port where nothing answers' => [
				'documents',
				0,
				'cURL error 7: Failed to connect to paperless.example.test port 443 after 0 ms: Could not connect to server',
				'Nothing answered at the address of Paperless (cURL error 7). Check the URL with its port, that Paperless runs, and that no firewall or Docker network stands between Nextcloud and Paperless.',
			],
			'a Paperless that answers too late' => [
				'documents',
				0,
				'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received',
				'Paperless did not answer in time (cURL error 28). Check that Paperless runs and is not overloaded, and that no proxy in front of it holds the request back.',
			],
			'HTTPS at a port of HTTP' => [
				'documents',
				0,
				'cURL error 35: OpenSSL/3.0.13: error:0A00010B:SSL routines::wrong version number',
				'Nextcloud could not set up a secure connection to Paperless (cURL error 35). If the URL starts with https:// at a port that speaks plain HTTP, use http:// or the port of HTTPS.',
			],
			'a certificate that Nextcloud does not trust' => [
				'documents',
				0,
				'cURL error 60: SSL certificate problem: self-signed certificate',
				'Nextcloud does not trust the certificate of Paperless (cURL error 60). Use a certificate of a public certificate authority, or import your own with occ security:certificates:import.',
			],
		];
	}

	/**
	 * A failed request of a run says what happened and what to do, in English for the log of the
	 * status and in German for a German settings page, and keeps the message of the HTTP client,
	 * without the query, as its detail; the exception keeps that message for the log (#447).
	 */
	#[DataProvider('explainedFailures')]
	public function testFailedRequestSaysWhatHappenedAndWhatToDo(string $operation, int $code, string $failure, string $explanation): void {
		// A list whose page takes too long asks for smaller ones, which fail as well.
		$this->responses = array_fill(0, 3, static function () use ($failure, $code): array {
			throw new RuntimeException($failure, $code);
		});

		try {
			$this->call($operation);
			self::fail('A request that failed must be reported.');
		} catch (PaperlessRequestException $exception) {
			$detail = $exception->getMessage();
			self::assertSame($code === 404, $exception instanceof PaperlessNotFoundException, 'A 404 is an answer that KnownContent tells from a failure.');
			self::assertStringNotContainsString('?', $detail, 'The detail leaves out the query of the URL.');
			$error = RunError::of($exception);
			self::assertSame("{$explanation} Details: {$detail}", $error->message());
			self::assertLessThanOrEqual(NotificationPublisher::ERROR_LIMIT, mb_strlen($explanation), 'The notification of a failing row, which cuts the error at its limit, keeps the whole explanation.');
			$german = $error->translated($this->germanL10n());
			self::assertStringStartsNotWith($explanation, $german, 'A German settings page shows the explanation in German.');
			self::assertStringEndsWith(" Details: {$detail}", $german, 'The message of the HTTP client stays as it came.');
			self::assertSame($error->message(), RunError::stored(json_decode(json_encode($error, JSON_THROW_ON_ERROR), true))?->message(), 'The status keeps the error as it is.');
		}
	}

	/** An exception may keep its code as a string, as PDOException does; the status counts as a number. */
	public function testFailedRequestWithItsStatusAsAStringIsExplainedToo(): void {
		$this->responses[] = static function (): array {
			throw new class('Client error: `GET https://paperless.example.test/api/documents/` resulted in a `401 Unauthorized` response') extends RuntimeException {
				/** @var int|string */
				protected $code = '401';
			};
		};

		try {
			$this->service->documents();
			self::fail('A request that failed must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertNotInstanceOf(PaperlessNotFoundException::class, $exception);
			self::assertStringStartsWith('Paperless refused the API token (HTTP 401).', RunError::of($exception)->message());
		}
	}

	/** A failure that the table doesn't explain, such as another error of cURL or a refused value, stays as it came. */
	#[DataProvider('unexplainedFailures')]
	public function testFailedRequestThatTheAppDoesNotKnowStaysAsItCame(int $code, string $failure): void {
		$this->responses[] = static function () use ($failure, $code): array {
			throw new RuntimeException($failure, $code);
		};

		try {
			$this->service->documents();
			self::fail('A request that failed must be reported.');
		} catch (PaperlessRequestException $exception) {
			$error = RunError::of($exception);
			self::assertFalse($error->translatable);
			self::assertSame($failure, $error->message());
		}
	}

	/** @return array<string, array{int, string}> */
	public static function unexplainedFailures(): array {
		return [
			'another error of cURL' => [0, 'cURL error 52: Empty reply from server'],
			'a value that Paperless refuses' => [400, 'Client error: `GET https://paperless.example.test/api/documents/` resulted in a `400 Bad Request` response'],
			'a status beyond the errors of a server' => [600, 'Unknown status 600'],
			'an exception without its status' => [0, 'Client error: `GET https://paperless.example.test/api/documents/` resulted in a `401 Unauthorized` response'],
		];
	}

	/** @return array<string, array{string, bool}> every operation that sends the token, with the setting off and on */
	public static function requestsInTheLocalNetwork(): array {
		$cases = [];
		foreach (self::requestsWithTheToken() as $name => [$operation]) {
			$cases[$name . ', setting off'] = [$operation, false];
			$cases[$name . ', setting on'] = [$operation, true];
		}

		return $cases;
	}

	/**
	 * Nextcloud refuses addresses of the local network unless a request allows them. Every request
	 * of the app to Paperless allows them exactly when the setting "Paperless runs in my local
	 * network" is on, so that no administrator has to turn off the protection of Nextcloud for
	 * every app with allow_local_remote_servers.
	 */
	#[DataProvider('requestsInTheLocalNetwork')]
	public function testRequestsAllowTheLocalNetworkOnlyWithTheSetting(string $operation, bool $localNetwork): void {
		$this->service = $this->client(localNetwork: $localNetwork);
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 7: Failed to connect to paperless.example.test');
		};

		try {
			$this->call($operation);
		} catch (\Throwable) {
			// The options of the request are what counts, not its failure.
		}

		self::assertCount(1, $this->requests);
		$options = $this->requests[0]['options'];
		if ($localNetwork) {
			self::assertSame(['allow_local_address' => true], $options['nextcloud'] ?? null);
		} else {
			self::assertArrayNotHasKey('nextcloud', $options, 'Without the setting, Nextcloud decides as for any other app.');
		}
	}

	/**
	 * Paperless answers in the shape of the API version that a request asks for, and in that of
	 * its default without one, which changed from 9 to 10 with Paperless-ngx 3.0. Every request asks
	 * for 9, which Paperless-ngx 2.16 to 2.20 and 3.x all serve, so that one shape holds for all.
	 */
	#[DataProvider('requestsWithTheToken')]
	public function testEveryRequestAsksForApiVersion9(string $operation): void {
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 7: Failed to connect to paperless.example.test');
		};

		try {
			$this->call($operation);
		} catch (\Throwable) {
			// The headers of the request are what counts, not its failure.
		}

		self::assertCount(1, $this->requests);
		self::assertSame('application/json; version=9', $this->requests[0]['options']['headers']['Accept']);
	}

	/**
	 * Nextcloud's HTTP client asks for HTTP/2 over TLS alone, with its default of cURL, and merges
	 * its defaults with the options of a request key by key. A request that hands it options of
	 * cURL of its own, as the transfer of a document does, keeps that default, or cURL asks a
	 * Paperless at http:// to upgrade to HTTP/2 in clear text, which some servers close without an
	 * answer: cURL error 52 for every download and upload (#542).
	 */
	#[DataProvider('requestsWithTheToken')]
	public function testEveryRequestKeepsTheHttpVersionOfNextcloud(string $operation): void {
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 7: Failed to connect to paperless.example.test');
		};

		try {
			$this->call($operation);
		} catch (\Throwable) {
			// The options of the request are what counts, not its failure.
		}

		self::assertCount(1, $this->requests);
		$options = self::asNextcloudSendsThem($this->requests[0]['options']);
		self::assertSame('2.0', $options['version'], 'Nextcloud prefers HTTP/2, which Guzzle gives cURL unless the options of cURL say otherwise.');
		self::assertIsArray($options['curl']);
		self::assertSame(\CURL_HTTP_VERSION_2TLS, $options['curl'][\CURLOPT_HTTP_VERSION] ?? null, 'HTTP/2 over TLS alone, and HTTP/1.1 over http://.');
	}

	/**
	 * The options of a request as Nextcloud 33 to 35 hand them to Guzzle: its defaults, merged
	 * with those of the request key by key (OC\Http\Client\Client::buildRequestOptions()).
	 *
	 * @param array<array-key, mixed> $options
	 * @return array<array-key, mixed>
	 */
	private static function asNextcloudSendsThem(array $options): array {
		return array_merge([
			'timeout' => 30,
			'version' => '2.0',
			'curl' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_2TLS],
		], $options);
	}

	/**
	 * Paperless refuses an API version that it doesn't serve with 406 Not Acceptable, which
	 * Nextcloud's HTTP client throws with the status as its code: Paperless-ngx before 2.16, or a
	 * Paperless of the future that no longer serves version 9.
	 */
	#[DataProvider('requestsWithTheToken')]
	public function testPaperlessWithoutApiVersion9IsNamed(string $operation): void {
		$ignoreArgs = ini_set('zend.exception_ignore_args', '0');
		$this->responses[] = static function (): array {
			throw new RuntimeException('Client error: `GET https://paperless.example.test/api/documents/?page=1` resulted in a `406 Not Acceptable` response: {"detail":"Invalid version in \\"Accept\\" header."}', 406);
		};

		try {
			$this->call($operation);
			self::fail('A Paperless without API version 9 must be reported.');
		} catch (\Throwable $exception) {
			self::assertSame(self::VERSION_REQUIRED, $exception->getMessage());
			self::assertNull($exception->getPrevious());
			self::assertStringNotContainsString('secret-token', self::logged($exception));
		} finally {
			ini_set('zend.exception_ignore_args', (string)$ignoreArgs);
		}
	}

	public function testRefusedApiVersionIsAFailureOfTheRequest(): void {
		$this->responses[] = static function (): array {
			throw new RuntimeException('Client error: `GET https://paperless.example.test/api/documents/` resulted in a `406 Not Acceptable` response', 406);
		};

		$this->expectException(PaperlessVersionException::class);
		$this->service->documents();
	}

	/** The status of a run names the Paperless that the app needs in the language of the reader (#447). */
	public function testRefusedApiVersionIsExplainedInTheLanguageOfTheReader(): void {
		$error = RunError::of(new PaperlessVersionException());

		self::assertSame(self::VERSION_REQUIRED, $error->message());
		self::assertSame(
			'Paperless stellt Version 9 seiner API nicht bereit, die Paperless Sync verwendet (HTTP 406 Not Acceptable). Paperless Sync braucht Paperless-ngx 2.16 oder neuer; bei einem neueren Paperless-ngx aktualisiere Paperless Sync.',
			$error->translated($this->germanL10n()),
		);
	}

	/** An error that comes back as an answer, as to an upload, whose body has the reason. */
	public function testUploadToAPaperlessWithoutApiVersion9WaitsLikeAnUnreachableOne(): void {
		$this->responses[] = [406, ['detail' => 'Invalid version in "Accept" header.']];

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('A Paperless without API version 9 must be reported.');
		} catch (PaperlessUploadException $exception) {
			self::assertSame(self::VERSION_REQUIRED, $exception->getMessage());
			self::assertFalse($exception->permanent, 'Another file would fail the same way: the file is not to blame.');
			self::assertSame(406, $exception->statusCode);
			self::assertStringStartsWith('Paperless stellt Version 9 seiner API nicht bereit', RunError::of($exception)->translated($this->germanL10n()));
		}
	}

	public function testAnswer406OfAListIsNamedToo(): void {
		$this->responses[] = [406, ['detail' => 'Invalid version in "Accept" header.']];

		$this->expectException(PaperlessVersionException::class);
		$this->expectExceptionMessage(self::VERSION_REQUIRED);
		$this->service->documents();
	}

	/** Each client allows the local network as its connection does, whatever another one allows. */
	public function testConnectionTestAllowsTheLocalNetworkAsItsConnectionDoes(): void {
		$this->responses[] = [200, ['count' => 0, 'results' => []]];
		$this->responses[] = [200, ['count' => 0, 'results' => []]];
		$closed = $this->client('http://paperless:8000', 'other-token', false);
		$open = $this->client('http://paperless:8000', 'other-token', true);

		$closed->testConnection();
		$open->testConnection();

		self::assertArrayNotHasKey('nextcloud', $this->requests[0]['options']);
		self::assertSame(['allow_local_address' => true], $this->requests[1]['options']['nextcloud']);
	}

	/** @return array<string, array{string, string}> the message of Nextcloud's refusal and the host that the advice names */
	public static function refusedLocalAddresses(): array {
		return [
			'a name without a domain' => ['Host "paperless" violates local access rules', 'paperless'],
			'an address of the network' => ['Host "192.168.1.20" violates local access rules', '192.168.1.20'],
			'a name that points into the network' => ['Host "192.168.1.20" (paperless.lan:8000) violates local access rules', 'paperless.lan'],
			'no host in the message' => ['violates local access rules', 'paperless.example.test'],
		];
	}

	/**
	 * Nextcloud refuses an address of the local network with a message that names neither the
	 * reason nor the way out. The app says both, for the host that the administrator entered.
	 */
	#[DataProvider('refusedLocalAddresses')]
	public function testRefusedLocalAddressSaysHowToAllowIt(string $refusal, string $host): void {
		$ignoreArgs = ini_set('zend.exception_ignore_args', '0');
		$this->responses[] = static function () use ($refusal): array {
			throw new LocalServerException($refusal);
		};

		try {
			$this->service->documents();
			self::fail('A refused address must be reported.');
		} catch (PaperlessLocalNetworkException $exception) {
			self::assertSame($host, $exception->host);
			self::assertSame(
				"Nextcloud blocks connections to local addresses such as {$host}. If Paperless runs in your network, turn on \"Paperless runs in my local network\" and save the settings.",
				$exception->getMessage(),
			);
			self::assertInstanceOf(PaperlessRequestException::class, $exception, 'An upload treats it as any other failed request.');
			self::assertNull($exception->getPrevious());
			self::assertStringNotContainsString('secret-token', self::logged($exception));
		} finally {
			ini_set('zend.exception_ignore_args', (string)$ignoreArgs);
		}
	}

	/**
	 * Nextcloud says "No DNS record found" for a name that it can't look up. Without the setting it
	 * asks only the DNS, not the hosts file of the server, such as Docker's extra_hosts, so the app
	 * names the setting as a way out; with the setting on, the name has no address at all.
	 */
	public function testNameWithoutADnsRecordNamesTheSettingWhileItIsOff(): void {
		$this->responses[] = static function (): array {
			throw new LocalServerException('No DNS record found for paperless.home.arpa');
		};

		try {
			$this->service->documents();
			self::fail('A name without an address must be reported.');
		} catch (PaperlessLocalNetworkException $exception) {
			self::assertSame('paperless.home.arpa', $exception->host);
			self::assertTrue($exception->withoutDnsRecord);
			self::assertSame(
				'Nextcloud found no DNS record for paperless.home.arpa. If the name is set only in the hosts file of the server, or Paperless runs in your network, turn on "Paperless runs in my local network" and save the settings.',
				$exception->getMessage(),
			);
		}
	}

	public function testNameWithoutADnsRecordNamesTheHostOfTheUrlWhenNextcloudDoesNot(): void {
		$this->responses[] = static function (): array {
			throw new LocalServerException('No DNS record found');
		};

		try {
			$this->service->documents();
			self::fail('A name without an address must be reported.');
		} catch (PaperlessLocalNetworkException $exception) {
			self::assertSame('paperless.example.test', $exception->host);
		}
	}

	public function testNameWithoutAnAddressIsNoQuestionOfTheLocalNetworkWithTheSettingOn(): void {
		$this->responses[] = static function (): array {
			throw new LocalServerException('No DNS record found for paperless.example.test');
		};

		try {
			$this->client(localNetwork: true)->documents();
			self::fail('A name without an address must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertNotInstanceOf(PaperlessLocalNetworkException::class, $exception);
			self::assertSame('No DNS record found for paperless.example.test', $exception->getMessage());
			self::assertSame(
				'Nextcloud could not resolve the name of Paperless (cURL error 6). Enter the URL under which the Nextcloud server, not your browser, reaches Paperless. Details: No DNS record found for paperless.example.test',
				RunError::of($exception)->message(),
				'A run explains it as cURL does its error 6 (#447).',
			);
		}
	}

	public function testTaskIsAskedForByItsId(): void {
		$this->responses[] = [200, []];

		$this->service->taskStatus('task-1');

		self::assertSame(self::URL . '/api/tasks/', $this->requests[0]['url']);
		self::assertSame(['task_id' => 'task-1', 'page_size' => 10], $this->requests[0]['options']['query']);
	}

	/**
	 * Import tasks as Paperless lists them, for an upload of the app: API version 9 as
	 * Paperless-ngx 2.20 serves it (TasksViewSerializer) and as 3.x serves it (TaskSerializerV9,
	 * which derives its result from result_data), in a list; version 10 of 3.x
	 * (TaskSerializerV10), in pages, with a status in lower case and the result in result_data.
	 *
	 * @return array<string, array{mixed, array{status: string, message: string, documentId: int|null, listed: bool}}>
	 */
	public static function tasks(): array {
		$v9 = static fn (array $task): array => [[
			'id' => 41,
			'task_id' => 'task-1',
			'task_name' => 'consume_file',
			'task_file_name' => 'police.pdf',
			'date_created' => '2026-10-13T10:00:00+02:00',
			'date_done' => '2026-10-13T10:00:30+02:00',
			'type' => 'manual_task',
			'acknowledged' => false,
			'owner' => 3,
			...$task,
		]];
		$v10 = static fn (array $task): array => ['count' => 1, 'next' => null, 'previous' => null, 'results' => [[
			'id' => 41,
			'task_id' => 'task-1',
			'task_type' => 'consume_file',
			'task_type_display' => 'Consume File',
			'trigger_source' => 'api_upload',
			'trigger_source_display' => 'API Upload',
			'date_created' => '2026-10-13T10:00:00+02:00',
			'date_started' => '2026-10-13T10:00:01+02:00',
			'date_done' => '2026-10-13T10:00:30+02:00',
			'duration_seconds' => 29.0,
			'wait_time_seconds' => 1.0,
			'input_data' => ['filename' => 'police.pdf'],
			'acknowledged' => false,
			'owner' => 3,
			...$task,
		]]];

		return [
			'2.20, pending' => [$v9(['status' => 'PENDING', 'result' => null, 'related_document' => null]), ['status' => 'PENDING', 'message' => '', 'documentId' => null, 'listed' => true]],
			'2.20, success' => [
				$v9(['status' => 'SUCCESS', 'result' => 'Success. New document id 456 created', 'related_document' => '456']),
				['status' => 'SUCCESS', 'message' => 'Success. New document id 456 created', 'documentId' => 456, 'listed' => true],
			],
			'2.20, success without related_document' => [
				$v9(['status' => 'SUCCESS', 'result' => 'Success. New document id 457 created']),
				['status' => 'SUCCESS', 'message' => 'Success. New document id 457 created', 'documentId' => 457, 'listed' => true],
			],
			'2.20, failure' => [
				$v9(['status' => 'FAILURE', 'result' => 'police.pdf: Unsupported mime type application/octet-stream', 'related_document' => null]),
				['status' => 'FAILURE', 'message' => 'police.pdf: Unsupported mime type application/octet-stream', 'documentId' => null, 'listed' => true],
			],
			'2.20, duplicate, whose related_document is the original' => [
				$v9(['status' => 'FAILURE', 'result' => 'Not consuming police.pdf: It is a duplicate of Police (#123).', 'related_document' => '123']),
				['status' => 'FAILURE', 'message' => 'Not consuming police.pdf: It is a duplicate of Police (#123).', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 9, success' => [
				$v9(['status' => 'SUCCESS', 'result' => 'Success. New document id 456 created', 'related_document' => 456, 'duplicate_documents' => []]),
				['status' => 'SUCCESS', 'message' => 'Success. New document id 456 created', 'documentId' => 456, 'listed' => true],
			],
			'3.x in version 9, duplicate' => [
				$v9(['status' => 'FAILURE', 'result' => 'Not consuming: It is a duplicate of document #123', 'related_document' => 123, 'duplicate_documents' => [['id' => 123, 'title' => 'Police', 'deleted_at' => null]]]),
				['status' => 'FAILURE', 'message' => 'Not consuming: It is a duplicate of document #123', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 9, revoked' => [
				$v9(['status' => 'REVOKED', 'result' => null, 'related_document' => null, 'duplicate_documents' => []]),
				['status' => 'REVOKED', 'message' => '', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 10, started' => [$v10(['status' => 'started', 'status_display' => 'Started', 'result_data' => null, 'related_document_ids' => []]), ['status' => 'STARTED', 'message' => '', 'documentId' => null, 'listed' => true]],
			'3.x in version 10, success' => [
				$v10(['status' => 'success', 'status_display' => 'Success', 'result_data' => ['document_id' => 456], 'related_document_ids' => [456]]),
				['status' => 'SUCCESS', 'message' => '', 'documentId' => 456, 'listed' => true],
			],
			'3.x in version 10, success with the ID only in related_document_ids' => [
				$v10(['status' => 'success', 'status_display' => 'Success', 'result_data' => [], 'related_document_ids' => [458]]),
				['status' => 'SUCCESS', 'message' => '', 'documentId' => 458, 'listed' => true],
			],
			'3.x in version 10, stopped, such as after a split at a barcode' => [
				$v10(['status' => 'success', 'status_display' => 'Success', 'result_data' => ['reason' => 'Barcode splitting complete!'], 'related_document_ids' => []]),
				['status' => 'SUCCESS', 'message' => 'Barcode splitting complete!', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 10, failure' => [
				$v10(['status' => 'failure', 'status_display' => 'Failure', 'result_data' => [
					'error_type' => 'ConsumerError',
					'error_message' => 'police.pdf: Unsupported mime type application/octet-stream',
					'traceback' => "Traceback (most recent call last):\n  File \"consumer.py\"",
				], 'related_document_ids' => []]),
				['status' => 'FAILURE', 'message' => 'police.pdf: Unsupported mime type application/octet-stream', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 10, failure with its type alone' => [
				$v10(['status' => 'failure', 'status_display' => 'Failure', 'result_data' => ['error_type' => 'WorkerLostError', 'error_message' => ''], 'related_document_ids' => []]),
				['status' => 'FAILURE', 'message' => 'WorkerLostError', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 10, duplicate' => [
				$v10(['status' => 'failure', 'status_display' => 'Failure', 'result_data' => ['duplicate_of' => 123, 'duplicate_in_trash' => false], 'related_document_ids' => [123]]),
				['status' => 'FAILURE', 'message' => 'Not consuming: It is a duplicate of document #123', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 10, duplicate of a document in the trash' => [
				$v10(['status' => 'failure', 'status_display' => 'Failure', 'result_data' => ['duplicate_of' => 123, 'duplicate_in_trash' => true], 'related_document_ids' => [123]]),
				['status' => 'FAILURE', 'message' => 'Not consuming: It is a duplicate of document #123, which is in the trash of Paperless', 'documentId' => null, 'listed' => true],
			],
			'3.x in version 10, revoked' => [
				$v10(['status' => 'revoked', 'status_display' => 'Revoked', 'result_data' => null, 'related_document_ids' => []]),
				['status' => 'REVOKED', 'message' => '', 'documentId' => null, 'listed' => true],
			],
			'a status of the future' => [$v9(['status' => 'Retrying', 'result' => ['not text'], 'related_document' => 'none']), ['status' => 'RETRYING', 'message' => '', 'documentId' => null, 'listed' => true]],
			'no status' => [[['task_id' => 'task-1']], ['status' => 'PENDING', 'message' => '', 'documentId' => null, 'listed' => true]],
			'not listed yet, in version 9' => [[], ['status' => 'PENDING', 'message' => 'Paperless does not list the task.', 'documentId' => null, 'listed' => false]],
			'not listed yet, in version 10' => [['count' => 0, 'results' => []], ['status' => 'PENDING', 'message' => 'Paperless does not list the task.', 'documentId' => null, 'listed' => false]],
		];
	}

	/** @param array{status: string, message: string, documentId: int|null, listed: bool} $expected */
	#[DataProvider('tasks')]
	public function testTaskStatusInEveryShapeOfPaperless(mixed $body, array $expected): void {
		$this->responses[] = [200, $body];

		self::assertSame($expected, $this->service->taskStatus('task-1'));
	}

	/**
	 * The end of a task ends the file of its upload, which leaves the inbox: the task of another
	 * upload, as an answer that ignores the filter gives it first, never counts for it.
	 */
	public function testTheTaskOfAnotherUploadIsNotTheTaskOfThisOne(): void {
		$other = ['task_id' => 'task-9', 'status' => 'SUCCESS', 'result' => 'Success. New document id 456 created'];
		$this->responses[] = [200, [$other]];
		$this->responses[] = [200, [$other, ['task_id' => 'task-1', 'status' => 'STARTED']]];

		self::assertSame(['PENDING', null, false], array_values(array_diff_key($this->service->taskStatus('task-1'), ['message' => 0])));
		self::assertSame(['STARTED', null, true], array_values(array_diff_key($this->service->taskStatus('task-1'), ['message' => 0])));
	}

	/**
	 * A file of the inbox whose task Paperless has not finished a day after the upload may be in
	 * Paperless already. Paperless-ngx keeps the SHA-256 of an original since 3.0 and its MD5 before,
	 * so the SHA-256 is asked for first, then the MD5, and the answer says which of them found the
	 * document: one that the MD5 alone found needs the SHA-256 of its original.
	 *
	 * @return array<string, array{list<mixed>, array{int, bool}|null, int}>
	 */
	public static function documentsByChecksum(): array {
		$none = ['count' => 0, 'next' => null, 'previous' => null, 'results' => []];
		$found = static fn (mixed $id): array => ['count' => 1, 'next' => null, 'previous' => null, 'results' => [['id' => $id]]];

		return [
			'3.x, by its SHA-256' => [[$found(456)], [456, true], 1],
			'2.x, by its MD5' => [[$none, $found(457)], [457, false], 2],
			'an ID as a text' => [[$found('458')], [458, true], 1],
			'not in Paperless' => [[$none, $none], null, 2],
			'an answer without an ID' => [[$found(null), $found('none')], null, 2],
		];
	}

	/**
	 * @param list<mixed> $bodies
	 * @param array{int, bool}|null $expected
	 */
	#[DataProvider('documentsByChecksum')]
	public function testDocumentIsFoundByTheChecksumsOfItsOriginal(array $bodies, ?array $expected, int $requests): void {
		foreach ($bodies as $body) {
			$this->responses[] = [200, $body];
		}
		$content = new DocumentFingerprint(hash('sha256', '%PDF-inbox'), hash('md5', '%PDF-inbox'));

		$match = $this->service->findDocument($content);

		self::assertSame($expected, $match !== null ? [$match->id, $match->bySha256] : null);
		self::assertCount($requests, $this->requests);
		self::assertSame(self::URL . '/api/documents/', $this->requests[0]['url']);
		self::assertSame(['checksum__iexact' => $content->sha256, 'fields' => 'id', 'ordering' => '-id', 'page_size' => 1], $this->requests[0]['options']['query']);
		if ($requests === 2) {
			self::assertSame(['checksum__iexact' => $content->md5, 'fields' => 'id', 'ordering' => '-id', 'page_size' => 1], $this->requests[1]['options']['query']);
		}
	}

	/** @return array<string, array{int, mixed, class-string<\Throwable>, string}> */
	public static function invalidResponses(): array {
		return [
			'server error' => [500, ['detail' => 'Server error'], PaperlessRequestException::class, 'Server error: `GET https://paperless.example.test/api/documents/` resulted in a `500` response'],
			'redirect' => [302, null, RuntimeException::class, 'Paperless could not query /api/documents/: HTTP 302.'],
			'empty body' => [200, '', UnexpectedValueException::class, 'Paperless returned an empty response body.'],
			'no body' => [200, null, UnexpectedValueException::class, 'Paperless returned an empty response body.'],
			'invalid JSON' => [200, '{"results": [', UnexpectedValueException::class, 'Paperless returned invalid JSON.'],
			'number' => [200, '42', UnexpectedValueException::class, 'Paperless returned an unsupported JSON value.'],
			'text' => [200, '"text"', UnexpectedValueException::class, 'Paperless returned an invalid JSON object.'],
		];
	}

	/** @param class-string<\Throwable> $exception */
	#[DataProvider('invalidResponses')]
	public function testInvalidResponsesAreRejected(int $status, mixed $body, string $exception, string $message): void {
		$this->responses[] = [$status, $body];

		$this->expectException($exception);
		$this->expectExceptionMessage($message);
		$this->service->documents();
	}

	public function testResponseBodyMayBeAStream(): void {
		$body = fopen('php://temp', 'w+b');
		self::assertIsResource($body);
		fwrite($body, '{"count": 1, "results": [{"id": 1}]}');
		rewind($body);
		$this->responses[] = [200, $body];

		self::assertSame([['id' => 1]], $this->service->documents()->documents);
	}

	/** No request of a connection without a token leaves Nextcloud, not even with an empty header. */
	#[DataProvider('requestsWithTheToken')]
	public function testUnconfiguredAppDoesNotCallPaperless(string $operation): void {
		$this->service = $this->client(self::URL, '');

		try {
			$this->call($operation);
			self::fail('A connection without a token must not reach Paperless.');
		} catch (UnexpectedValueException $exception) {
			self::assertSame('Paperless is not configured.', $exception->getMessage());
		}
		self::assertSame([], $this->requests);
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));
	}

	/**
	 * The checklist reads one entry of every list that the enabled modules need, as a run reads
	 * them, and asks Paperless about the account of the token, with the token and its timeouts.
	 * Each line says how many entries the account sees, and the version of Paperless. The trash
	 * passes when the account owns every document that it sees, or they have no owner.
	 */
	public function testPreflightChecksEveryListThatTheModulesNeed(): void {
		$this->responses[] = [200, self::page(12), ['X-Version' => '2.20.15']];
		$this->responses[] = [200, self::account(false, ['view_document', 'add_document', 'view_paperlesstask'])];
		foreach ([2, 0, 3, 4, 0, 5] as $count) {
			$this->responses[] = [200, self::page($count)];
		}

		$checks = $this->preflight();

		self::assertEquals([
			ConnectionCheck::passed('paperless', 'Paperless-ngx %s answers at this URL.', ['2.20.15']),
			ConnectionCheck::passed('documents', 'Visible to the account: %s', ['12']),
			ConnectionCheck::passed('trash', 'Visible to the account: %s', ['2']),
			ConnectionCheck::passed('correspondents', 'Visible to the account: %s', ['3']),
			ConnectionCheck::passed('document_types', 'Visible to the account: %s', ['4']),
			ConnectionCheck::passed('storage_paths', 'Visible to the account: %s', ['0']),
			ConnectionCheck::passed('tags', 'Visible to the account: %s', ['5']),
			ConnectionCheck::passed('upload', 'The account may add documents and view the tasks that import them.'),
		], $checks);
		self::assertSame([
			self::URL . '/api/documents/',
			self::URL . '/api/ui_settings/',
			self::URL . '/api/trash/',
			self::URL . '/api/documents/',
			self::URL . '/api/correspondents/',
			self::URL . '/api/document_types/',
			self::URL . '/api/storage_paths/',
			self::URL . '/api/tags/',
		], array_column($this->requests, 'url'));
		self::assertSame(['page' => 1, 'page_size' => 1], $this->requests[0]['options']['query']);
		self::assertSame([], $this->requests[1]['options']['query']);
		self::assertSame(self::FOREIGN_QUERY, $this->requests[3]['options']['query'], 'The documents with an owner other than the account.');
		foreach ($this->requests as $request) {
			self::assertSame('GET', $request['method']);
			self::assertSame('Token secret-token', $request['options']['headers']['Authorization']);
			self::assertFalse($request['options']['http_errors'], 'An answer with an error is a line of the checklist.');
			self::assertSame(30, $request['options']['timeout']);
			self::assertArrayNotHasKey('nextcloud', $request['options']);
		}
	}

	/** @return array<string, array{array<string, bool|string>, list<string>, list<string>}> the modules, the requests and the lines */
	public static function modules(): array {
		return [
			'neither module' => [['export_enabled' => false, 'inbox_enabled' => false, 'send_group' => ''], ['documents'], ['paperless', 'documents']],
			'the export alone' => [['inbox_enabled' => false, 'send_group' => ''], ['documents', 'ui_settings', 'trash', 'correspondents', 'document_types', 'storage_paths', 'tags'], ['paperless', 'documents', 'trash', 'correspondents', 'document_types', 'storage_paths', 'tags']],
			'the inbox alone' => [['export_enabled' => false, 'send_group' => ''], ['documents', 'ui_settings'], ['paperless', 'documents', 'upload']],
			// The files that people send from Files are uploads as well.
			'sending from Files alone' => [['export_enabled' => false, 'inbox_enabled' => false], ['documents', 'ui_settings'], ['paperless', 'documents', 'upload']],
		];
	}

	/**
	 * @param array<string, bool|string> $settings
	 * @param list<string> $requests
	 * @param list<string> $lines
	 */
	#[DataProvider('modules')]
	public function testPreflightChecksOnlyWhatTheEnabledModulesNeed(array $settings, array $requests, array $lines): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(true, [])];
		for ($list = 0; $list < 5; ++$list) {
			$this->responses[] = [200, self::page(1)];
		}

		$checks = $this->preflight($settings);

		self::assertSame($lines, array_map(static fn (ConnectionCheck $check): string => $check->id, $checks));
		self::assertSame($requests, array_map(static fn (array $request): string => explode('/', $request['url'])[4], $this->requests));
	}

	/**
	 * A token without the permission for the tags passes the test of the documents, but every
	 * export would fail on its list of tags. The checklist names it and the permission to grant.
	 */
	public function testATokenWithoutThePermissionForTagsIsReportedWithTheFix(): void {
		$this->responses[] = [200, self::page(12)];
		$this->responses[] = [200, self::account(false, ['view_document', 'view_paperlesstask'])];
		foreach ([0, 0, 1, 1, 1] as $count) {
			$this->responses[] = [200, self::page($count)];
		}
		$this->responses[] = [403, ['detail' => 'You do not have permission to perform this action.']];

		$checks = $this->preflight();

		self::assertEquals(
			ConnectionCheck::failed('tags', 'The account may not view them (HTTP 403).', [], 'In Paperless, under Users & Groups, give the account the permission View for Tags.'),
			$checks[6],
		);
		self::assertFalse($checks[6]->blocks(), 'The other settings may be saved, and the permission granted afterwards.');
		self::assertEquals(
			ConnectionCheck::failed('upload', 'The account may not add documents.', [], 'In Paperless, under Users & Groups, give the account the permission Add for Documents.'),
			$checks[7],
		);
	}

	/** @return array<string, array{string, string}> the list and what to grant for it */
	public static function listsWithoutThePermission(): array {
		return [
			'trash' => ['trash', 'In Paperless, under Users & Groups, give the account the permission View for Documents.'],
			'correspondents' => ['correspondents', 'In Paperless, under Users & Groups, give the account the permission View for Correspondents.'],
			'document types' => ['document_types', 'In Paperless, under Users & Groups, give the account the permission View for Document Types.'],
			'storage paths' => ['storage_paths', 'In Paperless, under Users & Groups, give the account the permission View for Storage Paths.'],
		];
	}

	#[DataProvider('listsWithoutThePermission')]
	public function testEveryListThatTheAccountMayNotViewNamesItsPermission(string $list, string $hint): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(true, [])];
		foreach (['trash', 'correspondents', 'document_types', 'storage_paths', 'tags'] as $path) {
			$this->responses[] = $path === $list ? [403, ['detail' => 'You do not have permission to perform this action.']] : [200, self::page(1)];
		}

		$checks = $this->preflight(['inbox_enabled' => false]);

		$failed = array_values(array_filter($checks, static fn (ConnectionCheck $check): bool => $check->status === ConnectionCheck::FAILED));
		self::assertEquals([ConnectionCheck::failed($list, 'The account may not view them (HTTP 403).', [], $hint)], $failed);
	}

	/** @return array<string, array{int, mixed, ConnectionCheck}> an answer to the first request that is not a page of Paperless, and its line */
	public static function answersThatAreNoPage(): array {
		$noApi = static fn (string $status): ConnectionCheck => ConnectionCheck::failed('paperless', 'No Paperless API answered at this URL (HTTP %s).', [$status], self::NO_API_HINT, true);
		$status = static fn (string $status): ConnectionCheck => ConnectionCheck::failed('paperless', 'Paperless answered with HTTP %s.', [$status], self::STATUS_HINT, true);

		return [
			'a refused token' => [401, ['detail' => 'Invalid token.'], ConnectionCheck::failed(
				'paperless',
				'Paperless refused the API token (HTTP 401).',
				[],
				'Copy the token again from Paperless, under My Profile in the menu of its account, and check that the account is active.',
				true,
			)],
			'a path without Paperless' => [404, ['detail' => 'Not found.'], $noApi('404')],
			'the login page of a proxy' => [200, '<html><title>Sign in</title></html>', $noApi('200')],
			'JSON of another app' => [200, ['status' => 'ok'], $noApi('200')],
			'a proxy that forbids the path' => [403, '<html><title>403 Forbidden</title></html>', $noApi('403')],
			'a Paperless that is down behind its proxy' => [502, '<html><title>502 Bad Gateway</title></html>', $status('502')],
			'an error of Paperless' => [500, ['detail' => 'Server error'], $status('500')],
			'too many requests' => [429, ['detail' => 'Request was throttled.'], $status('429')],
		];
	}

	/** @return array<string, array{int, string, string, string}> a redirect of the first request, the address that it leads to and the URL of Paperless that this address means */
	public static function redirects(): array {
		return [
			'to a new name' => [301, 'https://paperless.example.org/api/documents/?page=1&page_size=1', 'https://paperless.example.org/api/documents/', 'https://paperless.example.org'],
			'to a path on the same host' => [308, '/paperless/api/documents/?page=1&page_size=1', self::URL . '/paperless/api/documents/', self::URL . '/paperless'],
			'to another port, relative to the protocol' => [302, '//docs.example.test:8443/api/documents/', 'https://docs.example.test:8443/api/documents/', 'https://docs.example.test:8443'],
			'with a user and a password' => [307, 'https://user:secret@paperless.example.org/api/documents/#top', 'https://paperless.example.org/api/documents/', 'https://paperless.example.org'],
			'to the sign-in of a proxy' => [302, 'https://sso.example.test/login?rd=https%3A%2F%2Fpaperless.example.test%2F', 'https://sso.example.test/login', ''],
			'to a path relative to the request' => [303, 'login/?next=/api/documents/', self::URL . '/api/documents/login/', ''],
			'to the same address with a query' => [302, '/api/documents/?page=1', self::URL . '/api/documents/', ''],
			'to an address that is no web address' => [302, 'urn:example:paperless?token=secret', 'urn:example:paperless', ''],
		];
	}

	/**
	 * A redirect, such as from http:// to https://, would reach Paperless without the token, which
	 * looked like a token that Paperless refused (#458): the checklist names where it leads instead.
	 */
	#[DataProvider('redirects')]
	public function testARedirectEndsTheChecklistWithTheAddressThatItLeadsTo(int $status, string $location, string $target, string $url): void {
		$this->responses[] = [$status, '', ['Location' => $location]];

		$checks = $this->preflight();

		$hint = $url !== ''
			? 'Enter %s as the URL of Paperless. Paperless Sync follows no redirect: it would send the token to another address, or turn an upload into a request without its file.'
			: 'Enter the URL under which Paperless answers without a redirect: a proxy that asks for a sign-in has to let the API of Paperless through.';
		self::assertEquals([new ConnectionCheck(
			'paperless',
			ConnectionCheck::FAILED,
			'Paperless, or a proxy in front of it, redirects to %1$s (HTTP %2$s).',
			[$target, (string)$status],
			$hint,
			$url !== '' ? [$url] : [],
			true,
			'paperless_url',
		)], $checks);
		self::assertTrue($checks[0]->blocks());
		self::assertCount(1, $this->requests);
		self::assertFalse($this->requests[0]['options']['allow_redirects'], 'Nextcloud would follow the redirect without the token.');
	}

	/** A run names the redirect and the setting that ends it, not a failure without a cause. */
	public function testARedirectFailsARequestWithTheAddressThatItLeadsTo(): void {
		$this->responses[] = [301, '', ['Location' => 'https://paperless.example.org/api/documents/?page=1&page_size=1000']];

		try {
			$this->service->documents();
			self::fail('A redirect must be reported.');
		} catch (PaperlessRequestException $exception) {
			$error = RunError::of($exception);
			self::assertSame('Paperless, or a proxy in front of it, redirects the requests of Paperless Sync to https://paperless.example.org/api/documents/ (HTTP 301). Enter https://paperless.example.org as the URL of Paperless in the settings of Paperless Sync.', $error->message());
			self::assertSame('paperless_url', $error->setting);
		}
		self::assertFalse($this->requests[0]['options']['allow_redirects']);
	}

	/** A Location without a host takes the scheme, the host and the port of the request. */
	public function testARedirectOnTheSameHostKeepsThePortOfTheUrl(): void {
		$this->responses[] = [308, '', ['Location' => '/paperless/api/documents/?page=1&page_size=1000']];

		try {
			$this->client('http://paperless.example.test:8000')->documents();
			self::fail('A redirect must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertSame('Paperless, or a proxy in front of it, redirects the requests of Paperless Sync to http://paperless.example.test:8000/paperless/api/documents/ (HTTP 308). Enter http://paperless.example.test:8000/paperless as the URL of Paperless in the settings of Paperless Sync.', $exception->getMessage());
		}
	}

	public function testARedirectToTheSignInOfAProxyNamesNoUrl(): void {
		$this->responses[] = [302, '', ['Location' => 'https://sso.example.test/login?rd=x']];

		$this->expectException(PaperlessRequestException::class);
		$this->expectExceptionMessage('Paperless, or a proxy in front of it, redirects the requests of Paperless Sync to https://sso.example.test/login (HTTP 302). Enter the URL under which Paperless answers without a redirect: a proxy that asks for a sign-in has to let the API of Paperless through.');
		$this->service->documents();
	}

	/** A redirect would have turned the upload into a GET without the file, so the file waits, as for an unreachable Paperless, with the cause. */
	public function testARedirectOfAnUploadNamesTheAddressThatItLeadsTo(): void {
		$this->responses[] = [302, '', ['Location' => '/paperless/api/documents/post_document/']];

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('A redirect of the upload must be reported.');
		} catch (PaperlessUploadException $exception) {
			self::assertSame('Paperless, or a proxy in front of it, redirects the requests of Paperless Sync to ' . self::URL . '/paperless/api/documents/post_document/ (HTTP 302). Enter ' . self::URL . '/paperless as the URL of Paperless in the settings of Paperless Sync.', $exception->getMessage());
			self::assertFalse($exception->permanent, 'Every other file would be redirected as well.');
			self::assertSame(302, $exception->statusCode);
			self::assertSame('paperless_url', RunError::of($exception)->setting, 'The report names the setting that ends the redirect.');
		}
		self::assertSame('POST', $this->requests[0]['method']);
		self::assertFalse($this->requests[0]['options']['allow_redirects']);
	}

	/** Without the documents, nothing else of Paperless works, so the checklist ends there and blocks a save. */
	#[DataProvider('answersThatAreNoPage')]
	public function testAnAnswerThatIsNoPageOfPaperlessEndsTheChecklist(int $status, mixed $body, ConnectionCheck $line): void {
		$this->responses[] = [$status, $body];

		$checks = $this->preflight();

		self::assertEquals([$line], $checks);
		self::assertTrue($checks[0]->blocks());
		self::assertCount(1, $this->requests);
	}

	/**
	 * Paperless-ngx 3.5 and newer with PAPERLESS_URL answer only its host name and localhost, and
	 * Django answers any other with its plain page, without the header X-Version, as measured with
	 * ghcr.io/paperless-ngx/paperless-ngx:3.5.0 (#532). The checklist names the cause and the fix,
	 * and no host name.
	 */
	public function testAPaperlessThatRefusesTheHostNameEndsTheChecklistWithTheCause(): void {
		$this->responses[] = [400, self::REFUSED_HOST_PAGE, ['Content-Type' => 'text/html; charset=utf-8']];

		$checks = $this->preflight();

		self::assertEquals([new ConnectionCheck(
			'paperless',
			ConnectionCheck::FAILED,
			'Paperless does not accept the host name of its URL (HTTP 400).',
			[],
			self::REFUSED_HOST_HINT,
			[],
			true,
			'paperless_url',
		)], $checks);
		self::assertTrue($checks[0]->blocks());
		self::assertCount(1, $this->requests);
		$german = $this->germanL10n();
		self::assertSame('Paperless akzeptiert den Hostnamen seiner Adresse nicht (HTTP 400).', $german->t($checks[0]->message));
		self::assertStringStartsWith('Trage den Hostnamen der Adresse von Paperless in PAPERLESS_ALLOWED_HOSTS', $german->t($checks[0]->hint));
	}

	/**
	 * Only Django's page without the header of Paperless means a refused host name: a value that
	 * Paperless refuses comes in JSON, a proxy writes a page of its own, and any other status or an
	 * answer with X-Version keeps the line that it had.
	 *
	 * @return array<string, array{int, mixed, array<string, string>, ConnectionCheck}>
	 */
	public static function answersLikeARefusedHostName(): array {
		$noApi = static fn (string $status): ConnectionCheck => ConnectionCheck::failed('paperless', 'No Paperless API answered at this URL (HTTP %s).', [$status], self::NO_API_HINT, true);

		return [
			'a value that Paperless refuses' => [400, ['detail' => 'Invalid query.'], ['X-Version' => '3.5.0'], ConnectionCheck::failed('paperless', 'Paperless answered with HTTP %s.', ['400'], self::STATUS_HINT, true)],
			'the 400 page of a proxy' => [400, "<html>\n<head><title>400 Bad Request</title></head>\n<body><center><h1>400 Bad Request</h1></center><hr><center>nginx</center></body>\n</html>", [], $noApi('400')],
			'the page of Django with the version of Paperless' => [400, self::REFUSED_HOST_PAGE, ['X-Version' => '3.5.0'], $noApi('400')],
			'the page of Django with another status' => [200, self::REFUSED_HOST_PAGE, [], $noApi('200')],
		];
	}

	#[DataProvider('answersLikeARefusedHostName')]
	public function testOnlyTheAnswerToARefusedHostNameNamesTheHostName(int $status, mixed $body, array $headers, ConnectionCheck $line): void {
		$this->responses[] = [$status, $body, $headers];

		self::assertEquals([$line], $this->preflight());
	}

	/**
	 * A run stops at its first request with the cause and the fix, in the language of the reader,
	 * and no host name, in the status, the report, the notifications and the log, which people
	 * share when they ask for help. Nextcloud's HTTP client throws the answer with the start of its
	 * page in its message.
	 */
	public function testARunThatPaperlessRefusesTheHostNameNamesTheCause(): void {
		$this->responses[] = static function (): array {
			throw new RuntimeException('Client error: `GET ' . self::URL . '/api/documents/?page=1&page_size=1000` resulted in a `400 Bad Request` response:' . substr(self::REFUSED_HOST_PAGE, 0, 120) . ' (truncated...)', 400);
		};

		try {
			$this->service->documents();
			self::fail('A refused host name must be reported.');
		} catch (PaperlessRequestException $exception) {
			$error = RunError::of($exception);
			self::assertSame(self::REFUSED_HOST_RUN, $error->message());
			self::assertSame(self::REFUSED_HOST_RUN, $exception->getMessage());
			self::assertSame('paperless_url', $error->setting);
			self::assertLessThanOrEqual(NotificationPublisher::ERROR_LIMIT, mb_strlen($error->message()), 'The notification of a failing row keeps the whole explanation.');
			self::assertStringStartsWith('Paperless akzeptiert den Hostnamen seiner Adresse nicht (HTTP 400). Trage ihn in PAPERLESS_ALLOWED_HOSTS', $error->translated($this->germanL10n()));
			self::assertStringNotContainsString('paperless.example.test', self::logged($exception));
		}
	}

	/** A 400 of a run without Django's page, or Django's page without its status, stays as it came. */
	#[DataProvider('failuresLikeARefusedHostName')]
	public function testARunFailureLikeARefusedHostNameStaysAsItCame(int $code, string $failure): void {
		$this->responses[] = static function () use ($failure, $code): array {
			throw new RuntimeException($failure, $code);
		};

		try {
			$this->service->documents();
			self::fail('A request that failed must be reported.');
		} catch (PaperlessRequestException $exception) {
			self::assertSame($failure, RunError::of($exception)->message());
		}
	}

	/** @return array<string, array{int, string}> */
	public static function failuresLikeARefusedHostName(): array {
		return [
			'the 400 page of a proxy' => [400, 'Client error: `GET https://paperless.example.test/api/documents/` resulted in a `400 Bad Request` response: <html><head><title>400 Bad Request</title></head>'],
			'the page of Django without the status' => [0, 'Client error: `GET https://paperless.example.test/api/documents/` resulted in a response: <title>Bad Request (400)</title>'],
		];
	}

	/**
	 * Every other file would get the same answer, so the file waits as for an unreachable
	 * Paperless and is not refused for good, although Paperless answers 400.
	 */
	public function testAnUploadThatPaperlessRefusesTheHostNameWaits(): void {
		$this->responses[] = [400, self::REFUSED_HOST_PAGE, ['Content-Type' => 'text/html; charset=utf-8']];

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf');
			self::fail('A refused host name must be reported.');
		} catch (PaperlessUploadException $exception) {
			self::assertFalse($exception->permanent, 'Every other file would get the same answer: the file is not to blame.');
			self::assertSame(400, $exception->statusCode);
			self::assertSame(self::REFUSED_HOST_RUN, $exception->getMessage());
			self::assertSame('paperless_url', RunError::of($exception)->setting);
			self::assertStringStartsWith('Paperless akzeptiert den Hostnamen', RunError::of($exception)->translated($this->germanL10n()));
		}
		self::assertSame([], array_filter($this->temporaryFiles, 'file_exists'));
	}

	/** A request that reads the error in the answer itself, such as the one for the token of a user, names the cause too. */
	public function testAChangeThatPaperlessRefusesTheHostNameNamesTheCause(): void {
		$this->responses[] = [400, self::REFUSED_HOST_PAGE];

		$this->expectException(PaperlessHostException::class);
		$this->expectExceptionMessage(self::REFUSED_HOST_RUN);
		$this->service->userToken('alice', 'password-of-alice');
	}

	/** An account that may not view documents can't mirror any: a save refuses it, and the other lines say what else it lacks. */
	public function testAnAccountWithoutTheDocumentsBlocksTheSave(): void {
		$this->responses[] = [403, ['detail' => 'You do not have permission to perform this action.'], ['X-Version' => '3.3.0']];
		$this->responses[] = [200, self::account(false, [])];

		$checks = $this->preflight(['export_enabled' => false]);

		self::assertEquals([
			ConnectionCheck::passed('paperless', 'Paperless-ngx %s answers at this URL.', ['3.3.0']),
			ConnectionCheck::failed('documents', 'The account may not view them (HTTP 403).', [], 'In Paperless, under Users & Groups, give the account the permission View for Documents.', true),
			ConnectionCheck::failed('upload', 'The account may neither add documents nor view the tasks that import them.', [], 'In Paperless, under Users & Groups, give the account the permissions Add for Documents and View for Paperless Tasks.'),
		], $checks);
	}

	/** An account that sees no document usually lacks the permissions of the documents themselves. */
	public function testAnAccountThatSeesNoDocumentGetsANote(): void {
		$this->responses[] = [200, self::page(0)];

		$checks = $this->preflight(['export_enabled' => false, 'inbox_enabled' => false]);

		self::assertEquals(ConnectionCheck::warning(
			'documents',
			'Visible to the account: %s',
			['0'],
			'Paperless shows an account only the documents that it owns, that have no owner, or that are shared with it. Give the account access to the documents to mirror: as their owner, through their permissions, or with a workflow of Paperless that sets them.',
		), $checks[1]);
	}

	/** @return array<string, array{string, ConnectionCheck}> the header X-Version and the line of Paperless */
	public static function versions(): array {
		return [
			'Paperless-ngx 3' => ['3.3.0', ConnectionCheck::passed('paperless', 'Paperless-ngx %s answers at this URL.', ['3.3.0'])],
			'the first version with version 9 of the API' => ['2.16.0', ConnectionCheck::passed('paperless', 'Paperless-ngx %s answers at this URL.', ['2.16.0'])],
			'a version with a v' => [' v2.20.15 ', ConnectionCheck::passed('paperless', 'Paperless-ngx %s answers at this URL.', ['2.20.15'])],
			'a version before version 9 of the API, behind a proxy that drops the header Accept' => ['2.15.3', ConnectionCheck::warning(
				'paperless',
				'Paperless-ngx %s answers at this URL, but Paperless Sync needs %s or newer.',
				['2.15.3', '2.16'],
				'Update Paperless-ngx, so that it serves version %s of its API, which every request of Paperless Sync asks for.',
				['9'],
			)],
			'no version, behind a proxy that drops the header' => ['', ConnectionCheck::passed('paperless', 'Paperless answers at this URL.')],
			'a version that is no number' => ['dev', ConnectionCheck::passed('paperless', 'Paperless answers at this URL.')],
		];
	}

	#[DataProvider('versions')]
	public function testTheLineOfPaperlessNamesItsVersion(string $version, ConnectionCheck $line): void {
		$this->responses[] = [200, self::page(1), ['X-Version' => $version]];

		self::assertEquals($line, $this->preflight(['export_enabled' => false, 'inbox_enabled' => false])[0]);
	}

	/** @return array<string, array{string, string}> the failure of the HTTP client and the hint of its line */
	public static function unreachablePaperless(): array {
		return [
			'no connection' => ['cURL error 7: Failed to connect to paperless.example.test port 443', 'Check the Paperless URL, and that the Nextcloud server reaches it through its network, firewall and proxy.'],
			'a name without an address' => ['cURL error 6: Could not resolve host: paperless.example.test', 'Check the Paperless URL, and that the Nextcloud server reaches it through its network, firewall and proxy.'],
			'a self-signed certificate' => ['cURL error 60: SSL certificate problem: self-signed certificate', self::CERTIFICATE_HINT],
			'a failed handshake' => ['cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL', self::CERTIFICATE_HINT],
		];
	}

	#[DataProvider('unreachablePaperless')]
	public function testUnreachablePaperlessSaysWhatToCheck(string $failure, string $hint): void {
		$this->responses[] = static function () use ($failure): array {
			throw new RuntimeException($failure . ' for https://paperless.example.test/api/documents/?page=1&page_size=1');
		};

		$checks = $this->preflight();

		self::assertEquals([ConnectionCheck::failed(
			'paperless',
			'Paperless could not be reached: %s',
			[$failure . ' for https://paperless.example.test/api/documents/'],
			$hint,
			true,
		)], $checks);
	}

	/**
	 * A Paperless that doesn't serve version 9 of its API answers every request with 406 Not
	 * Acceptable, so the checklist stops at its first line, which no run gets past, and says
	 * which Paperless the app needs.
	 */
	public function testAPaperlessWithoutApiVersion9FailsTheChecklist(): void {
		$this->responses[] = [406, ['detail' => 'Invalid version in "Accept" header.'], ['X-Version' => '2.15.3']];

		self::assertEquals([ConnectionCheck::failed(
			'paperless',
			'Paperless does not serve version %s of its API, which Paperless Sync uses (HTTP 406 Not Acceptable).',
			['9'],
			'Update Paperless-ngx to %s or newer; with a newer Paperless-ngx, update Paperless Sync.',
			true,
			['2.16'],
		)], $this->preflight());
		self::assertSame('application/json; version=9', $this->requests[0]['options']['headers']['Accept']);
	}

	/** The message of a failure goes into the checklist as the log gets it: without the token, should a server repeat it. */
	public function testTheChecklistKeepsTheTokenOutOfItsLines(): void {
		$this->responses[] = static function (): array {
			throw new RuntimeException('Server error: rejected "Token secret-token"');
		};

		$checks = $this->preflight();

		self::assertSame(['Server error: rejected "Token [redacted]"'], $checks[0]->parameters);
	}

	/**
	 * Nextcloud refuses an address of the local network unless the setting allows it: the line
	 * says what to do and names the setting, which a save moves the focus to.
	 */
	public function testARefusedLocalAddressNamesTheSetting(): void {
		$this->responses[] = static function (): array {
			throw new LocalServerException('Host "paperless" violates local access rules');
		};

		$checks = $this->preflight(['paperless_url' => 'http://paperless:8000']);

		self::assertEquals([new ConnectionCheck(
			'paperless',
			ConnectionCheck::FAILED,
			'Nextcloud blocks connections to local addresses such as %s. If Paperless runs in your network, turn on "Paperless runs in my local network" and save the settings.',
			['paperless'],
			blocking: true,
			setting: 'paperless_local_network',
		)], $checks);
	}

	/** Every request of the checklist allows the local network as the settings of the form do. */
	public function testThePreflightAllowsTheLocalNetworkAsTheFormAsks(): void {
		$this->responses[] = [200, self::page(1)];

		$this->preflight(['paperless_url' => 'http://paperless:8000', 'paperless_local_network' => true, 'export_enabled' => false, 'inbox_enabled' => false]);

		self::assertSame('http://paperless:8000/api/documents/', $this->requests[0]['url']);
		self::assertSame(['allow_local_address' => true], $this->requests[0]['options']['nextcloud']);
	}

	/**
	 * The answer of /api/ui_settings/, the answer to the count of the documents of other owners
	 * when the checklist asks for it, and the lines of the trash and the inbox.
	 *
	 * @return array<string, array{array{0: int, 1: mixed}, array{0: int, 1: mixed}|null, ConnectionCheck, ConnectionCheck}>
	 */
	public static function accounts(): array {
		$trash = static fn (string $hint, array $parameters = []): ConnectionCheck => ConnectionCheck::warning('trash', 'Visible to the account: %s', ['1'], $hint, $parameters);
		$owner = ConnectionCheck::passed('trash', 'Visible to the account: %s', ['1']);
		$mayUpload = ConnectionCheck::passed('upload', 'The account may add documents and view the tasks that import them.');
		$unknown = static fn (string $hint): ConnectionCheck => ConnectionCheck::warning(
			'upload',
			'Paperless did not say whether the account may add documents and view the tasks that import them.',
			[],
			$hint,
		);
		$firstUpload = $unknown('The first upload from the inbox shows it; the account needs the permissions Add for Documents and View for Paperless Tasks.');
		$mayNeither = ConnectionCheck::failed(
			'upload',
			'The account may neither add documents nor view the tasks that import them.',
			[],
			'In Paperless, under Users & Groups, give the account the permissions Add for Documents and View for Paperless Tasks.',
		);
		$inbox = ['documents.add_document', 'documents.view_paperlesstask'];

		return [
			'a superuser, whose token controls all of Paperless' => [[200, self::account(true, [])], null, $trash(self::SUPERUSER_HINT), $mayUpload],
			'the owner of every document it sees' => [[200, self::account(false, $inbox)], [200, self::page(0)], $owner, $mayUpload],
			'an account that sees documents of others' => [[200, self::account(false, $inbox)], [200, self::page(4)], $trash(self::FOREIGN_DOCUMENTS_HINT, ['4']), $mayUpload],
			'a count of other owners that fails' => [[200, self::account(false, $inbox)], [400, ['owner__id__none' => ['Unknown filter.']]], $trash(self::TRASH_HINT), $mayUpload],
			'an account without its ID' => [[200, ['user' => ['is_superuser' => false], 'permissions' => []]], null, $trash(self::TRASH_HINT), $mayNeither],
			'an account without View for UI Settings' => [[403, ['detail' => 'You do not have permission to perform this action.']], null, $trash(self::TRASH_UNKNOWN_HINT), $unknown(self::UI_SETTINGS_HINT)],
			'a Paperless without the page' => [[404, ['detail' => 'Not found.']], null, $trash(self::TRASH_HINT), $firstUpload],
			'a page without permissions' => [[200, ['user' => ['is_superuser' => true]]], null, $trash(self::TRASH_HINT), $firstUpload],
			'a page that fails' => [[500, '<html>Server Error</html>'], null, $trash(self::TRASH_HINT), $firstUpload],
		];
	}

	/**
	 * @param array{0: int, 1: mixed} $account
	 * @param array{0: int, 1: mixed}|null $foreign
	 */
	#[DataProvider('accounts')]
	public function testTheAccountDecidesTheLinesOfTheTrashAndTheInbox(array $account, ?array $foreign, ConnectionCheck $trash, ConnectionCheck $upload): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = $account;
		$this->responses[] = [200, self::page(1)];
		if ($foreign !== null) {
			$this->responses[] = $foreign;
		}
		for ($list = 0; $list < 4; ++$list) {
			$this->responses[] = [200, self::page(1)];
		}

		$checks = $this->preflight();

		self::assertEquals($trash, $checks[2]);
		self::assertEquals($upload, $checks[7]);
		self::assertCount($foreign === null ? 7 : 8, $this->requests);
	}

	/**
	 * The settings of the tags of the inbox, the answer of /api/ui_settings/, and the line of the tags.
	 *
	 * @return array<string, array{array<string, mixed>, array{0: int, 1: mixed}, ConnectionCheck}>
	 */
	public static function inboxTagAccounts(): array {
		$view = ConnectionCheck::passed('inbox_tags', 'The account may view the tags that the inbox gives its files.');
		$create = ConnectionCheck::passed('inbox_tags', 'The account may view and create the tags that the inbox gives its files.');
		$noView = static fn (string $hint): ConnectionCheck => ConnectionCheck::failed('inbox_tags', 'The account may not view tags, so the files of the inbox wait in the inbox.', [], $hint);
		$unknown = static fn (string $message, string $hint): ConnectionCheck => ConnectionCheck::warning('inbox_tags', $message, [], $hint);
		$uiSettings = 'In Paperless, under Users & Groups, give the account the permission View for UI Settings, so that this checklist can read its permissions. The tags of the inbox need View for Tags, and Add for Tags to create the missing ones.';
		$firstUpload = 'The first upload from the inbox shows it; the tags of the inbox need the permission View for Tags, and Add for Tags to create the missing ones.';
		$folders = ['inbox_folder_tags' => true];
		$creating = ['inbox_folder_tags' => true, 'inbox_create_tags' => true];
		$forbidden = [403, ['detail' => 'You do not have permission to perform this action.']];

		return [
			'subfolders, with View for Tags' => [$folders, [200, self::account(false, ['documents.view_tag'])], $view],
			'tags for every import, with View for Tags' => [['inbox_tags' => 'Scanned'], [200, self::account(false, ['view_tag'])], $view],
			'creating them, with View and Add for Tags' => [$creating, [200, self::account(false, ['view_tag', 'add_tag'])], $create],
			'creating them, as a superuser' => [$creating, [200, self::account(true, [])], $create],
			'creating them, without Add for Tags' => [$creating, [200, self::account(false, ['view_tag'])], new ConnectionCheck(
				'inbox_tags',
				ConnectionCheck::FAILED,
				'The account may not create tags, so a file that needs a tag that Paperless lacks waits in the inbox.',
				[],
				'In Paperless, under Users & Groups, give the account the permission Add for Tags, or turn off "Create missing tags".',
				setting: 'inbox_create_tags',
			)],
			'without View for Tags' => [$folders, [200, self::account(false, ['add_tag'])], $noView('In Paperless, under Users & Groups, give the account the permission View for Tags.')],
			'creating them, with Add for Tags alone' => [$creating, [200, self::account(false, ['add_tag'])], $noView('In Paperless, under Users & Groups, give the account the permission View for Tags.')],
			'creating them, without either' => [$creating, [200, self::account(false, [])], $noView('In Paperless, under Users & Groups, give the account the permissions View and Add for Tags.')],
			'without View for UI Settings' => [$folders, $forbidden, $unknown('Paperless did not say whether the account may view tags.', $uiSettings)],
			'creating them, without View for UI Settings' => [$creating, $forbidden, $unknown('Paperless did not say whether the account may view and create tags.', $uiSettings)],
			'a Paperless without the page' => [['inbox_tags' => 'Scanned'], [404, ['detail' => 'Not found.']], $unknown('Paperless did not say whether the account may view tags.', $firstUpload)],
		];
	}

	/**
	 * With tags for the files of the inbox, the checklist checks that the account may view them,
	 * and create them when it should; a file that can't get its tags waits in the inbox.
	 *
	 * @param array<string, mixed> $settings
	 * @param array{0: int, 1: mixed} $account
	 */
	#[DataProvider('inboxTagAccounts')]
	public function testTheTagsOfTheInboxHaveALineOfTheirOwn(array $settings, array $account, ConnectionCheck $line): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = $account;

		$checks = $this->preflight(['export_enabled' => false] + $settings);

		self::assertSame(['paperless', 'documents', 'upload', 'inbox_tags'], array_map(static fn (ConnectionCheck $check): string => $check->id, $checks));
		self::assertEquals($line, $checks[3]);
		self::assertCount(2, $this->requests, 'The permissions are those of the account, which the checklist read for the upload.');
	}

	/**
	 * The answer of /api/ui_settings/ and the line of the imported documents that are to have no owner.
	 *
	 * @return array<string, array{array{0: int, 1: mixed}, ConnectionCheck}>
	 */
	public static function uploadOwnerAccounts(): array {
		$passed = ConnectionCheck::passed('upload_owner', 'The account may change documents, so the imported ones get no owner.');
		$unknown = static fn (string $hint): ConnectionCheck => ConnectionCheck::warning('upload_owner', 'Paperless did not name the account of the app, so the imported documents may keep it as their owner.', [], $hint);

		return [
			'with Change for Documents' => [[200, self::account(false, ['documents.change_document'])], $passed],
			'as a superuser' => [[200, self::account(true, [])], $passed],
			'without Change for Documents' => [[200, self::account(false, ['view_document', 'add_document'])], new ConnectionCheck(
				'upload_owner',
				ConnectionCheck::FAILED,
				'The account may not change documents, so the imported ones keep it as their owner.',
				[],
				'In Paperless, under Users & Groups, give the account the permission Change for Documents, or choose "The account of the app" in "Owner of imported documents".',
				setting: 'upload_owner',
			)],
			'without View for UI Settings' => [[403, ['detail' => 'You do not have permission to perform this action.']], $unknown('In Paperless, under Users & Groups, give the account the permissions View for UI Settings and Change for Documents: the app takes the owner only from documents of its own account.')],
			'a Paperless without the page' => [[404, ['detail' => 'Not found.']], $unknown('The first import shows it; the account needs the permissions View for UI Settings and Change for Documents.')],
		];
	}

	/**
	 * With "No owner" for the imported documents, the checklist checks that the account may change
	 * documents. Without the setting, and in per-user ownership, in which it has no effect, there is
	 * no such line.
	 *
	 * @param array{0: int, 1: mixed} $account
	 */
	#[DataProvider('uploadOwnerAccounts')]
	public function testTheOwnerOfImportedDocumentsHasALineOfItsOwn(array $account, ConnectionCheck $line): void {
		foreach ([['upload_owner' => 'none'], ['upload_owner' => 'none', 'ownership' => 'per-user'], []] as $settings) {
			$this->responses = [[200, self::page(1)], $account];

			$checks = $this->preflight(['export_enabled' => false] + $settings);

			$lines = array_values(array_filter($checks, static fn (ConnectionCheck $check): bool => $check->id === 'upload_owner'));
			self::assertEquals($settings === ['upload_owner' => 'none'] ? [$line] : [], $lines);
		}
	}

	/** A count of the documents of other owners that can't be read leaves the trash with its note. */
	public function testACountOfOtherOwnersThatCannotBeReadKeepsTheNote(): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(false, [])];
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 28: Operation timed out');
		};
		for ($list = 0; $list < 4; ++$list) {
			$this->responses[] = [200, self::page(1)];
		}

		$checks = $this->preflight(['inbox_enabled' => false]);

		self::assertEquals(ConnectionCheck::warning('trash', 'Visible to the account: %s', ['1'], self::TRASH_HINT), $checks[2]);
		self::assertSame('passed', $checks[3]->status, 'The other lists are still checked.');
	}

	public function testAnAccountThatCannotBeAskedForIsUnknown(): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 28: Operation timed out');
		};

		$checks = $this->preflight(['export_enabled' => false]);

		self::assertSame(ConnectionCheck::WARNING, $checks[2]->status);
		self::assertSame('Paperless did not say whether the account may add documents and view the tasks that import them.', $checks[2]->message);
	}

	/**
	 * Without the inbox, only "Send to Paperless" uploads. A mirror whose token may not add
	 * documents keeps working, so the missing permissions are warnings there, not failures.
	 */
	public function testWithoutTheInboxAMissingUploadPermissionIsAWarning(): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(false, ['view_document'])];

		$checks = $this->preflight(['export_enabled' => false, 'inbox_enabled' => false, 'inbox_tags' => 'Inbox']);

		self::assertSame(['upload', 'inbox_tags'], array_map(static fn (ConnectionCheck $check): string => $check->id, array_slice($checks, 2)));
		self::assertSame([ConnectionCheck::WARNING, ConnectionCheck::WARNING], [$checks[2]->status, $checks[3]->status]);
		self::assertSame('The account may neither add documents nor view the tasks that import them.', $checks[2]->message);
		self::assertFalse($checks[2]->blocks());
	}

	/** @return array<string, array{list<string>, ConnectionCheck}> the permissions of the account and the line of the inbox */
	public static function inboxPermissions(): array {
		return [
			'both' => [['add_document', 'view_paperlesstask'], ConnectionCheck::passed('upload', 'The account may add documents and view the tasks that import them.')],
			'only the tasks' => [['view_paperlesstask'], ConnectionCheck::failed(
				'upload',
				'The account may not add documents.',
				[],
				'In Paperless, under Users & Groups, give the account the permission Add for Documents.',
			)],
			'only the upload, which never learns what became of a file' => [['add_document'], ConnectionCheck::failed(
				'upload',
				'The account may not view the tasks that import its uploads.',
				[],
				'In Paperless, under Users & Groups, give the account the permission View for Paperless Tasks. Without it, the inbox never learns whether Paperless imported a file, and keeps the file.',
			)],
			'neither' => [['view_document'], ConnectionCheck::failed(
				'upload',
				'The account may neither add documents nor view the tasks that import them.',
				[],
				'In Paperless, under Users & Groups, give the account the permissions Add for Documents and View for Paperless Tasks.',
			)],
		];
	}

	/**
	 * The inbox uploads with Add for Documents and then asks for the task that imports the file,
	 * which needs View for Paperless Tasks; the line names each permission that is missing.
	 *
	 * @param list<string> $permissions
	 */
	#[DataProvider('inboxPermissions')]
	public function testTheInboxNeedsToAddDocumentsAndViewTheirTasks(array $permissions, ConnectionCheck $line): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(false, $permissions)];

		$checks = $this->preflight(['export_enabled' => false]);

		self::assertEquals($line, $checks[2]);
	}

	/** @return array<string, array{int, mixed, ConnectionCheck}> an answer for the trash that is no page, and its line */
	public static function trashesThatAreNoPage(): array {
		return [
			'a Paperless without a trash' => [404, ['detail' => 'Not found.'], ConnectionCheck::failed('trash', 'Paperless has no trash (HTTP 404).', [], 'Update Paperless-ngx to %s or newer.', hintParameters: ['2.16'])],
			'an error of Paperless' => [500, '<html>Server Error</html>', ConnectionCheck::failed('trash', 'Paperless answered without the list (HTTP %s).', ['500'], self::STATUS_HINT)],
			'no list' => [200, ['detail' => 'ok'], ConnectionCheck::failed('trash', 'Paperless answered without the list (HTTP %s).', ['200'], self::STATUS_HINT)],
		];
	}

	#[DataProvider('trashesThatAreNoPage')]
	public function testATrashThatIsNoPageIsReported(int $status, mixed $body, ConnectionCheck $line): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(true, [])];
		$this->responses[] = [$status, $body];
		for ($list = 0; $list < 4; ++$list) {
			$this->responses[] = [200, self::page(1)];
		}

		$checks = $this->preflight(['inbox_enabled' => false]);

		self::assertEquals($line, $checks[2]);
		self::assertFalse($checks[2]->blocks());
	}

	/** A list that can't be reached after the documents could is reported on its own line, and the others are still checked. */
	public function testAListThatCannotBeReachedIsReportedOnItsLine(): void {
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = [200, self::account(true, [])];
		$this->responses[] = [200, self::page(1)];
		$this->responses[] = static function (): array {
			throw new RuntimeException('cURL error 28: Operation timed out');
		};
		for ($list = 0; $list < 3; ++$list) {
			$this->responses[] = [200, self::page(1)];
		}

		$checks = $this->preflight(['inbox_enabled' => false, 'send_group' => '']);

		self::assertEquals(ConnectionCheck::failed(
			'correspondents',
			'Paperless could not be reached: %s',
			['cURL error 28: Operation timed out'],
			'Check the Paperless URL, and that the Nextcloud server reaches it through its network, firewall and proxy.',
		), $checks[3]);
		self::assertCount(7, $checks);
	}

	/** An answer may come as a stream, as Nextcloud's HTTP client gives it. */
	public function testThePreflightReadsAnAnswerFromAStream(): void {
		$this->responses[] = static function (): array {
			$stream = fopen('php://memory', 'w+b');
			self::assertIsResource($stream);
			fwrite($stream, (string)json_encode(['count' => 7, 'results' => [['id' => 1]]]));
			rewind($stream);

			return [200, $stream];
		};

		self::assertEquals(ConnectionCheck::passed('documents', 'Visible to the account: %s', ['7']), $this->preflight(['export_enabled' => false, 'inbox_enabled' => false])[1]);
	}

	/**
	 * The answers of a real Paperless-ngx, which the contract tests (tests/e2e/run-contract.sh)
	 * recorded from the last release of 2.x and the current release of 3.x into
	 * tests/fixtures/paperless-ngx-<line>/. The answers of the tests above follow what the app
	 * expects; these are what Paperless sends, and the weekly contract tests fail when Paperless
	 * stops sending them.
	 *
	 * @return array<string, array{string}>
	 */
	public static function paperlessLines(): array {
		return ['Paperless-ngx 2.x' => ['2'], 'Paperless-ngx 3.x' => ['3']];
	}

	#[DataProvider('paperlessLines')]
	public function testTheConnectionTestNamesTheVersionThatPaperlessSends(string $line): void {
		$this->responses[] = self::recorded($line, 'connection');

		$server = $this->service->testConnection();

		self::assertSame(['version' => self::recording($line, 'connection')['headers']['X-Version'], 'apiVersion' => '9'], $server);
		self::assertStringStartsWith("{$line}.", $server['version']);
	}

	/** Paperless sends the fields of a run alone, and the scan reads every document of the page. */
	#[DataProvider('paperlessLines')]
	public function testTheDocumentsOfPaperlessCarryExactlyTheFieldsOfARun(string $line): void {
		$this->responses[] = self::recorded($line, 'documents');

		$scan = $this->service->documents();

		self::assertTrue($scan->complete);
		self::assertSame(3, $scan->listed);
		self::assertCount(3, $scan->documents);
		$fields = self::fieldsOf($line);
		foreach ($scan->documents as $document) {
			$keys = array_keys($document);
			sort($keys);
			self::assertSame($fields, $keys, 'Paperless answers with the fields that the run asked for, and only those.');
			self::assertIsInt($document['id']);
			self::assertIsString($document['title']);
			self::assertIsString($document['created']);
			self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $document['created']);
			self::assertIsList($document['tags']);
			self::assertIsString($document['archived_file_name']);
			self::assertSame('application/pdf', $document['mime_type']);
		}
		self::assertSame(self::recordedQuery($line, 'documents'), self::sentQuery($this->requests[0]), 'The contract tests ask Paperless as the app does.');
	}

	#[DataProvider('paperlessLines')]
	public function testTheTrashOfPaperlessIsReadCompletely(string $line): void {
		$this->responses[] = self::recorded($line, 'trash');

		$scan = $this->service->trash();

		self::assertTrue($scan->complete);
		self::assertCount(1, $scan->documents);
		self::assertIsInt($scan->documents[0]['id']);
		self::assertIsString($scan->documents[0]['deleted_at']);
		self::assertSame(self::recordedQuery($line, 'trash'), self::sentQuery($this->requests[0]));
	}

	#[DataProvider('paperlessLines')]
	public function testTheListsOfPaperlessGiveTheNamesOfThePathTemplate(string $line): void {
		foreach (['correspondents', 'document_types', 'storage_paths', 'tags', 'users', 'custom_fields'] as $list) {
			$this->responses[] = self::recorded($line, $list);
		}

		self::assertEqualsCanonicalizing(['Example GmbH', 'Example Insurance'], array_values($this->service->correspondents()));
		self::assertEqualsCanonicalizing(['Invoice', 'Statement', 'Letter'], array_values($this->service->documentTypes()));
		$storagePaths = $this->service->storagePaths();
		self::assertSame(['Contracts'], array_values($storagePaths['names']));
		self::assertSame(['{{ correspondent }}/{{ title }}'], array_values($storagePaths['templates']), 'Paperless gives the template of each storage path in its field path.');
		$tags = $this->service->tags();
		self::assertEqualsCanonicalizing(['Inbox', 'Contract'], array_values($tags['names']));
		self::assertSame(['Inbox'], array_map(static fn (string $id): string => $tags['names'][$id], $tags['inbox']));
		self::assertContains('contract-admin', $this->service->users());
		$fields = array_values($this->service->customFields());
		self::assertCount(1, $fields);
		self::assertSame('Priority', $fields[0]['name']);
		self::assertSame('select', $fields[0]['type']);
		self::assertSame(['High', 'Low'], array_values($fields[0]['options']));
		self::assertSame(self::recordedQuery($line, 'tags'), self::sentQuery($this->requests[3]));
	}

	/**
	 * The tasks of uploads as Paperless lists them for a poll of the app: one that made a document,
	 * one of a file that Paperless can't read, the second upload of the same file, which Paperless-ngx
	 * 2.x refuses as a duplicate and 3.x consumes by default, a task that Paperless doesn't know, and
	 * one that Paperless split by its barcodes, which names no document.
	 *
	 * @return array<string, array{string, string, string, string, bool}>
	 */
	public static function recordedTasks(): array {
		$failure = 'broken.pdf: Error occurred while consuming document broken.pdf: ';
		return [
			'2.x, success' => ['2', 'task-success', 'SUCCESS', 'Success. New document id ', true],
			'2.x, failure' => ['2', 'task-failure', 'FAILURE', $failure, false],
			'2.x, duplicate' => ['2', 'task-duplicate', 'FAILURE', 'copy.pdf: Not consuming copy.pdf: It is a duplicate of ', false],
			'2.x, unknown' => ['2', 'task-unknown', 'PENDING', 'Paperless does not list the task.', false],
			'3.x, success' => ['3', 'task-success', 'SUCCESS', 'Success. New document id ', true],
			'3.x, success in version 10' => ['3', 'task-success.v10', 'SUCCESS', '', true],
			'3.x, failure' => ['3', 'task-failure', 'FAILURE', $failure, false],
			'3.x, failure in version 10' => ['3', 'task-failure.v10', 'FAILURE', $failure, false],
			'3.x, duplicate' => ['3', 'task-duplicate', 'SUCCESS', 'Success. New document id ', true],
			'3.x, unknown' => ['3', 'task-unknown', 'PENDING', 'Paperless does not list the task.', false],
			'2.x, split by barcodes' => ['2', 'task-upload-split', 'SUCCESS', 'Barcode splitting complete!', false],
			'3.x, split by barcodes' => ['3', 'task-upload-split', 'SUCCESS', 'Barcode splitting complete!', false],
		];
	}

	#[DataProvider('recordedTasks')]
	public function testTheTasksOfPaperlessTellHowAnUploadEnded(string $line, string $name, string $status, string $message, bool $document): void {
		$this->responses[] = self::recorded($line, $name);

		$task = $this->service->taskStatus(self::recordedQuery($line, $name)['task_id']);

		self::assertSame($status, $task['status']);
		if ($message === '') {
			self::assertSame('', $task['message'], 'Version 10 tells a success by the ID of its document alone.');
		} else {
			self::assertStringStartsWith($message, $task['message']);
		}
		self::assertSame($status !== 'PENDING', $task['listed']);
		if ($document) {
			self::assertIsInt($task['documentId']);
			self::assertStringContainsString((string)$task['documentId'], json_encode(self::recording($line, $name)['body'], JSON_THROW_ON_ERROR));
		} else {
			self::assertNull($task['documentId']);
		}
	}

	/**
	 * Paperless-ngx 2.x marks a failed task in two steps: its handler of task_failure writes
	 * FAILURE with the traceback object as the result, "<traceback object at 0x…>", and its
	 * handler of task_postrun the reason a moment later. A poll between the two reads the recorded
	 * failure with the placeholder as its result; for the app, the task has not ended until the
	 * reason is there, so the .error.txt next to the file names it (issue #161).
	 */
	public function testAFailureWhoseReasonPaperlessHasNotWrittenYetIsStillPending(): void {
		[$status, $body, $headers] = self::recorded('2', 'task-failure');
		$tasks = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($tasks);
		self::assertIsArray($tasks[0]);
		$tasks[0]['result'] = '<traceback object at 0x7f3c2a1b4e80>';
		$this->responses[] = [$status, json_encode($tasks, JSON_THROW_ON_ERROR), $headers];
		$this->responses[] = [$status, $body, $headers];

		$placeholder = $this->service->taskStatus((string)$tasks[0]['task_id']);
		$reason = $this->service->taskStatus((string)$tasks[0]['task_id']);

		self::assertSame([
			'status' => 'PENDING',
			'message' => 'Paperless has marked the task as failed, but not yet written the reason.',
			'documentId' => null,
			'listed' => true,
		], $placeholder);
		self::assertSame('FAILURE', $reason['status']);
		self::assertStringStartsWith('broken.pdf: Error occurred while consuming document broken.pdf: ', $reason['message']);
	}

	/**
	 * Paperless-ngx 2.x and 3.x split an upload by its barcodes: its task ends with "Barcode
	 * splitting complete!" and no document, and the list of tasks of the account, which has no
	 * pages in version 9, holds a task for each part, named after the stem of the name of the
	 * upload as Paperless cleaned it, "split: scan?.pdf" as "split scan.pdf".
	 */
	#[DataProvider('paperlessLines')]
	public function testTheTasksOfPaperlessNameThePartsOfASplitUpload(string $line): void {
		$upload = self::recordedQuery($line, 'task-upload-split')['task_id'];
		$parts = self::recording($line, 'task-upload-split-parts')['body'];
		self::assertIsArray($parts);
		$ids = [];
		foreach ($parts as $task) {
			self::assertIsArray($task);
			$ids[(string)$task['task_file_name']] = (string)$task['task_id'];
		}
		$this->responses[] = self::recorded($line, 'task-upload-split');
		$this->responses[] = self::recorded($line, 'task-upload-split');
		$this->responses[] = self::recorded($line, 'task-upload-split-parts');

		$task = $this->service->taskStatus($upload);
		$found = $this->service->splitParts($upload);

		self::assertSame(['status' => 'SUCCESS', 'message' => 'Barcode splitting complete!', 'documentId' => null, 'listed' => true], $task);
		self::assertStringContainsString(UploadSettlement::SPLIT, $task['message']);
		self::assertSame([
			['taskId' => $ids['split scan_document_0.pdf'], 'fileName' => 'split scan_document_0.pdf', 'part' => 0],
			['taskId' => $ids['split scan_document_1.pdf'], 'fileName' => 'split scan_document_1.pdf', 'part' => 1],
		], $found->parts);
		self::assertSame(self::recordedQuery($line, 'task-upload-split'), self::sentQuery($this->requests[1]));
		self::assertSame(self::recordedQuery($line, 'task-upload-split-parts'), self::sentQuery($this->requests[2]), 'The contract tests ask Paperless as the app does.');
	}

	/**
	 * Of the tasks that the account sees, only those of the owner of the upload's task, with the
	 * name of a part of its file, that Paperless created while that task ran, are its parts, the
	 * first part first; the time of each counts with its offset.
	 */
	public function testThePartsOfASplitUploadAreTheTasksThatItQueued(): void {
		$this->responses[] = [200, [self::task('upload', 'a.b (1).pdf', 3, '2026-01-01T10:00:00.000000+02:00', '2026-01-01T10:05:00.000000+02:00')]];
		$this->responses[] = [200, [
			self::task('part-1', 'a.b (1)_document_1.pdf', 3, '2026-01-01T08:04:59.999999Z'),
			self::task('part-0', 'a.b (1)_document_0.pdf', 3, '2026-01-01T10:00:00.000000+02:00'),
			self::task('upload', 'a.b (1)_document_2.pdf', 3, '2026-01-01T08:01:00Z'),
			self::task('earlier', 'a.b (1)_document_0.pdf', 3, '2026-01-01T07:59:59.999999Z'),
			self::task('later', 'a.b (1)_document_2.pdf', 3, '2026-01-01T08:05:00.000001Z'),
			self::task('other-owner', 'a.b (1)_document_2.pdf', 4, '2026-01-01T08:01:00Z'),
			self::task('no-owner', 'a.b (1)_document_2.pdf', null, '2026-01-01T08:01:00Z'),
			self::task('no-time', 'a.b (1)_document_2.pdf', 3, null),
			self::task('bad-time', 'a.b (1)_document_2.pdf', 3, 'not a time'),
			self::task('', 'a.b (1)_document_2.pdf', 3, '2026-01-01T08:01:00Z'),
			self::task('another-name', 'aXb (1)_document_2.pdf', 3, '2026-01-01T08:01:00Z'),
			self::task('suffix', 'a.b (1)_document_2.pdf.pdf', 3, '2026-01-01T08:01:00Z'),
			self::task('no-number', 'a.b (1)_document_.pdf', 3, '2026-01-01T08:01:00Z'),
			self::task('upper', 'A.B (1)_document_2.pdf', 3, '2026-01-01T08:01:00Z'),
			self::task('no-name', null, 3, '2026-01-01T08:01:00Z'),
		]];

		$split = $this->service->splitParts('upload');

		self::assertSame([
			['taskId' => 'part-0', 'fileName' => 'a.b (1)_document_0.pdf', 'part' => 0],
			['taskId' => 'part-1', 'fileName' => 'a.b (1)_document_1.pdf', 'part' => 1],
		], $split->parts);
		self::assertSame(['task_id' => 'upload', 'page_size' => '10'], self::sentQuery($this->requests[0]));
		self::assertSame(['task_name' => 'consume_file'], self::sentQuery($this->requests[1]));
	}

	/**
	 * Another upload of the account whose file is named like the next part, and which Paperless
	 * created while the task of the split upload ran, is listed among the parts: a plain upload,
	 * and a later part of another split upload of the same name that continues the numbering.
	 * UploadSettlement tells an upload of the app apart by its note. One created outside that
	 * time is not listed.
	 */
	public function testATaskOfTheAccountNamedLikeTheNextPartWhileTheSplitRanIsListedAmongTheParts(): void {
		$this->responses[] = [200, [self::task('upload', 'scan.pdf', 9, '2026-01-01T08:00:00Z', '2026-01-01T08:05:00Z')]];
		$this->responses[] = [200, [
			self::task('other-0', 'scan_document_0.pdf', 9, '2026-01-01T07:59:59Z'),
			self::task('other-1', 'scan_document_1.pdf', 9, '2026-01-01T07:59:59Z'),
			self::task('other-2', 'scan_document_2.pdf', 9, '2026-01-01T08:00:00Z'),
			self::task('part-0', 'scan_document_0.pdf', 9, '2026-01-01T08:04:59Z'),
			self::task('part-1', 'scan_document_1.pdf', 9, '2026-01-01T08:04:59Z'),
			self::task('plain-upload', 'scan_document_3.pdf', 9, '2026-01-01T08:02:00Z'),
			self::task('later-upload', 'scan_document_4.pdf', 9, '2026-01-01T08:05:01Z'),
		]];

		$parts = $this->service->splitParts('upload')->parts;

		self::assertSame([
			['taskId' => 'part-0', 'fileName' => 'scan_document_0.pdf', 'part' => 0],
			['taskId' => 'part-1', 'fileName' => 'scan_document_1.pdf', 'part' => 1],
			['taskId' => 'other-2', 'fileName' => 'scan_document_2.pdf', 'part' => 2],
			['taskId' => 'plain-upload', 'fileName' => 'scan_document_3.pdf', 'part' => 3],
		], $parts);
	}

	/**
	 * The stem of a name as Python names it, which Paperless names the parts after: without the
	 * last suffix, unless the name starts with its only dot or ends with a dot.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function stemsOfNames(): array {
		return [
			'one suffix' => ['scan.pdf', 'scan'],
			'two suffixes' => ['scan.tar.pdf', 'scan.tar'],
			'no suffix' => ['scan', 'scan'],
			'a dot first' => ['.pdf', '.pdf'],
			'a dot last' => ['scan.', 'scan.'],
			'a suffix of one letter' => ['scan.p', 'scan'],
		];
	}

	#[DataProvider('stemsOfNames')]
	public function testThePartsOfASplitUploadCarryTheStemOfItsName(string $name, string $stem): void {
		$this->responses[] = [200, [self::task('upload', $name, 3, '2026-01-01T08:00:00Z', '2026-01-01T08:05:00Z')]];
		$this->responses[] = [200, [self::task('part-0', "{$stem}_document_0.pdf", 3, '2026-01-01T08:01:00Z')]];

		self::assertSame([['taskId' => 'part-0', 'fileName' => "{$stem}_document_0.pdf", 'part' => 0]], $this->service->splitParts('upload')->parts);
	}

	/**
	 * The task of the upload that Paperless doesn't list, that has no name, owner or time, or that
	 * has not ended: the upload has no parts to follow, and the app reads no further list.
	 *
	 * @return array<string, array{list<array<string, mixed>>}>
	 */
	public static function uploadsWithoutParts(): array {
		return [
			'a task that Paperless doesn\'t list' => [[]],
			'a task without a name' => [[self::task('upload', null, 3, '2026-01-01T08:00:00Z', '2026-01-01T08:05:00Z')]],
			'a task without an owner' => [[self::task('upload', 'scan.pdf', null, '2026-01-01T08:00:00Z', '2026-01-01T08:05:00Z')]],
			'a task without its creation' => [[self::task('upload', 'scan.pdf', 3, null, '2026-01-01T08:05:00Z')]],
			'a task that has not ended' => [[self::task('upload', 'scan.pdf', 3, '2026-01-01T08:00:00Z', null)]],
		];
	}

	/** @param list<array<string, mixed>> $upload */
	#[DataProvider('uploadsWithoutParts')]
	public function testAnUploadWithoutItsTaskHasNoParts(array $upload): void {
		$this->responses[] = [200, $upload];

		self::assertEquals(new SplitUpload(), $this->service->splitParts('upload'));
		self::assertCount(1, $this->requests);
	}

	/** A list of tasks in pages that holds only some of them fails, so that no part is missed; one that holds all of them counts. */
	public function testAListOfTasksWithOnlySomeOfThemFails(): void {
		$upload = [self::task('upload', 'scan.pdf', 3, '2026-01-01T08:00:00Z', '2026-01-01T08:05:00Z')];
		$part = self::task('part-0', 'scan_document_0.pdf', 3, '2026-01-01T08:01:00Z');
		$this->responses[] = [200, $upload];
		$this->responses[] = [200, ['count' => 1, 'next' => null, 'results' => [$part]]];
		$this->responses[] = [200, $upload];
		$this->responses[] = [200, ['count' => 2, 'next' => 'https://paperless.example.test/api/tasks/?page=2', 'results' => [$part]]];

		self::assertSame([['taskId' => 'part-0', 'fileName' => 'scan_document_0.pdf', 'part' => 0]], $this->service->splitParts('upload')->parts);
		$this->expectExceptionObject(new \UnexpectedValueException('Paperless listed only some of its tasks.'));
		$this->service->splitParts('upload');
	}

	/**
	 * A task as version 9 of the API lists it, with what splitParts() reads.
	 *
	 * @return array<string, mixed>
	 */
	private static function task(string $id, ?string $name, ?int $owner, ?string $created, ?string $done = '2026-01-01T09:00:00Z'): array {
		return ['task_id' => $id, 'task_file_name' => $name, 'owner' => $owner, 'date_created' => $created, 'date_done' => $done, 'status' => 'SUCCESS', 'task_name' => 'consume_file'];
	}

	#[DataProvider('paperlessLines')]
	public function testAnUploadToPaperlessGivesItsTask(string $line): void {
		$this->responses[] = self::recorded($line, 'upload');

		$task = $this->service->uploadDocument($this->source('%PDF-inbox'), 'invoice.pdf');

		self::assertSame(self::recording($line, 'upload')['body'], $task);
		self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $task);
	}

	#[DataProvider('paperlessLines')]
	public function testAFileOfATypeThatPaperlessDoesNotTakeIsRefusedForGood(string $line): void {
		$this->responses[] = self::recorded($line, 'upload-refused');

		try {
			$this->service->uploadDocument($this->source('%PDF-inbox'), 'notes.bin');
			self::fail('Paperless refuses the file.');
		} catch (PaperlessUploadException $exception) {
			self::assertSame('Paperless answered the upload with HTTP 400: document: File type application/octet-stream not supported', $exception->getMessage());
			self::assertTrue($exception->permanent);
		}
	}

	/**
	 * The checksums that Paperless keeps of a document are those of its downloads, MD5 on 2.x and
	 * SHA-256 on 3.x, and the fingerprint of a download names both (decision 0009), so a run tells
	 * a change of the metadata from one of the file without a download.
	 */
	#[DataProvider('paperlessLines')]
	public function testTheChecksumsOfPaperlessMatchTheFingerprintsOfItsDownloads(string $line): void {
		$downloads = self::recording($line, 'downloads');
		$original = base64_decode((string)$downloads['true']['base64'], true);
		self::assertIsString($original);
		$this->responses[] = static function (array $options) use ($original): array {
			file_put_contents($options['sink'], $original);
			return [200, null];
		};
		$this->responses[] = self::recorded($line, 'metadata');
		$this->responses[] = self::recorded($line, 'metadata');

		$fingerprint = $this->service->downloadDocument(1, true, self::discard());
		$checksum = $this->service->documentChecksum(1, true);
		$archive = $this->service->documentChecksum(1, false);

		self::assertSame($line === '2' ? 32 : 64, strlen($checksum), 'Paperless-ngx 2.x keeps MD5 checksums, 3.x SHA-256.');
		self::assertTrue(DocumentFingerprint::matches($fingerprint->value(), $checksum));
		self::assertTrue(DocumentFingerprint::matches("{$downloads['false']['sha256']} {$downloads['false']['md5']}", $archive));
		self::assertFalse(DocumentFingerprint::matches($fingerprint->value(), $archive), 'The archived version is another file than the original.');
	}

	/**
	 * A file of the inbox whose task got lost is found by the checksum of its original: the MD5 on
	 * Paperless-ngx 2.x, the SHA-256 on 3.x.
	 */
	#[DataProvider('paperlessLines')]
	public function testPaperlessFindsADocumentByTheChecksumOfItsOriginal(string $line): void {
		// Paperless-ngx 3.x finds the SHA-256 at once, 2.x the MD5 after it.
		$checksums = $line === '2' ? ['sha256', 'md5'] : ['sha256'];
		foreach ($checksums as $checksum) {
			$this->responses[] = self::recorded($line, "lookup-{$checksum}");
		}
		$downloads = self::recording($line, 'downloads');

		$found = $this->service->findDocument(new DocumentFingerprint((string)$downloads['true']['sha256'], (string)$downloads['true']['md5']));

		self::assertNotNull($found);
		self::assertSame([1, $line !== '2'], [$found->id, $found->bySha256]);
		self::assertCount(count($checksums), $this->requests);
		foreach ($checksums as $index => $checksum) {
			self::assertSame(self::recordedQuery($line, "lookup-{$checksum}"), self::sentQuery($this->requests[$index]));
		}
	}

	/**
	 * A recording of tests/fixtures/paperless-ngx-<line>/: the request, the status, the headers
	 * and the body of an answer of Paperless.
	 *
	 * @return array<string, mixed>
	 */
	private static function recording(string $line, string $name): array {
		$path = dirname(__DIR__, 2) . "/fixtures/paperless-ngx-{$line}/{$name}.json";
		$recording = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($recording);

		return $recording;
	}

	/**
	 * The fields of a run that a real Paperless sends, sorted, with $more: Paperless-ngx 2.x keeps no
	 * versions of a document and leaves that field out, as one that it doesn't know.
	 *
	 * @return list<string>
	 */
	private static function fieldsOf(string $line, string ...$more): array {
		$fields = array_values(array_diff([...PaperlessApiService::DOCUMENT_FIELDS, ...$more], $line === '2' ? ['versions'] : []));
		sort($fields);

		return $fields;
	}

	/**
	 * A recorded answer as the HTTP client of Nextcloud would give it.
	 *
	 * @return array{int, string, array<string, string>}
	 */
	private static function recorded(string $line, string $name): array {
		$recording = self::recording($line, $name);
		self::assertIsInt($recording['status']);
		self::assertIsArray($recording['headers']);

		return [$recording['status'], json_encode($recording['body'], JSON_THROW_ON_ERROR), $recording['headers']];
	}

	/**
	 * The query of a recorded request, as the values that PHP reads from it.
	 *
	 * @return array<string, string>
	 */
	private static function recordedQuery(string $line, string $name): array {
		$request = self::recording($line, $name)['request'];
		self::assertIsString($request);
		parse_str((string)parse_url(explode(' ', $request, 2)[1], PHP_URL_QUERY), $query);

		return array_map('strval', $query);
	}

	/**
	 * The query of a request of the app, as Paperless reads it.
	 *
	 * @param array{method: string, url: string, options: array<string, mixed>} $request
	 * @return array<string, string>
	 */
	private static function sentQuery(array $request): array {
		$query = $request['options']['query'];
		self::assertIsArray($query);

		return array_map('strval', $query);
	}

	/** Calls an operation of the client that sends the token, with arguments that work. */
	private function call(string $operation): void {
		match ($operation) {
			'testConnection' => $this->service->testConnection(),
			'documents' => $this->service->documents(),
			'trash' => $this->service->trash(),
			'document' => $this->service->document(123),
			'tags' => $this->service->tags(),
			'downloadDocument' => $this->service->downloadDocument(123, true, self::discard()),
			'documentChecksum' => $this->service->documentChecksum(123, true),
			'findDocument' => $this->service->findDocument(new DocumentFingerprint(hash('sha256', '%PDF-inbox'), hash('md5', '%PDF-inbox'))),
			'uploadDocument' => $this->service->uploadDocument($this->source('%PDF-inbox'), 'police.pdf'),
			'createTag' => $this->service->createTag('Steuer'),
			'taskStatus' => $this->service->taskStatus('task-1'),
		};
	}

	/**
	 * What Nextcloud's log writes of an exception: its class, its message and its trace with the
	 * arguments of every frame, and the same of every exception before it.
	 */
	private static function logged(\Throwable $exception): string {
		$entries = [];
		for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
			$entries[] = ['class' => $current::class, 'message' => $current->getMessage(), 'trace' => $current->getTrace()];
		}
		$json = json_encode($entries, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
		self::assertIsString($json);

		return $json;
	}

	/**
	 * The checklist of Paperless for the valid settings with $settings, through a client of their
	 * URL and local network with the token of the tests, as the settings page makes it.
	 *
	 * @param array<string, mixed> $settings
	 * @return list<ConnectionCheck>
	 */
	private function preflight(array $settings = []): array {
		$config = $this->configService()->validate($settings + self::validSettings(), 'secret-token');

		return $this->client($config->paperlessUrl, 'secret-token', $config->paperlessLocalNetwork)->preflight($config);
	}

	/** @return array<string, mixed> the first page of a list of Paperless with one entry, that counts $count */
	private static function page(int $count): array {
		return ['count' => $count, 'next' => null, 'previous' => null, 'results' => $count > 0 ? [['id' => 1]] : []];
	}

	/**
	 * What Paperless says of the account of a token in /api/ui_settings/.
	 *
	 * @param list<string> $permissions
	 * @return array<string, mixed>
	 */
	private static function account(bool $superuser, array $permissions): array {
		return [
			'user' => ['id' => 3, 'username' => 'nextcloud', 'is_staff' => false, 'is_superuser' => $superuser, 'groups' => []],
			'settings' => [],
			'permissions' => $permissions,
		];
	}

	/** @return list<array{id: int}> the documents with the IDs from $first to $last */
	private static function entries(int $first, int $last): array {
		return array_map(static fn (int $id): array => ['id' => $id], range($first, $last));
	}

	/** @param array<string, mixed> $options */
	private function respond(string $method, string $url, array $options): IResponse {
		$this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
		$next = array_shift($this->responses);
		self::assertNotNull($next, "Unexpected request {$method} {$url}");
		$answer = $next instanceof Closure ? $next($options) : $next;
		[$status, $body] = $answer;
		// The names of headers are case-insensitive, as in Guzzle.
		$headers = array_change_key_case($answer[2] ?? [], CASE_LOWER);
		if (is_array($body)) {
			$body = json_encode($body, JSON_THROW_ON_ERROR);
		}
		// Nextcloud's client throws an answer with an error, with its status as the code and the start
		// of its body in the message, as Guzzle does, unless the request takes errors as answers.
		if ($status >= 400 && ($options['http_errors'] ?? true) !== false) {
			throw new RuntimeException(sprintf("%s error: `%s %s` resulted in a `%d` response:\n%s", $status < 500 ? 'Client' : 'Server', $method, $url, $status, is_string($body) ? substr($body, 0, 120) : ''), $status);
		}
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeader')->willReturnCallback(static fn (string $name): string => $headers[strtolower($name)] ?? '');

		return $response;
	}

	/** The target of a redirect, as Guzzle passes it to on_redirect. */
	private static function uri(string $uri): \Stringable {
		return new class($uri) implements \Stringable {
			public function __construct(
				private string $uri,
			) {
			}

			public function __toString(): string {
				return $this->uri;
			}
		};
	}

	/** A write of a download that reads nothing. */
	private static function discard(): Closure {
		return static function ($download): void {
		};
	}

	/** A write of a download that a failed download must never reach. */
	private static function noWrite(): Closure {
		return static function ($download): void {
			self::fail('A failed download must not reach the write.');
		};
	}

	/** @return resource a file of the inbox */
	private function source(string $content) {
		$source = fopen('php://temp', 'w+b');
		self::assertIsResource($source);
		fwrite($source, $content);
		rewind($source);

		return $source;
	}

	/**
	 * The file in the request, read while the request is made, with the size that its stream has.
	 *
	 * @param array<string, mixed> $options
	 * @return array{name: mixed, filename: mixed, content: string|false, size: mixed}
	 */
	private function uploadedFile(array $options): array {
		$part = $options['multipart'][0];
		self::assertIsResource($part['contents']);
		$stat = fstat($part['contents']);

		return [
			'name' => $part['name'],
			'filename' => $part['filename'],
			'content' => stream_get_contents($part['contents']),
			'size' => is_array($stat) ? $stat['size'] : null,
		];
	}
}
