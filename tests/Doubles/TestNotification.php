<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Doubles;

use DateTime;
use LogicException;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use OCP\Notification\InvalidValueException;

/**
 * A notification as Nextcloud keeps it: what the app sets is what it reads back, and a value that
 * Nextcloud refuses is refused here as well, such as an ID of an object of 65 bytes. Unlike
 * Nextcloud, it checks no rich objects; NotifierTest checks them itself.
 */
final class TestNotification implements INotification {
	private string $app = '';
	private string $user = '';
	private ?DateTime $dateTime = null;
	private string $objectType = '';
	private string $objectId = '';
	private string $subject = '';
	private array $subjectParameters = [];
	private string $parsedSubject = '';
	private string $richSubject = '';
	/** @var array<string, array<string, string>> */
	private array $richSubjectParameters = [];
	private string $message = '';
	private array $messageParameters = [];
	private string $parsedMessage = '';
	private string $link = '';
	private string $icon = '';

	public function setApp(string $app): INotification {
		self::requireValue('app', $app, 32, true);
		$this->app = $app;
		return $this;
	}

	public function getApp(): string {
		return $this->app;
	}

	public function setUser(string $user): INotification {
		self::requireValue('user', $user, 64, true);
		$this->user = $user;
		return $this;
	}

	public function getUser(): string {
		return $this->user;
	}

	public function setDateTime(DateTime $dateTime): INotification {
		$this->dateTime = $dateTime;
		return $this;
	}

	public function getDateTime(): DateTime {
		return $this->dateTime ?? throw new LogicException('The notification has no time.');
	}

	public function setObject(string $type, string $id): INotification {
		self::requireValue('objectType', $type, 64, true);
		self::requireValue('objectId', $id, 64, true);
		$this->objectType = $type;
		$this->objectId = $id;
		return $this;
	}

	public function getObjectType(): string {
		return $this->objectType;
	}

	public function getObjectId(): string {
		return $this->objectId;
	}

	public function setSubject(string $subject, array $parameters = []): INotification {
		self::requireValue('subject', $subject, 64, true);
		$this->subject = $subject;
		$this->subjectParameters = $parameters;
		return $this;
	}

	public function getSubject(): string {
		return $this->subject;
	}

	public function getSubjectParameters(): array {
		return $this->subjectParameters;
	}

	public function setParsedSubject(string $subject): INotification {
		self::requireValue('parsedSubject', $subject, PHP_INT_MAX, true);
		$this->parsedSubject = $subject;
		return $this;
	}

	public function getParsedSubject(): string {
		return $this->parsedSubject;
	}

	public function setRichSubject(string $subject, array $parameters = []): INotification {
		$this->richSubject = $subject;
		/** @var array<string, array<string, string>> $parameters */
		$this->richSubjectParameters = $parameters;
		return $this;
	}

	public function getRichSubject(): string {
		return $this->richSubject;
	}

	/** @return array<string, array<string, string>> */
	public function getRichSubjectParameters(): array {
		return $this->richSubjectParameters;
	}

	public function setMessage(string $message, array $parameters = []): INotification {
		self::requireValue('message', $message, 64, true);
		$this->message = $message;
		$this->messageParameters = $parameters;
		return $this;
	}

	public function getMessage(): string {
		return $this->message;
	}

	public function getMessageParameters(): array {
		return $this->messageParameters;
	}

	public function setParsedMessage(string $message): INotification {
		self::requireValue('parsedMessage', $message, PHP_INT_MAX, true);
		$this->parsedMessage = $message;
		return $this;
	}

	public function getParsedMessage(): string {
		return $this->parsedMessage;
	}

	public function setRichMessage(string $message, array $parameters = []): INotification {
		throw new LogicException('Paperless Sync sets no rich message.');
	}

	public function getRichMessage(): string {
		return '';
	}

	public function getRichMessageParameters(): array {
		return [];
	}

	public function setLink(string $link): INotification {
		self::requireAddress('link', $link);
		$this->link = $link;
		return $this;
	}

	public function getLink(): string {
		return $this->link;
	}

	public function setIcon(string $icon): INotification {
		self::requireAddress('icon', $icon);
		$this->icon = $icon;
		return $this;
	}

	public function getIcon(): string {
		return $this->icon;
	}

	public function setPriorityNotification(bool $priorityNotification): INotification {
		throw new LogicException('Paperless Sync sends no priority notifications.');
	}

	public function isPriorityNotification(): bool {
		return false;
	}

	public function createAction(): IAction {
		throw new LogicException('Paperless Sync adds no actions.');
	}

	public function addAction(IAction $action): INotification {
		throw new LogicException('Paperless Sync adds no actions.');
	}

	public function getActions(): array {
		return [];
	}

	public function addParsedAction(IAction $action): INotification {
		throw new LogicException('Paperless Sync adds no actions.');
	}

	public function getParsedActions(): array {
		return [];
	}

	public function isValid(): bool {
		return $this->app !== '' && $this->user !== '' && $this->dateTime !== null && $this->objectType !== '' && $this->objectId !== '' && $this->subject !== '';
	}

	public function isValidParsed(): bool {
		return $this->isValid() && $this->parsedSubject !== '';
	}

	/** As Nextcloud, which takes only a whole address, for the clients of the desktop and the phone. */
	private static function requireAddress(string $name, string $value): void {
		self::requireValue($name, $value, 4000, true);
		if (!str_starts_with($value, 'http://') && !str_starts_with($value, 'https://')) {
			throw new InvalidValueException($name);
		}
	}

	/** As Nextcloud, which counts the bytes: a longer value, or an empty one where it needs one, is refused. */
	private static function requireValue(string $name, string $value, int $limit, bool $needed): void {
		if (strlen($value) > $limit || ($needed && $value === '')) {
			throw new InvalidValueException($name);
		}
	}
}
