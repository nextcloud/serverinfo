<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests;

use OCA\ServerInfo\StorageStatistics;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

/**
 * @group DB
 */
class StorageStatisticsTest extends TestCase {
	private IDBConnection $connection;
	private StorageStatistics $statistics;
	/** @var list<int> */
	private array $storageIds = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);

		$appDataFolder = $this->createMock(Folder::class);
		$appDataFolder->method('getSize')->willReturn(0);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getAppDataDirectoryName')->willReturn('appdata_test');
		$rootFolder->method('get')->willReturn($appDataFolder);
		$this->statistics = new StorageStatistics(
			$this->connection,
			$rootFolder,
			Server::get(IAppConfig::class),
			Server::get(IUserManager::class),
		);
	}

	#[\Override]
	protected function tearDown(): void {
		foreach ($this->storageIds as $storageId) {
			foreach (['filecache' => 'storage', 'storages' => 'numeric_id'] as $table => $column) {
				$query = $this->connection->getQueryBuilder();
				$query->delete($table)
					->where($query->expr()->eq($column, $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
		}
		parent::tearDown();
	}

	public static function storageProvider(): array {
		return [
			'local home' => ['home::', ['files' => 5_000_000_000, 'files_trashbin' => 300], 5_000_000_000, 300],
			'object store home' => ['object::user:', ['files' => 2000, 'files_trashbin' => 40], 2000, 40],
			'other folders of a home' => ['home::', ['files' => 10, 'files_versions' => 500, 'files/files' => 7], 10, 0],
			'home that is not fully scanned' => ['home::', ['files' => -1, 'files_trashbin' => -1], 0, 0],
			'local external storage' => ['local::/', ['files' => 900, 'files_trashbin' => 900], 0, 0],
			'shared object store' => ['object::store:', ['files' => 900], 0, 0],
		];
	}

	#[DataProvider('storageProvider')]
	public function testSizeOfUserFiles(string $idPrefix, array $sizes, int $files, int $trashbin): void {
		$this->statistics->updateStorageCounts();
		$before = $this->statistics->getStorageStatistics();

		$this->addStorage($idPrefix . $this->getUniqueID('si'), $sizes);
		$this->addStorage($idPrefix . $this->getUniqueID('si'), $sizes);
		$this->statistics->updateStorageCounts();
		$after = $this->statistics->getStorageStatistics();

		$this->assertSame(2 * $files, $after['size_user_files'] - $before['size_user_files']);
		$this->assertSame(2 * $trashbin, $after['size_user_trashbin'] - $before['size_user_trashbin']);
		$this->assertSame(2, $after['num_storages'] - $before['num_storages']);
		$this->assertSame(2 * count($sizes), $after['num_files'] - $before['num_files']);
	}

	/**
	 * @param array<string, int> $sizes size by path
	 */
	private function addStorage(string $id, array $sizes): void {
		$query = $this->connection->getQueryBuilder();
		$query->insert('storages')
			->values(['id' => $query->createNamedParameter($id)])
			->executeStatement();
		$storageId = $query->getLastInsertId();
		$this->storageIds[] = $storageId;

		foreach ($sizes as $path => $size) {
			$query = $this->connection->getQueryBuilder();
			$query->insert('filecache')
				->values([
					'storage' => $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT),
					'path' => $query->createNamedParameter($path),
					'path_hash' => $query->createNamedParameter(md5($path)),
					'name' => $query->createNamedParameter(basename($path)),
					'size' => $query->createNamedParameter($size, IQueryBuilder::PARAM_INT),
				])
				->executeStatement();
		}
	}
}
