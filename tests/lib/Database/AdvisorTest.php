<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ServerInfo\Tests\Database;

use OCA\ServerInfo\Database\Advisor;
use OCA\ServerInfo\Database\ExpressionEvaluator;
use OCA\ServerInfo\Database\Rule;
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
	 * Disk-backed temporary tables caused by TEXT or BLOB columns cannot be
	 * avoided by raising the memory limits, so the warning only applies when
	 * the configured limits are below the recommended values.
	 */
	public function testTmpDiskTablesPassesAtRecommendedLimit(): void {
		$result = $this->resultFor('Created_tmp_disk_tables', [
			'Created_tmp_disk_tables' => 30,
			'Created_tmp_tables' => 100,
		], [], [
			'tmp_table_size' => '67108864',
			'max_heap_table_size' => '67108864',
		]);

		$this->assertSame(RuleResult::STATUS_OK, $result->status);
	}

	public function testTmpDiskTablesFailsBelowRecommendedLimit(): void {
		$result = $this->resultFor('Created_tmp_disk_tables', [
			'Created_tmp_disk_tables' => 30,
			'Created_tmp_tables' => 100,
		], [], [
			'tmp_table_size' => '33554432',
			'max_heap_table_size' => '67108864',
		]);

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

	/**
	 * Select_scan alone exceeds one per hour on any active Nextcloud, so the
	 * rule is a hint rather than a warning.
	 */
	public function testJoinWithoutIndexRateIsANotice(): void {
		$result = $this->resultFor('Join_without_index_rate', [
			'Select_range_check' => 0,
			'Select_scan' => 50000,
			'Select_full_join' => 0,
		]);

		$this->assertSame(RuleResult::STATUS_FAIL, $result->status);
		$this->assertSame(Rule::SEVERITY_NOTICE, $result->rule->severity);
	}
}
