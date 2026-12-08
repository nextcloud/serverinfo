<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Controller;

use OCA\ServerInfo\Collector\BackgroundJobs;
use OCA\ServerInfo\Collector\Cron;
use OCA\ServerInfo\LiveData;
use OCA\ServerInfo\PhpInfoResponse;
use OCA\ServerInfo\Settings\AdminSettings;
use OCA\ServerInfo\StaticData;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\Response;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IConfig $config,
		private IGroupManager $groupManager,
		private ?IUserSession $userSession,
		private StaticData $staticData,
		private LiveData $liveData,
		private Cron $cron,
		private BackgroundJobs $backgroundJobs,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * One-time snapshot of static/slow-changing server data for the admin page.
	 */
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	public function data(): JSONResponse {
		$data = $this->staticData->getData();
		$data['phpinfo'] = $data['phpinfo'] && $this->isFullAdmin();

		return new JSONResponse($data);
	}

	/**
	 * request data update
	 */
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	public function update(): JSONResponse {
		return new JSONResponse($this->liveData->getData());
	}

	/**
	 * Data cheap enough to re-read every minute. Anything scanning a large
	 * table belongs in data() instead.
	 */
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	public function periodic(): JSONResponse {
		return new JSONResponse([
			'cron' => $this->cron->get(),
			'backgroundJobs' => $this->backgroundJobs->get(),
		]);
	}

	/**
	 * @NoCSRFRequired
	 */
	public function phpinfo(): Response {
		// phpinfo can expose environment variables and paths, so it stays full-admin.
		if ($this->config->getAppValue($this->appName, 'phpinfo', 'no') === 'yes') {
			return new PhpInfoResponse();
		}
		return new NotFoundResponse();
	}

	private function isFullAdmin(): bool {
		$user = $this->userSession?->getUser();

		return $user !== null && $this->groupManager->isAdmin($user->getUID());
	}
}
