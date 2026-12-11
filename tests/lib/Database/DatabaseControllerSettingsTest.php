<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests\Database;

use OCA\ServerInfo\AuditLog\AuditLogger;
use OCA\ServerInfo\Controller\DatabaseController;
use OCA\ServerInfo\Database\Advisor;
use OCA\ServerInfo\Database\CheckSummary;
use OCA\ServerInfo\Database\DatabaseProbe;
use OCA\ServerInfo\Database\LiveMetrics;
use OCA\ServerInfo\Database\RuleSet\Mysql;
use OCA\ServerInfo\Database\RuleSet\Postgres;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\Security\ICredentialsManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class DatabaseControllerSettingsTest extends \Test\TestCase {
	private IConfig&MockObject $config;
	private ICredentialsManager&MockObject $credentials;
	private DatabaseProbe&MockObject $probe;
	private AuditLogger&MockObject $auditLogger;
	private array $stored = [
		'override.host' => 'db.example.com',
		'override.port' => '3306',
		'override.user' => 'monitor',
		'override.database' => 'nextcloud',
		'override.driver' => 'pdo_mysql',
	];

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->credentials = $this->createMock(ICredentialsManager::class);
		$this->probe = $this->createMock(DatabaseProbe::class);
		$this->auditLogger = $this->createMock(AuditLogger::class);

		$this->config->method('getAppValue')
			->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->stored[$key] ?? $default);
		$this->config->method('setAppValue')
			->willReturnCallback(function (string $app, string $key, string $value): void {
				$this->stored[$key] = $value;
			});
		$this->probe->method('isHostAllowed')->willReturn(true);
	}

	private function controller(): DatabaseController {
		return new DatabaseController(
			'serverinfo',
			$this->createMock(IRequest::class),
			$this->config,
			$this->credentials,
			$this->createMock(ISession::class),
			$this->probe,
			new LiveMetrics($this->probe, $this->createMock(LoggerInterface::class)),
			$this->createMock(Advisor::class),
			$this->createMock(CheckSummary::class),
			new Mysql(),
			new Postgres(),
			$this->createMock(LoggerInterface::class),
			$this->auditLogger,
		);
	}

	public function testChangedSettingIsLogged(): void {
		$this->auditLogger->expects($this->once())
			->method('databaseOverrideUpdated')
			->with($this->callback(fn (array $override): bool => $override['host'] === 'db2.example.com'), false);

		$this->controller()->updateSettings('db2.example.com', 3306, 'monitor', 'nextcloud', 'pdo_mysql');
	}

	public function testNewPasswordIsLogged(): void {
		$this->auditLogger->expects($this->once())
			->method('databaseOverrideUpdated')
			->with($this->anything(), true);
		$this->auditLogger->expects($this->never())->method('databaseOverridePasswordDeleted');

		$this->controller()->updateSettings('db.example.com', 3306, 'monitor', 'nextcloud', 'pdo_mysql', 'secret');
	}

	public function testUnchangedSaveIsNotLogged(): void {
		$this->auditLogger->expects($this->never())->method($this->anything());

		$this->controller()->updateSettings('db.example.com', 3306, 'monitor', 'nextcloud', 'pdo_mysql');
	}

	public function testRejectedDriverIsNotLogged(): void {
		$this->auditLogger->expects($this->never())->method($this->anything());

		$this->controller()->updateSettings(driver: 'pdo_sqlite');
	}

	public function testClearedPasswordIsLogged(): void {
		$this->credentials->expects($this->once())->method('delete')->willReturn(1);

		$this->auditLogger->expects($this->once())->method('databaseOverridePasswordDeleted');
		$this->auditLogger->expects($this->never())->method('databaseOverrideUpdated');

		$this->controller()->updateSettings(clearPassword: true);
	}

	public function testClearingWithoutStoredPasswordLogsNothing(): void {
		$this->credentials->method('delete')->willReturn(0);
		$this->auditLogger->expects($this->never())->method($this->anything());

		$this->controller()->updateSettings(clearPassword: true);
	}

	public function testRejectedHostIsNotLogged(): void {
		$this->probe = $this->createMock(DatabaseProbe::class);
		$this->probe->method('isHostAllowed')->willReturn(false);
		$this->auditLogger->expects($this->never())->method($this->anything());

		$this->controller()->updateSettings('evil.example.com');
	}
}
