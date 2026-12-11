<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\AuditLog;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/** @psalm-api */
class AuditLogger {
	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * @param array{host: string, port: int, user: string, database: string, driver: string, passwordSet: bool} $override
	 */
	public function databaseOverrideUpdated(array $override, bool $passwordChanged): void {
		$this->log('serverinfo.database_override.updated', 'The database check override connection was updated: host %s, port %s, user %s, database %s, driver %s, password changed %s', [
			'host' => $override['host'],
			'port' => $override['port'],
			'user' => $override['user'],
			'database' => $override['database'],
			'driver' => $override['driver'],
			'passwordChanged' => $passwordChanged ? 'yes' : 'no',
		]);
	}

	public function databaseOverridePasswordDeleted(): void {
		$this->log('serverinfo.database_override.password_deleted', 'The stored password of the database check override connection was deleted');
	}

	/**
	 * @param array<string, string|int> $parameters
	 */
	private function log(string $operation, string $message, array $parameters = []): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters, false, $operation));
	}
}
