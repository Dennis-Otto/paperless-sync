<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Notification;

use OCA\PaperlessSync\AppInfo\AppConstants;
use OCA\PaperlessSync\Service\ConfigService;
use OCA\PaperlessSync\Service\StatusService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Puts the notifications of NotificationPublisher into words, in the language of the reader, with a
 * link to the settings of the app, to the file of the inbox or to the file sent from Files, or to
 * the document in Paperless that a sent file became.
 */
final class Notifier implements INotifier {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private StatusService $status,
		private ConfigService $config,
	) {
	}

	public function getID(): string {
		return AppConstants::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(AppConstants::APP_ID)->t('Paperless Sync');
	}

	/**
	 * @throws UnknownNotificationException for a notification of another app, or one that it can't read
	 * @throws AlreadyProcessedException for the notification of a failing mirror that works again
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== AppConstants::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(AppConstants::APP_ID, $languageCode);
		$parameters = $notification->getSubjectParameters();
		switch ($notification->getSubject()) {
			case NotificationPublisher::SUBJECT_FAILING:
				$this->failing($l, $notification);
				break;
			case NotificationPublisher::SUBJECT_IMPORT_FAILED:
				$this->import($notification, $parameters, $l->t('Paperless could not import {file}'));
				break;
			case NotificationPublisher::SUBJECT_IMPORT_REJECTED:
				$this->import($notification, $parameters, $l->t('Paperless refused {file}; it stays in the inbox until it changes'));
				break;
			case NotificationPublisher::SUBJECT_SEND_IMPORTED:
				// The reason of an imported file is why Paperless refused its owner (#439).
				if (isset($parameters['reason']) && is_string($parameters['reason']) && $parameters['reason'] !== '') {
					$parameters['reason'] = $l->t('The document keeps the owner that Paperless gave it, as Paperless refused to change it: %s', [$parameters['reason']]);
				}
				$this->import($notification, $parameters, $l->t('{file} is in Paperless now'));
				$this->linkToDocument($notification, $parameters);
				break;
			case NotificationPublisher::SUBJECT_SEND_KNOWN:
				$this->import($notification, $parameters, $l->t('Paperless already has {file}'));
				$this->linkToDocument($notification, $parameters);
				break;
			case NotificationPublisher::SUBJECT_SEND_FAILED:
				$this->import($notification, $parameters, $l->t('Paperless could not import {file}'));
				break;
			case NotificationPublisher::SUBJECT_SEND_REFUSED:
				$this->import($notification, $parameters, $l->t('Paperless refused {file}'));
				break;
			case NotificationPublisher::SUBJECT_SEND_GONE:
				// The file is gone, or the user may no longer read it: a link to it would find nothing.
				$file = isset($parameters['file']) && is_array($parameters['file']) ? $parameters['file'] : [];
				$this->import($notification, ['file' => ['id' => 0] + $file] + $parameters, $l->t('Paperless Sync could not send {file}: it was deleted, or you may no longer read it'));
				break;
			case NotificationPublisher::SUBJECT_SEND_UNFOLLOWED:
				$parameters['reason'] = $l->t('A day after the upload, Paperless has no document with its content, and it does not show Paperless Sync what became of the upload. Look for the document in Paperless, and send the file again if it is not there. An administrator can give the account of Paperless Sync the permission View for Paperless Tasks; Paperless Sync then tells you how each import ends.');
				$this->import($notification, $parameters, $l->t('It is not known whether {file} is in Paperless'));
				break;
			case NotificationPublisher::SUBJECT_SENT_WITHOUT_TAGS:
				$this->sentWithoutTags($l, $notification, $parameters);
				break;
			case NotificationPublisher::SUBJECT_TARGET_USER_DELETED:
				$this->targetUserDeleted($l, $notification, $parameters);
				break;
			default:
				throw new UnknownNotificationException();
		}

		return $notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppConstants::APP_ID, 'app-dark.svg')));
	}

	/**
	 * "Paperless Sync failed 3 times in a row", with the error of the last run below it, in the
	 * language of the reader when the app wrote it, and a link to the settings, at the setting that
	 * the error names as the way out, if any. It names the row as it is when the reader opens it, and
	 * goes away once a run succeeded, also when the success could not remove it.
	 */
	private function failing(IL10N $l, INotification $notification): void {
		$failures = $this->status->failures();
		if ($failures['runs'] === 0) {
			throw new AlreadyProcessedException();
		}
		$subject = $failures['failed']
			? $l->n('Paperless Sync failed %n time in a row', 'Paperless Sync failed %n times in a row', $failures['runs'])
			: $l->n('Paperless Sync completed with errors %n time in a row', 'Paperless Sync completed with errors %n times in a row', $failures['runs']);
		$failure = $this->status->lastFailure();
		$notification->setParsedSubject($subject)->setLink($this->settings($failure->setting ?? ''));
		$error = mb_substr($failure?->translated($l) ?? $failures['error'], 0, NotificationPublisher::ERROR_LIMIT);
		if ($error !== '') {
			// The error is text, never a template, so it is the plain message: a brace in it stays as it is.
			$notification->setParsedMessage($error);
		}
	}

	/**
	 * "Nextcloud deleted dennis, the target user of Paperless Sync", with what that means below it
	 * and a link to the settings. It goes away once the settings name another target user; a new
	 * account with the same ID keeps it, as that account would get every document.
	 *
	 * @param array<array-key, mixed> $parameters
	 * @throws UnknownNotificationException for a notification without its user
	 * @throws AlreadyProcessedException once the settings name another target user
	 */
	private function targetUserDeleted(IL10N $l, INotification $notification, array $parameters): void {
		$user = isset($parameters['user']) && is_string($parameters['user']) ? $parameters['user'] : '';
		if ($user === '') {
			throw new UnknownNotificationException();
		}
		if (mb_strtolower($this->config->targetUser()) !== mb_strtolower($user)) {
			throw new AlreadyProcessedException();
		}
		$notification->setParsedSubject($l->t('Nextcloud deleted %s, the target user of Paperless Sync', [$user]))
			->setParsedMessage($l->t('Every run fails until you choose another target user. A new account with the ID %s would get every document.', [$user]))
			->setLink($this->settings('target_user'));
	}

	/** The settings page, which js/settings.js opens at the setting with that name, or at its top for ''. */
	private function settings(string $setting): string {
		return $this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => AppConstants::APP_ID]) . ($setting === '' ? '' : '#' . $setting);
	}

	/**
	 * "Sent to Paperless without the tags Scans, Taxes", with the files below it and what brings the
	 * tags back.
	 *
	 * @param array<array-key, mixed> $parameters
	 * @throws UnknownNotificationException for a notification without its tags or files
	 */
	private function sentWithoutTags(IL10N $l, INotification $notification, array $parameters): void {
		$tags = isset($parameters['tags']) && is_string($parameters['tags']) ? $parameters['tags'] : '';
		$files = isset($parameters['files']) && is_string($parameters['files']) ? $parameters['files'] : '';
		if ($tags === '' || $files === '') {
			throw new UnknownNotificationException();
		}
		$notification->setParsedSubject($l->t('Sent to Paperless without %s', [$tags]))
			->setParsedMessage($l->t('The account of Paperless Sync sees no tag of such a name in Paperless, or no document type, correspondent or value of a custom field that such a folder names, so these files went there without it: %s. Ask an administrator to create it in Paperless or to share it with the account, or, for tags, to turn on "Create missing tags".', [$files]));
	}

	/**
	 * The notification of a file that Paperless has opens its document in Paperless, as "Open in
	 * Paperless" in Files does.
	 *
	 * @param array<array-key, mixed> $parameters
	 */
	private function linkToDocument(INotification $notification, array $parameters): void {
		$document = isset($parameters['document']) && is_int($parameters['document']) ? $parameters['document'] : 0;
		$url = isset($parameters['url']) && is_string($parameters['url']) ? $parameters['url'] : '';
		if ($document > 0 && $url !== '') {
			$notification->setLink(rtrim($url, '/') . '/documents/' . $document . '/details');
		}
	}

	/**
	 * "Paperless could not import broken.pdf", with the reason of Paperless below it and a link to
	 * the file.
	 *
	 * @param array<array-key, mixed> $parameters
	 * @throws UnknownNotificationException for a notification without its file
	 */
	private function import(INotification $notification, array $parameters, string $subject): void {
		$file = isset($parameters['file']) && is_array($parameters['file']) ? $parameters['file'] : [];
		if (!isset($file['id'], $file['path']) || !is_int($file['id']) || !is_string($file['path']) || $file['path'] === '') {
			throw new UnknownNotificationException();
		}
		$id = $file['id'];
		$path = $file['path'];
		$name = basename($path);
		if ($id > 0) {
			$link = $this->urlGenerator->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $id]);
			$object = ['type' => 'file', 'id' => (string)$id, 'name' => $name, 'path' => $path, 'link' => $link];
			$notification->setLink($link);
		} else {
			// A file that is gone has its name alone.
			$object = ['type' => 'highlight', 'id' => $path, 'name' => $name];
		}
		$notification->setParsedSubject(str_replace('{file}', $name, $subject))
			->setRichSubject($subject, ['file' => $object]);
		if (isset($parameters['reason']) && is_string($parameters['reason']) && $parameters['reason'] !== '') {
			$notification->setParsedMessage($parameters['reason']);
		}
	}
}
