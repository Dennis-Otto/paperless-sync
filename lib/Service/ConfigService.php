<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

use Exception;
use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Model\Owners;
use OCA\PaperlessSync\Model\PaperlessConnection;
use OCA\PaperlessSync\Model\SavedView;
use OCA\PaperlessSync\Model\SyncConfig;
use OCP\DB\Exception as DatabaseException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Security\ICredentialsManager;
use Psr\Log\LoggerInterface;

/**
 * The settings of the app, in the app configuration of Nextcloud, and the API token, in its
 * credentials store. Every setting is lazy: Nextcloud loads it when the app asks for it, not with
 * every request of every user.
 *
 * @psalm-import-type Known from FollowedTags
 * @psalm-import-type KnownFields from FollowedFields
 * @psalm-import-type KnownUsers from FollowedUsers
 * @psalm-import-type KnownView from MirroredView
 */
final class ConfigService {
	/**
	 * The shortest interval of the scheduled synchronization: Nextcloud starts the background job
	 * that runs it every five minutes at most.
	 */
	public const MINIMUM_INTERVAL_MINUTES = 5;
	/** The longest interval of the scheduled synchronization, a day. */
	public const MAXIMUM_INTERVAL_MINUTES = 1440;

	private const TOKEN_IDENTIFIER = AppConstants::APP_ID . '.api-token';
	/**
	 * The URL that the token was stored with, '' after a disconnect, for settings(). No setting, and
	 * no secret: the URL is a setting of its own.
	 */
	private const TOKEN_URL_KEY = 'token_url';
	/** The users whose archives the tags filled, see tagArchives(); no setting. */
	private const TAG_ARCHIVES_KEY = 'tag_archives';
	/** The IDs of the custom fields that the path template names, see knownFields(); no setting. */
	private const KNOWN_FIELDS_KEY = 'known_custom_fields';
	/** The IDs of the tags that the settings name, see knownTags(); no setting. */
	private const KNOWN_TAGS_KEY = 'known_tags';
	/** The IDs of the tags, correspondents, document types and custom fields that uploads found, see uploadNames(); no settings. */
	private const UPLOAD_KEYS = [UploadLists::TAGS, UploadLists::CORRESPONDENTS, UploadLists::DOCUMENT_TYPES, UploadLists::CUSTOM_FIELDS];
	/** The user of Nextcloud of each user of Paperless, see knownUsers(); no setting. */
	private const KNOWN_USERS_KEY = 'known_users';
	/** The saved view that the archive mirrors, with its last name, see knownView(); no setting. */
	private const KNOWN_VIEW_KEY = 'known_saved_view';
	/** The saved views that users may see, with their last names, see knownUserViews(); no setting. */
	private const KNOWN_USER_VIEWS_KEY = 'known_user_views';

	private const DEFAULTS = [
		'paperless_url' => '',
		'paperless_local_network' => false,
		'paperless_public_url' => '',
		'enabled' => false,
		'target_user' => '',
		'path_template' => PathTemplateService::DEFAULT_TEMPLATE,
		'export_enabled' => true,
		'inbox_enabled' => true,
		'prefer_archive' => true,
		'skip_inbox' => true,
		'excluded_tags' => '',
		'included_tags' => '',
		'sync_interval_minutes' => 5,
		'batch_size' => 100,
		'trash_mode' => 'move',
		'permanent_delete' => false,
		'allow_direct_delete' => false,
		'missing_grace_runs' => 3,
		'prune_empty_folders' => true,
		'delete_inbox_after_success' => true,
		'recursive_inbox' => true,
		'inbox_folder_tags' => false,
		'inbox_tags' => '',
		'inbox_create_tags' => false,
		'conflict_mode' => 'replace',
		'webhook_immediate' => true,
		'write_metadata' => false,
		'send_group' => 'admin',
		'nextcloud_tags' => false,
		'ownership' => SyncConfig::SINGLE,
		'user_map' => '',
		'user_group' => '',
		'follow_storage_paths' => false,
		'user_tags' => '',
		'upload_owner' => SyncConfig::UPLOAD_OWNER_ACCOUNT,
		'saved_view' => 0,
	];

	/**
	 * The names of the folders and the fallbacks for empty metadata that a new installation
	 * proposes, in English. They follow the default language of Nextcloud through the catalog of the
	 * app, so that a German instance proposes Dokumente/Paperless, Archiv and Eingang, a French one
	 * Documents/Paperless, Archives and Boîte de réception, and an English one Documents/Paperless,
	 * Archive and Inbox. Once saved, or used by a run, a name stays as it is.
	 */
	private const NAMES = [
		'base_path' => 'Documents/Paperless',
		'archive_folder' => 'Archive',
		'inbox_folder' => 'Inbox',
		'error_folder' => 'Failed imports',
		'deleted_folder' => '_Deleted',
		'empty_correspondent' => '_No correspondent',
		'empty_document_type' => '_No document type',
		'empty_date' => '_No date',
		'untitled' => 'Untitled',
	];

	/** Whether this request already logged that the token can't be read: once is enough. */
	private bool $unreadableLogged = false;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IAppConfig $appConfig,
		private ICredentialsManager $credentialsManager,
		private PathTemplateService $pathTemplate,
		private IFactory $l10nFactory,
		private IConfig $config,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Makes lazy the settings that an earlier version stored to be loaded with every request of
	 * Nextcloud, and returns how many it changed.
	 */
	public function storeLazily(): int {
		$changed = 0;
		foreach (self::keys() as $key) {
			if ($this->appConfig->updateLazy(AppConstants::APP_ID, $this->storageKey($key), true)) {
				++$changed;
			}
		}

		return $changed;
	}

	public function get(): SyncConfig {
		return $this->fromValues($this->readValues(), $this->getToken() !== '');
	}

	/**
	 * The saved settings, as get() has them, but without a read of the credentials store: whether a
	 * token is configured comes from the URL that it was stored with, which each save and each
	 * disconnect records. For what reads the settings with every load of Files, for every user, such
	 * as its menu and its note, and for the setup checks: none of them needs the token, and none
	 * should decrypt it, as the decryption fails after a restore or a move of Nextcloud with another
	 * secret. Then this still names the token as configured, until it is entered again, while get(),
	 * which the routes and the runs read, counts it as none: "Send to Paperless" stays in the menu
	 * and answers that the app is not connected.
	 *
	 * An installation of an earlier version has no such record yet: the first call reads the store
	 * once and records what it finds.
	 */
	public function settings(): SyncConfig {
		$values = $this->readValues();
		if (!$this->appConfig->hasKey(AppConstants::APP_ID, self::TOKEN_URL_KEY, null)) {
			$this->rememberTokenUrl($this->storedToken()['url'] ?? '');
		}
		$tokenUrl = $this->appConfig->getValueString(AppConstants::APP_ID, self::TOKEN_URL_KEY, '', lazy: true);

		return $this->fromValues($values, $tokenUrl !== '' && $tokenUrl === rtrim(trim((string)$values['paperless_url']), '/'));
	}

	/**
	 * Whether the credentials store holds a token that it can't decrypt, as after a restore or a
	 * move of Nextcloud with another secret in config.php, or with a damaged row: such a token counts
	 * as none, and has to be entered again. The settings page and occ paperless_sync:status say so.
	 * A failure of the database is no such token and goes on as it is: entering the token again
	 * wouldn't help.
	 */
	public function tokenUnreadable(): bool {
		try {
			$this->credentialsManager->retrieve('', self::TOKEN_IDENTIFIER);
		} catch (DatabaseException $exception) {
			throw $exception;
		} catch (Exception) {
			return true;
		}

		return false;
	}

	/**
	 * The saved settings and the connection to Paperless that they name, from one read of the
	 * settings and one decryption of the token, so that the two agree: a run takes both at its
	 * start and keeps them to its end. The token joins the connection only for the URL that it was
	 * stored with, as in getToken().
	 *
	 * @return array{SyncConfig, PaperlessConnection}
	 */
	public function snapshot(): array {
		$values = $this->readValues();
		$token = $this->tokenFor((string)$values['paperless_url']);
		$config = $this->fromValues($values, $token !== '');

		return [$config, PaperlessConnection::of($config, $token)];
	}

	/**
	 * The connection to Paperless that $config names, such as the settings of a dry-run that are
	 * not saved: their URL and local network, which validateForDryRun() keeps as saved, with the
	 * stored token, but only for the URL that it was stored with.
	 */
	public function connection(SyncConfig $config): PaperlessConnection {
		return PaperlessConnection::of($config, $this->tokenFor($config->paperlessUrl));
	}

	/**
	 * The stored token, but only while the configured URL is the one that it was saved with. The
	 * URL may change without the settings page and its check in resolveToken(): through occ, or
	 * through the provisioning API of Nextcloud, which may set any value of the app configuration.
	 * The token is then held back until it is entered again, instead of going to the new URL with
	 * the next run.
	 */
	public function getToken(): string {
		return $this->tokenFor($this->configuredUrl());
	}

	/** The stored token, but only for $url, the URL that it was stored with. */
	private function tokenFor(string $url): string {
		$stored = $this->storedToken();

		return $stored !== null && $stored['url'] === rtrim(trim($url), '/') ? $stored['token'] : '';
	}

	/**
	 * The token for a connection to $url: the one that was entered, or else the stored one, but
	 * only for the URL that it was stored with. Otherwise, whoever may change the settings, with
	 * the session of an administrator for example, could point the URL at a server of their own and
	 * receive the stored token with the test of the connection, without ever knowing it.
	 */
	public function resolveToken(#[\SensitiveParameter] string $tokenCandidate, string $url): string {
		$token = trim($tokenCandidate);
		if ($token !== '') {
			return $token;
		}
		$stored = $this->storedToken();
		if ($stored === null) {
			throw new InvalidSettingException('A Paperless API token is required.');
		}
		// The whole URL, not only its host: one host may serve several apps behind a proxy.
		if (rtrim(trim($url), '/') !== $stored['url']) {
			throw new InvalidSettingException('Enter the API token again to connect to another Paperless URL.');
		}

		return $stored['token'];
	}

	/**
	 * Bind a token that an earlier version stored on its own to the configured URL, the one that
	 * it was saved with, so that it keeps working after the update.
	 *
	 * @return bool whether there was such a token
	 */
	public function bindUnboundToken(): bool {
		/** @psalm-suppress MixedAssignment */
		$token = $this->retrieveToken();
		if (!is_string($token) || trim($token) === '') {
			return false;
		}
		$this->storeToken($this->configuredUrl(), trim($token));

		return true;
	}

	/**
	 * Validate settings without changing persistent configuration.
	 *
	 * @param array<string, mixed> $settings
	 */
	public function validate(array $settings, #[\SensitiveParameter] string $tokenCandidate = ''): SyncConfig {
		$values = $this->readValues();
		$savedTargetUser = trim((string)$values['target_user']);
		foreach (self::keys() as $key) {
			if (array_key_exists($key, $settings)) {
				/** @psalm-suppress MixedAssignment */
				$values[$key] = $settings[$key];
			}
		}
		$normalized = $this->normalize($values, $savedTargetUser);
		$token = $this->resolveToken($tokenCandidate, (string)$normalized['paperless_url']);

		return $this->fromValues($normalized, $token !== '');
	}

	/**
	 * Settings for a dry-run that uses them without saving them, such as those of the settings page
	 * before a save, which validate() checks. Their connection to Paperless and their target user
	 * are the saved ones, which a save tests and confirms with the password of an administrator: a
	 * dry-run doesn't ask for it, so it may neither send the stored token to another address, nor
	 * allow one of the local network, nor read the files of another user.
	 *
	 * @param array<string, mixed> $settings
	 * @throws UnsavedSettingException when one of these settings differs from the saved one
	 * @throws InvalidSettingException when a setting is invalid
	 */
	public function validateForDryRun(array $settings): SyncConfig {
		$saved = $this->readValues();
		$same = [
			'paperless_url' => static fn (mixed $value): string => rtrim(trim(is_scalar($value) ? (string)$value : ''), '/'),
			'paperless_local_network' => static fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOLEAN),
			// The same user, whatever the case of the ID that the page sends, which a save stores as
			// Nextcloud spells it, and an earlier version stored as it was typed.
			'target_user' => fn (mixed $value): string => $this->spelledUserId(trim(is_scalar($value) ? (string)$value : '')),
			// Who gets the documents decides whose files a run reads, as the target user does.
			'ownership' => static fn (mixed $value): string => trim(is_scalar($value) ? (string)$value : ''),
			'user_map' => static fn (mixed $value): string => implode("\n", array_map(
				static fn (array $line): string => mb_strtolower($line['paperless']) . ' = ' . mb_strtolower($line['nextcloud']),
				OwnerMapping::parse(is_scalar($value) ? (string)$value : '', false),
			)),
			'user_group' => static fn (mixed $value): string => trim(is_scalar($value) ? (string)$value : ''),
			// The tags of a user decide which archives a run reaches, and what each gets.
			'user_tags' => static fn (mixed $value): string => implode("\n", array_map(
				static fn (array $line): string => mb_strtolower($line['user']) . ' = ' . mb_strtolower(UserTags::list($line)),
				array_values(array_filter(UserTags::parse(is_scalar($value) ? (string)$value : '', false), static fn (array $line): bool => UserTags::list($line) !== '')),
			)),
		];
		foreach ($same as $key => $normalize) {
			if (array_key_exists($key, $settings) && $normalize($settings[$key]) !== $normalize($saved[$key])) {
				throw new UnsavedSettingException($key);
			}
		}

		return $this->validate($settings);
	}

	/**
	 * Saves the settings. With $listedTags, the names of the tags of Paperless by their IDs as the
	 * checklist of the save read them, it keeps the IDs of the tags that the settings name at once,
	 * so that a tag that is renamed before the next run goes on doing what it did as well.
	 * $listedView is the saved view of the settings as that checklist read it, and $listedUserViews
	 * those that users may see, by their IDs.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, string>|null $listedTags
	 * @param array<int, SavedView> $listedUserViews
	 */
	public function save(array $settings, #[\SensitiveParameter] string $tokenCandidate = '', ?array $listedTags = null, ?SavedView $listedView = null, array $listedUserViews = []): SyncConfig {
		$config = $this->validate($settings, $tokenCandidate);
		$token = $this->resolveToken($tokenCandidate, $config->paperlessUrl);
		$sameConnection = $this->storedToken() === ['url' => $config->paperlessUrl, 'token' => $token];
		$values = $config->jsonSerialize();

		$mapping = [
			'paperless_url' => 'paperlessUrl', 'paperless_local_network' => 'paperlessLocalNetwork', 'enabled' => 'enabled', 'target_user' => 'targetUser',
			'base_path' => 'basePath', 'archive_folder' => 'archiveFolder', 'inbox_folder' => 'inboxFolder',
			'error_folder' => 'errorFolder', 'deleted_folder' => 'deletedFolder', 'path_template' => 'pathTemplate',
			'export_enabled' => 'exportEnabled', 'inbox_enabled' => 'inboxEnabled', 'prefer_archive' => 'preferArchive',
			'skip_inbox' => 'skipInbox', 'excluded_tags' => 'excludedTags', 'included_tags' => 'includedTags', 'sync_interval_minutes' => 'syncIntervalMinutes',
			'batch_size' => 'batchSize', 'trash_mode' => 'trashMode', 'permanent_delete' => 'permanentDelete',
			'allow_direct_delete' => 'allowDirectDelete', 'missing_grace_runs' => 'missingGraceRuns',
			'prune_empty_folders' => 'pruneEmptyFolders', 'delete_inbox_after_success' => 'deleteInboxAfterSuccess',
			'recursive_inbox' => 'recursiveInbox', 'inbox_folder_tags' => 'inboxFolderTags', 'inbox_tags' => 'inboxTags',
			'inbox_create_tags' => 'inboxCreateTags', 'conflict_mode' => 'conflictMode', 'webhook_immediate' => 'webhookImmediate',
			'write_metadata' => 'writeMetadata', 'send_group' => 'sendGroup', 'nextcloud_tags' => 'nextcloudTags',
			'ownership' => 'ownership', 'user_map' => 'userMap', 'user_group' => 'userGroup', 'follow_storage_paths' => 'followStoragePaths',
			'user_tags' => 'userTags', 'empty_correspondent' => 'emptyCorrespondent', 'empty_document_type' => 'emptyDocumentType',
			'empty_date' => 'emptyDate', 'untitled' => 'untitled', 'paperless_public_url' => 'paperlessPublicUrl',
			'upload_owner' => 'uploadOwner', 'saved_view' => 'savedView',
		];

		foreach ($mapping as $key => $property) {
			$value = $values[$property];
			$storageKey = $this->storageKey($key);
			if (is_bool($value)) {
				$this->appConfig->setValueBool(AppConstants::APP_ID, $storageKey, $value, lazy: true);
			} elseif (is_int($value)) {
				$this->appConfig->setValueInt(AppConstants::APP_ID, $storageKey, $value, lazy: true);
			} else {
				$this->appConfig->setValueString(AppConstants::APP_ID, $storageKey, $value, lazy: true);
			}
		}
		$this->storeToken($config->paperlessUrl, $token);
		$this->storeKnownFields(FollowedFields::stillNamed($this->pathTemplate, $config->pathTemplate, $this->knownFields()));
		$known = FollowedTags::stillNamed($config, $this->knownTags());
		if ($listedTags !== null) {
			$this->keepTags(FollowedTags::of($config, $known, $listedTags));
		} else {
			$this->storeKnownTags($known);
		}
		$this->saveView($config->savedView, $listedView, $sameConnection);
		$views = [];
		foreach (UserTags::of($config)->views() as $id) {
			$views[$id] = self::savedView($id, $listedUserViews[$id] ?? null, $this->knownUserViews()[$id] ?? null, $sameConnection);
		}
		$this->storeKnownUserViews($views);

		return $this->get();
	}

	/**
	 * Keeps the saved view that an administrator saved. With the connection that was stored before,
	 * its ID is that of the page, which showed the view by its name; a view that was chosen with
	 * another connection waits for a run or for another save to find it under the same name.
	 */
	private function saveView(int $id, ?SavedView $listed, bool $sameConnection): void {
		$known = $this->knownView();
		$this->storeKnownView($id === 0 ? null : self::savedView($id, $listed, $known !== null && $known['id'] === $id ? $known : null, $sameConnection));
	}

	/**
	 * What the app keeps of a saved view that an administrator saved, with its name as far as anyone knows it.
	 *
	 * @param KnownView|null $known the same view as the app knew it before
	 * @return KnownView
	 */
	private static function savedView(int $id, ?SavedView $listed, ?array $known, bool $sameConnection): array {
		return $sameConnection || $known === null ? ['id' => $id, 'name' => $listed->name ?? $known['name'] ?? '', 'other' => false] : $known;
	}

	/**
	 * Disconnect Paperless: delete the token and turn off what reaches Paperless without an
	 * administrator watching, the scheduled synchronization, and the access to the local network,
	 * which lifts a protection of Nextcloud. The other settings stay, the deletion policy too: to
	 * connect again, an administrator enters the token, and allows the local network again when
	 * Paperless runs there.
	 */
	public function reset(): SyncConfig {
		$this->credentialsManager->delete('', self::TOKEN_IDENTIFIER);
		$this->rememberTokenUrl('');
		foreach (['enabled', 'paperless_local_network'] as $key) {
			$this->appConfig->setValueBool(AppConstants::APP_ID, $this->storageKey($key), false, lazy: true);
		}

		return $this->get();
	}

	public function normalizeUrl(string $url): string {
		$normalized = rtrim(trim($url), '/');
		if ($normalized !== '' && !str_contains($normalized, '://')) {
			// paperless:8000 or paperless.example.com, as people type an address into a browser.
			throw new InvalidSettingException('The Paperless URL starts with http:// or https://, such as https://paperless.example.com.', [], 'paperless_url');
		}
		if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_URL) === false) {
			throw new InvalidSettingException('Enter a valid Paperless URL.', [], 'paperless_url');
		}
		$parts = parse_url($normalized);
		$scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
		if (!in_array($scheme, ['http', 'https'], true)) {
			throw new InvalidSettingException('The Paperless URL must use HTTP or HTTPS.', [], 'paperless_url');
		}
		if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))) {
			throw new InvalidSettingException('The Paperless URL must not contain credentials, a query, or a fragment.', [], 'paperless_url');
		}

		return $normalized;
	}

	/**
	 * The address of Paperless in the browser, without a trailing slash, or '' for the Paperless URL.
	 * Nextcloud never sends a request to it, so an address of the local network needs no permission;
	 * but it becomes the target of links, so it is an http(s) URL as the Paperless URL is, never one
	 * that runs a script, such as javascript:, and carries no credentials.
	 */
	private function normalizePublicUrl(string $url): string {
		$normalized = rtrim(trim($url), '/');
		if ($normalized === '') {
			return '';
		}
		if (filter_var($normalized, FILTER_VALIDATE_URL) === false) {
			throw new InvalidSettingException('Enter a valid address of Paperless in the browser, or leave it empty.', [], 'paperless_public_url');
		}
		$parts = parse_url($normalized);
		$scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
		if (!in_array($scheme, ['http', 'https'], true)) {
			throw new InvalidSettingException('The address of Paperless in the browser must use HTTP or HTTPS.', [], 'paperless_public_url');
		}
		if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))) {
			throw new InvalidSettingException('The address of Paperless in the browser must not contain credentials, a query, or a fragment.', [], 'paperless_public_url');
		}

		return $normalized;
	}

	/**
	 * The token with the URL that it may go to, nothing else, in the store of Nextcloud, which
	 * encrypts it. Another one may reach another Paperless, so the IDs that the app keeps count no more.
	 */
	private function storeToken(string $url, #[\SensitiveParameter] string $token): void {
		if ($this->storedToken() !== ['url' => $url, 'token' => $token]) {
			$this->storeKnownTags(FollowedTags::ofAnotherConnection($this->knownTags()));
			foreach ([...self::UPLOAD_KEYS, self::KNOWN_FIELDS_KEY, self::KNOWN_USERS_KEY, SystemTagService::SOURCES] as $key) {
				$this->appConfig->deleteKey(AppConstants::APP_ID, $key);
			}
			$view = $this->knownView();
			$this->storeKnownView($view !== null ? ['other' => true] + $view : null);
			$this->storeKnownUserViews(array_map(static fn (array $known): array => ['other' => true] + $known, $this->knownUserViews()));
		}
		$this->credentialsManager->store('', self::TOKEN_IDENTIFIER, ['url' => $url, 'token' => $token]);
		$this->rememberTokenUrl($url);
	}

	/**
	 * The stored token and the URL that it was saved with, null without one. A token that the store
	 * can't decrypt counts as none, so that the app goes on as not connected instead of failing.
	 *
	 * @return array{url: string, token: string}|null
	 */
	private function storedToken(): ?array {
		/** @psalm-suppress MixedAssignment */
		$stored = $this->retrieveToken();
		if (!is_array($stored)) {
			return null;
		}
		$url = $stored['url'] ?? null;
		$token = $stored['token'] ?? null;
		if (!is_string($url) || !is_string($token) || $token === '') {
			return null;
		}

		return ['url' => $url, 'token' => $token];
	}

	/**
	 * What the credentials store holds for the token, null when it holds nothing or can't decrypt
	 * it: Nextcloud throws then, as for a value that another secret encrypted, which a restore or a
	 * move of the instance with another config.php leaves behind. That is logged as a warning, with
	 * the way out, once a request, and the token counts as none until it is entered again. A failure
	 * of the database is no such value and goes on as it is.
	 */
	private function retrieveToken(): mixed {
		try {
			return $this->credentialsManager->retrieve('', self::TOKEN_IDENTIFIER);
		} catch (DatabaseException $exception) {
			throw $exception;
		} catch (Exception $exception) {
			if ($this->unreadableLogged) {
				return null;
			}
			$this->unreadableLogged = true;
			$this->logger->warning('Paperless Sync could not read its stored Paperless API token, as after a restore or a move of Nextcloud with another secret ({error}). Enter the token again in its settings.', [
				'app' => AppConstants::APP_ID,
				'error' => $exception->getMessage(),
				'exception' => $exception,
			]);

			return null;
		}
	}

	/** Records the URL that the token was stored with for settings(), '' for none. */
	private function rememberTokenUrl(string $url): void {
		$this->appConfig->setValueString(AppConstants::APP_ID, self::TOKEN_URL_KEY, $url, lazy: true);
	}

	/**
	 * Keep the names of the folders and the fallbacks of an installation that is in use: store
	 * each of $names whose setting has no stored value, so that the default of a newer version,
	 * in the default language of Nextcloud, doesn't move its archive. Returns how many it stored.
	 *
	 * @param array<string, string> $names by setting, such as base_path
	 */
	public function keepNames(array $names): int {
		$kept = 0;
		foreach (array_intersect_key($names, self::NAMES) as $key => $name) {
			$storageKey = $this->storageKey($key);
			if (!$this->appConfig->hasKey(AppConstants::APP_ID, $storageKey, null)) {
				$this->appConfig->setValueString(AppConstants::APP_ID, $storageKey, $name, lazy: true);
				++$kept;
			}
		}

		return $kept;
	}

	/**
	 * Keep the names that a run uses: store each that only its default gives, so that neither a
	 * catalog of a new language, nor another default language of Nextcloud, nor a new default of a
	 * later version moves an archive that exists. Returns how many it stored.
	 */
	public function keepDefaultNames(): int {
		return $this->keepNames($this->defaultNames());
	}

	/**
	 * The configured Paperless URL alone, without a trailing slash. Unlike get(), it doesn't read the
	 * token, which neither the check of a token's URL nor configuredLinkUrl() needs.
	 */
	public function configuredUrl(): string {
		return rtrim(trim($this->appConfig->getValueString(AppConstants::APP_ID, 'paperless_url', '', lazy: true)), '/');
	}

	/**
	 * The address of Paperless for the links that a browser opens, such as that of an import in the
	 * activity stream, without a trailing slash: the address in the browser, or else the Paperless
	 * URL, as SyncConfig::linkUrl() has it, also without a read of the token.
	 */
	public function configuredLinkUrl(): string {
		$public = rtrim(trim($this->appConfig->getValueString(AppConstants::APP_ID, 'paperless_public_url', '', lazy: true)), '/');

		return $public !== '' ? $public : $this->configuredUrl();
	}

	/**
	 * The configured target user alone. Unlike get(), it doesn't read the token, whose decryption
	 * fails after a restore with another secret, which a check whether the app is set up must survive.
	 */
	public function targetUser(): string {
		return trim($this->appConfig->getValueString(AppConstants::APP_ID, 'target_user', '', lazy: true));
	}

	/**
	 * Stores the target user with the ID as Nextcloud spells it, as a save does, for one that an
	 * earlier version or occ stored as it was typed, such as Dennis for the user dennis. Each run
	 * does it before it reads its settings, as it keeps the states of the copies under that ID:
	 * under another spelling it would know no copy. A target user that Nextcloud doesn't have stays
	 * as it is, for the connection checklist to name.
	 *
	 * @return string|null the ID as Nextcloud spells it, when the stored one differed, or else null
	 */
	public function spellTargetUser(): ?string {
		$stored = $this->targetUser();
		$spelled = $this->spelledUserId($stored);
		if ($spelled === $stored) {
			return null;
		}
		$this->appConfig->setValueString(AppConstants::APP_ID, 'target_user', $spelled, lazy: true);

		return $spelled;
	}

	/** The ID of a user as Nextcloud spells it, or $userId as it is for a user that Nextcloud doesn't have. */
	private function spelledUserId(string $userId): string {
		return $this->userManager->get($userId)?->getUID() ?? $userId;
	}

	/** @return array<string, mixed> */
	private function readValues(): array {
		$values = [];
		foreach ($this->defaults() as $key => $default) {
			$storageKey = $this->storageKey($key);
			if (is_bool($default)) {
				$values[$key] = $this->appConfig->getValueBool(AppConstants::APP_ID, $storageKey, $default, lazy: true);
			} elseif (is_int($default)) {
				$values[$key] = $this->appConfig->getValueInt(AppConstants::APP_ID, $storageKey, $default, lazy: true);
			} else {
				$values[$key] = $this->appConfig->getValueString(AppConstants::APP_ID, $storageKey, $default, lazy: true);
			}
		}
		// A shorter interval, which an earlier version or occ stored, always acted as the shortest.
		$values['sync_interval_minutes'] = max(self::MINIMUM_INTERVAL_MINUTES, (int)$values['sync_interval_minutes']);

		return $values;
	}

	/** @return list<string> every setting, by its key */
	private static function keys(): array {
		return array_keys(self::DEFAULTS + self::NAMES);
	}

	/**
	 * The default of every setting, with the names in the default language of Nextcloud: the
	 * language of the instance, not that of whoever reads the settings, so that the settings page
	 * and a scheduled run, which has no reader, agree on them.
	 *
	 * @return array<string, bool|int|string>
	 */
	private function defaults(): array {
		return self::DEFAULTS + $this->defaultNames();
	}

	/** @return array<string, string> the name of each setting of a name, in the default language of Nextcloud */
	private function defaultNames(): array {
		$l10n = $this->l10nFactory->get(AppConstants::APP_ID, $this->defaultLanguage());
		$names = [];
		foreach (array_keys(self::NAMES) as $key) {
			$names[$key] = $l10n->t(self::NAMES[$key]);
		}

		return $names;
	}

	/**
	 * The default language of Nextcloud, force_language before default_language as Nextcloud reads
	 * them, or else its generic language, such as de for de_DE, when the app has no catalog for the
	 * regional one, or else English. It reads the system configuration itself: IFactory's
	 * findGenericLanguage() gives English for a language that the app has no catalog for, before
	 * trying the generic one, and follows the forceLanguage parameter of a request. Nextcloud would
	 * fall back to the language of the user who reads, which differs between administrators and is
	 * missing in a scheduled run.
	 */
	public function defaultLanguage(): string {
		$language = $this->config->getSystemValueString('force_language', '');
		// force_language true, read as '1', only keeps users from choosing a language.
		if (in_array($language, ['', '1'], true)) {
			$language = $this->config->getSystemValueString('default_language', 'en');
		}
		foreach ([$language, explode('_', $language)[0]] as $candidate) {
			if ($this->l10nFactory->languageExists(AppConstants::APP_ID, $candidate)) {
				return $candidate;
			}
		}

		return 'en';
	}

	/**
	 * @param array<string, mixed> $values
	 * @param string $savedTargetUser the target user as it is saved, which may be gone since
	 * @return array<string, mixed>
	 */
	private function normalize(array $values, string $savedTargetUser): array {
		// Only a clear yes turns a switch on: true, as the settings page sends it, or 1, "1", "true",
		// "on" or "yes", as a form or a script sends it. "false" is a no, which PHP would take for
		// true: one switch deletes copies for good, and another lifts a protection of Nextcloud.
		foreach (array_keys(array_filter(self::DEFAULTS, 'is_bool')) as $key) {
			$values[$key] = filter_var($values[$key], FILTER_VALIDATE_BOOLEAN);
		}
		$values['paperless_url'] = $this->normalizeUrl((string)$values['paperless_url']);
		$values['paperless_public_url'] = $this->normalizePublicUrl((string)$values['paperless_public_url']);
		$values['target_user'] = trim((string)$values['target_user']);
		if ($values['target_user'] === '') {
			throw new InvalidSettingException('A Nextcloud target user is required.', [], 'target_user');
		}
		// With the ID as Nextcloud spells it, as the users of the tables are: Nextcloud finds a user
		// whatever the case of the ID, but its activities, notifications and shares name the user
		// as it spells it, so that Dennis for dennis would lose them. A new user that doesn't exist,
		// whom someone could create later under that name, would get every document; the saved one
		// stays, also when it is gone since, so that a schedule can always be paused, and the test
		// of the connection names it.
		$targetUser = $this->userManager->get($values['target_user']);
		if ($targetUser !== null) {
			$values['target_user'] = $targetUser->getUID();
		} elseif ($values['target_user'] !== $savedTargetUser) {
			throw new InvalidSettingException('Nextcloud user %s does not exist.', [$values['target_user']], 'target_user');
		}
		$values['base_path'] = $this->pathTemplate->normalizeRelativePath((string)$values['base_path'], false, 'base_path');
		foreach (['archive_folder', 'inbox_folder', 'error_folder', 'deleted_folder'] as $key) {
			$values[$key] = $this->pathTemplate->normalizeFolderName((string)($values[$key] ?? ''), $key);
		}
		if (count(array_unique([$values['archive_folder'], $values['inbox_folder'], $values['error_folder']])) !== 3) {
			// The later one of the two in the order of the page.
			$same = $values['inbox_folder'] === $values['archive_folder'] ? 'inbox_folder' : 'error_folder';
			throw new InvalidSettingException('Archive, inbox, and error folders must have different names.', [], $same);
		}
		$values['path_template'] = $this->pathTemplate->validateTemplate((string)$values['path_template']);
		// Each tag once, whatever its case: ExportFilter compares the names without it.
		$values['excluded_tags'] = implode(', ', InboxTags::names((string)$values['excluded_tags']));
		$values['included_tags'] = implode(', ', InboxTags::names((string)$values['included_tags']));
		$values['inbox_tags'] = implode(', ', InboxTags::names((string)$values['inbox_tags']));
		$view = trim(self::scalarString($values['saved_view']));
		if (preg_match('/^\d{1,18}$/', $view) !== 1) {
			throw new InvalidSettingException('Choose a saved view of Paperless from the list, or every document.', [], 'saved_view');
		}
		$values['saved_view'] = (int)$view;
		// Its members send files with the token of the app, so a typo must not leave the action to a
		// group that someone could create later under that name.
		$values['send_group'] = trim((string)$values['send_group']);
		if ($values['send_group'] !== '' && !$this->groupManager->groupExists($values['send_group'])) {
			throw new InvalidSettingException('Nextcloud group %s does not exist.', [$values['send_group']], 'send_group');
		}
		if (!in_array($values['ownership'], [SyncConfig::SINGLE, SyncConfig::PER_USER, SyncConfig::PER_USER_SHARED], true)) {
			throw new InvalidSettingException('Choose one of the options of "Who gets the documents".', [], 'ownership');
		}
		if (!in_array($values['upload_owner'], [SyncConfig::UPLOAD_OWNER_ACCOUNT, SyncConfig::UPLOAD_OWNER_NONE], true)) {
			throw new InvalidSettingException('Choose one of the options of "Owner of imported documents".', [], 'upload_owner');
		}
		$values['user_group'] = trim((string)$values['user_group']);
		// The table and the group count only in per-user ownership, whose settings show them.
		$values['user_map'] = $values['ownership'] !== SyncConfig::SINGLE ? $this->normalizeUserMap((string)$values['user_map']) : trim((string)$values['user_map']);
		// Its members get the documents that they own in Paperless, so a typo must not give them to
		// a group that someone could create later under that name.
		if ($values['ownership'] !== SyncConfig::SINGLE && $values['user_group'] !== '' && !$this->groupManager->groupExists($values['user_group'])) {
			throw new InvalidSettingException('Nextcloud group %s does not exist.', [$values['user_group']], 'user_group');
		}
		$values['user_tags'] = $this->normalizeUserTags((string)$values['user_tags'], $values['target_user']);
		// The numbers, by the labels of the settings page, which their messages name.
		$values['sync_interval_minutes'] = self::within((int)$values['sync_interval_minutes'], self::MINIMUM_INTERVAL_MINUTES, self::MAXIMUM_INTERVAL_MINUTES)
			?? throw new InvalidSettingException('"Interval in minutes" must be between %1$s and %2$s.', [(string)self::MINIMUM_INTERVAL_MINUTES, (string)self::MAXIMUM_INTERVAL_MINUTES], 'sync_interval_minutes');
		$values['batch_size'] = self::within((int)$values['batch_size'], 1, 1000)
			?? throw new InvalidSettingException('"Maximum changes per module and run" must be between %1$s and %2$s.', ['1', '1000'], 'batch_size');
		$values['missing_grace_runs'] = self::within((int)$values['missing_grace_runs'], 1, 30)
			?? throw new InvalidSettingException('"Required consecutive missing scans" must be between %1$s and %2$s.', ['1', '30'], 'missing_grace_runs');
		if (!in_array($values['trash_mode'], ['keep', 'move'], true)) {
			throw new InvalidSettingException('Choose one of the options of "Paperless trash behavior".', [], 'trash_mode');
		}
		if (!in_array($values['conflict_mode'], ['replace', 'skip'], true)) {
			throw new InvalidSettingException('Choose one of the options of "File conflict policy".', [], 'conflict_mode');
		}
		foreach (['empty_correspondent', 'empty_document_type', 'empty_date', 'untitled'] as $key) {
			$values[$key] = $this->pathTemplate->cleanComponent(self::scalarString($values[$key] ?? ''), 'Unknown');
		}

		return $values;
	}

	/**
	 * The users of Paperless with another ID in Nextcloud, one on each line as paperless = nextcloud,
	 * with the ID of each user as Nextcloud spells it. A user of Paperless twice, or a user of
	 * Nextcloud that doesn't exist, is refused with its line: a mapping to a user that someone
	 * could create later under that name would give that user the documents.
	 *
	 * @throws InvalidSettingException for a line that is no mapping, a user of Paperless twice or an unknown user of Nextcloud
	 */
	private function normalizeUserMap(string $map): string {
		$lines = [];
		$seen = [];
		foreach (OwnerMapping::parse($map) as $line) {
			$key = mb_strtolower($line['paperless']);
			if (isset($seen[$key])) {
				throw new InvalidSettingException('"Paperless users with another Nextcloud ID", line %1$s: the user %2$s of Paperless has a line already.', [(string)$line['line'], $line['paperless']], 'user_map');
			}
			$seen[$key] = true;
			$user = $this->userManager->get($line['nextcloud']);
			if ($user === null) {
				throw new InvalidSettingException('"Paperless users with another Nextcloud ID", line %1$s: Nextcloud has no user with the ID %2$s.', [(string)$line['line'], $line['nextcloud']], 'user_map');
			}
			$lines[] = $line['paperless'] . ' = ' . $user->getUID();
		}

		return implode("\n", $lines);
	}

	/**
	 * The tags that some users of Nextcloud may see, one line for each as user = Tag, Tag, with the
	 * ID of each user as Nextcloud spells it and each tag once, whatever its case, as Paperless
	 * Unified Search reads them too, then its saved views as view:3. A line without either means every
	 * document, as no line does, so it goes. A user twice, a user that doesn't exist, whom someone could create later under that
	 * name, and the target user, who gets every document, are refused with their line.
	 *
	 * @throws InvalidSettingException for a line that is no such line, a user twice, an unknown user or the target user
	 */
	private function normalizeUserTags(string $value, string $targetUser): string {
		$lines = [];
		$seen = [];
		foreach (UserTags::parse($value) as $line) {
			$user = $this->userManager->get($line['user']);
			if ($user === null) {
				throw new InvalidSettingException('"Tags that a user may see", line %1$s: Nextcloud has no user with the ID %2$s.', [(string)$line['line'], $line['user']], 'user_tags');
			}
			$uid = $user->getUID();
			if (isset($seen[mb_strtolower($uid)])) {
				throw new InvalidSettingException('"Tags that a user may see", line %1$s: the user %2$s has a line already.', [(string)$line['line'], $uid], 'user_tags');
			}
			$seen[mb_strtolower($uid)] = true;
			if (mb_strtolower($uid) === mb_strtolower($targetUser)) {
				throw new InvalidSettingException('"Tags that a user may see", line %1$s: %2$s is the target user, who gets every document.', [(string)$line['line'], $uid], 'user_tags');
			}
			$list = UserTags::list($line);
			if ($list !== '') {
				$lines[] = $uid . ' = ' . $list;
			}
		}

		return implode("\n", $lines);
	}

	/**
	 * The users whose archives the tags of the settings filled: a run reaches them until their
	 * copies are gone, also once their line is, which a run of single ownership would not, as it
	 * reads the state of the target user and of the users with tags alone.
	 *
	 * @return list<string>
	 */
	public function tagArchives(): array {
		$value = $this->appConfig->getValueString(AppConstants::APP_ID, self::TAG_ARCHIVES_KEY, '', lazy: true);

		return array_values(array_filter(explode("\n", $value), static fn (string $user): bool => $user !== ''));
	}

	/**
	 * What uploads found in Paperless by the name of a folder, of a rule of Flow or of the tags for
	 * every import, by the list of UploadLists: each by its ID with the names that it had, the last
	 * one first, so that such a name goes on finding it once someone renamed it in Paperless
	 * (UploadNames).
	 *
	 * @return array<UploadLists::*, array<int, list<string>>>
	 * @psalm-suppress MixedAssignment the value of the config is checked before it is used
	 */
	public function uploadNames(): array {
		$kept = [];
		foreach (self::UPLOAD_KEYS as $key) {
			$kept[$key] = [];
			foreach ($this->storedList($key) as $id => $names) {
				$names = self::texts($names);
				if ($names !== []) {
					$kept[$key][(int)$id] = $names;
				}
			}
		}

		return $kept;
	}

	/** Keeps what the uploads of a run or of a round found. */
	public function keepUploadNames(UploadLists $lists): void {
		$before = $this->uploadNames();
		foreach ($lists->names as $key => $names) {
			if ($names->kept() !== ($before[$key] ?? [])) {
				$this->storeList($key, $names->kept());
			}
		}
	}

	/**
	 * The user of Nextcloud of each user of Paperless that has one, by the ID of the user of
	 * Paperless, with the name that this user had, as the last run of per-user ownership kept them,
	 * so that a user with a new name in Paperless keeps their archive (FollowedUsers).
	 *
	 * @return KnownUsers
	 * @psalm-suppress MixedAssignment the value of the config is checked before it is used
	 */
	public function knownUsers(): array {
		$known = [];
		foreach ($this->storedList(self::KNOWN_USERS_KEY) as $id => $entry) {
			$name = is_array($entry) ? ($entry['name'] ?? null) : null;
			$user = is_array($entry) ? ($entry['user'] ?? null) : null;
			if (is_string($name) && is_string($user)) {
				$known[(int)$id] = ['name' => $name, 'user' => $user];
			}
		}

		return $known;
	}

	/**
	 * Keeps the users of Paperless of a run with their users of Nextcloud, and gives the table the
	 * new names of the renamed ones, which the log says. When an administrator changed the table
	 * since the run read it as $userMap, the next run follows them with the new one.
	 */
	public function keepUsers(string $userMap, Owners $owners): void {
		$this->appConfig->clearCache();
		if ($this->appConfig->getValueString(AppConstants::APP_ID, 'user_map', '', lazy: true) !== $userMap) {
			return;
		}
		if ($owners->known !== $this->knownUsers()) {
			$this->storeList(self::KNOWN_USERS_KEY, $owners->known);
		}
		if ($owners->renamed === []) {
			return;
		}
		foreach ($owners->renamed as $rename) {
			$this->logger->warning('Paperless renamed the user {from} to {to}, so Paperless Sync names them by their new name in "Paperless users with another Nextcloud ID", and their documents go to {user} as before.', ['app' => AppConstants::APP_ID] + $rename);
		}
		$this->appConfig->setValueString(AppConstants::APP_ID, 'user_map', $owners->userMap, lazy: true);
	}

	/**
	 * A list that the app keeps beside its settings; a value that is none, such as one that someone
	 * changed by hand, counts as an empty one.
	 *
	 * @return array<array-key, mixed>
	 * @psalm-suppress MixedAssignment the value of the config is checked before it is used
	 */
	private function storedList(string $key): array {
		$stored = json_decode($this->appConfig->getValueString(AppConstants::APP_ID, $key, '{}', lazy: true), true);

		return is_array($stored) ? $stored : [];
	}

	/** @param array<array-key, mixed> $list */
	private function storeList(string $key, array $list): void {
		$this->appConfig->setValueString(AppConstants::APP_ID, $key, json_encode($list, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), lazy: true);
	}

	/** @return list<string> the texts of a stored list */
	private static function texts(mixed $values): array {
		return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
	}

	/**
	 * The tags of Paperless that the settings name, for each setting the names of each by its ID, as
	 * the last run or save that read them kept them, so that a renamed tag goes on doing what it did
	 * (FollowedTags). A value that is no such list, such as one that someone changed by hand, counts
	 * as none.
	 *
	 * @return Known
	 * @psalm-suppress MixedAssignment the value of the config is checked before it is used
	 */
	public function knownTags(): array {
		$stored = $this->storedList(self::KNOWN_TAGS_KEY);
		$known = [];
		foreach (FollowedTags::SETTINGS as $setting) {
			$known[$setting] = [];
			$tags = $stored[$setting] ?? null;
			foreach (is_array($tags) ? $tags : [] as $id => $names) {
				$names = self::texts($names);
				if ($names !== []) {
					$known[$setting][$id] = $names;
				}
			}
		}

		return $known;
	}

	/**
	 * Keeps the tags as Paperless has them now, and gives the settings the new names of the renamed
	 * ones, which the log says. An administrator may have saved the settings since $followed read
	 * them, so they are read anew, and only the names of the renamed tags change.
	 */
	public function keepTags(FollowedTags $followed): void {
		$this->storeKnownTags($followed->known);
		$renamed = array_filter($followed->renamed, static fn (array $rename): bool => $rename['named']);
		if ($renamed === []) {
			return;
		}
		foreach ($renamed as $rename) {
			$this->logger->warning('Paperless renamed the tag {from} to {to}, so Paperless Sync names it by its new name in its setting {setting}, which works as before.', [
				'app' => AppConstants::APP_ID,
				'from' => $rename['from'],
				'to' => $rename['to'],
				'setting' => $rename['setting'],
			]);
		}
		$this->appConfig->clearCache();
		foreach (FollowedTags::SETTINGS as $setting) {
			$value = $this->appConfig->getValueString(AppConstants::APP_ID, $setting, '', lazy: true);
			$renamed = FollowedTags::rename($setting, $value, $followed->renamed);
			if ($renamed !== $value) {
				$this->appConfig->setValueString(AppConstants::APP_ID, $setting, $renamed, lazy: true);
			}
		}
	}

	/**
	 * The custom fields of Paperless that the path template names, the names of each by its ID, as
	 * the last run kept them, so that a renamed field stays in the template (FollowedFields). A value
	 * that is no such list, such as one that someone changed by hand, counts as none.
	 *
	 * @return KnownFields
	 */
	public function knownFields(): array {
		return array_filter(array_map(self::texts(...), $this->storedList(self::KNOWN_FIELDS_KEY)), static fn (array $names): bool => $names !== []);
	}

	/**
	 * Keeps the custom fields as Paperless has them now, and gives the path template the new names of
	 * the renamed ones, which the log says. An administrator may have saved the settings since
	 * $followed read them, so the template is read anew, and only the names of the renamed fields
	 * change.
	 */
	public function keepFields(FollowedFields $followed): void {
		$this->storeKnownFields($followed->known);
		if ($followed->renamed === []) {
			return;
		}
		foreach ($followed->renamed as $from => $to) {
			$this->logger->warning('Paperless renamed the custom field {from} to {to}, so Paperless Sync names it by its new name in the archive path template, and the files stay where they are.', ['app' => AppConstants::APP_ID, 'from' => $from, 'to' => $to]);
		}
		$this->appConfig->clearCache();
		$template = $this->appConfig->getValueString(AppConstants::APP_ID, 'path_template', '', lazy: true);
		$renamed = $this->pathTemplate->renameCustomFields($template, $followed->renamed);
		if ($renamed !== $template) {
			$this->appConfig->setValueString(AppConstants::APP_ID, 'path_template', $renamed, lazy: true);
		}
	}

	/**
	 * The saved view of the settings as the last run or save knew it: its ID, its name, by which the
	 * page and the messages name it, and whether the connection to Paperless changed since, so that
	 * the ID may be that of another view (MirroredView). A value that is no such view, such as one
	 * that someone changed by hand, counts as none.
	 *
	 * @return KnownView|null
	 * @psalm-suppress MixedAssignment the value of the config is checked before it is used
	 */
	public function knownView(): ?array {
		$stored = $this->storedList(self::KNOWN_VIEW_KEY);
		$id = $stored['id'] ?? null;
		$name = $stored['name'] ?? null;

		return is_int($id) && $id > 0 && is_string($name) ? ['id' => $id, 'name' => $name, 'other' => ($stored['other'] ?? null) === true] : null;
	}

	/** Keeps the saved view as a run read it, unless an administrator chose another one meanwhile; the log says a new name. */
	public function keepView(SavedView $view): void {
		$known = $this->knownView();
		$this->appConfig->clearCache();
		if ($this->appConfig->getValueInt(AppConstants::APP_ID, 'saved_view', 0, lazy: true) !== $view->id) {
			return;
		}
		if ($known !== null && $known['id'] === $view->id && !in_array($known['name'], ['', $view->name], true)) {
			$this->logger->warning('Paperless renamed the saved view {from} to {to}, whose documents the archive of Paperless Sync mirrors as before.', ['app' => AppConstants::APP_ID, 'from' => $known['name'], 'to' => $view->name]);
		}
		$this->storeKnownView(['id' => $view->id, 'name' => $view->name, 'other' => false]);
	}

	/** @param KnownView|null $view */
	private function storeKnownView(?array $view): void {
		if ($view === null) {
			$this->appConfig->deleteKey(AppConstants::APP_ID, self::KNOWN_VIEW_KEY);
		} elseif ($view !== $this->knownView()) {
			$this->storeList(self::KNOWN_VIEW_KEY, $view);
		}
	}

	/**
	 * The saved views that the lines of "Tags that a user may see" name, by their IDs, each as
	 * knownView() has that of the archive.
	 *
	 * @return array<int, KnownView>
	 * @psalm-suppress MixedAssignment the value of the config is checked before it is used
	 */
	public function knownUserViews(): array {
		$known = [];
		foreach ($this->storedList(self::KNOWN_USER_VIEWS_KEY) as $id => $view) {
			$view = is_array($view) ? $view : [];
			$name = $view['name'] ?? null;
			if (is_int($id) && $id > 0 && is_string($name)) {
				$known[$id] = ['id' => $id, 'name' => $name, 'other' => ($view['other'] ?? null) === true];
			}
		}

		return $known;
	}

	/**
	 * Keeps the saved views of users as a run read them. One that the run couldn't follow stays as the
	 * app knew it, and one that no line names any more goes.
	 *
	 * @param array<int, SavedView> $views
	 */
	public function keepUserViews(array $views): void {
		$kept = array_map(static fn (SavedView $view): array => ['id' => $view->id, 'name' => $view->name, 'other' => false], $views) + $this->knownUserViews();
		if ($kept !== []) {
			// An administrator may have saved other lines since the run read them.
			$this->appConfig->clearCache();
			$this->storeKnownUserViews(array_intersect_key($kept, array_flip(UserTags::of($this->settings())->views())));
		}
	}

	/** @param array<int, KnownView> $views */
	private function storeKnownUserViews(array $views): void {
		ksort($views);
		if ($views === []) {
			$this->appConfig->deleteKey(AppConstants::APP_ID, self::KNOWN_USER_VIEWS_KEY);
		} elseif ($views !== $this->knownUserViews()) {
			$this->storeList(self::KNOWN_USER_VIEWS_KEY, $views);
		}
	}

	/** @param KnownFields $known */
	private function storeKnownFields(array $known): void {
		if ($known !== $this->knownFields()) {
			$this->storeList(self::KNOWN_FIELDS_KEY, $known);
		}
	}

	/** @param Known $known */
	private function storeKnownTags(array $known): void {
		if ($known !== $this->knownTags()) {
			$this->storeList(self::KNOWN_TAGS_KEY, $known);
		}
	}

	/** @param list<string> $users the users whose archives the tags filled */
	public function keepTagArchives(array $users): void {
		$this->appConfig->setValueString(AppConstants::APP_ID, self::TAG_ARCHIVES_KEY, implode("\n", $users), lazy: true);
	}

	/**
	 * Forgets a user whom Nextcloud deleted, so that a new account with the same ID gets nothing of
	 * theirs: their line of "Tags that a user may see", the lines of "Paperless users with another
	 * Nextcloud ID" that name them, their archive of the tags, whose files went with them, and
	 * whose user of Paperless they had. The
	 * settings then are as a save would accept them, which refuses a line of a user that doesn't
	 * exist; every other line stays as it is. The target user stays, as a save keeps it too: the
	 * runs fail without them, and NotificationPublisher::targetUserDeleted() tells the
	 * administrators.
	 *
	 * @return list<string> the keys of the settings that changed
	 */
	public function forgetUser(string $userId): array {
		$changed = [];
		foreach (['user_tags', 'user_map', self::TAG_ARCHIVES_KEY] as $key) {
			$lines = explode("\n", $this->appConfig->getValueString(AppConstants::APP_ID, $key, '', lazy: true));
			$kept = array_filter($lines, static fn (string $line): bool => mb_strtolower(self::userOfLine($key, $line)) !== mb_strtolower($userId));
			if (count($kept) !== count($lines)) {
				$this->appConfig->setValueString(AppConstants::APP_ID, $key, implode("\n", $kept), lazy: true);
				$changed[] = $key;
			}
		}
		$known = $this->knownUsers();
		$others = array_filter($known, static fn (array $entry): bool => mb_strtolower($entry['user']) !== mb_strtolower($userId));
		if ($others !== $known) {
			$this->storeList(self::KNOWN_USERS_KEY, $others);
		}

		return $changed;
	}

	/** The user of Nextcloud whom a line of the setting $key names, or '' for a line that names none. */
	private static function userOfLine(string $key, string $line): string {
		return match ($key) {
			'user_tags' => UserTags::parse($line, false)[0]['user'] ?? '',
			'user_map' => OwnerMapping::parse($line, false)[0]['nextcloud'] ?? '',
			default => trim($line),
		};
	}

	/** The value when it is from $minimum to $maximum, or else null. */
	private static function within(int $value, int $minimum, int $maximum): ?int {
		return $value >= $minimum && $value <= $maximum ? $value : null;
	}

	/**
	 * A setting from a request as text: a number as its digits, a list or an object as nothing,
	 * which takes the default name then.
	 */
	private static function scalarString(mixed $value): string {
		return is_scalar($value) ? (string)$value : '';
	}

	private function storageKey(string $key): string {
		return $key === 'enabled' ? 'sync_enabled' : $key;
	}

	/** @param array<string, mixed> $values */
	private function fromValues(array $values, bool $tokenConfigured): SyncConfig {
		return new SyncConfig(
			(string)$values['paperless_url'], $tokenConfigured, (bool)$values['enabled'], (string)$values['target_user'],
			(string)$values['base_path'], (string)$values['archive_folder'], (string)$values['inbox_folder'],
			(string)$values['error_folder'], (string)$values['deleted_folder'], (string)$values['path_template'],
			(bool)$values['export_enabled'], (bool)$values['inbox_enabled'], (bool)$values['prefer_archive'],
			(bool)$values['skip_inbox'], (string)$values['excluded_tags'], (int)$values['sync_interval_minutes'],
			(int)$values['batch_size'], (string)$values['trash_mode'], (bool)$values['permanent_delete'],
			(bool)$values['allow_direct_delete'], (int)$values['missing_grace_runs'], (bool)$values['prune_empty_folders'],
			(bool)$values['delete_inbox_after_success'], (bool)$values['recursive_inbox'], (string)$values['conflict_mode'],
			(string)$values['empty_correspondent'], (string)$values['empty_document_type'], (string)$values['empty_date'],
			(string)$values['untitled'], (bool)$values['paperless_local_network'], (bool)$values['inbox_folder_tags'],
			(string)$values['inbox_tags'], (bool)$values['inbox_create_tags'], (bool)$values['webhook_immediate'],
			(bool)$values['write_metadata'], (string)$values['send_group'], (string)$values['included_tags'],
			(bool)$values['nextcloud_tags'], (string)$values['ownership'], (string)$values['user_map'],
			(string)$values['user_group'], (bool)$values['follow_storage_paths'], (string)$values['user_tags'],
			(string)$values['paperless_public_url'], (string)$values['upload_owner'], (int)$values['saved_view'],
		);
	}
}
