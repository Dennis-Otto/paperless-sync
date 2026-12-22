<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Doubles;

use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\DocumentLookup;
use OCA\PaperlessSync\Service\PathTemplateService;
use OCA\PaperlessSync\Service\SyncService;
use OCA\PaperlessSync\Service\UserTimeZones;
use OCP\Config\IUserConfig;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/** DocumentLookup and the runs beside it, over the doubles of Paperless, the storage and the states, for the tests of the lookup, its route and its command. */
trait LookedUpDocuments {
	use InMemoryConfiguration;
	use RecordedActivities;
	use RecordedNotifications;

	private TestPaperlessClient $paperless;
	private TestStorage $storage;
	private TestStateRepository $state;
	private ConfigService $configService;
	private SyncService $service;
	private DocumentLookup $lookup;

	/** @param array<string, bool|int|string> $settings */
	private function connect(array $settings = []): void {
		$clock = new TestClock();
		$this->paperless = new TestPaperlessClient();
		$this->paperless->users = ['1' => 'alice', '2' => 'bob', '9' => 'paperless-sync'];
		$this->paperless->accountId = 9;
		$this->paperless->tagInfo = ['names' => ['5' => 'Private', '6' => 'Household', '7' => 'New'], 'inbox' => ['7']];
		$this->storage = new TestStorage();
		$this->state = new TestStateRepository();
		$this->usersOfNextcloud = ['paperless', 'alice', 'bob'];
		$this->configService = $this->configService();
		$this->configService->save($settings + self::validSettings() + ['enabled' => true, 'path_template' => '{{ title }} [P{{ id }}]{{ extension }}', 'base_path' => 'Paperless'], 'test-token');
		$logger = $this->createStub(LoggerInterface::class);
		$status = $this->statusService($clock);
		$userConfig = $this->createStub(IUserConfig::class);
		$userConfig->method('getValueString')->willReturn('');
		$this->service = new SyncService(
			$this->configService, $this->paperless, $this->storage, $this->state, new PathTemplateService(), $status,
			$this->createStub(ILockingProvider::class), $logger, $clock, $this->activityPublisher($this->storage, $logger),
			new UserTimeZones($userConfig, new TestTimeZones()),
			$this->notificationPublisher($status, $this->storage, $clock, $logger),
			$this->systemTagService($this->storage), $this->ownerMapping(),
		);
		$this->lookup = new DocumentLookup($this->configService, $this->paperless, $this->state, $this->service);
	}

	/**
	 * A document of Paperless, which the lookup and the runs find.
	 *
	 * @param array<string, mixed> $values
	 */
	private function document(int $id, array $values = []): void {
		$this->paperless->documents[] = $values + ['id' => $id, 'title' => 'Letter', 'correspondent' => null, 'document_type' => null, 'storage_path' => null, 'tags' => [], 'created' => '2026-08-26', 'added' => '2026-08-26T10:00:00+02:00', 'modified' => '2026-08-26T10:00:00+02:00', 'archive_serial_number' => null, 'original_file_name' => 'letter.pdf', 'archived_file_name' => 'letter.pdf', 'owner' => null, 'mime_type' => 'application/pdf', 'page_count' => 1, 'custom_fields' => []];
		$this->paperless->contents[$id] = "%PDF-{$id}";
	}
}
