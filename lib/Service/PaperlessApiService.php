<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use JsonException;
use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Model\ConnectionCheck;
use OCA\PaperlessSync\Model\DocumentFile;
use OCA\PaperlessSync\Model\DocumentFingerprint;
use OCA\PaperlessSync\Model\DocumentMatch;
use OCA\PaperlessSync\Model\PaperlessConnection;
use OCA\PaperlessSync\Model\PaperlessScan;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SplitUpload;
use OCA\PaperlessSync\Model\SyncConfig;
use OCP\AppFramework\Http;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\ITempManager;
use OCP\Security\IRemoteHostValidator;
use RuntimeException;
use UnexpectedValueException;

final class PaperlessApiService implements PaperlessClientInterface {
	/**
	 * The version of the API of Paperless that every request asks for, so that the answers keep
	 * their shape whatever version a Paperless serves by default: 9 on Paperless-ngx 2.16 to 2.20,
	 * 10 since 3.0, which serves 9 as well, for at least a year after 10 came (decision 0012).
	 */
	public const API_VERSION = '9';
	/** The first version of Paperless-ngx that serves version 9 of its API. */
	public const MINIMUM_VERSION = '2.16';
	/** The first version that takes the values of custom fields with an upload; an earlier one refuses the file. */
	private const UPLOAD_FIELDS_VERSION = '2.19';
	/** The longest version of Paperless-ngx that the status keeps, such as 3.3.0 or 3.4.0-beta.1. */
	private const VERSION_LENGTH = 32;
	/** The longest message of a task that the app keeps, such as the reason of a failed import. */
	private const TASK_MESSAGE_LENGTH = 4000;
	/**
	 * The start of the result of a task that Paperless-ngx 2.x has marked as failed without its
	 * reason yet: the text of the traceback object of Python, such as "<traceback object at 0x…>".
	 */
	private const UNWRITTEN_REASON = '<traceback object at ';
	/** The entries that a page of a list has at first, and at least once Paperless took too long for more: see pages(). */
	private const PAGE_SIZE = 1000;
	private const SMALLEST_PAGE_SIZE = 40;
	/** The message of the HTTP client for a page that took Paperless longer than its request waits, or than a proxy in front of it does (504). */
	private const PAGE_TOO_LONG = '/\bcURL error 28: Operation |resulted in a `504\b/';
	/** The matching algorithm "None" of Paperless: a tag that Paperless assigns to no document on its own. */
	private const MATCH_NONE = 0;
	/**
	 * The fields of a document that a run reads: those of the path template, the tags of the
	 * exclusion, the revision and the files of the document, with its versions since Paperless-ngx
	 * 3.0 (FileVersions), which Paperless-ngx 2.x leaves out as a field it doesn't know. A run asks
	 * Paperless for these alone, because the whole document holds its text, which Paperless would
	 * send of every document in every run.
	 */
	public const DOCUMENT_FIELDS = [
		'id', 'title', 'correspondent', 'document_type', 'storage_path', 'created', 'added', 'modified',
		'tags', 'original_file_name', 'archived_file_name', 'mime_type', 'owner', 'archive_serial_number',
		'page_count', 'custom_fields', 'versions',
	];
	/** The answers to an upload that repeat for the same file: invalid, too large, or of a type Paperless doesn't take. */
	private const PERMANENT_UPLOAD_STATUSES = [400, 413, 415, 422];
	/** The statuses of a redirect, which Guzzle would follow; 300 and 304 are none. */
	private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];
	private const REASON_LENGTH = 300;
	/** The lists that the export reads, by the line of the connection checklist, in the order of a run. */
	private const EXPORT_LISTS = [
		ConnectionCheck::TRASH => '/api/trash/',
		ConnectionCheck::CORRESPONDENTS => '/api/correspondents/',
		ConnectionCheck::DOCUMENT_TYPES => '/api/document_types/',
		ConnectionCheck::STORAGE_PATHS => '/api/storage_paths/',
		ConnectionCheck::TAGS => '/api/tags/',
	];
	/** What to do when Paperless doesn't let the account view a list, by the line of the checklist. */
	private const VIEW_HINTS = [
		ConnectionCheck::DOCUMENTS => 'In Paperless, under Users & Groups, give the account the permission View for Documents.',
		ConnectionCheck::TRASH => 'In Paperless, under Users & Groups, give the account the permission View for Documents.',
		ConnectionCheck::CORRESPONDENTS => 'In Paperless, under Users & Groups, give the account the permission View for Correspondents.',
		ConnectionCheck::DOCUMENT_TYPES => 'In Paperless, under Users & Groups, give the account the permission View for Document Types.',
		ConnectionCheck::STORAGE_PATHS => 'In Paperless, under Users & Groups, give the account the permission View for Storage Paths.',
		ConnectionCheck::TAGS => 'In Paperless, under Users & Groups, give the account the permission View for Tags.',
	];
	/** What to do when Paperless answers with an error of its own. */
	private const STATUS_HINT = 'Check that Paperless runs, and the log of Paperless or of the proxy in front of it.';
	/** What the trash of Paperless leaves out, and what that means: synchronization works, only deletions come late. */
	private const TRASH_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account in its trash only its own documents and those without an owner, so the copy of a deleted document of another owner moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Optional: make the account of the app the owner of the documents to mirror, and deletions arrive with the next run. This does not go together with per-user ownership.';
	/** The same, when Paperless doesn't tell the checklist the account, which it would check otherwise. */
	private const TRASH_UNKNOWN_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account in its trash only its own documents and those without an owner, so the copy of a deleted document of another owner moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Optional: make the account of the app the owner of the documents to mirror, and deletions arrive with the next run. This does not go together with per-user ownership. Give the account the permission View for UI Settings, so that this checklist can check the owners.';
	/** The same, with the number of visible documents of other owners, which the trash of Paperless leaves out. */
	private const FOREIGN_DOCUMENTS_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account in its trash only its own documents and those without an owner, and the account sees documents of other owners: %s. When one of them is deleted, its copy moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.';
	/** The same in per-user ownership, whose documents belong to their users: they stay theirs. */
	private const PER_USER_TRASH_HINT = 'Synchronization works despite this note; only deletions in Paperless arrive later. Paperless shows an account that is no superuser in its trash only its own documents and those without an owner, and in per-user ownership the documents belong to their users. When one of them is deleted, its copy moves to the deleted folder only after the runs set in "Required consecutive missing scans". Keep "Also delete copies of documents that disappeared without passing the Paperless trash" off, so that such a copy is not deleted. Leave the owners as they are: per-user ownership gives each document to the user who owns it.';
	/** A superuser sees the trash of every owner, but its token controls all of Paperless. */
	private const SUPERUSER_HINT = 'Synchronization works, and deletions in Paperless arrive with the next run, because a superuser sees the trash of every owner. But the token of a superuser controls all of Paperless, so use an account that is no superuser.';
	/** What /api/ui_settings/ needs, which tells the checklist the permissions and the ID of the account. */
	private const UI_SETTINGS_HINT = 'In Paperless, under Users & Groups, give the account the permission View for UI Settings, so that this checklist can read its permissions. The inbox needs Add for Documents and View for Paperless Tasks.';
	/** The account of the token when Paperless refused to name it, without the permission View for UI Settings. */
	private const ACCOUNT_FORBIDDEN = 'forbidden';
	/** The account of the token when Paperless didn't name it for another reason. */
	private const ACCOUNT_UNKNOWN = 'unknown';
	/**
	 * The transfer of a document, its download or its upload, stops when less than STALL_BYTES a
	 * second move for STALL_SECONDS, as the low speed limit of cURL measures it, and after
	 * TRANSFER_TIMEOUT seconds in any case: a large file over a slow line goes on as long as it
	 * moves, and a Paperless that stalls or only trickles holds the run for a minute or an hour at
	 * most (#459). The texts of a transfer that took too long name these limits.
	 */
	private const STALL_BYTES = 1024;
	private const STALL_SECONDS = 60;
	private const TRANSFER_TIMEOUT = 3600;
	/**
	 * The options of cURL that Nextcloud's HTTP client sets for every request, which the transfer of
	 * a document keeps beside its own. Nextcloud merges its defaults with the options of a request
	 * key by key, so the options of cURL of a request replace all of its own. Without its
	 * CURLOPT_HTTP_VERSION, Guzzle takes the HTTP/2 of Nextcloud's default version for every URL,
	 * and cURL asks a Paperless at http:// to upgrade to HTTP/2 in clear text, which some servers
	 * close without an answer: cURL error 52 (#542). CURL_HTTP_VERSION_2TLS speaks HTTP/2 over
	 * https:// where the server agrees, and HTTP/1.1 over http://. Nextcloud 33 to 35 set exactly
	 * these; the end-to-end tests compare them with the defaults of each version that they run
	 * (tests/e2e/client_defaults.php), so that a new default of Nextcloud fails them.
	 */
	private const NEXTCLOUD_CURL_DEFAULTS = [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_2TLS];
	/** The message of cURL for a transfer that the limits above stopped; its error 28 also names a connection or a name that took too long. */
	private const TRANSFER_TOO_LONG = '/\bcURL error 28: Operation (?:timed out|too slow)/';
	/**
	 * The title of Django's plain page for HTTP 400, with which Paperless answers a host name that
	 * PAPERLESS_ALLOWED_HOSTS leaves out (PaperlessHostException). A proxy writes its own page, such
	 * as nginx's "400 Bad Request", and Paperless its errors in JSON.
	 */
	private const REFUSED_HOST_PAGE = '~<title>\s*Bad Request \(400\)\s*</title>~i';
	private IClient $client;
	/** The entries that a page of a list asks for, which Paperless gave in time. */
	private int $pageSize = self::PAGE_SIZE;
	/** The version of Paperless-ngx that the last page of a list named, or ''. */
	private string $version = '';

	/**
	 * A client of the Paperless of $connection alone, which PaperlessClientFactory makes: it never
	 * reads the settings, so that every request of a run goes where the run started.
	 */
	public function __construct(
		private PaperlessConnection $connection,
		IClientService $clientService,
		private ITempManager $tempManager,
		private IRemoteHostValidator $remoteHostValidator,
		/** @var (\Closure(): void)|null what the transfer of a document calls while it moves, and a list after each of its pages: see transferLimits() and pages() */
		private ?\Closure $signOfLife = null,
	) {
		$this->client = $clientService->newClient();
	}

	public function testConnection(): array {
		$page = $this->requestPage('/api/documents/', ['page' => 1, 'page_size' => 1]);

		return ['version' => $page['version'], 'apiVersion' => self::API_VERSION];
	}

	public function preflight(SyncConfig $config): array {
		try {
			$documents = $this->probe('/api/documents/');
		} catch (PaperlessLocalNetworkException $exception) {
			return [new ConnectionCheck(
				ConnectionCheck::PAPERLESS,
				ConnectionCheck::FAILED,
				$exception->advice(),
				[$exception->host],
				blocking: true,
				setting: PaperlessLocalNetworkException::SETTING,
			)];
		} catch (PaperlessRedirectException $redirect) {
			return [$redirect->check()];
		} catch (PaperlessHostException $refused) {
			return [$refused->check()];
		} catch (PaperlessVersionException) {
			return [ConnectionCheck::failed(
				ConnectionCheck::PAPERLESS,
				'Paperless does not serve version %s of its API, which Paperless Sync uses (HTTP 406 Not Acceptable).',
				[self::API_VERSION],
				'Update Paperless-ngx to %s or newer; with a newer Paperless-ngx, update Paperless Sync.',
				true,
				[self::MINIMUM_VERSION],
			)];
		} catch (PaperlessRequestException $exception) {
			return [self::unreachable(ConnectionCheck::PAPERLESS, $exception->getMessage(), true)];
		}
		$status = $documents['status'];
		$listed = self::listed($documents);
		if ($status === 401) {
			return [ConnectionCheck::failed(
				ConnectionCheck::PAPERLESS,
				'Paperless refused the API token (HTTP 401).',
				[],
				'Copy the token again from Paperless, under My Profile in the menu of its account, and check that the account is active.',
				true,
			)];
		}
		// Paperless answers a token without the permission for the documents with its own error in JSON.
		$forbidden = $status === 403 && $documents['data'] !== null;
		if ($listed === null && !$forbidden) {
			return [self::unexpectedAnswer($status, $documents['data'] !== null)];
		}

		$checks = [self::answered($documents['version']), self::visibleDocuments($listed)];
		// The inbox and the files that people send from Files reach Paperless as uploads.
		$uploads = $config->inboxEnabled || $config->sendGroup !== '';
		$account = $config->exportEnabled || $uploads ? $this->account() : self::ACCOUNT_UNKNOWN;
		if ($config->exportEnabled) {
			foreach (self::EXPORT_LISTS as $id => $path) {
				$checks[] = $this->listCheck($id, $path, $account, $config->perUser());
			}
		}
		if ($uploads) {
			$uploadChecks = [self::upload($account)];
			if ($config->inboxFolderTags || $config->inboxTags !== '') {
				$uploadChecks[] = self::inboxTags($account, $config->inboxCreateTags);
			}
			if ($config->withoutOwner()) {
				$uploadChecks[] = self::uploadOwner($account);
			}
			foreach ($uploadChecks as $check) {
				// Without the inbox, only "Send to Paperless" uploads, which the group of the setting
				// offers to admins by default. A token that may not upload still keeps every run
				// working, as for a mirror that never sends, so it gets a warning, not a failure.
				$checks[] = $config->inboxEnabled ? $check : $check->warningOnly();
			}
		}

		return $checks;
	}

	public function documents(bool $notes = false, bool $permissions = false): PaperlessScan {
		// Ordered by their IDs, a document added during the scan joins the last page instead of
		// shifting the pages that the run has not read yet. Only the fields that a run reads come
		// back, without the text of the documents, their permissions unless the run gives them to
		// the users who may view them, and their notes unless the run writes the metadata next to
		// the archive. A Paperless that ignored the list of fields would still cut the text short.
		return $this->scan('/api/documents/', [
			'ordering' => 'id',
			'fields' => self::documentFields($notes, $permissions),
			'truncate_content' => 'true',
		] + self::fullPermissions($permissions));
	}

	public function trash(): PaperlessScan {
		// Paperless orders its trash on its own; the check of the scan finds the pages that shifted.
		return $this->scan('/api/trash/');
	}

	/** @psalm-suppress MixedAssignment */
	public function document(int $documentId, bool $notes = false, bool $permissions = false): ?array {
		try {
			$response = $this->send(
				'GET',
				'/api/documents/' . $documentId . '/',
				[
					// The fields of the scan of a run, so that the document takes the same path as in a run.
					'query' => ['fields' => self::documentFields($notes, $permissions), 'truncate_content' => 'true'] + self::fullPermissions($permissions),
					'connect_timeout' => 10,
					'timeout' => 60,
				],
			);
		} catch (PaperlessNotFoundException) {
			// Paperless answers 404 for a document in its trash, a deleted one, and one that the
			// account may not view, which a run leaves to the scheduled runs as well.
			return null;
		}
		$this->requireSuccess($response->getStatusCode(), 'query document ' . $documentId);
		$data = $this->decodeBody($response->getBody());
		$document = [];
		foreach (is_array($data) ? $data : [] as $key => $value) {
			if (is_string($key)) {
				$document[$key] = $value;
			}
		}
		$id = $document['id'] ?? null;
		if (!is_numeric($id) || (int)$id !== $documentId) {
			throw new UnexpectedValueException("Paperless returned no document {$documentId}.");
		}

		return $document;
	}

	/**
	 * The fields of a document that a run asks for: those that it reads, the notes of the document,
	 * which only the metadata next to the archive holds, and who may view it.
	 */
	private static function documentFields(bool $notes, bool $permissions): string {
		return implode(',', [...self::DOCUMENT_FIELDS, ...($notes ? ['notes'] : []), ...($permissions ? ['permissions'] : [])]);
	}

	/**
	 * What makes Paperless send the field permissions of a document, which it leaves out of every
	 * other answer, whatever the list of fields names.
	 *
	 * @return array<string, string>
	 */
	private static function fullPermissions(bool $permissions): array {
		return $permissions ? ['full_perms' => 'true'] : [];
	}

	public function savedViews(): array {
		return $this->namedMap('/api/saved_views/');
	}

	/** @psalm-suppress MixedAssignment */
	public function savedView(int $id): ?SavedView {
		try {
			$response = $this->send('GET', "/api/saved_views/{$id}/", ['connect_timeout' => 10, 'timeout' => 60]);
		} catch (PaperlessNotFoundException) {
			// Deleted, or, as Paperless tells an account nothing of a view that it may not see, of someone else.
			return null;
		}
		$this->requireSuccess($response->getStatusCode(), "query saved view {$id}");
		$data = $this->decodeBody($response->getBody());
		$rules = is_array($data) ? ($data['filter_rules'] ?? null) : null;
		if (!is_array($data) || ($data['id'] ?? null) !== $id || !is_array($rules)) {
			throw new UnexpectedValueException("Paperless returned no saved view {$id}.");
		}
		$read = [];
		foreach ($rules as $rule) {
			$type = is_array($rule) ? ($rule['rule_type'] ?? null) : null;
			if (!is_array($rule) || !is_int($type)) {
				// A view without one of its rules would show more documents.
				throw new UnexpectedValueException("Paperless returned a rule without its type for the saved view {$id}.");
			}
			$value = $rule['value'] ?? null;
			$read[] = ['type' => $type, 'value' => is_scalar($value) ? (string)$value : null];
		}

		return new SavedView($id, self::text($data['name'] ?? null), $read, self::serverVersion($response));
	}

	public function viewedDocuments(SavedView $view, ?array $documentIds = null): PaperlessScan {
		return $this->scan('/api/documents/', self::idsOnly($documentIds) + SavedViewQuery::of($view));
	}

	public function searchableDocuments(array $documentIds): PaperlessScan {
		// A search that every document meets which the index holds: the index of 2.x and that of 3.x
		// both keep when a document was added, and only 2.x can be asked for an ID.
		return $this->scan('/api/documents/', self::idsOnly($documentIds) + ['query' => 'added:[19700101 to 21000101]']);
	}

	/**
	 * A request for the IDs of documents alone, of those of $documentIds that match, or of every one.
	 *
	 * @param list<int>|null $documentIds
	 * @return array<string, string>
	 */
	private static function idsOnly(?array $documentIds): array {
		return ['ordering' => 'id', 'fields' => 'id', 'truncate_content' => 'true'] + ($documentIds !== null ? ['id__in' => implode(',', $documentIds)] : []);
	}

	public function correspondents(): array {
		return $this->namedMap('/api/correspondents/');
	}

	public function documentTypes(): array {
		return $this->namedMap('/api/document_types/');
	}

	/** @psalm-suppress MixedAssignment */
	public function storagePaths(): array {
		$names = [];
		$templates = [];
		foreach ($this->getAll('/api/storage_paths/') as $key => $storagePath) {
			$id = (string)$key;
			$name = $storagePath['name'] ?? null;
			$path = $storagePath['path'] ?? null;
			if (is_string($name)) {
				$names[$id] = $name;
			}
			if (is_string($path)) {
				$templates[$id] = $path;
			}
		}

		return ['names' => $names, 'templates' => $templates];
	}

	/** @psalm-suppress MixedAssignment */
	public function tags(): array {
		/** @var array<string, string> $names */
		$names = [];
		$inbox = [];
		foreach ($this->getAll('/api/tags/') as $key => $tag) {
			$id = (string)$key;
			$name = $tag['name'] ?? null;
			$names[$id] = is_string($name) ? $name : $id;
			if (($tag['is_inbox_tag'] ?? false) === true) {
				$inbox[] = $id;
			}
		}

		return ['names' => $names, 'inbox' => $inbox];
	}

	public function users(): array {
		return $this->namedMap('/api/users/', 'username');
	}

	/** @psalm-suppress MixedAssignment */
	public function groupMembers(): array {
		$members = array_fill_keys(array_map('intval', array_keys($this->getAll('/api/groups/'))), []);
		foreach ($this->getAll('/api/users/') as $user => $fields) {
			$groups = $fields['groups'] ?? null;
			if (!is_array($groups)) {
				throw new UnexpectedValueException('Paperless named no groups for a user of its list /api/users/.');
			}
			foreach ($groups as $group) {
				$id = is_numeric($group) ? (int)$group : 0;
				if (isset($members[$id])) {
					$members[$id][] = (int)$user;
				}
			}
		}

		return $members;
	}

	public function ownedDocuments(?int $owner): int {
		// The filters of the document list of Paperless, as the line of the trash uses them.
		$filter = $owner === null ? ['owner__isnull' => 1] : ['owner__id' => $owner];

		return $this->requestPage('/api/documents/', ['page' => 1, 'page_size' => 1] + $filter)['count'];
	}

	public function accountId(): ?int {
		$account = $this->account();

		return is_array($account) ? $account['id'] : null;
	}

	public function setOwner(int $documentId, ?int $owner): void {
		$answer = $this->change('PATCH', "/api/documents/{$documentId}/", ['owner' => $owner], 60);
		$status = $answer['status'];
		// Paperless-ngx 2.x saves the owner and then reads the document again as the account, which
		// no longer sees a document that it gave away without keeping the permission View on it:
		// the answer is 404, but the document has its new owner. The task of the upload named the
		// document, so a 404 means it was given away, or deleted, and has nothing more to change.
		if ($status === 404) {
			return;
		}
		if ($status < 200 || $status >= 300) {
			$refused = $owner !== null ? "make the user {$owner} the owner of the document {$documentId}" : "take the owner from the document {$documentId}";
			throw new PaperlessOwnerException("Paperless did not {$refused}: HTTP {$status}" . ($answer['reason'] !== '' ? ": {$answer['reason']}" : '.'), $status);
		}
	}

	/** @psalm-suppress MixedAssignment */
	public function user(string $username): ?array {
		// The filter of the list of users of Paperless; the username is compared here as well, so
		// that a Paperless that ignores the filter answers right too.
		$answer = $this->probe('/api/users/', ['page' => 1, 'page_size' => self::PAGE_SIZE, 'username__iexact' => $username]);
		self::requireUserManagement($answer['status']);
		if (self::listed($answer) === null) {
			throw new RuntimeException("Paperless did not list its users: HTTP {$answer['status']}.");
		}
		/** @var array{results: list<mixed>} $data what listed() checked */
		$data = $answer['data'];
		foreach ($data['results'] as $user) {
			$id = is_array($user) ? ($user['id'] ?? null) : null;
			if (is_array($user) && ($user['username'] ?? null) === $username && is_int($id)) {
				return ['id' => $id, 'superuser' => ($user['is_superuser'] ?? false) === true];
			}
		}

		return null;
	}

	public function createUser(string $username, #[\SensitiveParameter] string $password, array $permissions): void {
		$answer = $this->change('POST', '/api/users/', [
			'username' => $username,
			'password' => $password,
			'is_active' => true,
			'is_staff' => false,
			'is_superuser' => false,
			'user_permissions' => $permissions,
		]);
		self::requireUserManagement($answer['status']);
		if ($answer['status'] === 400) {
			throw new InvalidSettingException('Paperless did not create the user %1$s: %2$s', [$username, $answer['reason']], 'account_username');
		}
		if ($answer['status'] < 200 || $answer['status'] >= 300) {
			throw new RuntimeException("Paperless did not create the user {$username}: HTTP {$answer['status']}" . ($answer['reason'] !== '' ? ": {$answer['reason']}" : '.'));
		}
	}

	public function updateUser(int $id, #[\SensitiveParameter] string $password, array $permissions): void {
		$answer = $this->change('PATCH', "/api/users/{$id}/", [
			'password' => $password,
			'is_active' => true,
			// An account of the app is no staff, which reads the logs and the status of Paperless.
			'is_staff' => false,
			'user_permissions' => $permissions,
		]);
		self::requireUserManagement($answer['status']);
		if ($answer['status'] < 200 || $answer['status'] >= 300) {
			throw new RuntimeException("Paperless did not change the user {$id}: HTTP {$answer['status']}" . ($answer['reason'] !== '' ? ": {$answer['reason']}" : '.'));
		}
	}

	public function userToken(string $username, #[\SensitiveParameter] string $password): string {
		$answer = $this->change('POST', '/api/token/', ['username' => $username, 'password' => $password]);
		$token = $answer['data']['token'] ?? null;
		if ($answer['status'] !== 200 || !is_string($token) || trim($token) === '') {
			throw new RuntimeException("Paperless did not give the token of the user {$username}: HTTP {$answer['status']}" . ($answer['reason'] !== '' ? ": {$answer['reason']}" : '.'));
		}

		return trim($token);
	}

	/** @psalm-suppress MixedAssignment */
	public function customFields(): array {
		$fields = [];
		foreach ($this->getAll('/api/custom_fields/') as $id => $field) {
			$name = $field['name'] ?? null;
			if (!is_string($name)) {
				continue;
			}
			$type = $field['data_type'] ?? null;
			$extra = $field['extra_data'] ?? null;
			$choices = is_array($extra) ? ($extra['select_options'] ?? null) : null;
			$options = [];
			foreach (is_array($choices) ? $choices : [] as $choice) {
				// Each choice of a select field has an ID, which a document holds, and a label.
				$choiceId = is_array($choice) ? ($choice['id'] ?? null) : null;
				$label = is_array($choice) ? ($choice['label'] ?? null) : null;
				if (is_scalar($choiceId) && is_string($label)) {
					$options[(string)$choiceId] = $label;
				}
			}
			$fields[(string)$id] = ['name' => $name, 'type' => is_string($type) ? $type : '', 'options' => $options];
		}

		return $fields;
	}

	public function uploadFields(): array {
		try {
			$fields = $this->customFields();
		} catch (PaperlessRequestException $exception) {
			if ($exception->getCode() === Http::STATUS_FORBIDDEN) {
				return [];
			}
			throw $exception;
		}

		return version_compare($this->version, self::UPLOAD_FIELDS_VERSION, '>=') ? $fields : [];
	}

	public function newestDocuments(int $count): array {
		$page = $this->requestPage(
			'/api/documents/',
			[
				'page' => 1,
				'page_size' => $count,
				'ordering' => '-added',
				'fields' => implode(',', self::DOCUMENT_FIELDS),
				'truncate_content' => 'true',
			],
		);

		return array_slice($page['results'], 0, $count);
	}

	public function downloadDocument(int $documentId, bool $original, callable $consume): DocumentFingerprint {
		$temporaryPath = $this->tempManager->getTemporaryFile();
		if ($temporaryPath === false) {
			throw new RuntimeException('Could not create a temporary Paperless download file.');
		}
		chmod($temporaryPath, 0600);
		try {
			try {
				$response = $this->send(
					'GET',
					'/api/documents/' . $documentId . '/download/',
					[
						'query' => ['original' => $original ? 'true' : 'false'],
						'allow_redirects' => ['max' => 3, 'strict' => true, 'referer' => false, 'protocols' => ['http', 'https']],
						...$this->transferLimits(),
						'sink' => $temporaryPath,
					],
				);
			} catch (PaperlessRequestException $exception) {
				$message = $exception->getMessage();
				if (preg_match(self::TRANSFER_TOO_LONG, $message) !== 1) {
					throw $exception;
				}
				// What arrived before the transfer stopped, which tells a stall from a slow line.
				clearstatcache(true, $temporaryPath);
				$received = (string)(int)filesize($temporaryPath);
				throw new PaperlessRequestException($message, self::withDetail(new RunError('The download of the document P%1$s took too long and stopped after %2$s bytes. A transfer stops after a minute below 1 KB a second, or after an hour. Check the network to Paperless, such as a VPN.', [(string)$documentId, $received]), $message));
			}
			$this->requireSuccess($response->getStatusCode(), 'download document');
			$download = fopen($temporaryPath, 'rb');
			if (!is_resource($download)) {
				throw new RuntimeException('Could not open the temporary Paperless download.');
			}
			// The temporary file goes on to Nextcloud as it is: no copy of the document, neither in
			// memory nor on disk, whatever its size.
			try {
				$fingerprint = DocumentFingerprint::of($download);
				$consume($download);
			} finally {
				/** @psalm-suppress RedundantCondition Nextcloud may close the stream that it writes. */
				if (is_resource($download)) {
					fclose($download);
				}
			}

			return $fingerprint;
		} finally {
			if (is_file($temporaryPath)) {
				unlink($temporaryPath);
			}
		}
	}

	public function documentChecksum(int $documentId, bool $original): string {
		$data = $this->metadata($documentId);
		$key = $original ? 'original_checksum' : 'archive_checksum';
		$checksum = $data[$key] ?? null;
		if (!is_string($checksum) || $checksum === '') {
			throw new UnexpectedValueException("Paperless did not return {$key}.");
		}

		return $checksum;
	}

	public function documentFile(int $documentId): DocumentFile {
		$data = $this->metadata($documentId);
		$hasArchive = $data['has_archive_version'] ?? null;
		if (!is_bool($hasArchive)) {
			throw new UnexpectedValueException('Paperless did not return has_archive_version.');
		}
		// The name of the archived file in the media folder of Paperless, without its folders, such
		// as those of a storage path. A version without one is served as its original.
		$archive = $hasArchive ? self::filled(basename(self::text($data['archive_media_filename'] ?? null))) : null;

		return new DocumentFile(
			self::filled(self::text($data['original_filename'] ?? null)),
			$archive,
			self::filled(self::text($data['original_mime_type'] ?? null)),
			self::filled(self::text($data['original_checksum'] ?? null)),
			$archive !== null ? self::filled(self::text($data['archive_checksum'] ?? null)) : null,
		);
	}

	/**
	 * The metadata of a document, which since Paperless-ngx 3.0 describes its newest version.
	 *
	 * @return array<array-key, mixed>
	 */
	private function metadata(int $documentId): array {
		$response = $this->send(
			'GET',
			'/api/documents/' . $documentId . '/metadata/',
			[
				'connect_timeout' => 10,
				'timeout' => 60,
			],
		);
		$this->requireSuccess($response->getStatusCode(), 'query document metadata');
		$data = $this->decodeBody($response->getBody());
		if (!is_array($data)) {
			throw new UnexpectedValueException('Paperless returned invalid document metadata.');
		}

		return $data;
	}

	public function createTag(string $name): int {
		// Without a match, Paperless assigns the tag to no other document on its own. Without an
		// owner, as the tags of the consume folder of Paperless, every account that may view tags
		// sees it; left out, the owner would be the account of the app.
		$answer = $this->change('POST', '/api/tags/', ['name' => $name, 'matching_algorithm' => self::MATCH_NONE, 'owner' => null], 60);
		$status = $answer['status'];
		if ($status < 200 || $status >= 300) {
			throw new RuntimeException("Paperless could not create the tag {$name}: HTTP {$status}" . ($answer['reason'] !== '' ? ": {$answer['reason']}" : '.'));
		}
		$id = self::id($answer['data']['id'] ?? null);
		if ($id === null) {
			throw new UnexpectedValueException("Paperless did not return the ID of the new tag {$name}.");
		}

		return $id;
	}

	/** @psalm-suppress DocblockTypeContradiction */
	public function uploadDocument($source, string $filename, array $tags = [], ?DocumentFingerprint $content = null, ?int $correspondent = null, ?int $documentType = null, array $customFields = []): string {
		if (!is_resource($source)) {
			throw new UnexpectedValueException('A readable upload stream is required.');
		}
		$temporaryPath = $this->tempManager->getTemporaryFile();
		if ($temporaryPath === false) {
			throw new RuntimeException('Could not create a temporary Paperless upload file.');
		}
		chmod($temporaryPath, 0600);
		$upload = fopen($temporaryPath, 'w+b');
		try {
			// The copy on local disk has a size, so that the request has a Content-Length. The stream of
			// a file on object storage has none, and Paperless reads a body without one as "No file was
			// submitted.", so that it refused every file of the inbox.
			$size = is_resource($upload) ? stream_copy_to_stream($source, $upload) : false;
			if (!is_resource($upload) || $size === false) {
				throw new RuntimeException('Could not copy the file for the Paperless upload.');
			}
			rewind($upload);
			// A storage that breaks off in the middle of a file ends its stream as one that is
			// complete, so only the checksum of the copy tells that a part is missing.
			if ($content !== null && DocumentFingerprint::of($upload)->sha256 !== $content->sha256) {
				throw new ChangedFileException();
			}
			if ($size === 0) {
				// Paperless refuses it too: "The submitted file is empty."
				throw new PaperlessUploadException('The file is empty.', true);
			}

			// Paperless takes the tags of the new document as one field tags for each.
			$fields = array_map(static fn (int $tag): array => ['name' => 'tags', 'contents' => (string)$tag], $tags);
			foreach (['correspondent' => $correspondent, 'document_type' => $documentType] as $name => $id) {
				if ($id !== null) {
					$fields[] = ['name' => $name, 'contents' => (string)$id];
				}
			}
			if ($customFields !== []) {
				$fields[] = ['name' => 'custom_fields', 'contents' => json_encode($customFields, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
			}

			return $this->postDocument($upload, $filename, $fields, $size);
		} finally {
			/** @psalm-suppress RedundantCondition Nextcloud's HTTP client may close the stream. */
			if (is_resource($upload)) {
				fclose($upload);
			}
			if (is_file($temporaryPath)) {
				unlink($temporaryPath);
			}
		}
	}

	/**
	 * @param resource $upload
	 * @param list<array{name: string, contents: string}> $fields what Paperless is to know of the new document
	 * @param int $size the bytes of the file, which a transfer that took too long names
	 */
	private function postDocument($upload, string $filename, array $fields, int $size): string {
		try {
			$response = $this->send(
				'POST',
				'/api/documents/post_document/',
				[
					'multipart' => [['name' => 'document', 'contents' => $upload, 'filename' => self::sentName($filename)], ...$fields],
					...$this->transferLimits(),
					// An error comes back as a response, so that the reason in its body can be read.
					'http_errors' => false,
				],
			);
		} catch (PaperlessVersionException $exception) {
			// Every other file would fail the same way, so the file waits as for an unreachable Paperless.
			throw new PaperlessUploadException($exception->getMessage(), false, Http::STATUS_NOT_ACCEPTABLE, $exception->runError());
		} catch (PaperlessRedirectException $exception) {
			// So does a redirect, which would have turned the upload into a GET without the file.
			throw new PaperlessUploadException($exception->getMessage(), false, $exception->status, $exception->runError());
		} catch (PaperlessRequestException $exception) {
			$message = $exception->getMessage();
			if (preg_match(self::TRANSFER_TOO_LONG, $message) === 1) {
				// It may pass, on a better line or with a Paperless that is less busy.
				throw new PaperlessUploadException("The upload of {$filename} ({$size} bytes) took too long and stopped. A transfer stops after a minute below 1 KB a second, or after an hour. Check the network to Paperless, such as a VPN. Details: {$message}", false);
			}
			// The report explains it as the failure of any other request, in the language of its reader.
			throw new PaperlessUploadException('Paperless could not be reached for the upload: ' . $message, false, 0, $exception->runError());
		}
		$body = self::bodyText($response);
		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			if (self::refusesHost($response, $body)) {
				// Every other file would get the same answer, so the file waits as for an unreachable
				// Paperless, although 400 is one of PERMANENT_UPLOAD_STATUSES.
				$refused = new PaperlessHostException();
				throw new PaperlessUploadException($refused->getMessage(), false, $status, $refused->runError());
			}
			$reason = $this->errorReason($body);
			throw new PaperlessUploadException(
				"Paperless answered the upload with HTTP {$status}" . ($reason !== '' ? ": {$reason}" : '.'),
				in_array($status, self::PERMANENT_UPLOAD_STATUSES, true),
				$status,
			);
		}
		$data = $this->decodeBody($body);
		if (is_string($data) && $data !== '') {
			return $data;
		}
		if (is_array($data)) {
			foreach (['task_id', 'id', 'data'] as $key) {
				if (isset($data[$key]) && is_scalar($data[$key])) {
					return (string)$data[$key];
				}
			}
		}

		throw new UnexpectedValueException('Paperless returned an invalid upload task response.');
	}

	/**
	 * The name of a file as the upload sends it: without its quotation marks. Guzzle writes the
	 * name into filename="…" of the header of the part as it is, and Django's parser of that header
	 * ends the name at a quotation mark and reads what follows as further parameters, such as a
	 * second filename, so Paperless would name the file after a piece of its name.
	 * pathvalidate.sanitize_filename drops the quotation marks of a whole name anyway, and so does
	 * UploadNotes::cleaned(), so the note of the upload keeps the name that the app sent. Nextcloud
	 * refuses a name with a backslash or a control character, so no other character can end the
	 * name or the header.
	 */
	private static function sentName(string $filename): string {
		return str_replace('"', '', $filename);
	}

	/**
	 * The task of an upload, in either shape of Paperless. Version 9 of its API, which the app asks
	 * for, lists tasks without pages, with the status in upper case, the result as a text, such as
	 * "Success. New document id 456 created" or the reason of a failure, and related_document,
	 * which on Paperless-ngx 2.x is also the original of a duplicate. Version 10 of Paperless-ngx
	 * 3.x lists them in pages, with the status in lower case and the result in result_data, as
	 * document_id, reason, duplicate_of or error_message.
	 *
	 * Paperless-ngx 2.x marks a failed task in two steps: its handler of task_failure writes
	 * FAILURE with the traceback object as the result, "<traceback object at 0x…>", and its
	 * handler of task_postrun the reason a moment later. Such a task is still pending, so that a
	 * poll between the two steps doesn't end the import with the placeholder as its reason.
	 *
	 * @psalm-suppress MixedAssignment
	 */
	public function taskStatus(string $taskId): array {
		$task = $this->task($taskId);
		if ($task === null) {
			return ['status' => 'PENDING', 'message' => 'Paperless does not list the task.', 'documentId' => null, 'listed' => false];
		}
		$status = strtoupper(self::text($task['status'] ?? null));
		$result = $task['result_data'] ?? null;
		$data = is_array($result) ? $result : [];
		$message = self::text($task['result'] ?? null);
		if ($message === '') {
			$message = self::resultMessage($data);
		}
		if ($status === 'FAILURE' && str_starts_with($message, self::UNWRITTEN_REASON)) {
			return ['status' => 'PENDING', 'message' => 'Paperless has marked the task as failed, but not yet written the reason.', 'documentId' => null, 'listed' => true];
		}
		$ids = $task['related_document_ids'] ?? null;
		$documentId = null;
		if ($status === 'SUCCESS') {
			$documentId = self::id($data['document_id'] ?? null)
				?? self::id($task['related_document'] ?? null)
				?? self::id(is_array($ids) ? ($ids[0] ?? null) : null)
				?? (preg_match('/New document id (\d+) created/', $message, $match) === 1 ? self::id($match[1]) : null);
		}

		return [
			'status' => $status !== '' ? $status : 'PENDING',
			'message' => mb_substr($message, 0, self::TASK_MESSAGE_LENGTH),
			'documentId' => $documentId,
			'listed' => true,
		];
	}

	/**
	 * The task with this ID as Paperless lists it, or null when it doesn't. The ID is compared here
	 * as well: the end of a task ends the file of its upload, which leaves the inbox, so the task of
	 * another upload, as a Paperless or a proxy that ignores the filter gives it, must not count.
	 *
	 * @return array<string, mixed>|null
	 */
	private function task(string $taskId): ?array {
		foreach ($this->requestPage('/api/tasks/', ['task_id' => $taskId, 'page_size' => 10])['results'] as $task) {
			if (self::text($task['task_id'] ?? null) === $taskId) {
				return $task;
			}
		}

		return null;
	}

	/**
	 * Version 9 of the API lists the tasks without pages and filters them neither by the name of
	 * their file nor by their time, on Paperless-ngx 2.x and on 3.x, so the app reads the tasks of
	 * consumption that the account may see and picks the parts itself. The account sees its own
	 * tasks and those without an owner, so the owner of each task still counts: a superuser sees
	 * every task. A list in pages that holds only some of the tasks fails, so that no part of
	 * the upload is missed.
	 */
	public function splitParts(string $taskId): SplitUpload {
		$upload = $this->task($taskId);
		$name = self::text($upload['task_file_name'] ?? null);
		$owner = self::id($upload['owner'] ?? null);
		$from = self::taskTime($upload['date_created'] ?? null);
		$to = self::taskTime($upload['date_done'] ?? null);
		if ($name === '' || $owner === null || $from === null || $to === null) {
			return new SplitUpload();
		}
		$page = $this->requestPage('/api/tasks/', ['task_name' => 'consume_file']);
		if ($page['count'] > count($page['results'])) {
			throw new UnexpectedValueException('Paperless listed only some of its tasks.');
		}
		$pattern = '/^' . preg_quote(UploadNotes::stem($name), '/') . '_document_(\d+)\.pdf$/D';
		$parts = [];
		foreach ($page['results'] as $task) {
			$id = self::text($task['task_id'] ?? null);
			$file = self::text($task['task_file_name'] ?? null);
			$created = self::taskTime($task['date_created'] ?? null);
			if ($id === '' || $id === $taskId || self::id($task['owner'] ?? null) !== $owner || $created === null || $created < $from || $created > $to || preg_match($pattern, $file, $match) !== 1) {
				continue;
			}
			$parts[] = ['taskId' => $id, 'fileName' => $file, 'part' => (int)$match[1]];
		}
		usort($parts, static fn (array $first, array $second): int => $first['part'] <=> $second['part']);

		return new SplitUpload($parts);
	}

	/** The time of a task, such as 2026-01-01T00:00:00.000000Z, or null for none or another value. */
	private static function taskTime(mixed $value): ?\DateTimeImmutable {
		$text = self::text($value);
		if ($text === '') {
			return null;
		}
		try {
			return new \DateTimeImmutable($text);
		} catch (\Exception) {
			return null;
		}
	}

	public function findDocument(DocumentFingerprint $content): ?DocumentMatch {
		foreach ([$content->sha256, $content->md5] as $checksum) {
			$page = $this->requestPage('/api/documents/', ['checksum__iexact' => $checksum, 'fields' => 'id', 'ordering' => '-id', 'page_size' => 1]);
			$documentId = self::id($page['results'][0]['id'] ?? null);
			if ($documentId !== null) {
				return new DocumentMatch($documentId, $checksum === $content->sha256);
			}
		}

		return null;
	}

	/**
	 * What result_data of version 10 says about the end of a task, in the words that version 9
	 * uses for it; its traceback stays out.
	 *
	 * @param array<array-key, mixed> $data
	 */
	private static function resultMessage(array $data): string {
		foreach (['error_message', 'reason'] as $key) {
			$text = self::text($data[$key] ?? null);
			if ($text !== '') {
				return $text;
			}
		}
		$duplicate = self::id($data['duplicate_of'] ?? null);
		if ($duplicate !== null) {
			return "Not consuming: It is a duplicate of document #{$duplicate}" . (($data['duplicate_in_trash'] ?? false) === true ? ', which is in the trash of Paperless' : '');
		}

		return self::text($data['error_type'] ?? null);
	}

	/** A text of an answer of Paperless, or '' for anything else, such as null or a list. */
	private static function text(mixed $value): string {
		return is_string($value) || is_int($value) || is_float($value) ? trim((string)$value) : '';
	}

	/** A text, or null for an empty one. */
	private static function filled(string $text): ?string {
		return $text !== '' ? $text : null;
	}

	/** The ID of a document or a tag, as a number or as the text of one, or null for anything else. */
	private static function id(mixed $value): ?int {
		if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
			$value = (int)$value;
		}

		return is_int($value) && $value > 0 ? $value : null;
	}

	/**
	 * Every entry of a small list of Paperless, such as its tags, by its ID. Without every tag, a
	 * document with an excluded tag or in the inbox would be exported, and without every
	 * correspondent, document type or storage path, documents would move to other paths. So a list
	 * that came back incomplete fails the run, before it changes anything in the archive.
	 *
	 * @return array<array-key, array<string, mixed>>
	 */
	private function getAll(string $path): array {
		$scan = $this->pages($path);
		if (!$scan['complete']) {
			$received = count($scan['results']);
			throw new UnexpectedValueException("Paperless's list {$path} came back incomplete or changed while the run read it ({$received} of {$scan['listed']} received).");
		}

		return $scan['byId'];
	}

	/** @param array<string, string> $query */
	private function scan(string $path, array $query = []): PaperlessScan {
		$scan = $this->pages($path, $query);

		return new PaperlessScan($scan['results'], $scan['complete'], $scan['listed']);
	}

	/**
	 * Every page of a list. A Paperless on a small computer, or one that is busy importing, may take
	 * longer for a thousand documents than the request waits, and would in every run, so that no
	 * run of a large archive ever got past the list: the list then starts anew with smaller pages,
	 * which the other lists of this client keep.
	 *
	 * @param array<string, string> $query
	 * @return array{results: list<array<string, mixed>>, byId: array<array-key, array<string, mixed>>, complete: bool, listed: int}
	 */
	private function pages(string $path, array $query = []): array {
		while (true) {
			try {
				return $this->pagesOf($path, $query, $this->pageSize);
			} catch (PaperlessRequestException $exception) {
				if ($this->pageSize <= self::SMALLEST_PAGE_SIZE || preg_match(self::PAGE_TOO_LONG, $exception->getMessage()) !== 1) {
					throw $exception;
				}
				$this->pageSize = intdiv($this->pageSize, 5);
			}
		}
	}

	/**
	 * The pages of a list, its entries in the order of Paperless and by their IDs. The scan is
	 * complete only when every page carries the same count of Paperless, every page before the last
	 * is full, and the run received as many entries with different IDs as Paperless listed: a page
	 * that came back short or empty, or a list that changed while the run read it, may have left
	 * entries out. Each page is a sign of life of the run: a Paperless on a small computer takes many
	 * seconds for a thousand documents with who may view each, and a large archive has many pages.
	 *
	 * @param array<string, string> $query
	 * @return array{results: list<array<string, mixed>>, byId: array<array-key, array<string, mixed>>, complete: bool, listed: int}
	 */
	private function pagesOf(string $path, array $query, int $size): array {
		$results = [];
		$byId = [];
		$complete = true;
		$listed = 0;
		$pages = 1;
		for ($page = 1; $page <= $pages; ++$page) {
			$next = $this->requestPage($path, $query + ['page' => $page, 'page_size' => $size]);
			if ($this->signOfLife !== null) {
				($this->signOfLife)();
			}
			if ($page === 1) {
				$pages = max(1, (int)ceil($next['count'] / $size));
			} elseif ($next['count'] !== $listed) {
				$complete = false;
			}
			$listed = $next['count'];
			if (!$next['paginated'] || ($page < $pages && count($next['results']) !== $size)) {
				$complete = false;
			}
			foreach ($next['results'] as $result) {
				$results[] = $result;
				if (isset($result['id']) && (is_int($result['id']) || is_string($result['id']))) {
					$byId[(string)$result['id']] = $result;
				}
			}
		}

		return [
			'results' => $results,
			'byId' => $byId,
			'complete' => $complete && count($byId) === $listed && count($results) === $listed,
			'listed' => $listed,
		];
	}

	/**
	 * The name of every entry of a list by its ID, from the field $field of the entry.
	 *
	 * @return array<string, string>
	 * @psalm-suppress MixedAssignment
	 */
	private function namedMap(string $path, string $field = 'name'): array {
		/** @var array<string, string> $map */
		$map = [];
		foreach ($this->getAll($path) as $id => $item) {
			$name = $item[$field] ?? null;
			if (is_string($name)) {
				$map[(string)$id] = $name;
			}
		}

		return $map;
	}

	/**
	 * The page of a list, with the count of Paperless, and whether it was a page of a paginated list
	 * of Paperless: an object with the count and the results.
	 *
	 * @param array<string, int|string> $query
	 * @return array{count: int, results: list<array<string, mixed>>, paginated: bool, version: string}
	 * @psalm-suppress MixedAssignment
	 */
	private function requestPage(string $path, array $query): array {
		$response = $this->send(
			'GET',
			$path,
			[
				'query' => $query,
				'connect_timeout' => 10,
				'timeout' => 60,
			],
		);
		$this->requireSuccess($response->getStatusCode(), 'query ' . $path);
		$this->version = self::serverVersion($response);
		$data = $this->decodeBody($response->getBody());
		if (!is_array($data)) {
			throw new UnexpectedValueException('Paperless returned an invalid JSON object.');
		}
		$rawResults = isset($data['results']) && is_array($data['results']) ? $data['results'] : (array_is_list($data) ? $data : []);
		/** @var list<array<string, mixed>> $results */
		$results = [];
		foreach ($rawResults as $result) {
			if (is_array($result)) {
				$normalized = [];
				foreach ($result as $key => $value) {
					if (is_string($key)) {
						$normalized[$key] = $value;
					}
				}
				$results[] = $normalized;
			}
		}

		$counted = isset($data['count']) && is_numeric($data['count']);

		return [
			'count' => $counted ? (int)$data['count'] : count($results),
			'results' => $results,
			'paginated' => $counted && isset($data['results']) && is_array($data['results']),
			'version' => $this->version,
		];
	}

	/**
	 * The first page of a list of Paperless, or another of its endpoints: the status of the
	 * answer, its JSON, and the version of Paperless that its header X-Version names. An answer
	 * with an error comes back as well, for the line of the checklist that it decides.
	 *
	 * @param array<string, int|string> $query
	 * @return array{status: int, data: array<array-key, mixed>|null, version: string}
	 * @throws PaperlessRequestException when no answer arrives, or a PaperlessHostException when Paperless refuses the host name
	 */
	private function probe(string $path, array $query = ['page' => 1, 'page_size' => 1]): array {
		$response = $this->send(
			'GET',
			$path,
			[
				'query' => $query,
				'connect_timeout' => 10,
				'timeout' => 30,
				'http_errors' => false,
			],
		);
		$body = self::bodyText($response);
		self::refuseHost($response, $body);
		/** @psalm-suppress MixedAssignment */
		$data = json_decode($body, true);

		return [
			'status' => $response->getStatusCode(),
			'data' => is_array($data) ? $data : null,
			'version' => self::serverVersion($response),
		];
	}

	/**
	 * A request that changes Paperless, with $fields as its JSON: the status of the answer, its
	 * JSON, and the reason of an error in it, in one line. An answer with an error comes back as
	 * well, so that the caller tells a refused token from a refused value.
	 *
	 * @param 'POST'|'PATCH' $method
	 * @param array<string, mixed> $fields
	 * @param int $timeout the seconds after which Paperless took too long: a page that an administrator waits for asks for fewer than a run
	 * @return array{status: int, data: array<array-key, mixed>|null, reason: string}
	 * @throws PaperlessRequestException when no answer arrives, or a PaperlessHostException when Paperless refuses the host name
	 */
	private function change(string $method, string $path, #[\SensitiveParameter] array $fields, int $timeout = 30): array {
		$response = $this->send(
			$method,
			$path,
			[
				'json' => $fields,
				'connect_timeout' => 10,
				'timeout' => $timeout,
				'http_errors' => false,
			],
		);
		$body = self::bodyText($response);
		self::refuseHost($response, $body);
		/** @psalm-suppress MixedAssignment */
		$data = json_decode($body, true);
		$status = $response->getStatusCode();

		return [
			'status' => $status,
			'data' => is_array($data) ? $data : null,
			'reason' => $status >= 200 && $status < 300 ? '' : $this->errorReason($body),
		];
	}

	/**
	 * Refuses an answer that says that the token can't manage the users of Paperless: a token that
	 * Paperless doesn't know, or one of an account without the permissions, which only a superuser
	 * has at once.
	 */
	private static function requireUserManagement(int $status): void {
		if ($status === Http::STATUS_UNAUTHORIZED) {
			throw new InvalidSettingException('Paperless refused this token (HTTP 401). Copy the token of a superuser of Paperless, under My Profile in the menu of its account.', [], 'account_token');
		}
		if ($status === Http::STATUS_FORBIDDEN) {
			throw new InvalidSettingException('Paperless does not let the account of this token manage users (HTTP 403). Use the token of a superuser of Paperless.', [], 'account_token');
		}
	}

	/**
	 * The number of entries that a successful page of a list of Paperless counts, or null when the
	 * answer is an error or no page of a list.
	 *
	 * @param array{status: int, data: array<array-key, mixed>|null, version: string} $answer
	 */
	private static function listed(array $answer): ?int {
		$data = $answer['data'];
		if ($answer['status'] < 200 || $answer['status'] >= 300 || $data === null || !isset($data['count']) || !is_numeric($data['count']) || !is_array($data['results'] ?? null)) {
			return null;
		}

		return (int)$data['count'];
	}

	/**
	 * What Paperless says of the account of the token, in /api/ui_settings/: its ID, whether it
	 * is a superuser, and its permissions, such as add_document. Paperless answers that page only
	 * for an account with the permission View for UI Settings, and refuses it otherwise.
	 *
	 * @return array{id: int|null, superuser: bool, permissions: list<string>}|self::ACCOUNT_*
	 */
	private function account(): array|string {
		try {
			$answer = $this->probe('/api/ui_settings/', []);
		} catch (PaperlessRequestException) {
			return self::ACCOUNT_UNKNOWN;
		}
		if ($answer['status'] === 403) {
			return self::ACCOUNT_FORBIDDEN;
		}
		$data = $answer['data'] ?? [];
		/** @psalm-suppress MixedAssignment */
		$permissions = $data['permissions'] ?? null;
		if ($answer['status'] !== 200 || !is_array($permissions)) {
			return self::ACCOUNT_UNKNOWN;
		}
		/** @psalm-suppress MixedAssignment */
		$user = $data['user'] ?? null;
		/** @psalm-suppress MixedAssignment */
		$id = is_array($user) ? ($user['id'] ?? null) : null;

		return [
			'id' => is_int($id) ? $id : null,
			'superuser' => is_array($user) && ($user['is_superuser'] ?? false) === true,
			'permissions' => array_values(array_filter($permissions, 'is_string')),
		];
	}

	/**
	 * The line of a list that the export reads, with the number of its entries that the account
	 * sees. The trash gets its line from trashCheck().
	 *
	 * @param array{id: int|null, superuser: bool, permissions: list<string>}|self::ACCOUNT_* $account
	 */
	private function listCheck(string $id, string $path, array|string $account, bool $perUser): ConnectionCheck {
		try {
			$answer = $this->probe($path);
		} catch (PaperlessRequestException $exception) {
			return self::unreachable($id, $exception->getMessage(), false);
		}
		$listed = self::listed($answer);
		if ($listed === null) {
			return match (true) {
				$answer['status'] === 403 => ConnectionCheck::failed($id, 'The account may not view them (HTTP 403).', [], self::VIEW_HINTS[$id]),
				$id === ConnectionCheck::TRASH && $answer['status'] === 404 => ConnectionCheck::failed($id, 'Paperless has no trash (HTTP 404).', [], 'Update Paperless-ngx to %s or newer.', hintParameters: [self::MINIMUM_VERSION]),
				default => ConnectionCheck::failed($id, 'Paperless answered without the list (HTTP %s).', [(string)$answer['status']], self::STATUS_HINT),
			};
		}
		if ($id === ConnectionCheck::TRASH) {
			return $this->trashCheck($listed, $account, $perUser);
		}

		return ConnectionCheck::passed($id, 'Visible to the account: %s', [(string)$listed]);
	}

	/**
	 * The line of the trash, whose list the account may view. Paperless lists in its trash only
	 * the documents that the account owns and those without an owner, unless it is a superuser:
	 * a document of another owner that goes there looks to a run as if it were deleted without
	 * the trash. So the line counts the documents that the account sees but another account
	 * owns, and passes when there are none. A superuser sees every trashed document, but its
	 * token controls all of Paperless, which the line notes instead.
	 *
	 * @param array{id: int|null, superuser: bool, permissions: list<string>}|self::ACCOUNT_* $account
	 */
	private function trashCheck(int $listed, array|string $account, bool $perUser): ConnectionCheck {
		$visible = [(string)$listed];
		// In per-user ownership, the documents of the users are not the account's, and a superuser
		// sees the trash of all of them.
		if ($perUser) {
			return is_array($account) && $account['superuser']
				? ConnectionCheck::passed(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible)
				: ConnectionCheck::warning(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible, self::PER_USER_TRASH_HINT);
		}
		if (!is_array($account)) {
			return ConnectionCheck::warning(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible, $account === self::ACCOUNT_FORBIDDEN ? self::TRASH_UNKNOWN_HINT : self::TRASH_HINT);
		}
		if ($account['superuser']) {
			return ConnectionCheck::warning(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible, self::SUPERUSER_HINT);
		}
		$foreign = null;
		if ($account['id'] !== null) {
			try {
				// The filters of the document list of Paperless: with an owner, and not this account.
				$foreign = self::listed($this->probe('/api/documents/', ['page' => 1, 'page_size' => 1, 'owner__isnull' => 0, 'owner__id__none' => $account['id']]));
			} catch (PaperlessRequestException) {
				$foreign = null;
			}
		}
		if ($foreign === null) {
			return ConnectionCheck::warning(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible, self::TRASH_HINT);
		}
		if ($foreign > 0) {
			return ConnectionCheck::warning(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible, self::FOREIGN_DOCUMENTS_HINT, [(string)$foreign]);
		}

		return ConnectionCheck::passed(ConnectionCheck::TRASH, 'Visible to the account: %s', $visible);
	}

	/** The line of Paperless after it answered, with its version when its header names one. */
	private static function answered(string $version): ConnectionCheck {
		if (preg_match('/^\d+(\.\d+)+/', $version) !== 1) {
			return ConnectionCheck::passed(ConnectionCheck::PAPERLESS, 'Paperless answers at this URL.');
		}
		if (version_compare($version, self::MINIMUM_VERSION, '<')) {
			return ConnectionCheck::warning(
				ConnectionCheck::PAPERLESS,
				'Paperless-ngx %s answers at this URL, but Paperless Sync needs %s or newer.',
				[$version, self::MINIMUM_VERSION],
				'Update Paperless-ngx, so that it serves version %s of its API, which every request of Paperless Sync asks for.',
				[self::API_VERSION],
			);
		}

		return ConnectionCheck::passed(ConnectionCheck::PAPERLESS, 'Paperless-ngx %s answers at this URL.', [$version]);
	}

	/**
	 * The line of the documents: how many the account sees, or that it may see none. An account
	 * that sees no document at all usually lacks the permissions of the documents themselves.
	 */
	private static function visibleDocuments(?int $listed): ConnectionCheck {
		if ($listed === null) {
			return ConnectionCheck::failed(ConnectionCheck::DOCUMENTS, 'The account may not view them (HTTP 403).', [], self::VIEW_HINTS[ConnectionCheck::DOCUMENTS], true);
		}
		if ($listed === 0) {
			return ConnectionCheck::warning(
				ConnectionCheck::DOCUMENTS,
				'Visible to the account: %s',
				['0'],
				'Paperless shows an account only the documents that it owns, that have no owner, or that are shared with it. Give the account access to the documents to mirror: as their owner, through their permissions, or with a workflow of Paperless that sets them.',
			);
		}

		return ConnectionCheck::passed(ConnectionCheck::DOCUMENTS, 'Visible to the account: %s', [(string)$listed]);
	}

	/**
	 * The line of the inbox, as the permissions of the account say: it uploads every file with
	 * Add for Documents, and asks for the task of Paperless that imports it with View for
	 * Paperless Tasks, without which it never learns whether a file arrived.
	 *
	 * @param array{id: int|null, superuser: bool, permissions: list<string>}|self::ACCOUNT_* $account
	 */
	private static function upload(array|string $account): ConnectionCheck {
		if (!is_array($account)) {
			return ConnectionCheck::warning(
				ConnectionCheck::UPLOAD,
				'Paperless did not say whether the account may add documents and view the tasks that import them.',
				[],
				$account === self::ACCOUNT_FORBIDDEN
					? self::UI_SETTINGS_HINT
					: 'The first upload from the inbox shows it; the account needs the permissions Add for Documents and View for Paperless Tasks.',
			);
		}
		$add = $account['superuser'] || self::permitted(AccountPermissions::ADD_DOCUMENT, $account['permissions']);
		$tasks = $account['superuser'] || self::permitted(AccountPermissions::VIEW_PAPERLESS_TASK, $account['permissions']);

		return match (true) {
			$add && $tasks => ConnectionCheck::passed(ConnectionCheck::UPLOAD, 'The account may add documents and view the tasks that import them.'),
			$tasks => ConnectionCheck::failed(
				ConnectionCheck::UPLOAD,
				'The account may not add documents.',
				[],
				'In Paperless, under Users & Groups, give the account the permission Add for Documents.',
			),
			$add => ConnectionCheck::failed(
				ConnectionCheck::UPLOAD,
				'The account may not view the tasks that import its uploads.',
				[],
				'In Paperless, under Users & Groups, give the account the permission View for Paperless Tasks. Without it, the inbox never learns whether Paperless imported a file, and keeps the file.',
			),
			default => ConnectionCheck::failed(
				ConnectionCheck::UPLOAD,
				'The account may neither add documents nor view the tasks that import them.',
				[],
				'In Paperless, under Users & Groups, give the account the permissions Add for Documents and View for Paperless Tasks.',
			),
		};
	}

	/**
	 * The line of the tags that the files of the inbox get: the account finds them with the
	 * permission View for Tags, and creates those that Paperless lacks with Add for Tags. Without
	 * them, the files that need a tag wait in the inbox.
	 *
	 * @param array{id: int|null, superuser: bool, permissions: list<string>}|self::ACCOUNT_* $account
	 */
	private static function inboxTags(array|string $account, bool $create): ConnectionCheck {
		if (!is_array($account)) {
			return ConnectionCheck::warning(
				ConnectionCheck::INBOX_TAGS,
				$create ? 'Paperless did not say whether the account may view and create tags.' : 'Paperless did not say whether the account may view tags.',
				[],
				$account === self::ACCOUNT_FORBIDDEN
					? 'In Paperless, under Users & Groups, give the account the permission View for UI Settings, so that this checklist can read its permissions. The tags of the inbox need View for Tags, and Add for Tags to create the missing ones.'
					: 'The first upload from the inbox shows it; the tags of the inbox need the permission View for Tags, and Add for Tags to create the missing ones.',
			);
		}
		$view = $account['superuser'] || self::permitted(AccountPermissions::VIEW_TAG, $account['permissions']);
		$add = $account['superuser'] || self::permitted(AccountPermissions::ADD_TAG, $account['permissions']);

		return match (true) {
			$view && $add && $create => ConnectionCheck::passed(ConnectionCheck::INBOX_TAGS, 'The account may view and create the tags that the inbox gives its files.'),
			$view && !$create => ConnectionCheck::passed(ConnectionCheck::INBOX_TAGS, 'The account may view the tags that the inbox gives its files.'),
			$view => new ConnectionCheck(
				ConnectionCheck::INBOX_TAGS,
				ConnectionCheck::FAILED,
				'The account may not create tags, so a file that needs a tag that Paperless lacks waits in the inbox.',
				[],
				'In Paperless, under Users & Groups, give the account the permission Add for Tags, or turn off "Create missing tags".',
				setting: 'inbox_create_tags',
			),
			default => ConnectionCheck::failed(
				ConnectionCheck::INBOX_TAGS,
				'The account may not view tags, so the files of the inbox wait in the inbox.',
				[],
				$create && !$add
					? 'In Paperless, under Users & Groups, give the account the permissions View and Add for Tags.'
					: 'In Paperless, under Users & Groups, give the account the permission View for Tags.',
			),
		};
	}

	/**
	 * The line of the imported documents that are to have no owner: the account takes itself away
	 * with the permission Change for Documents, and knows which documents are its own by its ID,
	 * which Paperless names with View for UI Settings. Without them, it stays their owner.
	 *
	 * @param array{id: int|null, superuser: bool, permissions: list<string>}|self::ACCOUNT_* $account
	 */
	private static function uploadOwner(array|string $account): ConnectionCheck {
		if (!is_array($account)) {
			return ConnectionCheck::warning(
				ConnectionCheck::UPLOAD_OWNER,
				'Paperless did not name the account of the app, so the imported documents may keep it as their owner.',
				[],
				$account === self::ACCOUNT_FORBIDDEN
					? 'In Paperless, under Users & Groups, give the account the permissions View for UI Settings and Change for Documents: the app takes the owner only from documents of its own account.'
					: 'The first import shows it; the account needs the permissions View for UI Settings and Change for Documents.',
			);
		}
		if ($account['superuser'] || self::permitted(AccountPermissions::CHANGE_DOCUMENT, $account['permissions'])) {
			return ConnectionCheck::passed(ConnectionCheck::UPLOAD_OWNER, 'The account may change documents, so the imported ones get no owner.');
		}

		return new ConnectionCheck(
			ConnectionCheck::UPLOAD_OWNER,
			ConnectionCheck::FAILED,
			'The account may not change documents, so the imported ones keep it as their owner.',
			[],
			'In Paperless, under Users & Groups, give the account the permission Change for Documents, or choose "The account of the app" in "Owner of imported documents".',
			setting: 'upload_owner',
		);
	}

	/**
	 * Whether $permissions hold $permission of the documents app of Paperless, which names its
	 * permissions without their app, as add_document; with it is fine as well.
	 *
	 * @param list<string> $permissions
	 */
	private static function permitted(string $permission, array $permissions): bool {
		return array_intersect([$permission, 'documents.' . $permission], $permissions) !== [];
	}

	/**
	 * The line of a request without an answer, with the message of the failure; a certificate
	 * that Nextcloud doesn't trust gets its own hint.
	 */
	private static function unreachable(string $id, string $message, bool $blocking): ConnectionCheck {
		$certificate = preg_match('/certificate|SSL|TLS|cURL error (35|51|58|60|77|83|90|91)\b/i', $message) === 1;

		return ConnectionCheck::failed(
			$id,
			'Paperless could not be reached: %s',
			[$message],
			$certificate
				? 'Nextcloud does not trust the certificate of Paperless. Use a certificate of a public certificate authority, or import your own with occ security:certificates:import.'
				: 'Check the Paperless URL, and that the Nextcloud server reaches it through its network, firewall and proxy.',
			$blocking,
		);
	}

	/**
	 * The line of an answer that is not one of Paperless's lists: an error of the server, or one
	 * with JSON of its own, or else a page that is no list, such as the login page of a proxy, a
	 * 404 of a wrong path, or the website of another app.
	 */
	private static function unexpectedAnswer(int $status, bool $json): ConnectionCheck {
		if ($status >= 500 || ($json && $status !== 404 && ($status < 200 || $status >= 300))) {
			return ConnectionCheck::failed(ConnectionCheck::PAPERLESS, 'Paperless answered with HTTP %s.', [(string)$status], self::STATUS_HINT, true);
		}

		return ConnectionCheck::failed(
			ConnectionCheck::PAPERLESS,
			'No Paperless API answered at this URL (HTTP %s).',
			[(string)$status],
			'Check the URL: when Paperless runs under a path, such as https://example.com/paperless, the URL needs that path, and a proxy in front of Paperless may answer with its login page.',
			true,
		);
	}

	/**
	 * Whether the answer is the one of a Paperless that refuses the host name of its URL: HTTP 400
	 * with Django's plain page "Bad Request (400)" and without the header X-Version of Paperless,
	 * as Django answers before the request reaches Paperless.
	 */
	private static function refusesHost(IResponse $response, string $body): bool {
		return $response->getStatusCode() === Http::STATUS_BAD_REQUEST
			&& $response->getHeader('X-Version') === ''
			&& preg_match(self::REFUSED_HOST_PAGE, $body) === 1;
	}

	/** @throws PaperlessHostException when the answer is the one of a Paperless that refuses the host name of its URL */
	private static function refuseHost(IResponse $response, string $body): void {
		if (self::refusesHost($response, $body)) {
			throw new PaperlessHostException();
		}
	}

	/**
	 * The version of Paperless-ngx that its header X-Version names, such as 3.3.0, or '' without
	 * one: a proxy may leave the header out, and its text comes from the server, so anything that
	 * doesn't look like a version is left out too.
	 */
	private static function serverVersion(IResponse $response): string {
		$version = ltrim(trim($response->getHeader('X-Version')), 'vV');

		return strlen($version) <= self::VERSION_LENGTH && preg_match('/^\d+(?:\.\d+)*(?:[-+][0-9A-Za-z.-]+)?$/', $version) === 1 ? $version : '';
	}

	/**
	 * Every request to Paperless, to $path below the URL of the connection, with its token in the
	 * header Authorization, and in its header Accept the version of the API that the app reads, so
	 * that a new default of Paperless doesn't change the shape of its answers. A connection without
	 * a URL or a token sends nothing. When the HTTP client fails before Paperless answers, as when
	 * Paperless can't be reached, only the message of its exception goes on, in a
	 * PaperlessRequestException: the trace of the exception of the client holds the options of the
	 * request with the token, which Nextcloud's log would write, and no attribute can leave them
	 * out of it. A Paperless that doesn't serve the version answers 406 Not Acceptable, which is a
	 * PaperlessVersionException, also when the request takes errors as answers.
	 *
	 * Nextcloud refuses addresses of the local network, against server-side request forgery. When
	 * the connection allows the local network, with the setting "Paperless runs in my local
	 * network", this request alone may go there: its URL is always the one of Paperless that an
	 * administrator entered, and the switch
	 * allow_local_remote_servers, which would lift the protection for every app, stays off.
	 * Without it, a request that follows redirects checks every one of them as Nextcloud does.
	 *
	 * A request follows no redirect unless it says so, as the download does: Nextcloud's HTTP client
	 * would follow it with the defaults of Guzzle, which take the token off a request to another
	 * address and turn a POST or a PATCH into a GET without its body. A redirect is a
	 * PaperlessRedirectException then, which names the address that it leads to (#458).
	 *
	 * @param 'GET'|'POST'|'PATCH' $method
	 * @param array<string, mixed> $options the options of Nextcloud's HTTP client, without the headers
	 */
	private function send(string $method, string $path, #[\SensitiveParameter] array $options): IResponse {
		$token = $this->connection->token();
		$localNetwork = $this->connection->localNetwork;
		if ($this->connection->url === '' || $token === '') {
			throw new UnexpectedValueException('Paperless is not configured.');
		}
		$url = self::server($this->connection->url) . '/' . ltrim($path, '/');
		$options['headers'] = $this->headersForToken($token);
		$followsRedirects = isset($options['allow_redirects']) && $options['allow_redirects'] !== false;
		if (!$followsRedirects) {
			$options['allow_redirects'] = false;
		}
		if ($localNetwork) {
			$options['nextcloud'] = ['allow_local_address' => true];
		} elseif (isset($options['allow_redirects']) && is_array($options['allow_redirects'])) {
			$options['allow_redirects'] = ['on_redirect' => $this->refuseLocalRedirect(...)] + $options['allow_redirects'];
		}
		try {
			$response = match ($method) {
				'POST' => $this->client->post($url, $options),
				'PATCH' => $this->client->patch($url, $options),
				default => $this->client->get($url, $options),
			};
		} catch (LocalServerException $exception) {
			$message = $this->failureMessage($exception->getMessage(), $token);
			if (!str_starts_with($message, 'No DNS record found')) {
				throw new PaperlessLocalNetworkException(self::refusedHost($message, $url));
			}
			// Nextcloud says with the same exception that it found no address for a name. Without
			// the setting, it looks the name up only in the DNS, so a name of the hosts file of the
			// server needs the setting; with it, the name has no address at all.
			if ($localNetwork) {
				throw new PaperlessRequestException($message, self::withDetail(self::unresolvedName(), $message));
			}
			$host = preg_match('/^No DNS record found for (\S+)/', $message, $match) === 1 ? $match[1] : (string)parse_url($url, PHP_URL_HOST);
			throw new PaperlessLocalNetworkException($host, true);
		} catch (\Throwable $exception) {
			// Nextcloud's HTTP client throws an answer with an error, with its status as the code.
			if ($exception->getCode() === Http::STATUS_NOT_ACCEPTABLE) {
				throw new PaperlessVersionException();
			}
			// Its message names the URL with the host name and holds the start of the page that came
			// back, which shows the title of Django's page; the message of the error names neither.
			if ($exception->getCode() === Http::STATUS_BAD_REQUEST && preg_match(self::REFUSED_HOST_PAGE, $exception->getMessage()) === 1) {
				throw new PaperlessHostException();
			}
			$message = $this->failureMessage($exception->getMessage(), $token);
			$error = self::explained($exception->getCode(), $path, $message);
			throw (int)$exception->getCode() === Http::STATUS_NOT_FOUND ? new PaperlessNotFoundException($message, $error) : new PaperlessRequestException($message, $error, (int)$exception->getCode());
		}
		if ($response->getStatusCode() === Http::STATUS_NOT_ACCEPTABLE) {
			throw new PaperlessVersionException();
		}
		if (!$followsRedirects) {
			self::refuseRedirect($response, $url, $path);
		}

		return $response;
	}

	/**
	 * Throws the redirect of an answer to a request that follows none, with the address that it
	 * leads to, without its query, and the URL of Paperless that this address means when it leads
	 * to the same path of the API under another address. An answer of 3xx without a Location, which
	 * is no redirect, stays an answer.
	 *
	 * @throws PaperlessRedirectException
	 */
	private static function refuseRedirect(IResponse $response, string $url, string $path): void {
		$status = $response->getStatusCode();
		$location = trim($response->getHeader('Location'));
		if (!in_array($status, self::REDIRECT_STATUSES, true) || $location === '') {
			return;
		}
		$target = self::withoutQuery(self::absolute($location, $url));
		$apiPath = '/' . ltrim($path, '/');
		// A redirect to the same address, such as one that only adds a query, names no other URL.
		$base = str_ends_with($target, $apiPath) && $target !== self::withoutQuery($url) ? substr($target, 0, -strlen($apiPath)) : '';

		throw new PaperlessRedirectException($status, $target, $base);
	}

	/** The address of a Location, which may be relative to the URL of the request, as an absolute one. */
	private static function absolute(string $location, string $url): string {
		if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location) === 1) {
			return $location;
		}
		$scheme = (string)parse_url($url, PHP_URL_SCHEME);
		if (str_starts_with($location, '//')) {
			return $scheme . ':' . $location;
		}
		$port = parse_url($url, PHP_URL_PORT);
		$origin = $scheme . '://' . (string)parse_url($url, PHP_URL_HOST) . (is_int($port) ? ':' . $port : '');
		if (str_starts_with($location, '/')) {
			return $origin . $location;
		}
		// A relative path replaces the last part of the path of the request.
		$path = (string)parse_url($url, PHP_URL_PATH);

		return $origin . substr($path, 0, (int)strrpos($path, '/')) . '/' . $location;
	}

	/** An address without its query, its fragment and the user and password in it, which may hold secrets. */
	private static function withoutQuery(string $address): string {
		$parts = parse_url($address);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			return (string)preg_replace('/[?#].*$/s', '', $address);
		}

		return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
	}

	/**
	 * Refuses a redirect to an address of the local network, as Nextcloud's HTTP client does with
	 * an on_redirect of its own, which the allow_redirects of a request replaces. Nextcloud's DNS
	 * pinning checks every redirect as well, but an administrator can turn it off with dns_pinning.
	 *
	 * @psalm-suppress UnusedParam Guzzle passes the request and the response before the target.
	 */
	private function refuseLocalRedirect(mixed $request, mixed $response, \Stringable $target): void {
		$host = (string)parse_url((string)$target, PHP_URL_HOST);
		if (!$this->remoteHostValidator->isValid($host)) {
			throw new LocalServerException('Host "' . $host . '" violates local access rules');
		}
	}

	/**
	 * The Paperless URL of the connection without a trailing slash, before the path of a request,
	 * which a slash keeps from changing the server.
	 *
	 * Psalm's taint analysis ends here the paths from a request to the HTTP client of Nextcloud:
	 * the server that Nextcloud talks to is the one an administrator chose. Only an administrator
	 * reaches the settings, after confirming the password; ConfigService::normalizeUrl() allows
	 * http and https only, and no credentials, query or fragment; a stored token is only sent to
	 * the origin that it was saved for; and Nextcloud refuses an address of the local network
	 * unless the administrator allowed it. Psalm 7 follows the settings of a request through the
	 * array of all of them and through new SyncConfig(...$values), so the URL looks tainted by
	 * every setting; the escape is here, where every request takes the URL, not in normalizeUrl().
	 *
	 * @psalm-taint-escape ssrf
	 */
	private static function server(string $url): string {
		return rtrim($url, '/');
	}

	/**
	 * The host that Nextcloud refused, as its message names it: 'Host "paperless" violates local
	 * access rules', or 'Host "192.168.1.20" (paperless.lan:8000) violates …' after it looked up the
	 * name, which the administrator knows better than the address. Without one, the host of the
	 * request.
	 */
	private static function refusedHost(string $message, string $url): string {
		if (preg_match('/Host "([^"]+)"(?: \((.+):\d+\))?/', $message, $match) === 1) {
			$name = $match[2] ?? '';
			return $name !== '' ? $name : $match[1];
		}

		return (string)parse_url($url, PHP_URL_HOST);
	}

	/**
	 * What a failed request means and what to do, in the words of the app, with the message of the
	 * HTTP client as its detail, for the status, the report and the notifications of a run (#447):
	 * an answer with an error, whose status Nextcloud's HTTP client throws as the code of its
	 * exception, or an error of cURL, which its message names, as the table "Messages and their
	 * fixes" of docs/troubleshooting.md explains them. Null for any other failure, which stays as it
	 * came. A 404 for a document means that it went away during the run, any other one a wrong URL.
	 */
	private static function explained(int|string $code, string $path, string $message): ?RunError {
		$status = (int)$code;
		$curl = preg_match('/\bcURL error (\d+):/', $message, $match) === 1 ? (int)$match[1] : 0;
		$explanation = match (true) {
			$status === Http::STATUS_UNAUTHORIZED => new RunError('Paperless refused the API token (HTTP 401). Copy a new token from My Profile in Paperless, enter it in the settings of Paperless Sync, and check that the account is active.'),
			$status === Http::STATUS_FORBIDDEN => new RunError('Paperless refused the request (HTTP 403): the account of the API token lacks a permission. Click "Test connection" in the settings of Paperless Sync: its checklist names it.'),
			$status === Http::STATUS_NOT_FOUND && preg_match('~^/?api/documents/\d+/~', $path) === 1 => new RunError('Paperless no longer has this document (HTTP 404): it was deleted during the run, or the account of the API token may no longer view it. Nothing to do: the next run follows the change.'),
			$status === Http::STATUS_NOT_FOUND => new RunError('Paperless did not find the address of the request (HTTP 404). Check the URL of Paperless: when Paperless runs under a path, such as https://example.com/paperless, the URL needs that path.'),
			$status >= 500 && $status < 600 => new RunError('Paperless, or the proxy in front of it, failed with HTTP %s. Check that Paperless runs, and the log of Paperless or of the proxy.', [(string)$status]),
			$curl === 6 => self::unresolvedName(),
			$curl === 7 => new RunError('Nothing answered at the address of Paperless (cURL error 7). Check the URL with its port, that Paperless runs, and that no firewall or Docker network stands between Nextcloud and Paperless.'),
			$curl === 28 => new RunError('Paperless did not answer in time (cURL error 28). Check that Paperless runs and is not overloaded, and that no proxy in front of it holds the request back.'),
			$curl === 35 => new RunError('Nextcloud could not set up a secure connection to Paperless (cURL error 35). If the URL starts with https:// at a port that speaks plain HTTP, use http:// or the port of HTTPS.'),
			$curl === 60 => new RunError('Nextcloud does not trust the certificate of Paperless (cURL error 60). Use a certificate of a public certificate authority, or import your own with occ security:certificates:import.'),
			default => null,
		};

		return $explanation === null ? null : self::withDetail($explanation, $message);
	}

	/** The explanation of a name of Paperless that has no address, which cURL names with its error 6. */
	private static function unresolvedName(): RunError {
		return new RunError('Nextcloud could not resolve the name of Paperless (cURL error 6). Enter the URL under which the Nextcloud server, not your browser, reaches Paperless.');
	}

	/**
	 * The limits of the time of the transfer of a document, which Guzzle hands to cURL: see
	 * STALL_BYTES. A transfer may last longer than StatusService::HEARTBEAT_GRACE, after which a
	 * run without a sign of life counts as ended and another may start beside it, so the progress
	 * of the transfer gives the sign of life of a run, which StatusService::heartbeat() writes once
	 * a minute at most. The options of cURL keep those of Nextcloud: see NEXTCLOUD_CURL_DEFAULTS.
	 *
	 * @return array{connect_timeout: int, timeout: int, curl: array<int, int>, progress?: \Closure}
	 */
	private function transferLimits(): array {
		$limits = [
			'connect_timeout' => 10,
			'timeout' => self::TRANSFER_TIMEOUT,
			'curl' => self::NEXTCLOUD_CURL_DEFAULTS + [\CURLOPT_LOW_SPEED_LIMIT => self::STALL_BYTES, \CURLOPT_LOW_SPEED_TIME => self::STALL_SECONDS],
		];
		$signOfLife = $this->signOfLife;
		if ($signOfLife !== null) {
			// Guzzle passes the bytes of the transfer, which the sign of life doesn't need.
			$limits['progress'] = static function () use ($signOfLife): void {
				$signOfLife();
			};
		}

		return $limits;
	}

	/** An explanation with the message of the HTTP client, which tells an administrator which request failed. */
	private static function withDetail(RunError $explanation, string $message): RunError {
		return new RunError('%1$s Details: %2$s', [$explanation, $message]);
	}

	/**
	 * The message of a failed request without the queries of its URLs, such as ?page=2 or the ID of
	 * a task, which the log doesn't need, and without the token, should a server repeat it.
	 */
	private function failureMessage(string $message, #[\SensitiveParameter] string $token): string {
		$message = (string)preg_replace('~(https?://[^\s?#`\'"<>]*)\?[^\s#`\'"<>]*~i', '$1', $message);

		return str_replace($token, '[redacted]', $message);
	}

	/** @return array<string, string> */
	private function headersForToken(#[\SensitiveParameter] string $token): array {
		return [
			'Authorization' => 'Token ' . $token,
			'User-Agent' => AppConstants::USER_AGENT,
			'Accept' => 'application/json; version=' . self::API_VERSION,
		];
	}

	/** The body of an answer as a text, which Nextcloud's HTTP client gives as a stream or a text; '' without one. */
	private static function bodyText(IResponse $response): string {
		$body = $response->getBody();
		if (is_resource($body)) {
			$body = stream_get_contents($body);
		}

		return is_string($body) ? $body : '';
	}

	/** @param resource|string|null $body @return array<array-key, mixed>|string */
	private function decodeBody($body): array|string {
		if (is_resource($body)) {
			$body = stream_get_contents($body);
		}
		if (!is_string($body) || $body === '') {
			throw new UnexpectedValueException('Paperless returned an empty response body.');
		}
		try {
			$decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
			if (!is_array($decoded) && !is_string($decoded)) {
				throw new UnexpectedValueException('Paperless returned an unsupported JSON value.');
			}
			return $decoded;
		} catch (JsonException $exception) {
			throw new UnexpectedValueException('Paperless returned invalid JSON.', 0, $exception);
		}
	}

	/**
	 * The reason in the body of an error, in one line: the messages of a validation error of
	 * Paperless, such as {"document": ["File type text/plain not supported"]}, or the title of
	 * the page of a proxy in front of it, such as "413 Request Entity Too Large".
	 *
	 * @psalm-suppress MixedAssignment
	 */
	private function errorReason(string $body): string {
		$decoded = json_decode($body, true);
		if (is_array($decoded)) {
			$parts = [];
			foreach ($decoded as $field => $value) {
				$messages = [];
				$values = is_array($value) ? $value : [$value];
				array_walk_recursive($values, static function (mixed $item) use (&$messages): void {
					if (is_scalar($item)) {
						$messages[] = (string)$item;
					}
				});
				$text = implode(' ', $messages);
				$parts[] = is_string($field) && !in_array($field, ['detail', 'non_field_errors'], true) ? "{$field}: {$text}" : $text;
			}
			$reason = implode('; ', $parts);
		} elseif (is_string($decoded)) {
			$reason = $decoded;
		} else {
			$reason = preg_match('#<title[^>]*>(.*?)</title>#is', $body, $match) === 1 ? $match[1] : strip_tags($body);
		}

		return mb_substr(trim((string)preg_replace('/\s+/', ' ', html_entity_decode($reason))), 0, self::REASON_LENGTH);
	}

	private function requireSuccess(int $statusCode, string $operation): void {
		if ($statusCode < 200 || $statusCode >= 300) {
			throw new RuntimeException("Paperless could not {$operation}: HTTP {$statusCode}.");
		}
	}
}
