<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\SetupChecks;

use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\StatusService;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Says under Administration → Overview and on the settings page whether the mirror works, from
 * the health that StatusService keeps: an error when the last run failed, a warning when it
 * completed with errors or when no run succeeded for longer than StatusService::staleAfter(), and
 * a note with the way to the settings while the app is installed but not set up, and a warning
 * when its stored token can't be read.
 */
final class SyncHealth implements ISetupCheck {
	/**
	 * The most characters of the error that the result names: enough for every advice of the app in
	 * each of its languages, while the answer of a server may be far longer.
	 */
	private const ERROR_LIMIT = 500;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private StatusService $status,
		private ConfigService $configService,
		private IL10N $l10n,
		private IDateTimeFormatter $dateTimeFormatter,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return $this->l10n->t('Paperless Sync');
	}

	public function run(): SetupResult {
		// A token that the credentials store can't decrypt counts as none, and the settings say so
		// with this warning on top, instead of leading through the first steps again.
		if ($this->configService->tokenUnreadable()) {
			return SetupResult::warning(
				$this->l10n->t('Paperless Sync cannot read its stored API token of Paperless, as after a restore or a move of Nextcloud with another secret. Enter the token again in its settings, and create a new secret for the webhook if it had one.'),
				$this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => AppConstants::APP_ID]),
			);
		}
		$config = $this->configService->settings();
		$health = $this->status->health($config);
		$failures = $this->status->failures();
		$message = $this->status->lastFailure()?->translated($this->l10n) ?? $failures['error'];
		if (mb_strlen($message) > self::ERROR_LIMIT) {
			$message = mb_substr($message, 0, self::ERROR_LIMIT - 1) . '…';
		}
		// The error is a value of its own in the sentence of the result, as Nextcloud wants it for a
		// text that comes from elsewhere, so that the overview shows it as it is written.
		$error = ['error' => ['type' => 'highlight', 'id' => 'error', 'name' => $message]];
		// Each result links to its fix: the table of the messages, or why no run starts.
		$language = $this->l10n->getLanguageCode();
		$fixes = AppConstants::troubleshooting($language, 'messages-and-their-fixes');
		$lastSuccess = $this->status->get()['lastSuccess'];

		return match ($health) {
			'unconfigured' => SetupResult::info(
				$this->l10n->t('Paperless Sync is installed but not set up yet. Its settings lead through the first steps.'),
				$this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => AppConstants::APP_ID]),
			),
			'off' => SetupResult::success($this->l10n->t('Scheduled runs of Paperless Sync are off.')),
			'waiting' => SetupResult::info($this->l10n->t('Paperless Sync has not completed a run yet; the next background job starts one.')),
			'failed' => SetupResult::error(
				$this->l10n->n('The last run of Paperless Sync failed: %s', 'The last %n runs of Paperless Sync failed, the last one with: %s', $failures['runs'], ['{error}']),
				$fixes,
				$error,
			),
			'errors' => SetupResult::warning(
				$this->l10n->n('The last run of Paperless Sync completed with errors: %s', 'The last %n runs of Paperless Sync completed with errors, the last one with: %s', $failures['runs'], ['{error}']),
				$fixes,
				$error,
			),
			'stale' => SetupResult::warning(
				$this->l10n->t('The last successful run of Paperless Sync was %s. Check that the background jobs of Nextcloud run.', [$this->dateTimeFormatter->formatTimeSpan($lastSuccess)]),
				AppConstants::troubleshooting($language, 'no-run-starts'),
			),
			'ok' => SetupResult::success($this->l10n->t('The last run of Paperless Sync succeeded %s.', [$this->dateTimeFormatter->formatTimeSpan($lastSuccess)])),
		};
	}
}
