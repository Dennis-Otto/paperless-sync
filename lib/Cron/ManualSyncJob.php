<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Cron;

use OCA\PaperlessSync\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The run that "Synchronize now" queues: Nextcloud starts it with its next background jobs, once,
 * and the request that queued it has answered long before. A run may take longer than a web server
 * or a proxy waits for an answer; here, it takes as long as it needs, as a scheduled run does, and
 * the settings page follows it through the status.
 */
final class ManualSyncJob extends QueuedJob {
	/** How long the run waits for another run to end before it tries again, in seconds. */
	public const RETRY_DELAY = 60;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		ITimeFactory $time,
		private SavedSettings $savedSettings,
		private SyncService $syncService,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setAllowParallelRuns(false);
	}

	/** @param mixed $argument the administrator who pressed the button, as {"author": user ID} */
	protected function run(mixed $argument): void {
		// First, as a worker that keeps running would otherwise run it with the settings of its start.
		$this->savedSettings->reload();
		/** @psalm-suppress MixedAssignment the argument is the JSON that the job list stored, checked below */
		$author = is_array($argument) ? ($argument['author'] ?? '') : '';
		$author = is_string($author) ? $author : '';
		try {
			$this->syncService->run(false, author: $author);
		} catch (LockedException) {
			// Another run holds the lock, such as a scheduled run, but also a dry-run or forgetting
			// copies, which don't make the changes of this run: it tries again, as often as it takes
			// to get the lock. After a run, it finds little to change. It waits a minute each time:
			// the cron run or the worker that started it would otherwise start it again at once, over
			// and over, for as long as the other run takes.
			$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::RETRY_DELAY, $argument);
			$this->logger->info('Paperless synchronization by hand postponed: another run is active.');
		} catch (\Throwable $exception) {
			// Only the message: the synchronization has logged the failure with its trace already.
			$this->logger->error('Paperless synchronization by hand failed: {error}', ['error' => $exception->getMessage()]);
		}
	}
}
