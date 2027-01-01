<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo;

use OCA\ServerInfo\Config\ConfigLexicon;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;

class StorageStatistics {

	public function __construct(
		private IDBConnection $connection,
		private IRootFolder $rootFolder,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
	) {
	}

	public function getStorageStatistics(): array {
		return [
			'num_users' => $this->countUserEntries(),
			'num_disabled_users' => $this->countDisabledUserEntries(),
			'num_files' => $this->getCountOf('filecache'),
			'num_storages' => $this->getCountOf('storages'),
			'num_storages_local' => $this->countStorages('local'),
			'num_storages_home' => $this->countStorages('home'),
			'num_storages_other' => $this->countStorages('other'),
			'size_user_files' => $this->appConfig->getValueInt('serverinfo', ConfigLexicon::SIZE_USER_FILES),
			'size_user_trashbin' => $this->appConfig->getValueInt('serverinfo', ConfigLexicon::SIZE_USER_TRASHBIN),
			'size_appdata_storage' => $this->appConfig->getValueFloat('serverinfo', 'size_appdata_storage'),
			'num_files_appdata' => $this->getCountOf('appdata_files'),
		];
	}

	/**
	 * count number of users
	 */
	protected function countUserEntries(): int {
		return $this->userManager->countSeenUsers();
	}

	protected function countDisabledUserEntries(): int {
		return $this->userManager->countDisabledUsers();
	}

	protected function getCountOf(string $table): int {
		return $this->appConfig->getValueInt('serverinfo', 'cached_count_' . $table);
	}

	public function updateStorageCounts(): void {
		$storageCount = 0;
		$fileCount = 0;
		$userSizes = ['files' => 0, 'files_trashbin' => 0];

		$fileQuery = $this->connection->getQueryBuilder();
		$fileQuery->select($fileQuery->func()->count())
			->from('filecache')
			->where($fileQuery->expr()->eq('storage', $fileQuery->createParameter('storageId')));

		$sizeQuery = $this->connection->getQueryBuilder();
		$sizeQuery->select('path', 'size')
			->from('filecache')
			->where($sizeQuery->expr()->eq('storage', $sizeQuery->createParameter('storageId')))
			->andWhere($sizeQuery->expr()->in('path_hash', $sizeQuery->createNamedParameter(
				array_map(md5(...), array_keys($userSizes)),
				IQueryBuilder::PARAM_STR_ARRAY,
			)));

		$storageQuery = $this->connection->getQueryBuilder();
		$storageQuery->select('numeric_id', 'id')
			->from('storages');
		$storageResult = $storageQuery->executeQuery();
		while ($storageRow = $storageResult->fetch()) {
			$storageCount++;
			$fileQuery->setParameter('storageId', $storageRow['numeric_id']);
			$fileResult = $fileQuery->executeQuery();
			$fileCount += (int)$fileResult->fetchOne();
			$fileResult->closeCursor();

			if (!$this->isUserStorage((string)$storageRow['id'])) {
				continue;
			}
			$sizeQuery->setParameter('storageId', $storageRow['numeric_id']);
			$sizeResult = $sizeQuery->executeQuery();
			while ($sizeRow = $sizeResult->fetch()) {
				// Folders that are not fully scanned yet have a negative size
				$userSizes[$sizeRow['path']] += max(0, (int)$sizeRow['size']);
			}
			$sizeResult->closeCursor();
		}
		$storageResult->closeCursor();

		$this->updateAppDataStorageStats();

		$this->appConfig->setValueInt('serverinfo', 'cached_count_filecache', $fileCount);
		$this->appConfig->setValueInt('serverinfo', 'cached_count_storages', $storageCount);
		$this->appConfig->setValueInt('serverinfo', ConfigLexicon::SIZE_USER_FILES, $userSizes['files']);
		$this->appConfig->setValueInt('serverinfo', ConfigLexicon::SIZE_USER_TRASHBIN, $userSizes['files_trashbin']);
	}

	/**
	 * Whether the storage is a user's home, on a local disk or as primary object storage
	 */
	private function isUserStorage(string $storageId): bool {
		return str_starts_with($storageId, 'home::') || str_starts_with($storageId, 'object::user:');
	}

	protected function countStorages(string $type): int {
		$query = $this->connection->getQueryBuilder();
		$query->selectAlias($query->createFunction('COUNT(*)'), 'num_entries')
			->from('storages');
		if ($type === 'home') {
			$query->where($query->expr()->like('id', $query->createNamedParameter('home::%')));
		} elseif ($type === 'local') {
			$query->where($query->expr()->like('id', $query->createNamedParameter('local::%')));
		} elseif ($type === 'other') {
			$query->where($query->expr()->notLike('id', $query->createNamedParameter('home::%')));
			$query->andWhere($query->expr()->notLike('id', $query->createNamedParameter('local::%')));
		}
		$result = $query->executeQuery();
		$row = $result->fetchOne();
		$result->closeCursor();

		if ($row === false) {
			return 0;
		}

		return (int)$row;
	}

	public function updateAppDataStorageStats(): void {
		$appDataPath = $this->rootFolder->getAppDataDirectoryName();
		$appDataFolder = $this->rootFolder->get($appDataPath);
		$this->appConfig->setValueFloat('serverinfo', 'size_appdata_storage', $appDataFolder->getSize());

		$query = $this->connection->getQueryBuilder();
		$query->select($query->func()->count())
			->from('filecache')
			->where($query->expr()->like('path', $query->createNamedParameter($appDataPath . '%')));
		$fileResult = $query->executeQuery();
		$fileCount = (int)$fileResult->fetchOne();
		$fileResult->closeCursor();
		$this->appConfig->setValueInt('serverinfo', 'cached_count_appdata_files', $fileCount);
	}
}
