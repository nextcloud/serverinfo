<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests\Database;

use OCA\ServerInfo\AppInfo\Application;
use OCA\ServerInfo\Controller\DatabaseController;
use OCA\ServerInfo\Database\Advisor;
use OCA\ServerInfo\Database\CheckSummary;
use OCA\ServerInfo\Database\DatabaseProbe;
use OCA\ServerInfo\Database\ExpressionEvaluator;
use OCA\ServerInfo\Database\LiveMetrics;
use OCA\ServerInfo\Database\RuleSet\Mysql;
use OCA\ServerInfo\Database\RuleSet\Postgres;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICredentialsManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class DatabaseControllerSettingsTest extends \Test\TestCase {
	private IConfig&MockObject $config;
	private ICredentialsManager&MockObject $credentials;
	private IGroupManager&MockObject $groupManager;
	private IRequest&MockObject $request;
	private ISession&MockObject $session;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->credentials = $this->createMock(ICredentialsManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->request = $this->createMock(IRequest::class);
		$this->session = $this->createMock(ISession::class);
	}

	private function getController(?IUserSession $userSession): DatabaseController {
		$logger = $this->createMock(LoggerInterface::class);
		$probe = $this->createMock(DatabaseProbe::class);

		return new DatabaseController(
			'serverinfo',
			$this->request,
			$this->config,
			$this->credentials,
			$this->session,
			$this->groupManager,
			$userSession,
			$probe,
			new LiveMetrics($probe),
			new Advisor(new ExpressionEvaluator(), $logger),
			$this->createMock(CheckSummary::class),
			new Mysql(),
			new Postgres(),
			$logger,
		);
	}

	private function getUserSession(string $uid): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		return $userSession;
	}

	public function testSettingsDoNotExposeOverrideToDelegatedUser(): void {
		$this->groupManager->method('isAdmin')->with('delegated')->willReturn(false);
		$this->config->expects($this->never())->method('getAppValue');
		$this->credentials->expects($this->never())->method('retrieve');

		$response = $this->getController($this->getUserSession('delegated'))->settings();

		$this->assertSame(['canManage' => false], $response->getData());
	}

	public function testSettingsExposeOverrideToFullAdmin(): void {
		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->config->method('getAppValue')->willReturnMap([
			[Application::APP_ID, 'override.host', '', 'db.internal'],
			[Application::APP_ID, 'override.port', '0', '3306'],
			[Application::APP_ID, 'override.user', '', 'monitoring'],
			[Application::APP_ID, 'override.database', '', 'nextcloud'],
			[Application::APP_ID, 'override.driver', 'pdo_mysql', 'pdo_pgsql'],
		]);
		$this->credentials->method('retrieve')->willReturn('secret');

		$response = $this->getController($this->getUserSession('admin'))->settings();

		$this->assertSame([
			'canManage' => true,
			'override' => [
				'host' => 'db.internal',
				'port' => 3306,
				'user' => 'monitoring',
				'database' => 'nextcloud',
				'driver' => 'pdo_pgsql',
				'passwordSet' => true,
			],
		], $response->getData());
	}
}
