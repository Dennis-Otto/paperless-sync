<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Controller;

use OCA\PaperlessSync\Controller\DirectoryController;
use OCA\PaperlessSync\Controller\DocumentController;
use OCA\PaperlessSync\Controller\FileActionController;
use OCA\PaperlessSync\Controller\FolderInfoController;
use OCA\PaperlessSync\Controller\HealthController;
use OCA\PaperlessSync\Controller\SettingsController;
use OCA\PaperlessSync\Controller\StatusApiController;
use OCA\PaperlessSync\Controller\SyncController;
use OCA\PaperlessSync\Controller\TagSharesController;
use OCA\PaperlessSync\Controller\WebhookController;
use OCA\PaperlessSync\Settings\AdminSettings;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\SubAdminRequired;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Nextcloud loads routes from appinfo/routes.php only for apps that are already loaded,
 * so a settings page rendered before the app was loaded got empty request URLs.
 * Attribute routes are loaded for every enabled app.
 */
final class ControllerRoutesTest extends TestCase {
	/**
	 * @return array<string, array{class-string, string, string, string}>
	 */
	public static function routes(): array {
		return [
			'settings save' => [SettingsController::class, 'save', 'POST', '/settings'],
			'settings reset' => [SettingsController::class, 'reset', 'DELETE', '/settings'],
			'settings test' => [SettingsController::class, 'test', 'POST', '/settings/test'],
			'settings preview' => [SettingsController::class, 'preview', 'POST', '/settings/preview'],
			'settings tags of Paperless' => [SettingsController::class, 'tags', 'GET', '/settings/paperless/tags'],
			'saved views of Paperless' => [SettingsController::class, 'views', 'GET', '/settings/paperless/views'],
			'settings account' => [SettingsController::class, 'account', 'POST', '/settings/account'],
			'users to pick' => [DirectoryController::class, 'users', 'GET', '/settings/users'],
			'user of the field' => [DirectoryController::class, 'user', 'GET', '/settings/users/{id}'],
			'groups to pick' => [DirectoryController::class, 'groups', 'GET', '/settings/groups'],
			'shares past the tags of a user' => [TagSharesController::class, 'shares', 'GET', '/settings/user-tags/shares'],
			'remove the shares past the tags' => [TagSharesController::class, 'remove', 'DELETE', '/settings/user-tags/shares'],
			'look up a document' => [DocumentController::class, 'explain', 'GET', '/settings/document'],
			'sync run' => [SyncController::class, 'run', 'POST', '/sync/run'],
			'sync status' => [SyncController::class, 'status', 'GET', '/sync/status'],
			'write copies again' => [SyncController::class, 'forget', 'POST', '/sync/forget'],
			'webhook' => [WebhookController::class, 'receive', 'POST', '/api/v1/webhook'],
			'webhook state' => [WebhookController::class, 'state', 'GET', '/settings/webhook'],
			'webhook secret' => [WebhookController::class, 'create', 'POST', '/settings/webhook'],
			'webhook off' => [WebhookController::class, 'remove', 'DELETE', '/settings/webhook'],
			'health check' => [HealthController::class, 'check', 'GET', '/api/v1/health'],
			'health check state' => [HealthController::class, 'state', 'GET', '/settings/health-token'],
			'health check token' => [HealthController::class, 'create', 'POST', '/settings/health-token'],
			'health check token revoked' => [HealthController::class, 'remove', 'DELETE', '/settings/health-token'],
			'send to Paperless from Files' => [FileActionController::class, 'send', 'POST', '/api/v1/send'],
			'the note in Files' => [FolderInfoController::class, 'show', 'GET', '/api/v1/folder-info'],
			'a missing document in Files' => [FolderInfoController::class, 'missing', 'GET', '/api/v1/missing-document'],
			'hide the note in Files' => [FolderInfoController::class, 'dismiss', 'POST', '/api/v1/folder-info/dismissed'],
		];
	}

	/**
	 * @param class-string $controller
	 */
	#[DataProvider('routes')]
	public function testEveryActionDeclaresItsRoute(string $controller, string $method, string $verb, string $url): void {
		$attributes = (new ReflectionMethod($controller, $method))->getAttributes(FrontpageRoute::class);

		self::assertCount(1, $attributes);
		$route = $attributes[0]->newInstance();
		self::assertSame($verb, $route->getVerb());
		self::assertSame($url, $route->getUrl());
	}

	/**
	 * The actions of every controller in lib/Controller that have a route, found by their attributes,
	 * so that no list of this test can miss a new one.
	 *
	 * @return array<string, ReflectionMethod>
	 */
	private static function actions(): array {
		$actions = [];
		foreach (glob(__DIR__ . '/../../../lib/Controller/*.php') ?: [] as $file) {
			/** @var class-string $controller */
			$controller = 'OCA\\PaperlessSync\\Controller\\' . basename($file, '.php');
			foreach ((new ReflectionClass($controller))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				if ($method->getAttributes(FrontpageRoute::class) !== [] || $method->getAttributes(ApiRoute::class) !== []) {
					$actions["{$controller}::{$method->getName()}"] = $method;
				}
			}
		}

		return $actions;
	}

	/** The list above has every route of the app but that of the OCS API, so a new one is checked as well. */
	public function testTheListHasEveryRouteOfThePages(): void {
		$listed = array_map(static fn (array $route): string => "{$route[0]}::{$route[1]}", array_values(self::routes()));
		$listed[] = StatusApiController::class . '::status';

		self::assertEqualsCanonicalizing(array_keys(self::actions()), $listed);
	}

	/**
	 * Who may call a route besides an administrator and their delegates: a new route that lets every
	 * user in, or anyone without an account, or skips the check against requests of other sites, is
	 * a decision that this list has to say.
	 */
	public function testOnlyTheseRoutesAreOpenToMoreThanTheAdministrators(): void {
		$open = [];
		foreach (self::actions() as $name => $method) {
			$attributes = array_filter([NoAdminRequired::class, SubAdminRequired::class, PublicPage::class, NoCSRFRequired::class], static fn (string $attribute): bool => $method->getAttributes($attribute) !== []);
			if ($attributes !== []) {
				$open[$name] = array_values($attributes);
			}
		}

		self::assertSame([
			FileActionController::class . '::send' => [NoAdminRequired::class],
			FolderInfoController::class . '::show' => [NoAdminRequired::class],
			FolderInfoController::class . '::missing' => [NoAdminRequired::class],
			FolderInfoController::class . '::dismiss' => [NoAdminRequired::class],
			HealthController::class . '::check' => [PublicPage::class, NoCSRFRequired::class],
			WebhookController::class . '::receive' => [PublicPage::class, NoCSRFRequired::class],
		], $open);
	}

	/** The status of the OCS API has its route there alone, which StatusApiControllerTest checks. */
	public function testTheStatusApiHasNoRouteOfThePages(): void {
		self::assertSame([], (new ReflectionMethod(StatusApiController::class, 'status'))->getAttributes(FrontpageRoute::class));
	}

	/**
	 * Every route of the settings page, found by its attribute, so that a new route can't be
	 * forgotten: without the attribute of the delegated settings, the page would break for the
	 * delegated group alone.
	 *
	 * @return array<string, array{ReflectionMethod}>
	 */
	public static function routesOfTheSettingsPage(): array {
		$routes = [];
		foreach (self::actions() as $name => $method) {
			// The webhook itself is for a workflow of Paperless, the health check and the status of the
			// OCS API for a monitor, and the routes of every user for Files, not for the page.
			if ($method->getAttributes(FrontpageRoute::class) !== [] && $method->getAttributes(PublicPage::class) === [] && $method->getAttributes(NoAdminRequired::class) === []) {
				$routes[$name] = [$method];
			}
		}

		return $routes;
	}

	public function testTheRoutesOfTheSettingsPageAreAllFound(): void {
		self::assertCount(22, self::routesOfTheSettingsPage());
	}

	/**
	 * Administrators and the group that they delegate the settings to, as Nextcloud checks it by this
	 * attribute, and no one else: each of the others would let more people in, or skip the CSRF check.
	 */
	#[DataProvider('routesOfTheSettingsPage')]
	public function testEveryRouteOfTheSettingsPageIsForAdministratorsAndTheirDelegates(ReflectionMethod $method): void {
		$delegated = $method->getAttributes(AuthorizedAdminSetting::class);

		self::assertCount(1, $delegated);
		self::assertSame(AdminSettings::class, $delegated[0]->newInstance()->getSettings());
		foreach ([NoAdminRequired::class, SubAdminRequired::class, NoCSRFRequired::class] as $attribute) {
			self::assertSame([], $method->getAttributes($attribute), $attribute);
		}
	}

	/** A delegate confirms their password for the same actions as an administrator. */
	public function testWhatChangesTheConnectionAsksForThePasswordAlsoOfADelegate(): void {
		$confirmed = [];
		foreach (self::routesOfTheSettingsPage() as $name => [$method]) {
			if ($method->getAttributes(PasswordConfirmationRequired::class) !== []) {
				$confirmed[] = $name;
			}
		}

		self::assertSame([
			HealthController::class . '::create',
			HealthController::class . '::remove',
			SettingsController::class . '::save',
			SettingsController::class . '::test',
			SettingsController::class . '::reset',
			SettingsController::class . '::account',
			TagSharesController::class . '::remove',
			WebhookController::class . '::create',
			WebhookController::class . '::remove',
		], $confirmed);
	}

	/** The status for monitors takes an app password of an administrator, and no delegation. */
	public function testTheStatusApiStaysWithTheAdministrators(): void {
		$method = new ReflectionMethod(StatusApiController::class, 'status');

		self::assertSame([], $method->getAttributes(AuthorizedAdminSetting::class));
		self::assertSame([], $method->getAttributes(NoAdminRequired::class));
	}

	public function testNoRoutesComeFromTheLegacyRoutesFile(): void {
		self::assertFileDoesNotExist(__DIR__ . '/../../../appinfo/routes.php');
	}
}
