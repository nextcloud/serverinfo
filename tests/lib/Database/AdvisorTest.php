<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests\Database;

use OCA\ServerInfo\Database\Advisor;
use OCA\ServerInfo\Database\ExpressionEvaluator;
use OCA\ServerInfo\Database\RuleResult;
use OCA\ServerInfo\Database\RuleSet\Mysql;
use OCA\ServerInfo\Database\Snapshot;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class AdvisorTest extends \Test\TestCase {
	private LoggerInterface&MockObject $logger;
	private Advisor $advisor;

	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->advisor = new Advisor(new ExpressionEvaluator(), $this->logger);
	}

	/**
	 * @param array<string, scalar|null> $status
	 * @param array<string, scalar|null> $derived
	 * @param array<string, scalar|null> $variables
	 */
	private function resultFor(string $ruleId, array $status, array $derived = [], array $variables = []): RuleResult {
		// Well past Advisor::MIN_UPTIME_HOURS so the uptime gate never
		// masks what a given test is actually asserting.
		$status += ['Uptime' => 864000];
		$derived += [
			'value' => 0.0,
			'Uptime_hours' => (float)$status['Uptime'] / 3600.0,
			'Uptime_days' => (float)$status['Uptime'] / 86400.0,
		];

		$snapshot = new Snapshot(Snapshot::FLAVOUR_MARIADB, '11.8.8-MariaDB', $status, $variables, $derived);

		foreach ($this->advisor->run(new Mysql(), $snapshot) as $result) {
			if ($result->rule->id === $ruleId) {
				return $result;
			}
		}

		$this->fail("Rule '$ruleId' was not evaluated");
	}

	/**
	 * A standalone server reports Slave_running = OFF simply because no
	 * replication was ever set up.  Without a replica the rule has nothing
	 * to say, so it must be skipped rather than raising an alert.
	 */
	public function testReplicaLagSkippedOnStandaloneServer(): void {
		$result = $this->resultFor('Slave_lag', ['Slave_running' => 'OFF']);

		$this->assertSame(RuleResult::STATUS_SKIPPED, $result->status);
	}

	/**
	 * Enabling the binary log does not make a server a replica; the rule
	 * must stay silent for a primary that simply writes binlogs.
	 */
	public function testReplicaLagSkippedOnPrimaryWithBinlogEnabled(): void {
		$result = $this->resultFor('Slave_lag', [
			'Slave_running' => 'OFF',
			'Binlog_commits' => 4242,
		]);

		$this->assertSame(RuleResult::STATUS_SKIPPED, $result->status);
	}

	/**
	 * On an actual replica whose threads have stopped, the alert is correct
	 * and must still fire.
	 */
	public function testReplicaLagFailsOnStoppedReplica(): void {
		$result = $this->resultFor(
			'Slave_lag',
			['Slave_running' => 'OFF'],
			['Replica_configured' => 1.0],
		);

		$this->assertSame(RuleResult::STATUS_FAIL, $result->status);
	}

	/**
	 * Table_open_cache derives from counters that reset with the server, so
	 * the cold-start opens dominate the ratio for hours after a restart.  It
	 * belongs behind the same uptime gate as the other hit-rate rules.
	 */
	public function testTableOpenCacheSkippedOnFreshlyRestartedServer(): void {
		$status = [
			'Uptime' => 3600,
			'Table_open_cache_hits' => 3411,
			'Table_open_cache_misses' => 87,
			'Open_tables' => 4000,
		];
		$derived = ['Uptime_hours' => 1.0, 'Uptime_days' => 1.0 / 24.0];

		$snapshot = new Snapshot(
			Snapshot::FLAVOUR_MARIADB,
			'11.8.8-MariaDB',
			$status,
			['table_open_cache' => 4000],
			$derived + ['value' => 0.0],
		);

		foreach ($this->advisor->run(new Mysql(), $snapshot) as $result) {
			if ($result->rule->id === 'Table_open_cache') {
				$this->assertSame(RuleResult::STATUS_SKIPPED, $result->status);
				$this->assertStringContainsString('Server has been up', (string)$result->skipReason);
				return;
			}
		}

		$this->fail("Rule 'Table_open_cache' was not evaluated");
	}

	/**
	 * A healthy replica must not be flagged.
	 */
	public function testReplicaLagPassesOnRunningReplica(): void {
		$result = $this->resultFor(
			'Slave_lag',
			['Slave_running' => 'ON'],
			['Replica_configured' => 1.0],
		);

		$this->assertSame(RuleResult::STATUS_OK, $result->status);
	}

	private function tableOpenCacheResult(int $openTables, int $hits = 4770, int $misses = 626): RuleResult {
		return $this->resultFor('Table_open_cache', [
			'Open_tables' => $openTables,
			'Table_open_cache_hits' => $hits,
			'Table_open_cache_misses' => $misses,
		], variables: ['table_open_cache' => 2000]);
	}

	/**
	 * First opens after a restart count as misses, which says nothing about
	 * the cache size while there is still plenty of room in it.
	 */
	public function testTableOpenCachePassesWithSpareRoom(): void {
		$this->assertSame(RuleResult::STATUS_OK, $this->tableOpenCacheResult(620)->status);
	}

	public function testTableOpenCacheFailsOnFullCacheWithMisses(): void {
		$result = $this->tableOpenCacheResult(1900);

		$this->assertSame(RuleResult::STATUS_FAIL, $result->status);
		$this->assertStringContainsString('1900', (string)$result->justification);
		$this->assertStringContainsString('2000', (string)$result->justification);
		$this->assertSame('4000', $result->apply['recommendedValue'] ?? null);
		$this->assertStringContainsString('table_definition_cache', (string)($result->apply['note'] ?? ''));
	}

	public function testTableOpenCacheFillThreshold(): void {
		$this->assertSame(RuleResult::STATUS_OK, $this->tableOpenCacheResult(1799)->status);
		$this->assertSame(RuleResult::STATUS_FAIL, $this->tableOpenCacheResult(1800)->status);
	}

	public function testTableOpenCachePassesOnFullCacheWithFewMisses(): void {
		$this->assertSame(RuleResult::STATUS_OK, $this->tableOpenCacheResult(2000, 990, 10)->status);
		$this->assertSame(RuleResult::STATUS_FAIL, $this->tableOpenCacheResult(2000, 989, 11)->status);
	}

	public function testTableOpenCacheSkippedWithoutFillMetrics(): void {
		$counters = ['Table_open_cache_hits' => 4770, 'Table_open_cache_misses' => 626];

		$withoutOpenTables = $this->resultFor('Table_open_cache', $counters, variables: ['table_open_cache' => 2000]);
		$withoutLimit = $this->resultFor('Table_open_cache', $counters + ['Open_tables' => 2000]);

		$this->assertSame(RuleResult::STATUS_SKIPPED, $withoutOpenTables->status);
		$this->assertStringContainsString("'Open_tables'", (string)$withoutOpenTables->skipReason);
		$this->assertSame(RuleResult::STATUS_SKIPPED, $withoutLimit->status);
		$this->assertStringContainsString("'table_open_cache'", (string)$withoutLimit->skipReason);
	}

	private function largeLogResult(int $logMib, int $poolMib): RuleResult {
		return $this->resultFor('Innodb_log_size_large', [], variables: [
			'innodb_log_file_size' => $logMib * 1024 * 1024,
			'innodb_buffer_pool_size' => $poolMib * 1024 * 1024,
		]);
	}

	public function testLargeLogPassesAtQuarterOfBufferPool(): void {
		$this->assertSame(RuleResult::STATUS_OK, $this->largeLogResult(512, 2048)->status);
	}

	public function testLargeLogFailsAboveQuarterOfBufferPool(): void {
		$half = $this->largeLogResult(512, 1024);
		$justOver = $this->largeLogResult(513, 2048);

		$this->assertSame(RuleResult::STATUS_FAIL, $half->status);
		$this->assertStringContainsString('512 MiB', (string)$half->justification);
		$this->assertStringContainsString('50%', (string)$half->justification);
		$this->assertSame(RuleResult::STATUS_FAIL, $justOver->status);
		$this->assertStringContainsString('25.0488%', (string)$justOver->justification);
	}

	public function testLargeLogPassesUpTo256MibOnSmallBufferPool(): void {
		$this->assertSame(RuleResult::STATUS_OK, $this->largeLogResult(256, 128)->status);
		$this->assertSame(RuleResult::STATUS_FAIL, $this->largeLogResult(257, 128)->status);
	}

	public function testLargeLogSkippedWithoutBufferPoolSize(): void {
		$result = $this->resultFor('Innodb_log_size_large', [], variables: ['innodb_log_file_size' => 536870912]);

		$this->assertSame(RuleResult::STATUS_SKIPPED, $result->status);
	}
}
