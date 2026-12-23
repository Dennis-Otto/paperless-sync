<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Settings;

use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Model\SyncConfig;
use OCA\PaperlessSync\Model\SyncReport;
use OCA\PaperlessSync\Service\GettingStarted;
use OCA\PaperlessSync\Service\InvalidSettingException;
use OCA\PaperlessSync\Settings\AdminSection;
use OCA\PaperlessSync\Settings\AdminSettings;
use OCA\PaperlessSync\SetupChecks\BackgroundJobMode;
use OCA\PaperlessSync\SetupChecks\SyncHealth;
use OCA\PaperlessSync\Tests\Doubles\GermanTranslations;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use OCA\PaperlessSync\Tests\Doubles\InMemoryWebhook;
use OCA\PaperlessSync\Tests\Doubles\RichTexts;
use OCA\PaperlessSync\Tests\Doubles\TestClock;
use OCP\AppFramework\Services\IInitialState;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IDelegatedSettings;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AdminSettingsTest extends TestCase {
	use GermanTranslations;
	use InMemoryConfiguration;
	use InMemoryWebhook;
	use RichTexts;

	/** @var IURLGenerator&MockObject */
	private IURLGenerator $urlGenerator;
	/** @var array<string, mixed> the initial state of the page, by its key */
	private array $initialState = [];

	protected function setUp(): void {
		$this->checkRichTexts();
		$this->urlGenerator = $this->createStub(IURLGenerator::class);
		$this->urlGenerator->method('linkToRoute')->willReturnCallback(static fn (string $route): string => '/route/' . $route);
		$this->urlGenerator->method('imagePath')->willReturnCallback(static fn (string $app, string $file): string => "/apps/{$app}/img/{$file}");
	}

	public function testFormShowsTheConfigurationTheStatusAndTheActions(): void {
		$this->configService()->save(self::validSettings(), 'secret-token');
		$this->settings['status_last_state'] = 'completed-with-errors';
		$this->settings['status_last_report'] = '{"errors":1,"errorMessages":["P123: Paperless is unavailable"]}';
		$this->lazyKeys['status_last_report'] = true;
		$settings = $this->adminSettings();

		$form = $settings->getForm();

		self::assertSame(AppConstants::APP_ID, $form->getApp());
		self::assertSame('settings', $form->getTemplateName());
		$parameters = $form->getParams();
		self::assertInstanceOf(SyncConfig::class, $parameters['config']);
		self::assertSame('https://paperless.example.test', $parameters['config']->paperlessUrl);
		self::assertSame('completed-with-errors', $parameters['status']['state']);
		self::assertSame($parameters['status'], $this->initialState['status'], 'The page shows the status and its errors from the start.');
		self::assertSame(['P123: Paperless is unavailable'], $this->initialState['status']['report']['errorMessages']);
		self::assertNull($this->initialState['status']['nextRun']);
		self::assertSame('/route/paperless_sync.settings.save', $parameters['saveUrl']);
		self::assertSame('/route/paperless_sync.settings.test', $parameters['testUrl']);
		self::assertSame('/route/paperless_sync.settings.account', $parameters['accountUrl']);
		self::assertSame('/route/paperless_sync.settings.reset', $parameters['resetUrl']);
		self::assertSame('/route/paperless_sync.sync.run', $parameters['runUrl']);
		self::assertSame('/route/paperless_sync.sync.status', $parameters['statusUrl']);
		self::assertSame('/route/paperless_sync.sync.forget', $parameters['forgetUrl']);
		self::assertSame('/route/paperless_sync.document.explain', $parameters['documentUrl']);
		self::assertSame('/route/paperless_sync.settings.preview', $parameters['previewUrl']);
		self::assertSame('/route/files.view.index', $parameters['filesUrl']);
		self::assertSame('/route/paperless_sync.settings.tags', $parameters['tagsUrl']);
		self::assertSame('/route/paperless_sync.directory.users', $parameters['usersUrl'], 'The users come from a route of the app, which a delegated group may ask too.');
		self::assertSame('/route/paperless_sync.directory.groups', $parameters['groupsUrl'], 'So do the groups.');
		self::assertSame('/route/paperless_sync.tagshares.shares', $parameters['tagSharesUrl'], 'And the shares past the tags of a user.');
		self::assertSame($parameters['config'], $this->initialState['config'], 'The page compares the form with the stored configuration.');
		self::assertSame('/route/paperless_sync.webhook.state', $parameters['webhookStateUrl']);
		self::assertSame(['configured' => false, 'created' => 0, 'url' => self::WEBHOOK_URL, 'lastCall' => null], $parameters['webhook']);
		self::assertSame($parameters['webhook'], $this->initialState['webhook']);
		self::assertSame('/route/paperless_sync.health.state', $parameters['healthTokenUrl']);
		self::assertSame(['configured' => false, 'created' => 0, 'url' => self::HEALTH_URL], $parameters['healthToken']);
		self::assertSame($parameters['healthToken'], $this->initialState['healthToken']);
	}

	/** The page shows the address of the health check and whether it has a token, never the token. */
	public function testFormShowsTheHealthCheckWithoutItsToken(): void {
		$this->configService()->save(self::validSettings(), 'secret-token');
		$this->healthToken(new TestClock())->create();

		$parameters = $this->adminSettings()->getForm()->getParams();

		self::assertSame(['configured' => true, 'created' => TestClock::START, 'url' => self::HEALTH_URL], $parameters['healthToken']);
		self::assertStringNotContainsString(self::SECRET, json_encode([$parameters['healthToken'], $this->initialState['healthToken']], JSON_THROW_ON_ERROR));
	}

	/**
	 * The page shows the error of a failed run and the errors of its report from the start in the
	 * language of its administrator, as the status that SyncController answers, without the records.
	 */
	public function testThePageShowsTheErrorsOfTheLastRunInGerman(): void {
		$this->configService()->save(self::validSettings(), 'secret-token');
		$this->statusService(new TestClock())->failed(new InvalidSettingException('Nextcloud user %s does not exist.', ['paperless'], 'target_user'));
		$this->settings['status_last_report'] = json_encode([
			'errors' => 1,
			'errorMessages' => ['Trash P7: The file is locked'],
			'errorRecords' => [['message' => 'Trash P7: The file is locked', 'text' => 'Trash P%1$s: %2$s', 'parameters' => ['7', ['message' => 'The file is locked']]]],
			'entries' => [
				['type' => 'error', 'document' => 7, 'detail' => 'Trash P7: The file is locked', 'error' => ['message' => 'Trash P7: The file is locked', 'text' => 'Trash P%1$s: %2$s', 'parameters' => ['7', ['message' => 'The file is locked']]]],
			],
		], JSON_THROW_ON_ERROR);
		$this->lazyKeys['status_last_report'] = true;

		$parameters = $this->adminSettings()->getForm()->getParams();

		$status = $this->initialState['status'];
		self::assertSame('failed', $status['state']);
		self::assertSame('Den Nextcloud-Benutzer paperless gibt es nicht.', $status['error']);
		self::assertSame(['Papierkorb P7: The file is locked'], $status['report']['errorMessages']);
		self::assertSame([['type' => 'error', 'document' => 7, 'detail' => 'Papierkorb P7: The file is locked']], $status['report']['entries']);
		self::assertArrayNotHasKey('errorRecord', $status);
		self::assertArrayNotHasKey('errorRecords', $status['report']);
		self::assertSame($status, $parameters['status'], 'The template shows the same status.');
	}

	/**
	 * A new installation gets the getting-started checklist from the start, with the connection
	 * next, in the template and in the status that js/settings.js updates it from, until the first
	 * successful run.
	 */
	public function testThePageLeadsANewInstallationThroughTheFirstSteps(): void {
		$parameters = $this->adminSettings()->getForm()->getParams();

		self::assertFalse($parameters['setup']['complete']);
		self::assertSame(['next', 'todo', 'todo', 'todo', 'todo'], array_column($parameters['setup']['steps'], 'state'));
		self::assertSame($parameters['setup'], $this->initialState['status']['setup']);
		self::assertSame([], $parameters['health'], 'The checklist leads the way; a missing setup is no warning on top of the page.');

		$this->configService()->save(self::validSettings(), 'secret-token');
		$this->statusService(new TestClock())->completed(new SyncReport(false, TestClock::START - 60, TestClock::START));
		self::assertTrue($this->adminSettings()->getForm()->getParams()['setup']['complete'], 'After the first successful run, the list hides.');
	}

	/** The page shows the address of the webhook and its last call, never its secret. */
	public function testThePageShowsTheWebhookWithoutItsSecret(): void {
		$this->configService()->save(self::validSettings(), 'secret-token');
		$webhook = $this->webhookService(new TestClock());
		$webhook->create();
		$webhook->called(123, 'moved');

		$parameters = $this->adminSettings()->getForm()->getParams();

		self::assertTrue($parameters['webhook']['configured']);
		self::assertSame(['at' => TestClock::START, 'document' => 123, 'result' => 'moved', 'message' => ''], $parameters['webhook']['lastCall']);
		self::assertStringNotContainsString(self::SECRET, json_encode($this->initialState, JSON_THROW_ON_ERROR));
	}

	/**
	 * The warnings and errors of the setup checks of the app appear on top of the page as under
	 * Administration → Overview, that of the runs first; what is fine adds nothing.
	 */
	public function testThePageShowsTheWarningsOfTheSetupChecks(): void {
		$this->configService()->save(['enabled' => false] + self::validSettings(), 'secret-token');
		self::assertSame([], $this->adminSettings()->getForm()->getParams()['health'], 'Scheduled runs that are off need nothing.');

		$this->configService()->save(['enabled' => true] + self::validSettings(), 'secret-token');
		$this->settings['backgroundjobs_mode'] = 'cron';
		self::assertSame([], $this->adminSettings()->getForm()->getParams()['health'], 'A mirror that waits for its first run is no warning.');

		unset($this->settings['backgroundjobs_mode']);
		$this->statusService(new TestClock())->failed(new RuntimeException('Paperless is down.'));
		$health = $this->adminSettings()->getForm()->getParams()['health'];

		self::assertSame([
			['check' => 'runs', 'severity' => 'error', 'description' => 'Der letzte Lauf von Paperless Sync ist fehlgeschlagen: Paperless is down.'],
			['check' => 'background-jobs', 'severity' => 'warning', 'description' => 'Nextcloud führt seine Hintergrundjobs mit AJAX aus, das sie nur startet, während jemand Nextcloud benutzt, sodass die geplanten Läufe von Paperless Sync zurückfallen oder mittendrin abbrechen. Stelle die „Hintergrundaufgaben“ in den „Grundeinstellungen“ auf Cron und richte den Cron-Job des Systems ein.'],
		], $health);
	}

	/**
	 * After a restore or a move of Nextcloud with another secret, the credentials store can't
	 * decrypt the token, nor the secret of the webhook: the page still opens, asks for the token as
	 * for none, and says on top why, so that the administrator can enter it again (#460).
	 */
	public function testThePageOpensAndAsksForATokenThatCanNotBeDecrypted(): void {
		$this->configService()->save(['enabled' => true] + self::validSettings(), 'secret-token');
		$this->webhookService(new TestClock())->create();
		$this->settings['backgroundjobs_mode'] = 'cron';
		$this->credentialsUnreadable = true;
		$this->webhookSecretUnreadable = true;

		$parameters = $this->adminSettings()->getForm()->getParams();

		self::assertFalse($parameters['config']->tokenConfigured, 'The token field is required again.');
		self::assertSame('https://paperless.example.test', $parameters['config']->paperlessUrl);
		self::assertFalse($parameters['webhook']['configured'], 'The page offers a new secret.');
		self::assertSame([
			['check' => 'runs', 'severity' => 'warning', 'description' => 'Paperless Sync kann sein gespeichertes API-Token von Paperless nicht lesen, wie nach einer Wiederherstellung oder einem Umzug von Nextcloud mit einem anderen Geheimnis. Gib das Token in seinen Einstellungen erneut ein, und erstelle ein neues Geheimnis für den Webhook, wenn er eines hatte.'],
		], $parameters['health']);
	}

	/** The page has the stored configuration without the token, which never reaches the browser. */
	public function testThePageGetsTheConfigurationWithoutTheToken(): void {
		$this->configService()->save(self::validSettings(), 'secret-token');

		$this->adminSettings()->getForm();

		$config = $this->initialState['config'];
		self::assertInstanceOf(SyncConfig::class, $config);
		self::assertTrue($config->tokenConfigured);
		self::assertStringNotContainsString('secret-token', json_encode($config, JSON_THROW_ON_ERROR));
	}

	/**
	 * js/settings.js fills every field of the form from the configuration that the server
	 * stored: the field data-setting="paperless_url" from paperlessUrl. Every field has its
	 * value there, and every value of the configuration but the state of the token has its field.
	 * A tag picker has the field of the setting that the template names first in its call.
	 */
	public function testEveryFieldOfTheFormHasAValueOfTheConfiguration(): void {
		$template = file_get_contents(__DIR__ . '/../../../templates/settings.php');
		self::assertIsString($template);
		preg_match_all('/data-setting="([a-z_]+)"|\$tagPicker\(\s*\'([a-z_]+)\'/', $template, $matches);
		$fields = array_map(
			static fn (string $setting): string => lcfirst(str_replace('_', '', ucwords($setting, '_'))),
			array_map(static fn (string $field, string $picker): string => $field . $picker, $matches[1], $matches[2]),
		);
		$values = array_keys($this->configService()->get()->jsonSerialize());

		sort($fields);
		$values = array_values(array_diff($values, ['tokenConfigured']));
		sort($values);
		self::assertSame($values, $fields);
	}

	/**
	 * Every section of the form links to its part of the guide on the website, which MkDocs builds
	 * from docs/guide.md and the parts of README.md that it includes, and for an administrator who
	 * reads German to the German guide, from docs/guide.de.md and README.de.md, under the same
	 * anchor. The anchor of a part is its heading as MkDocs turns it into one: in lowercase,
	 * without punctuation, and with hyphens for spaces; a German part has the English one above
	 * its heading, such as <a id="being-notified"></a>. The App Store links to the English guide.
	 */
	public function testEveryHelpLinkLeadsToAPartOfTheGuideInEnglishAndInGerman(): void {
		$root = __DIR__ . '/../../..';
		$template = file_get_contents("{$root}/templates/settings.php");
		self::assertIsString($template);
		preg_match_all('/\$help\(\'([a-z0-9-]+)\'/', $template, $links);
		self::assertCount(24, $links[1], 'The getting-started checklist, the lookup of a document, the delegation of the page, each of the six sections, the health check for a monitor, each warning of the setup checks, the setup of the account of the app, the address of Paperless in the browser, per-user ownership, the tags that a user may see, the storage paths of Paperless, the archive versions, the inbox of Paperless, the tags to mirror, the tags of the inbox, the owner of imported documents, the metadata next to the archive, the tags in Nextcloud and sending from Files link to the guide.');

		foreach (['docs/guide.md' => 'README.md', 'docs/guide.de.md' => 'README.de.md'] as $guide => $readme) {
			$anchors = self::anchorsOfTheGuide($root, $guide, $readme);
			foreach ($links[1] as $anchor) {
				self::assertContains($anchor, $anchors, "{$guide} has no part #{$anchor}.");
			}
		}

		$info = simplexml_load_file("{$root}/appinfo/info.xml");
		self::assertNotFalse($info);
		self::assertStringStartsWith(AppConstants::GUIDE_URL . '#', (string)$info->documentation->admin);
	}

	/**
	 * The box of the errors of a run links to the table of the messages and their fixes, which the
	 * troubleshooting page has in English and in German under the same anchor (#447), and each
	 * setup check to its part of that page.
	 */
	public function testTheErrorsLinkToTheTableOfTheMessagesAndTheirFixes(): void {
		$root = __DIR__ . '/../../..';
		$template = file_get_contents("{$root}/templates/settings.php");
		self::assertIsString($template);
		self::assertSame(1, preg_match('/<div id="paperless-sync-errors".*?AppConstants::troubleshooting\(\$l->getLanguageCode\(\), \'([a-z0-9-]+)\'\).*?<\/div>/s', $template, $link), 'The box of the errors links to the troubleshooting page.');
		self::assertSame('messages-and-their-fixes', $link[1]);
		$checks = file_get_contents("{$root}/lib/SetupChecks/SyncHealth.php") . file_get_contents("{$root}/lib/SetupChecks/BackgroundJobMode.php");
		preg_match_all('/AppConstants::troubleshooting\([^)]*(?:\(\))?, \'([a-z0-9-]+)\'\)/', $checks, $links);
		self::assertSame(['messages-and-their-fixes', 'no-run-starts', 'the-overview-warns-about-the-background-jobs-of-nextcloud'], $links[1]);

		foreach (['docs/troubleshooting.md' => 'README.md', 'docs/troubleshooting.de.md' => 'README.de.md'] as $page => $readme) {
			$anchors = self::anchorsOfTheGuide($root, $page, $readme);
			foreach ($links[1] as $anchor) {
				self::assertContains($anchor, $anchors, "{$page} has no part #{$anchor}.");
			}
		}
	}

	/**
	 * The anchors of a page of the guide with the parts of its README that it includes: those of
	 * its headings and those of the elements with an id.
	 *
	 * @return list<string>
	 */
	private static function anchorsOfTheGuide(string $root, string $guide, string $readme): array {
		$page = file_get_contents("{$root}/{$guide}");
		$parts = file_get_contents("{$root}/{$readme}");
		self::assertIsString($page);
		self::assertIsString($parts);
		$quoted = preg_quote($readme, '/');
		$page = preg_replace_callback("/^--8<-- \"{$quoted}:([a-z-]+)\"$/m", static function (array $include) use ($parts, $readme): string {
			$name = preg_quote($include[1], '/');
			self::assertSame(1, preg_match("/\\[start:{$name}\\] -->\\n(.*?)<!-- --8<-- \\[end:{$name}\\]/s", $parts, $part), "{$readme} has no part {$include[1]}.");

			return $part[1];
		}, $page);
		self::assertIsString($page);
		preg_match_all('/^#{1,6} (.+)$/m', $page, $headings);
		preg_match_all('/<a id="([a-z0-9-]+)"><\/a>/', $page, $ids);

		return [
			...array_map(
				static fn (string $heading): string => (string)preg_replace('/[\s-]+/', '-', trim((string)preg_replace('/[^\w\s-]/u', '', mb_strtolower($heading)))),
				$headings[1],
			),
			...$ids[1],
		];
	}

	/** Every text of the page, of the template and of js/settings.js, has its German translation. */
	public function testEveryTextOfThePageIsTranslatedIntoGerman(): void {
		$root = __DIR__ . '/../../..';
		$catalog = json_decode((string)file_get_contents("{$root}/l10n/de.json"), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($catalog);
		self::assertIsArray($catalog['translations']);
		$texts = [];
		foreach (['templates/settings.php' => '\$l->t', 'js/settings.js' => 'translate'] as $file => $call) {
			preg_match_all("/{$call}\\('((?:[^'\\\\]|\\\\.)*)'/", (string)file_get_contents("{$root}/{$file}"), $matches);
			self::assertNotEmpty($matches[1], "{$file} has no texts to translate.");
			$texts = [...$texts, ...array_map(static fn (string $text): string => str_replace("\\'", "'", $text), $matches[1])];
		}

		self::assertSame([], array_values(array_diff(array_unique($texts), array_keys($catalog['translations']))), 'l10n/de.json and l10n/de.js have no translation of these texts.');
	}

	public function testFormBelongsToTheSectionOfTheApp(): void {
		$settings = $this->adminSettings();
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text === 'Paperless Sync' ? 'Paperless-Synchronisation' : $text);
		$section = new AdminSection($l10n, $this->urlGenerator);

		self::assertSame($section->getID(), $settings->getSection());
		self::assertSame(AppConstants::APP_ID, $section->getID());
		self::assertSame('Paperless-Synchronisation', $section->getName());
		self::assertSame('/apps/paperless_sync/img/app-dark.svg', $section->getIcon());
		self::assertSame(55, $section->getPriority());
		self::assertSame(55, $settings->getPriority());
	}

	/**
	 * Administration privileges of Nextcloud offers only such a setting, under the name of its section
	 * when it names none itself. The form is the only one of the section, and the section says it all.
	 */
	public function testAdministrationPrivilegesOffersTheFormUnderTheNameOfItsSection(): void {
		$settings = $this->adminSettings();

		self::assertInstanceOf(IDelegatedSettings::class, $settings);
		self::assertNull($settings->getName());
	}

	/**
	 * What this names, a delegated group may write with the provisioning API of Nextcloud, past every
	 * check of ConfigService. The form saves through the routes of the app, so it names nothing.
	 */
	public function testADelegatedGroupGetsNoKeyOfTheAppConfigurationPastTheChecks(): void {
		self::assertSame([], $this->adminSettings()->getAuthorizedAppConfig());
	}

	private function adminSettings(): AdminSettings {
		$initialState = $this->createStub(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(function (string $key, mixed $data): void {
			$this->initialState[$key] = $data;
		});

		$status = $this->statusService(new TestClock());
		$formatter = $this->createStub(IDateTimeFormatter::class);
		$formatter->method('formatTimeSpan')->willReturn('vor 2 Stunden');

		return new AdminSettings(
			$this->configService(),
			$status,
			$this->urlGenerator,
			$initialState,
			new SyncHealth($status, $this->configService(), $this->germanL10n(), $formatter, $this->urlGenerator),
			new BackgroundJobMode($this->appConfig(), $this->configService(), $this->germanL10n()),
			$this->webhookService(new TestClock()),
			$this->germanL10n(),
			new GettingStarted($status, $this->germanL10n()),
			$this->healthToken(new TestClock()),
			$this->richTextFormatter(),
		);
	}
}
