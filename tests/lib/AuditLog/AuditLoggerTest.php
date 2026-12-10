<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests\AuditLog;

use OCA\ServerInfo\AuditLog\AuditLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class AuditLoggerTest extends TestCase {
	private const OVERRIDE = [
		'host' => 'db.example.com',
		'port' => 3306,
		'user' => 'monitor',
		'database' => 'nextcloud',
		'driver' => 'pdo_mysql',
		'passwordSet' => true,
	];

	public static function events(): array {
		return [
			'override updated' => [
				static fn (AuditLogger $logger) => $logger->databaseOverrideUpdated(self::OVERRIDE, true),
				'serverinfo.database_override.updated',
				'The database check override connection was updated: host %s, port %s, user %s, database %s, driver %s, password changed %s',
				['host' => 'db.example.com', 'port' => 3306, 'user' => 'monitor', 'database' => 'nextcloud', 'driver' => 'pdo_mysql', 'passwordChanged' => 'yes'],
			],
			'override updated, password unchanged' => [
				static fn (AuditLogger $logger) => $logger->databaseOverrideUpdated(self::OVERRIDE, false),
				'serverinfo.database_override.updated',
				'The database check override connection was updated: host %s, port %s, user %s, database %s, driver %s, password changed %s',
				['host' => 'db.example.com', 'port' => 3306, 'user' => 'monitor', 'database' => 'nextcloud', 'driver' => 'pdo_mysql', 'passwordChanged' => 'no'],
			],
			'password deleted' => [
				static fn (AuditLogger $logger) => $logger->databaseOverridePasswordDeleted(),
				'serverinfo.database_override.password_deleted',
				'The stored password of the database check override connection was deleted',
				[],
			],
		];
	}

	#[DataProvider('events')]
	public function testDispatchesAuditEvent(callable $action, string $operation, string $message, array $parameters): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (CriticalActionPerformedEvent $event) use ($operation, $message, $parameters): bool {
				$this->assertSame($message, $event->getLogMessage());
				$this->assertSame($parameters, $event->getParameters());
				$this->assertFalse($event->getObfuscateParameters());
				$this->assertSame($operation, $event->getOperation());
				return true;
			}));

		$action(new AuditLogger($dispatcher));
	}
}
