<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var array{config: \OCA\PaperlessSync\Model\SyncConfig, status: array<string, mixed>, saveUrl: string, testUrl: string, accountUrl: string, resetUrl: string, runUrl: string, statusUrl: string, forgetUrl: string, documentUrl: string, previewUrl: string, filesUrl: string, tagsUrl: string, usersUrl: string, groupsUrl: string, tagSharesUrl: string, webhookStateUrl: string, webhook: array{configured: bool, created: int, url: string, lastCall: array{at: int, document: int, result: string, message: string}|null}, healthTokenUrl: string, healthToken: array{configured: bool, created: int, url: string}, health: list<array{check: 'runs'|'background-jobs', severity: string, description: string}>, setup: array{complete: bool, steps: list<array{id: string, state: 'done'|'next'|'todo'}>, estimate: string}} $_
 */

use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Service\AccountSetup;
use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\PathTemplateService;
use OCP\Util;

script('paperless_sync', 'settings');
style('paperless_sync', 'settings');

$config = $_['config'];
$status = $_['status'];
// The webhook of the workflows of Paperless, without its secret, which only its creation shows.
$webhook = $_['webhook'];
// The health check of a monitor, without its token, which only its creation shows.
$healthToken = $_['healthToken'];
// The warnings and errors of the setup checks of Administration → Overview, as they were when the
// page loaded, which it shows on top; js/settings.js hides that of the runs once one succeeded.
$health = $_['health'];
// The getting-started checklist (GettingStarted), which shows until the first successful run, and
// for each step its title, what it asks for and the button that leads to it; js/settings.js
// updates the states with every status and has the same labels of the states.
$setup = $_['setup'];
$setupStates = [
	'done' => $l->t('Done'),
	'next' => $l->t('Next'),
	'todo' => $l->t('To do'),
];
$setupSteps = [
	'connect' => [$l->t('Connect to Paperless'), $l->t('Enter the URL of Paperless and, in the group below it, the target user who gets the files. Then create an account for the app in Paperless, or enter the API token of an account of its own and save. The step is done when no line of the connection checklist fails.'), $l->t('Go to the connection')],
	'owner' => [$l->t('Choose who gets the documents'), $l->t('The target user of Nextcloud gets the archive, or with per-user ownership each user gets the documents that they own in Paperless.'), $l->t('Go to the target user')],
	'dry-run' => [$l->t('Try a dry-run'), $l->t('A dry-run lists in its report every change that a run would make, without changing a file. Read it before you go on.'), $l->t('Go to the dry-run')],
	'schedule' => [$l->t('Turn on scheduled synchronization'), $l->t('Turn it on and save: the background jobs of Nextcloud then synchronize at the interval of the schedule.'), $l->t('Go to the schedule')],
	'first-run' => [$l->t('Wait for the first run'), $setup['estimate'], $l->t('Go to the status')],
];
// The state of the last run as StatusService stores it, and its label; js/settings.js has the same.
$state = (string)($status['state'] ?? 'never-run');
$stateLabels = [
	'never-run' => $l->t('Never run'),
	'queued' => $l->t('Queued'),
	'stalled' => $l->t('Not started'),
	'running' => $l->t('Running'),
	'dry-run-running' => $l->t('Dry-run running'),
	'completed' => $l->t('Completed'),
	'dry-run-completed' => $l->t('Dry-run completed'),
	'completed-with-errors' => $l->t('Completed with errors'),
	'failed' => $l->t('Failed'),
	'interrupted' => $l->t('Interrupted'),
];
// A link from a section to its part of the guide, in German for an administrator who reads
// German, which names the section for screen readers.
$help = static function (string $anchor, string $section) use ($l): void {
	print_unescaped(sprintf(
		'<a class="paperless-sync-help" href="%s" target="_blank" rel="noreferrer noopener" aria-label="%s">%s</a>',
		Util::sanitizeHTML(AppConstants::guide($l->getLanguageCode(), $anchor)),
		Util::sanitizeHTML($l->t('Help on %s', [$section])),
		Util::sanitizeHTML($l->t('Help')),
	));
};
// A list of tags of Paperless, which js/settings.js shows as a chip for each name, with a field
// that offers the tags of Paperless and takes any name that is typed, also of a tag that Paperless
// doesn't have yet. The setting itself is the hidden input, with the names separated by commas, as
// the server stores them. $id starts the IDs of its elements, $hint tells how to fill it, and
// $more, such as a link to the guide, follows the hint.
$tagPicker = static function (string $setting, string $value, string $id, string $label, string $listLabel, string $hint, ?Closure $more = null) use ($l): void {
	?>
	<div class="paperless-sync-field paperless-sync-field--wide paperless-sync-tags" data-tag-picker="<?php p($setting); ?>">
		<label for="<?php p($id); ?>-input"><?php p($label); ?></label>
		<input data-setting="<?php p($setting); ?>" type="hidden" value="<?php p($value); ?>">
		<ul id="<?php p($id); ?>-list" class="paperless-sync-chips" aria-label="<?php p($listLabel); ?>" hidden></ul>
		<div class="paperless-sync-combobox">
			<input id="<?php p($id); ?>-input" type="text" placeholder="<?php p($l->t('Add a tag')); ?>" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?php p($id); ?>-options" aria-describedby="<?php p($id); ?>-hint <?php p($id); ?>-status" autocomplete="off" spellcheck="false">
			<ul id="<?php p($id); ?>-options" class="paperless-sync-options" role="listbox" aria-label="<?php p($l->t('Tags of Paperless')); ?>" hidden></ul>
		</div>
		<p id="<?php p($id); ?>-hint" class="settings-hint"><?php p($hint); ?><?php if ($more !== null) { ?> <?php $more(); ?><?php } ?></p>
		<p id="<?php p($id); ?>-status" class="paperless-sync-field-hint" aria-live="polite"></p>
		<span id="<?php p($id); ?>-announcement" class="paperless-sync-visually-hidden" aria-live="polite"></span>
	</div>
	<?php
};
// The variables that a layout of folders mostly takes, before the fold with all others.
$commonVariables = ['correspondent', 'document_type', 'created_year', 'created', 'title', 'owner_username', 'id'];
$variableButton = static function (string $variable) use ($l): void {
	?>
	<button type="button" class="paperless-sync-code" data-variable="<?php p($variable); ?>" aria-label="<?php p($l->t('Insert %s', ['{{ ' . $variable . ' }}'])); ?>"><?php p($variable); ?></button>
	<?php
};
// A group of settings by what people want to do, folded away behind its title and what it is set
// to, which js/settings.js writes, so that one screen shows what the app does. A link to a setting,
// the search of the browser and an error open the group of theirs. $icon holds the shapes of an
// icon of 24 by 24, drawn for this page.
$group = static function (string $id, string $icon, string $title, bool $open = false): void {
	?>
		<details id="paperless-sync-group-<?php p($id); ?>" class="paperless-sync-group" data-group="<?php p($id); ?>" <?php if ($open) {
			print_unescaped('open');
		} ?>>
			<summary>
				<svg class="paperless-sync-group-icon" viewBox="0 0 24 24" aria-hidden="true"><?php print_unescaped($icon); ?></svg>
				<span class="paperless-sync-group-text">
					<h3><?php p($title); ?></h3>
					<span class="paperless-sync-group-summary" data-summary></span>
				</span>
				<span class="paperless-sync-group-changed" data-changed hidden></span>
			</summary>
			<div class="paperless-sync-group-body">
	<?php
};
$groupEnd = static function (): void {
	?>
			</div>
		</details>
	<?php
};
// A run waits for its background job or runs.
$active = $state === 'queued' || str_ends_with($state, 'running');
?>

<div
	id="paperless-sync-settings"
	class="section paperless-sync-settings"
	data-save-url="<?php p($_['saveUrl']); ?>"
	data-test-url="<?php p($_['testUrl']); ?>"
	data-account-url="<?php p($_['accountUrl']); ?>"
	data-reset-url="<?php p($_['resetUrl']); ?>"
	data-run-url="<?php p($_['runUrl']); ?>"
	data-status-url="<?php p($_['statusUrl']); ?>"
	data-forget-url="<?php p($_['forgetUrl']); ?>"
	data-document-url="<?php p($_['documentUrl']); ?>"
	data-preview-url="<?php p($_['previewUrl']); ?>"
	data-files-url="<?php p($_['filesUrl']); ?>"
	data-tags-url="<?php p($_['tagsUrl']); ?>"
	data-views-url="<?php p($_['viewsUrl']); ?>"
	data-users-url="<?php p($_['usersUrl']); ?>"
	data-groups-url="<?php p($_['groupsUrl']); ?>"
	data-tag-shares-url="<?php p($_['tagSharesUrl']); ?>"
	data-webhook-url="<?php p($_['webhookStateUrl']); ?>"
	data-health-token-url="<?php p($_['healthTokenUrl']); ?>">
	<div class="paperless-sync-hero">
		<img src="<?php p(image_path('paperless_sync', 'app.svg')); ?>" alt="" width="44" height="44">
		<div>
			<h2><?php p($l->t('Paperless Sync')); ?></h2>
			<p><?php p($l->t('Keep Paperless as your authoritative archive and make finalized documents available through Nextcloud Files.')); ?></p>
		</div>
		<button id="paperless-sync-getting-started-show" class="paperless-sync-getting-started-show" type="button" aria-controls="paperless-sync-getting-started" <?php if (!$setup['complete']) {
			print_unescaped('hidden');
		} ?>><?php p($l->t('Show getting started')); ?></button>
	</div>

	<section id="paperless-sync-getting-started" class="paperless-sync-getting-started" aria-labelledby="paperless-sync-getting-started-title" <?php if ($setup['complete']) {
		print_unescaped('hidden');
	} ?>>
		<div class="paperless-sync-getting-started-heading">
			<h3 id="paperless-sync-getting-started-title" tabindex="-1"><?php p($l->t('Getting started')); ?></h3>
			<button id="paperless-sync-getting-started-hide" type="button" aria-controls="paperless-sync-getting-started"><?php p($l->t('Hide getting started')); ?></button>
		</div>
		<p class="settings-hint"><?php p($l->t('Five steps lead to the first run in a safe order, and each shows when it is done. The list hides once the first run has succeeded.')); ?> <?php $help('getting-started-in-the-settings', $l->t('Getting started')); ?></p>
		<ol id="paperless-sync-getting-started-steps" class="paperless-sync-getting-started-steps">
			<?php foreach ($setup['steps'] as $index => $step) {
				[$title, $hint, $button] = $setupSteps[$step['id']]; ?>
			<li class="paperless-sync-getting-started-step" data-step="<?php p($step['id']); ?>" data-state="<?php p($step['state']); ?>" <?php if ($step['state'] === 'next') {
				print_unescaped('aria-current="step"');
			} ?>>
				<span class="paperless-sync-getting-started-marker" aria-hidden="true"><?php p((string)($index + 1)); ?></span>
				<div class="paperless-sync-getting-started-text">
					<span class="paperless-sync-getting-started-title">
						<strong id="paperless-sync-getting-started-<?php p($step['id']); ?>"><?php p($title); ?></strong>
						<span class="paperless-sync-getting-started-state"><?php p($setupStates[$step['state']]); ?></span>
					</span>
					<span class="paperless-sync-getting-started-hint" <?php if ($step['id'] === 'first-run') {
						print_unescaped('id="paperless-sync-getting-started-estimate"');
					} ?>><?php p($hint); ?></span>
				</div>
				<button type="button" data-step-target="<?php p($step['id']); ?>" aria-describedby="paperless-sync-getting-started-<?php p($step['id']); ?>"><?php p($button); ?></button>
			</li>
			<?php } ?>
		</ol>
		<p id="paperless-sync-getting-started-complete" class="paperless-sync-getting-started-complete" <?php if (!$setup['complete']) {
			print_unescaped('hidden');
		} ?>><?php p($l->t('Paperless Sync is set up: the first run succeeded. Every later run changes only what changed in Paperless.')); ?></p>
		<span id="paperless-sync-getting-started-announcement" class="paperless-sync-visually-hidden" aria-live="polite"></span>
	</section>

	<div id="paperless-sync-status" class="paperless-sync-status" role="region" tabindex="-1" aria-label="<?php p($l->t('Synchronization status')); ?>">
		<div class="paperless-sync-status-card">
			<div class="paperless-sync-status-main">
				<span class="paperless-sync-status-sign" aria-hidden="true"></span>
				<div>
					<span class="paperless-sync-status-label"><?php p($l->t('Synchronization status')); ?></span>
					<span class="paperless-sync-status-value">
						<span id="paperless-sync-running" class="paperless-sync-spinner icon-loading-small" <?php if (!$active) {
							print_unescaped('hidden');
						} ?>></span>
						<strong id="paperless-sync-last-state" data-state="<?php p($state); ?>" aria-live="polite"><?php p($stateLabels[$state] ?? $state); ?></strong>
					</span>
					<span id="paperless-sync-progress" class="paperless-sync-status-label" hidden></span>
				</div>
			</div>
			<div>
				<span class="paperless-sync-status-label"><?php p($l->t('Last finished')); ?></span>
				<strong id="paperless-sync-last-ended">—</strong>
			</div>
			<div>
				<span class="paperless-sync-status-label"><?php p($l->t('Last successful run')); ?></span>
				<strong id="paperless-sync-last-success">—</strong>
			</div>
			<div>
				<span class="paperless-sync-status-label"><?php p($l->t('Next scheduled run')); ?></span>
				<strong id="paperless-sync-next-run">—</strong>
			</div>
			<button id="paperless-sync-refresh-status" type="button"><?php p($l->t('Refresh')); ?></button>
		</div>
		<div id="paperless-sync-errors" class="paperless-sync-errors" role="alert" hidden>
			<h3 id="paperless-sync-errors-title"></h3>
			<ul id="paperless-sync-errors-list"></ul>
			<p class="paperless-sync-errors-help"><button id="paperless-sync-errors-setting" type="button" hidden><?php p($l->t('Go to the setting')); ?></button> <a href="<?php p(AppConstants::troubleshooting($l->getLanguageCode(), 'messages-and-their-fixes')); ?>" target="_blank" rel="noreferrer noopener"><?php p($l->t('Messages and their fixes')); ?></a></p>
		</div>
	</div>

	<!-- The errors of the last run above say what the warning about the runs says, and more: it waits hidden until they go, as after a dry-run. -->
	<?php foreach ($health as $result) { ?>
	<p class="paperless-sync-health paperless-sync-health--<?php p($result['severity']); ?>" data-health="<?php p($result['check']); ?>" role="<?php p($result['severity'] === 'error' ? 'alert' : 'status'); ?>" <?php if ($result['check'] === 'runs' && in_array($state, ['failed', 'completed-with-errors'], true)) {
		print_unescaped('hidden');
	} ?>>
		<strong><?php p($result['severity'] === 'error' ? $l->t('Error') : $l->t('Warning')); ?>:</strong>
		<?php p($result['description']); ?>
		<?php $help('being-notified', $l->t('Being notified')); ?>
	</p>
	<?php } ?>

	<details id="paperless-sync-report" class="paperless-sync-group paperless-sync-report" hidden>
		<summary>
			<svg class="paperless-sync-group-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 6h14M5 12h14M5 18h9"/></svg>
			<span class="paperless-sync-group-text">
				<h3 id="paperless-sync-report-title"><?php p($l->t('Run report')); ?></h3>
				<span class="paperless-sync-group-summary"><span id="paperless-sync-report-meta"></span><span id="paperless-sync-report-brief" class="paperless-sync-report-brief"></span></span>
			</span>
		</summary>
		<div class="paperless-sync-group-body">
			<div id="paperless-sync-report-summary" class="paperless-sync-report-summary"></div>
			<p id="paperless-sync-report-rest" class="paperless-sync-report-rest" hidden></p>
			<div id="paperless-sync-report-users" class="paperless-sync-report-users" hidden>
				<h4 id="paperless-sync-report-users-title"><?php p($l->t('By user')); ?></h4>
				<ul id="paperless-sync-report-users-list" aria-labelledby="paperless-sync-report-users-title"></ul>
			</div>
			<div id="paperless-sync-report-filters" class="paperless-sync-report-filters" role="group" aria-label="<?php p($l->t('Show changes of one kind')); ?>" hidden></div>
			<div id="paperless-sync-report-actions" class="paperless-sync-report-list" tabindex="0" role="region" aria-label="<?php p($l->t('File changes of the run')); ?>">
				<ul id="paperless-sync-report-entries"></ul>
			</div>
			<p id="paperless-sync-report-omitted" class="paperless-sync-report-omitted" hidden></p>
			<div class="paperless-sync-report-buttons"><button id="paperless-sync-report-copy" type="button"><?php p($l->t('Copy report')); ?></button></div>
		</div>
	</details>

	<details id="paperless-sync-lookup" class="paperless-sync-group">
		<summary>
			<svg class="paperless-sync-group-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6"/><path d="M15 15l5 5"/></svg>
			<span class="paperless-sync-group-text">
				<h3><?php p($l->t('Look up a document')); ?></h3>
				<span class="paperless-sync-group-summary"><?php p($l->t('Does someone miss a document in Nextcloud?')); ?></span>
			</span>
		</summary>
		<div class="paperless-sync-group-body">
			<form id="paperless-sync-lookup-form">
				<p class="settings-hint" id="paperless-sync-lookup-hint"><?php p($l->t('See where its copies are, what the next run does with it, or which setting keeps it out. The ID stands in the address of the document in Paperless and in the name of each copy, such as [P123].')); ?> <?php $help('look-up-a-document', $l->t('Look up a document')); ?></p>
				<div class="paperless-sync-lookup-row">
					<label class="paperless-sync-field"><span><?php p($l->t('ID of the document in Paperless, or its address there')); ?></span><input id="paperless-sync-lookup-id" type="text" inputmode="text" placeholder="123" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="paperless-sync-lookup-hint" required></label>
					<button id="paperless-sync-lookup-start" type="submit"><?php p($l->t('Look up')); ?></button>
				</div>
			</form>
			<div id="paperless-sync-lookup-result" class="paperless-sync-checks" role="status" hidden></div>
		</div>
	</details>

	<div class="paperless-sync-settings-heading">
		<h3 id="paperless-sync-settings-title"><?php p($l->t('Settings')); ?></h3>
		<button id="paperless-sync-open-all" class="paperless-sync-text-button" type="button" aria-controls="paperless-sync-form"><?php p($l->t('Show every setting')); ?></button>
	</div>
	<form id="paperless-sync-form" aria-labelledby="paperless-sync-settings-title">
		<?php $group('connection', '<path d="M9 15l6-6M10.5 6.5l1.8-1.8a4.2 4.2 0 0 1 6 6l-1.8 1.8M13.5 17.5l-1.8 1.8a4.2 4.2 0 0 1-6-6l1.8-1.8"/>', $l->t('Connection to Paperless'), $config->paperlessUrl === '' || !$config->tokenConfigured); ?>
				<div class="paperless-sync-grid">
					<label class="paperless-sync-field paperless-sync-field--wide">
						<span><?php p($l->t('Paperless URL')); ?></span>
						<input id="paperless-sync-paperless-url" data-setting="paperless_url" type="url" value="<?php p($config->paperlessUrl); ?>" placeholder="https://paperless.example.com" aria-describedby="paperless-sync-paperless-url-note" required>
						<span id="paperless-sync-paperless-url-note" class="paperless-sync-field-hint" aria-live="polite"></span>
					</label>
				</div>
				<div class="paperless-sync-switches">
					<label><input data-setting="paperless_local_network" type="checkbox" aria-describedby="paperless-sync-local-network-hint" <?php if ($config->paperlessLocalNetwork) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Paperless runs in my local network')); ?></span></label>
				</div>
				<p id="paperless-sync-local-network-hint" class="settings-hint"><?php p($l->t('Nextcloud blocks addresses of your network, such as http://paperless:8000 or http://192.168.1.20:8000. This allows them for the requests of this app alone; turn it on only for a Paperless that you trust.')); ?> <?php $help('paperless-in-your-local-network', $l->t('Paperless runs in my local network')); ?></p>
				<div class="paperless-sync-grid">
					<label class="paperless-sync-field paperless-sync-field--wide">
						<span><?php p($l->t('Paperless API token')); ?></span>
						<input id="paperless-sync-token" type="password" autocomplete="new-password" aria-describedby="paperless-sync-token-hint" placeholder="<?php p($config->tokenConfigured ? $l->t('Configured — leave blank to keep it') : $l->t('Required')); ?>"<?php if (!$config->tokenConfigured) { ?> required<?php } ?>>
					</label>
				</div>
				<p id="paperless-sync-token-hint" class="settings-hint"><?php p($l->t('Use the token of a dedicated Paperless account, which the app can create below. It is stored server-side and is never returned to the browser.')); ?> <?php $help('paperless-connection', $l->t('Connection to Paperless')); ?></p>
				<!-- The setup of the account of the app in Paperless, with the token of a superuser, which is never stored. Its fields are no settings: they have no data-setting. -->
				<details id="paperless-sync-account" class="paperless-sync-more">
					<summary><?php p($l->t('Create an account for the app in Paperless')); ?></summary>
					<p class="settings-hint" id="paperless-sync-account-hint"><?php p($l->t('Enter the API token of a superuser once: the app creates a user with only the permissions that these settings need, and saves its token. Yours is neither stored nor logged.')); ?> <?php $help('the-account-of-the-app', $l->t('The account of the app')); ?></p>
					<div class="paperless-sync-grid">
						<label class="paperless-sync-field">
							<span><?php p($l->t('API token of a Paperless superuser')); ?></span>
							<input id="paperless-sync-account-token" type="password" autocomplete="new-password" aria-describedby="paperless-sync-account-hint" autocapitalize="none" spellcheck="false">
						</label>
						<label class="paperless-sync-field">
							<span><?php p($l->t('Username of the account')); ?></span>
							<input id="paperless-sync-account-username" type="text" value="<?php p(AccountSetup::USERNAME); ?>" maxlength="150" autocomplete="off" autocapitalize="none" spellcheck="false">
						</label>
					</div>
					<div class="paperless-sync-account-actions">
						<button id="paperless-sync-account-create" type="button" aria-describedby="paperless-sync-account-next"><?php p($l->t('Create the account and save')); ?></button>
						<p class="settings-hint" id="paperless-sync-account-next"><?php p($l->t('Then give the account access to the documents to mirror, best as their owner, as the checklist says.')); ?></p>
					</div>
				</details>
				<!-- The address that a browser opens for the links to Paperless, when the server reaches Paperless at another one. -->
				<details id="paperless-sync-public-url" class="paperless-sync-more" <?php if ($config->paperlessPublicUrl !== '') {
					print_unescaped('open');
				} ?>>
					<summary><?php p($l->t('Address of Paperless in the browser')); ?></summary>
					<div class="paperless-sync-grid">
						<label class="paperless-sync-field paperless-sync-field--wide">
							<span><?php p($l->t('Address of Paperless in the browser')); ?></span>
							<input id="paperless-sync-paperless-public-url" data-setting="paperless_public_url" type="url" value="<?php p($config->paperlessPublicUrl); ?>" placeholder="<?php p($l->t('The Paperless URL')); ?>" aria-describedby="paperless-sync-paperless-public-url-note paperless-sync-public-url-hint" autocapitalize="none" spellcheck="false">
							<span id="paperless-sync-paperless-public-url-note" class="paperless-sync-field-hint" aria-live="polite"></span>
						</label>
					</div>
					<p id="paperless-sync-public-url-hint" class="settings-hint"><?php p($l->t('Enter it when browsers reach Paperless at another address than Nextcloud does, such as https://paperless.example.com instead of http://paperless:8000. The links to Paperless then lead there.')); ?> <?php $help('the-address-of-paperless-in-the-browser', $l->t('Address of Paperless in the browser')); ?></p>
				</details>
				<div class="paperless-sync-test">
					<button id="paperless-sync-test" type="button" aria-describedby="paperless-sync-test-hint"><?php p($l->t('Test connection')); ?></button>
					<p class="settings-hint" id="paperless-sync-test-hint"><?php p($l->t('Checks every Paperless permission that the enabled modules need, and the base folder, without saving.')); ?></p>
				</div>
				<div id="paperless-sync-checks" class="paperless-sync-checks" hidden>
					<h4 id="paperless-sync-checks-title"><?php p($l->t('Connection checklist')); ?></h4>
					<ul id="paperless-sync-checks-list" aria-labelledby="paperless-sync-checks-title"></ul>
				</div>
				<p id="paperless-sync-paperless-version" class="settings-hint" hidden></p>
				<div class="paperless-sync-test">
					<button id="paperless-sync-reset" type="button" aria-describedby="paperless-sync-reset-hint"><?php p($l->t('Disconnect')); ?></button>
					<p class="settings-hint" id="paperless-sync-reset-hint"><?php p($l->t('Deletes the stored token and turns scheduled synchronization off. The other settings and the files stay.')); ?></p>
				</div>
		<?php $groupEnd(); ?>

		<?php $group('owner', '<circle cx="12" cy="8" r="4"/><path d="M4.5 20c1-4 4-6 7.5-6s6.5 2 7.5 6"/>', $l->t('Who gets the documents'), $config->targetUser === ''); ?>
				<!-- The target user gets all of them, or each user of Nextcloud those of their user of Paperless. -->
				<div class="paperless-sync-grid">
					<div class="paperless-sync-field">
						<label for="paperless-sync-target-user"><?php p($l->t('Nextcloud target user ID')); ?></label>
						<div class="paperless-sync-combobox">
							<input id="paperless-sync-target-user" data-setting="target_user" type="text" value="<?php p($config->targetUser); ?>" placeholder="paperless-service" required role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="paperless-sync-target-user-options" aria-describedby="paperless-sync-target-user-hint" autocomplete="off" autocapitalize="none" spellcheck="false">
							<ul id="paperless-sync-target-user-options" class="paperless-sync-options" role="listbox" aria-label="<?php p($l->t('Users of Nextcloud')); ?>" hidden></ul>
						</div>
						<p id="paperless-sync-target-user-hint" class="paperless-sync-field-hint" aria-live="polite"></p>
					</div>
					<label class="paperless-sync-field"><span><?php p($l->t('Base folder')); ?></span><input data-setting="base_path" type="text" required value="<?php p($config->basePath); ?>"></label>
					<label class="paperless-sync-field">
						<span><?php p($l->t('Who gets the documents')); ?></span>
						<select id="paperless-sync-ownership" data-setting="ownership" aria-describedby="paperless-sync-ownership-hint">
							<option value="single" <?php if (!$config->perUser()) {
								print_unescaped('selected');
							} ?>><?php p($l->t('The target user, all of them')); ?></option>
							<option value="per-user" <?php if ($config->ownership === $config::PER_USER) {
								print_unescaped('selected');
							} ?>><?php p($l->t('Each user, those they own in Paperless')); ?></option>
							<option value="per-user-shared" <?php if ($config->sharedDocuments()) {
								print_unescaped('selected');
							} ?>><?php p($l->t('Each user, those they own or may view in Paperless')); ?></option>
						</select>
					</label>
					<div class="paperless-sync-field" data-per-user<?php if (!$config->perUser()) { ?> hidden<?php } ?>>
						<label for="paperless-sync-user-group"><?php p($l->t('Only members of this group')); ?></label>
						<div class="paperless-sync-combobox">
							<input id="paperless-sync-user-group" data-setting="user_group" type="text" value="<?php p($config->userGroup); ?>" placeholder="<?php p($l->t('Every user')); ?>" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="paperless-sync-user-group-options" aria-describedby="paperless-sync-user-group-problem paperless-sync-ownership-hint" autocomplete="off" autocapitalize="none" spellcheck="false">
							<ul id="paperless-sync-user-group-options" class="paperless-sync-options" role="listbox" aria-label="<?php p($l->t('Groups of Nextcloud')); ?>" hidden></ul>
						</div>
						<p id="paperless-sync-user-group-problem" class="paperless-sync-field-hint" aria-live="polite"></p>
					</div>
					<label class="paperless-sync-field paperless-sync-field--wide" data-per-user<?php if (!$config->perUser()) { ?> hidden<?php } ?>>
						<span><?php p($l->t('Paperless users with another Nextcloud ID')); ?></span>
						<textarea data-setting="user_map" rows="3" placeholder="jdoe = john.doe" autocapitalize="none" spellcheck="false" aria-describedby="paperless-sync-user-map-hint"><?php p($config->userMap); ?></textarea>
						<span id="paperless-sync-user-map-hint" class="paperless-sync-field-hint"><?php p($l->t('One on each line: the user of Paperless, an equals sign and the user ID of Nextcloud. Without a line, a user of Paperless gets the user of Nextcloud with the same ID, whatever its case, as single sign-on gives them.')); ?></span>
					</label>
				</div>
				<p id="paperless-sync-ownership-hint" class="settings-hint"><?php p($l->t('With "Each user", everyone finds the documents of their user of Paperless in their own files. The target user gets those without an owner and those whose owner has no user of Nextcloud.')); ?> <?php $help('per-user-ownership', $l->t('Per-user ownership')); ?></p>
				<!-- The tags of Paperless that some users of Nextcloud may see, in every choice of who gets the documents: a row for each user, which js/settings.js writes into the hidden setting as one line each, user = Tag, Tag, with view:3 for a saved view. -->
				<details id="paperless-sync-user-tags" class="paperless-sync-more" <?php if ($config->userTags !== '') {
					print_unescaped('open');
				} ?>>
					<summary><?php p($l->t('Tags that a user may see')); ?></summary>
					<p id="paperless-sync-user-tags-hint" class="settings-hint"><?php p($l->t('Each user in this table gets the documents with at least one of their tags, or in one of their saved views of Paperless, in an archive of their own, and no other document. The target user always gets every document.')); ?> <?php $help('tags-that-a-user-may-see', $l->t('Tags that a user may see')); ?></p>
					<div class="paperless-sync-field paperless-sync-field--wide paperless-sync-user-tags">
						<span id="paperless-sync-user-tags-label" class="paperless-sync-visually-hidden"><?php p($l->t('Tags that a user may see')); ?></span>
						<textarea data-setting="user_tags" hidden><?php p($config->userTags); ?></textarea>
						<table id="paperless-sync-user-tags-table" class="paperless-sync-user-tags-table" aria-labelledby="paperless-sync-user-tags-label" aria-describedby="paperless-sync-user-tags-hint" hidden>
							<thead>
								<tr>
									<th scope="col"><?php p($l->t('User of Nextcloud')); ?></th>
									<th scope="col"><?php p($l->t('Tags and saved views of Paperless')); ?></th>
									<th scope="col"><span class="paperless-sync-visually-hidden"><?php p($l->t('Remove this user')); ?></span></th>
								</tr>
							</thead>
							<tbody id="paperless-sync-user-tags-rows"></tbody>
						</table>
						<template id="paperless-sync-user-tags-row">
							<tr data-user-tags-row>
								<td>
									<div class="paperless-sync-combobox">
										<input data-row-user type="text" role="combobox" aria-label="<?php p($l->t('User of Nextcloud')); ?>" aria-autocomplete="list" aria-expanded="false" autocomplete="off" autocapitalize="none" spellcheck="false">
										<ul data-row-user-options class="paperless-sync-options" role="listbox" aria-label="<?php p($l->t('Users of Nextcloud')); ?>" hidden></ul>
									</div>
									<p data-row-user-problem class="paperless-sync-field-hint" aria-live="polite"></p>
								</td>
								<td>
									<div class="paperless-sync-tags" data-row-tags>
										<input data-tags type="hidden" value="">
										<ul data-part="list" class="paperless-sync-chips" aria-label="<?php p($l->t('Tags and saved views of Paperless')); ?>" hidden></ul>
										<div class="paperless-sync-combobox">
											<input type="text" placeholder="<?php p($l->t('Add a tag or a saved view')); ?>" role="combobox" aria-label="<?php p($l->t('Tags and saved views of Paperless')); ?>" aria-autocomplete="list" aria-expanded="false" autocomplete="off" spellcheck="false">
											<ul data-part="options" class="paperless-sync-options" role="listbox" aria-label="<?php p($l->t('Tags and saved views of Paperless')); ?>" hidden></ul>
										</div>
										<p data-part="status" class="paperless-sync-field-hint" aria-live="polite"></p>
										<span data-part="announcement" class="paperless-sync-visually-hidden" aria-live="polite"></span>
									</div>
								</td>
								<td><button data-row-remove type="button"><?php p($l->t('Remove this user')); ?></button></td>
							</tr>
						</template>
						<div><button id="paperless-sync-user-tags-add" type="button" aria-describedby="paperless-sync-user-tags-hint"><?php p($l->t('Add a user')); ?></button></div>
					</div>
					<!-- The shares of the target user that still show a user with tags every document in them, which only a click removes. -->
					<div id="paperless-sync-user-tags-shares" class="paperless-sync-user-tags-shares" hidden>
						<p id="paperless-sync-user-tags-shares-text"><?php p($l->t('These shares of the target user show, or may show, a user with tags every document in them, whatever their tags:')); ?></p>
						<ul id="paperless-sync-user-tags-share-list" aria-labelledby="paperless-sync-user-tags-shares-text"></ul>
						<button id="paperless-sync-user-tags-remove-shares" type="button" aria-describedby="paperless-sync-user-tags-shares-text"><?php p($l->t('Remove these shares')); ?></button>
					</div>
					<p id="paperless-sync-user-tags-shares-status" class="paperless-sync-field-hint" aria-live="polite"></p>
				</details>
		<?php $groupEnd(); ?>

		<?php $group('schedule', '<circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3.5 2"/>', $l->t('When it synchronizes')); ?>
				<div class="paperless-sync-switches">
					<label><input data-setting="enabled" type="checkbox" aria-describedby="paperless-sync-enabled-hint" <?php if ($config->enabled) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Enable scheduled synchronization')); ?></span></label>
				</div>
				<p id="paperless-sync-enabled-hint" class="settings-hint"><?php p($l->t('Keep synchronization disabled until a dry-run has been reviewed.')); ?> <?php $help('background-jobs', $l->t('When it synchronizes')); ?></p>
				<div class="paperless-sync-grid">
					<label class="paperless-sync-field">
						<span><?php p($l->t('Interval in minutes')); ?></span>
						<input data-setting="sync_interval_minutes" type="number" min="<?php p((string)ConfigService::MINIMUM_INTERVAL_MINUTES); ?>" max="<?php p((string)ConfigService::MAXIMUM_INTERVAL_MINUTES); ?>" value="<?php p((string)$config->syncIntervalMinutes); ?>" aria-describedby="paperless-sync-interval-hint">
						<span id="paperless-sync-interval-hint" class="paperless-sync-field-hint"><?php p($l->t('From 5 minutes to a day: Nextcloud starts background jobs every 5 minutes at most, and only with its system cron.')); ?></span>
					</label>
					<label class="paperless-sync-field">
						<span><?php p($l->t('Maximum changes per module and run')); ?></span>
						<input data-setting="batch_size" type="number" min="1" max="1000" value="<?php p((string)$config->batchSize); ?>" aria-describedby="paperless-sync-batch-hint">
						<span id="paperless-sync-batch-hint" class="paperless-sync-field-hint"><?php p($l->t('A large archive arrives in several runs: 4,000 documents take 40 runs of 100.')); ?></span>
					</label>
				</div>
				<details id="paperless-sync-webhook" class="paperless-sync-more" <?php if ($webhook['configured']) {
					print_unescaped('open');
				} ?>>
					<summary><?php p($l->t('Changes within seconds')); ?></summary>
					<p id="paperless-sync-webhook-hint" class="settings-hint"><?php p($l->t('A workflow of Paperless calls this webhook when it adds or changes a document, and the copy of the document changes within seconds instead of with the next scheduled run.')); ?> <?php $help('changes-within-seconds', $l->t('Changes within seconds')); ?></p>
					<div class="paperless-sync-grid">
						<div class="paperless-sync-field paperless-sync-field--wide">
							<label for="paperless-sync-webhook-address"><?php p($l->t('Webhook URL')); ?></label>
							<div class="paperless-sync-copy">
								<input id="paperless-sync-webhook-address" class="paperless-sync-code" type="text" value="<?php p($webhook['url']); ?>" readonly spellcheck="false">
								<button id="paperless-sync-webhook-copy-address" type="button" data-copy="paperless-sync-webhook-address"><?php p($l->t('Copy')); ?></button>
							</div>
						</div>
						<div id="paperless-sync-webhook-secret-field" class="paperless-sync-field paperless-sync-field--wide" hidden>
							<label for="paperless-sync-webhook-secret"><?php p($l->t('Secret')); ?></label>
							<div class="paperless-sync-copy">
								<input id="paperless-sync-webhook-secret" class="paperless-sync-code" type="text" readonly spellcheck="false" autocomplete="off" aria-describedby="paperless-sync-webhook-secret-hint">
								<button id="paperless-sync-webhook-copy-secret" type="button" data-copy="paperless-sync-webhook-secret"><?php p($l->t('Copy')); ?></button>
							</div>
							<p id="paperless-sync-webhook-secret-hint" class="settings-hint"><?php p($l->t('Copy the secret now: it is shown only this once. In Paperless, it goes into the header Authorization of the webhook, as Bearer followed by a space and the secret.')); ?></p>
						</div>
					</div>
					<div class="paperless-sync-webhook-actions">
						<button id="paperless-sync-webhook-create" type="button"><?php p($webhook['configured'] ? $l->t('Create a new secret') : $l->t('Create secret')); ?></button>
						<button id="paperless-sync-webhook-remove" type="button" <?php if (!$webhook['configured']) {
							print_unescaped('hidden');
						} ?>><?php p($l->t('Turn the webhook off')); ?></button>
						<p id="paperless-sync-webhook-state" class="settings-hint" aria-live="polite"><?php p($webhook['configured'] ? $l->t('The webhook accepts calls with its secret.') : $l->t('The webhook is off: it refuses every call until you create its secret.')); ?></p>
					</div>
					<p id="paperless-sync-webhook-last-call" class="settings-hint" hidden></p>
					<div class="paperless-sync-switches">
						<label><input data-setting="webhook_immediate" type="checkbox" aria-describedby="paperless-sync-webhook-immediate-hint" <?php if ($config->webhookImmediate) {
							print_unescaped('checked');
						} ?>> <span><?php p($l->t('Mirror the document during the call')); ?></span></label>
					</div>
					<p id="paperless-sync-webhook-immediate-hint" class="settings-hint"><?php p($l->t('Off, the document waits for the next background jobs, which system cron starts every 5 minutes. On, it waits only while another run is active.')); ?></p>
					<details class="paperless-sync-webhook-guide">
						<summary><?php p($l->t('Set up the workflow in Paperless')); ?></summary>
						<ol>
							<li><?php p($l->t('In Paperless, open Workflows and add a workflow, with the triggers Document Added and Document Updated.')); ?></li>
							<li><?php p($l->t('Add the action Webhook, with the webhook URL above as its Webhook url.')); ?></li>
							<li><?php p($l->t('Turn on "Use parameters for webhook body" and "Send webhook payload as JSON", and add the parameter document with the value {{ doc_id }}. Paperless-ngx 2.x has no {{ doc_id }}: use {{ doc_url }} there.')); ?></li>
							<li><?php p($l->t('Under Webhook headers, add Authorization with the value Bearer, a space and the secret, and save the workflow.')); ?></li>
							<li><?php p($l->t('Change the title of a document in Paperless: its copy moves within seconds, and the last call appears here.')); ?></li>
						</ol>
					</details>
				</details>
		<?php $groupEnd(); ?>

		<?php $group('documents', '<path d="M7 3.5h7l4 4v13H7zM14 3.5v4h4M9.5 12h6M9.5 15.5h6"/>', $l->t('Which documents come to Nextcloud')); ?>
				<div class="paperless-sync-switches">
					<label><input data-setting="export_enabled" type="checkbox" <?php if ($config->exportEnabled) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Enable Paperless → Nextcloud archive export')); ?></span></label>
					<label><input data-setting="skip_inbox" type="checkbox" aria-describedby="paperless-sync-skip-inbox-hint" <?php if ($config->skipInbox) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Skip Paperless inbox documents')); ?></span></label>
				</div>
				<p id="paperless-sync-skip-inbox-hint" class="settings-hint"><?php p($l->t('A document with an inbox tag of Paperless waits until someone files it there and takes the tag away.')); ?> <?php $help('which-documents-the-archive-mirrors', $l->t('Which documents the archive mirrors')); ?></p>
				<?php $tagPicker(
					'excluded_tags',
					$config->excludedTags,
					'paperless-sync-excluded-tags',
					$l->t('Additional excluded Paperless tags'),
					$l->t('Excluded tags'),
					$l->t('Pick a tag of Paperless, or type its name and press Enter; a tag that Paperless does not have yet works too.'),
				); ?>
				<?php $tagPicker(
					'included_tags',
					$config->includedTags,
					'paperless-sync-included-tags',
					$l->t('Only mirror documents with these tags'),
					$l->t('Tags to mirror'),
					$l->t('Without tags, the archive mirrors every document. With tags, it mirrors only those with at least one of them, and a run removes the copies of the others.'),
					static fn () => $help('which-documents-the-archive-mirrors', $l->t('Only mirror documents with these tags')),
				); ?>
				<!-- The saved view of Paperless whose documents the archive mirrors. The page asks Paperless for its views once the fold is open; until then, it offers the one that is chosen. -->
				<details id="paperless-sync-saved-view" class="paperless-sync-more" <?php if ($config->savedView !== 0) {
					print_unescaped('open');
				} ?>>
					<summary><?php p($l->t('Only the documents of a saved view')); ?></summary>
					<div class="paperless-sync-grid">
						<label class="paperless-sync-field paperless-sync-field--wide">
							<span><?php p($l->t('Saved view of Paperless')); ?></span>
							<select id="paperless-sync-view" data-setting="saved_view" aria-describedby="paperless-sync-view-status paperless-sync-view-hint">
								<option value="0"><?php p($l->t('Every document')); ?></option>
								<?php if ($config->savedView !== 0) { ?><option value="<?php p((string)$config->savedView); ?>" selected><?php p($_['viewName'] !== '' ? $_['viewName'] : $l->t('Saved view %s', [(string)$config->savedView])); ?></option><?php } ?>
							</select>
							<span id="paperless-sync-view-status" class="paperless-sync-field-hint" aria-live="polite"></span>
						</label>
					</div>
					<p id="paperless-sync-view-hint" class="settings-hint"><?php p($l->t('The archive holds the documents that Paperless shows in this view and follows every change of it: a run removes the copies of the others. The inbox, excluded tags and tags to mirror still leave documents out.')); ?> <?php $help('mirror-a-saved-view', $l->t('Only the documents of a saved view')); ?></p>
				</details>
				<details id="paperless-sync-copies" class="paperless-sync-more">
					<summary><?php p($l->t('What comes with each document')); ?></summary>
					<div class="paperless-sync-switches">
						<label><input data-setting="prefer_archive" type="checkbox" aria-describedby="paperless-sync-prefer-archive-hint" <?php if ($config->preferArchive) {
							print_unescaped('checked');
						} ?>> <span><?php p($l->t('Prefer Paperless archive versions')); ?></span></label>
					</div>
					<p id="paperless-sync-prefer-archive-hint" class="settings-hint"><?php p($l->t('The PDF with searchable text that Paperless makes of each document. Turned off, the copies are the originals as they came to Paperless, such as images or office documents.')); ?> <?php $help('which-documents-the-archive-mirrors', $l->t('Prefer Paperless archive versions')); ?></p>
					<div class="paperless-sync-switches">
						<label><input data-setting="nextcloud_tags" type="checkbox" aria-describedby="paperless-sync-nextcloud-tags-hint" <?php if ($config->nextcloudTags) {
							print_unescaped('checked');
						} ?>> <span><?php p($l->t('Show Paperless tags as Nextcloud tags')); ?></span></label>
					</div>
					<p id="paperless-sync-nextcloud-tags-hint" class="settings-hint"><?php p($l->t('Each copy gets the tags of its document as collaborative tags, which every user sees and only administrators assign, so that Files filters and searches the archive by them; they follow every change in Paperless.')); ?> <?php $help('tags-in-nextcloud', $l->t('Tags in Nextcloud')); ?></p>
					<div class="paperless-sync-switches">
						<label><input data-setting="write_metadata" type="checkbox" aria-describedby="paperless-sync-write-metadata-hint" <?php if ($config->writeMetadata) {
							print_unescaped('checked');
						} ?>> <span><?php p($l->t('Write metadata next to the archive')); ?></span></label>
					</div>
					<p id="paperless-sync-write-metadata-hint" class="settings-hint"><?php p($l->t('A JSON file for each document and an index of all of them, in the hidden folder .paperless of the archive.')); ?> <?php p($l->t('Everyone who can open the archive folder, also through a share or a public link, can read them, the notes and custom fields as well.')); ?> <?php $help('metadata-next-to-the-archive', $l->t('Metadata next to the archive')); ?></p>
				</details>
		<?php $groupEnd(); ?>

		<?php $group('folders', '<path d="M3.5 6.5h6l2 2.5h9v10h-17z"/>', $l->t('Folders and file names')); ?>
				<p class="settings-hint"><?php p($l->t('Metadata changes automatically move files to their new path.')); ?></p>
				<div class="paperless-sync-grid">
					<label class="paperless-sync-field"><span><?php p($l->t('Archive folder')); ?></span><input data-setting="archive_folder" type="text" value="<?php p($config->archiveFolder); ?>"></label>
					<!-- The path template, the paths of the newest documents with it, before a save, and the buttons of its variables. -->
					<div id="paperless-sync-template" class="paperless-sync-template paperless-sync-field--wide">
						<label class="paperless-sync-field">
							<span><?php p($l->t('Archive path template')); ?></span>
							<input id="paperless-sync-path-template" class="paperless-sync-code" data-setting="path_template" type="text" value="<?php p($config->pathTemplate); ?>" spellcheck="false" autocomplete="off" autocapitalize="off" aria-describedby="paperless-sync-path-template-hint paperless-sync-path-preview-status" required>
						</label>
						<div id="paperless-sync-path-preview" class="paperless-sync-path-preview">
							<p id="paperless-sync-path-preview-status" class="paperless-sync-path-preview-status" aria-live="polite"><?php p($config->tokenConfigured ? $l->t('The paths of the newest documents of Paperless appear here.') : $l->t('Save the connection to Paperless, and the paths of its newest documents appear here.')); ?></p>
							<ul id="paperless-sync-path-preview-list" class="paperless-sync-code" aria-label="<?php p($l->t('Paths of the newest documents in the archive folder')); ?>" hidden></ul>
							<p id="paperless-sync-path-preview-storage-paths" class="paperless-sync-path-preview-storage-paths" hidden></p>
						</div>
						<div class="paperless-sync-variables" role="group" aria-label="<?php p($l->t('Insert a variable at the cursor')); ?>">
							<?php foreach ($commonVariables as $variable) {
								$variableButton($variable);
							} ?>
						</div>
						<details class="paperless-sync-more">
							<summary><?php p($l->t('More variables')); ?></summary>
							<div class="paperless-sync-variables" role="group" aria-label="<?php p($l->t('More variables')); ?>">
								<?php foreach (array_diff(PathTemplateService::VARIABLES, $commonVariables) as $variable) {
									$variableButton($variable);
								} ?>
								<button type="button" class="paperless-sync-code" data-variable="custom_fields.<?php p($l->t('Name')); ?>" data-select="<?php p($l->t('Name')); ?>" title="<?php p($l->t('Insert a custom field, then type its name')); ?>">custom_fields.…</button>
								<button type="button" class="paperless-sync-code" data-variable="<?php p('custom_fields|get_cf_value("' . $l->t('Name') . '", "' . $l->t('none') . '")'); ?>" data-select="<?php p($l->t('Name')); ?>" title="<?php p($l->t('Insert a custom field as Paperless writes it, with the text for a document without a value, then type its name')); ?>">custom_fields|get_cf_value(…)</button>
							</div>
						</details>
						<p id="paperless-sync-path-template-hint" class="settings-hint"><?php p($l->t('Write variables as {{ name }}, and a custom field of Paperless as {{ custom_fields.Name }}; {{ id }} is required.')); ?> <?php p($l->t('Every file name keeps the marker [P{{ id }}] and ends with {{ extension }}, which are added when the template leaves them out.')); ?> <?php $help('path-template-variables', $l->t('Archive path template')); ?></p>
					</div>
				</div>
				<div class="paperless-sync-switches">
					<label><input data-setting="follow_storage_paths" type="checkbox" aria-describedby="paperless-sync-follow-storage-paths-hint" <?php if ($config->followStoragePaths) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Use the storage path of a document in Paperless')); ?></span></label>
				</div>
				<p id="paperless-sync-follow-storage-paths-hint" class="settings-hint"><?php p($l->t('A document with a storage path goes below the archive folder to the path of its template, as Paperless files it, with the marker [P{{ id }}] and its extension; the other documents follow the archive path template.')); ?> <?php $help('storage-paths-of-paperless', $l->t('Storage paths of Paperless')); ?></p>
				<details id="paperless-sync-fallbacks" class="paperless-sync-more">
					<summary><?php p($l->t('Conflicts and fallback names')); ?></summary>
					<div class="paperless-sync-grid">
						<label class="paperless-sync-field">
							<span><?php p($l->t('File conflict policy')); ?></span>
							<select data-setting="conflict_mode">
								<option value="replace" <?php if ($config->conflictMode === 'replace') {
									print_unescaped('selected');
								} ?>><?php p($l->t('Replace synchronized file')); ?></option>
								<option value="skip" <?php if ($config->conflictMode === 'skip') {
									print_unescaped('selected');
								} ?>><?php p($l->t('Skip and report conflict')); ?></option>
							</select>
						</label>
					</div>
					<div class="paperless-sync-grid">
						<label class="paperless-sync-field"><span><?php p($l->t('Missing correspondent')); ?></span><input data-setting="empty_correspondent" type="text" value="<?php p($config->emptyCorrespondent); ?>"></label>
						<label class="paperless-sync-field"><span><?php p($l->t('Missing document type')); ?></span><input data-setting="empty_document_type" type="text" value="<?php p($config->emptyDocumentType); ?>"></label>
						<label class="paperless-sync-field"><span><?php p($l->t('Missing date')); ?></span><input data-setting="empty_date" type="text" value="<?php p($config->emptyDate); ?>"></label>
						<label class="paperless-sync-field"><span><?php p($l->t('Missing title')); ?></span><input data-setting="untitled" type="text" value="<?php p($config->untitled); ?>"></label>
					</div>
				</details>
		<?php $groupEnd(); ?>

		<?php $group('send', '<path d="M12 15.5V5M7.5 9 12 4.5 16.5 9M4.5 15.5v4h15v-4"/>', $l->t('Send files to Paperless')); ?>
				<h4><?php p($l->t('From the inbox folder')); ?></h4>
				<div class="paperless-sync-switches">
					<label><input data-setting="inbox_enabled" type="checkbox" aria-describedby="paperless-sync-inbox-hint" <?php if ($config->inboxEnabled) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Enable Nextcloud inbox → Paperless import')); ?></span></label>
				</div>
				<p id="paperless-sync-inbox-hint" class="settings-hint"><?php p($l->t('A file in the inbox folder goes to Paperless with the next run, and stays until Paperless reports success. Videos, programs and archives never go there.')); ?> <?php $help('nextcloud-inbox', $l->t('Nextcloud inbox')); ?></p>
				<div class="paperless-sync-grid">
					<label class="paperless-sync-field"><span><?php p($l->t('Inbox folder')); ?></span><input data-setting="inbox_folder" type="text" value="<?php p($config->inboxFolder); ?>"></label>
				</div>
				<div class="paperless-sync-switches">
					<label><input data-setting="delete_inbox_after_success" type="checkbox" <?php if ($config->deleteInboxAfterSuccess) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Remove source after successful import')); ?></span></label>
					<label><input data-setting="recursive_inbox" type="checkbox" <?php if ($config->recursiveInbox) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Scan inbox subfolders')); ?></span></label>
					<label><input data-setting="inbox_folder_tags" type="checkbox" aria-describedby="paperless-sync-folder-tags-hint" <?php if ($config->inboxFolderTags) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Subfolders become tags')); ?></span></label>
				</div>
				<p id="paperless-sync-folder-tags-hint" class="settings-hint"><?php p($l->t('With "Subfolders become tags", a file in the subfolder Taxes/2026 of the inbox gets the tags Taxes and 2026, found by their names whatever their case.')); ?> <?php p($l->t('A subfolder named Type=Invoice or Correspondent=Example GmbH sets the document type or the correspondent instead of a tag, and Project=House the custom field Project, once Paperless has one of that name.')); ?> <?php p($l->t('The folders stay when their files are imported.')); ?> <?php $help('tags-of-the-inbox', $l->t('Tags of the inbox')); ?></p>
				<h4><?php p($l->t('From the menu of Files')); ?></h4>
				<div class="paperless-sync-grid">
					<div class="paperless-sync-field">
						<label for="paperless-sync-send-group"><?php p($l->t('Group that may send files')); ?></label>
						<div class="paperless-sync-combobox">
							<input id="paperless-sync-send-group" data-setting="send_group" type="text" value="<?php p($config->sendGroup); ?>" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="paperless-sync-send-group-options" aria-describedby="paperless-sync-send-group-problem paperless-sync-send-group-hint" autocomplete="off" autocapitalize="none" spellcheck="false">
							<ul id="paperless-sync-send-group-options" class="paperless-sync-options" role="listbox" aria-label="<?php p($l->t('Groups of Nextcloud')); ?>" hidden></ul>
						</div>
						<p id="paperless-sync-send-group-problem" class="paperless-sync-field-hint" aria-live="polite"></p>
					</div>
				</div>
				<p id="paperless-sync-send-group-hint" class="settings-hint"><?php p($l->t('Its members send a file with "Send to Paperless" in its menu; the file stays where it is. The uploads use the account of the app, so choose people whom you trust with it, or leave the field empty to turn this off.')); ?> <?php $help('send-from-files', $l->t('Send from Files')); ?></p>
				<details id="paperless-sync-send-more" class="paperless-sync-more">
					<summary><?php p($l->t('Tags, owner and error folder')); ?></summary>
					<?php $tagPicker(
						'inbox_tags',
						$config->inboxTags,
						'paperless-sync-inbox-tags',
						$l->t('Tags for every import'),
						$l->t('Tags for every import'),
						$l->t('Pick tags of Paperless, or type a name and press Enter.'),
						static fn () => $help('tags-of-the-inbox', $l->t('Tags for every import')),
					); ?>
					<div class="paperless-sync-switches">
						<label><input data-setting="inbox_create_tags" type="checkbox" <?php if ($config->inboxCreateTags) {
							print_unescaped('checked');
						} ?>> <span><?php p($l->t('Create missing tags')); ?></span></label>
					</div>
					<!-- The owner in Paperless of the documents that the app sends there. Per-user ownership gives each its user, so the choice has no effect there, which the page says. -->
					<div class="paperless-sync-grid">
						<label class="paperless-sync-field">
							<span><?php p($l->t('Owner of imported documents')); ?></span>
							<select id="paperless-sync-upload-owner" data-setting="upload_owner" aria-describedby="paperless-sync-upload-owner-hint" <?php if ($config->perUser()) {
								print_unescaped('disabled');
							} ?>>
								<option value="account" <?php if ($config->uploadOwner !== $config::UPLOAD_OWNER_NONE) {
									print_unescaped('selected');
								} ?>><?php p($l->t('The account of the app')); ?></option>
								<option value="none" <?php if ($config->uploadOwner === $config::UPLOAD_OWNER_NONE) {
									print_unescaped('selected');
								} ?>><?php p($l->t('No owner')); ?></option>
							</select>
						</label>
						<label class="paperless-sync-field"><span><?php p($l->t('Error folder')); ?></span><input data-setting="error_folder" type="text" value="<?php p($config->errorFolder); ?>"></label>
					</div>
					<p id="paperless-sync-upload-owner-hint" class="settings-hint"><span data-per-user<?php if (!$config->perUser()) { ?> hidden<?php } ?>><?php p($l->t('This choice has no effect while "Who gets the documents" is set to "Each user": each document then gets the user of Paperless whose file it was as its owner.')); ?> </span><?php p($l->t('With "No owner", everyone in Paperless who may view documents sees what the app sends, also a private one. Otherwise other users of Paperless see it only when it is shared with them.')); ?> <?php $help('owner-of-imported-documents', $l->t('Owner of imported documents')); ?></p>
				</details>
		<?php $groupEnd(); ?>

		<?php $group('deletion', '<path d="M5 7h14M10 7V4.5h4V7M7 7l1 13h8l1-13M10.5 11v5.5M13.5 11v5.5"/>', $l->t('When Paperless deletes a document')); ?>
				<div class="paperless-sync-grid">
					<label class="paperless-sync-field">
						<span><?php p($l->t('Paperless trash behavior')); ?></span>
						<select data-setting="trash_mode">
							<option value="move" <?php if ($config->trashMode === 'move') {
								print_unescaped('selected');
							} ?>><?php p($l->t('Move to deleted folder')); ?></option>
							<option value="keep" <?php if ($config->trashMode === 'keep') {
								print_unescaped('selected');
							} ?>><?php p($l->t('Keep archive file in place')); ?></option>
						</select>
					</label>
					<label class="paperless-sync-field"><span><?php p($l->t('Deleted folder')); ?></span><input data-setting="deleted_folder" type="text" value="<?php p($config->deletedFolder); ?>"></label>
					<label class="paperless-sync-field"><span><?php p($l->t('Required consecutive missing scans')); ?></span><input data-setting="missing_grace_runs" type="number" min="1" max="30" value="<?php p((string)$config->missingGraceRuns); ?>"></label>
				</div>
				<div class="paperless-sync-switches">
					<label class="paperless-sync-danger-toggle"><input data-setting="permanent_delete" type="checkbox" aria-describedby="paperless-sync-permanent-hint" <?php if ($config->permanentDelete) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Delete the Nextcloud copy after Paperless deletes the document for good')); ?></span></label>
					<label><input data-setting="allow_direct_delete" type="checkbox" <?php if ($config->allowDirectDelete) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Also delete copies of documents that disappeared without passing the Paperless trash')); ?></span></label>
				</div>
				<p id="paperless-sync-permanent-hint" class="settings-hint"><?php p($l->t('Deleting the copies of documents that Paperless deleted for good is off by default. Turn it on only after a few runs without it looked right. A copy that a run deletes goes to the trash bin of its user in Nextcloud.')); ?> <?php $help('deletion-safety', $l->t('When Paperless deletes a document')); ?></p>
				<div class="paperless-sync-switches">
					<label><input data-setting="prune_empty_folders" type="checkbox" aria-describedby="paperless-sync-prune-hint" <?php if ($config->pruneEmptyFolders) {
						print_unescaped('checked');
					} ?>> <span><?php p($l->t('Remove empty folders after moves and deletions')); ?></span></label>
				</div>
				<p id="paperless-sync-prune-hint" class="settings-hint"><?php p($l->t('Also the folders of the inbox that an import leaves empty, unless "Subfolders become tags" is on.')); ?></p>
		<?php $groupEnd(); ?>

		<?php $group('monitoring', '<path d="M3.5 12.5h4l2.5-7 4 13 2.5-6h4"/>', $l->t('Monitoring and maintenance')); ?>
				<h4><?php p($l->t('Health check for a monitor')); ?></h4>
				<p class="settings-hint"><?php p($l->t('A monitor, such as Uptime Kuma or Home Assistant, reads the health of the mirror at this address, with a token that opens nothing else: no file, no setting and no account of Nextcloud.')); ?> <?php $help('being-notified', $l->t('Being notified')); ?></p>
				<div class="paperless-sync-grid">
					<div class="paperless-sync-field paperless-sync-field--wide">
						<label for="paperless-sync-health-address"><?php p($l->t('Health check URL')); ?></label>
						<div class="paperless-sync-copy">
							<input id="paperless-sync-health-address" class="paperless-sync-code" type="text" value="<?php p($healthToken['url']); ?>" readonly spellcheck="false">
							<button id="paperless-sync-health-copy-address" type="button" data-copy="paperless-sync-health-address"><?php p($l->t('Copy')); ?></button>
						</div>
					</div>
					<div id="paperless-sync-health-token-field" class="paperless-sync-field paperless-sync-field--wide" hidden>
						<label for="paperless-sync-health-token"><?php p($l->t('Token')); ?></label>
						<div class="paperless-sync-copy">
							<input id="paperless-sync-health-token" class="paperless-sync-code" type="text" readonly spellcheck="false" autocomplete="off" aria-describedby="paperless-sync-health-token-hint">
							<button id="paperless-sync-health-copy-token" type="button" data-copy="paperless-sync-health-token"><?php p($l->t('Copy')); ?></button>
						</div>
						<p id="paperless-sync-health-token-hint" class="settings-hint"><?php p($l->t('Copy the token now: it is shown only this once. The monitor sends it in the header Authorization, as Bearer followed by a space and the token.')); ?></p>
					</div>
				</div>
				<div class="paperless-sync-health-actions">
					<button id="paperless-sync-health-create" type="button"><?php p($healthToken['configured'] ? $l->t('Create a new token') : $l->t('Create token')); ?></button>
					<button id="paperless-sync-health-remove" type="button" <?php if (!$healthToken['configured']) {
						print_unescaped('hidden');
					} ?>><?php p($l->t('Revoke the token')); ?></button>
					<p id="paperless-sync-health-state" class="settings-hint" aria-live="polite"><?php p($healthToken['configured'] ? $l->t('The health check answers calls with its token.') : $l->t('The health check is off: it refuses every call until you create its token.')); ?></p>
				</div>
				<h4><?php p($l->t('Maintenance')); ?></h4>
				<div class="paperless-sync-test">
					<button id="paperless-sync-rewrite" type="button" aria-describedby="paperless-sync-rewrite-hint"><?php p($l->t('Write all copies again')); ?></button>
					<p class="settings-hint" id="paperless-sync-rewrite-hint"><?php p($l->t('After copies were edited or damaged in Nextcloud: the next runs download every document again and write it in place of its copy.')); ?></p>
				</div>
				<p id="paperless-sync-delegation-hint" class="settings-hint"><?php p($l->t('An administrator can delegate this page to a group under Administration privileges. Its members can then do all that it offers, such as pointing the archive and the inbox at the files of any user, so delegate it only to people whom you trust with those files.')); ?> <?php $help('delegating-the-settings', $l->t('Delegating the settings')); ?></p>
		<?php $groupEnd(); ?>

		<div class="paperless-sync-actions">
			<button id="paperless-sync-save" type="submit" class="primary"><?php p($config->enabled ? $l->t('Test connection and save') : $l->t('Save')); ?></button>
			<button id="paperless-sync-dry-run" type="button"><?php p($l->t('Run dry-run')); ?></button>
			<button id="paperless-sync-run" type="button"><?php p($l->t('Synchronize now')); ?></button>
			<p id="paperless-sync-unsaved" class="paperless-sync-unsaved" hidden><?php p($l->t('Unsaved changes: "Run dry-run" tries them without saving them, and "Synchronize now" waits until you save.')); ?></p>
			<p id="paperless-sync-message" class="paperless-sync-message" role="status" aria-live="polite" tabindex="-1"></p>
		</div>
	</form>
</div>
