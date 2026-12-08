<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests;

use OCA\ServerInfo\Collector\BackgroundJobs;
use OCA\ServerInfo\Collector\Cron;
use OCA\ServerInfo\Controller\PageController;
use OCA\ServerInfo\LiveData;
use OCA\ServerInfo\StaticData;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;

class PageControllerTest extends \Test\TestCase {
	private IGroupManager&MockObject $groupManager;
	private StaticData&MockObject $staticData;

	protected function setUp(): void {
		parent::setUp();

		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->staticData = $this->createMock(StaticData::class);
	}

	private function getController(?IUserSession $userSession): PageController {
		return new PageController(
			'serverinfo',
			$this->createMock(IRequest::class),
			$this->createMock(IConfig::class),
			$this->groupManager,
			$userSession,
			$this->staticData,
			$this->createMock(LiveData::class),
			$this->createMock(Cron::class),
			$this->createMock(BackgroundJobs::class),
		);
	}

	private function getUserSession(string $uid): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		return $userSession;
	}

	public function testPhpinfoLinkHiddenFromDelegatedUser(): void {
		$this->staticData->method('getData')->willReturn(['phpinfo' => true]);
		$this->groupManager->method('isAdmin')->with('delegated')->willReturn(false);

		$response = $this->getController($this->getUserSession('delegated'))->data();

		$this->assertSame(['phpinfo' => false], $response->getData());
	}

	public function testPhpinfoLinkVisibleToFullAdmin(): void {
		$this->staticData->method('getData')->willReturn(['phpinfo' => true]);
		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);

		$response = $this->getController($this->getUserSession('admin'))->data();

		$this->assertSame(['phpinfo' => true], $response->getData());
	}
}
