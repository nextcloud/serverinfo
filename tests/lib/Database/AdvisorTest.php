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
use PHPUnit\Framework\Attributes\DataProvider;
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
	 */
	private function resultFor(string $ruleId, array $status, array $derived = []): RuleResult {
		// Well past Advisor::MIN_UPTIME_HOURS so the uptime gate never
		// masks what a given test is actually asserting.
		$status += ['Uptime' => 864000];
		$derived += [
			'value' => 0.0,
			'Uptime_hours' => (float)$status['Uptime'] / 3600.0,
			'Uptime_days' => (float)$status['Uptime'] / 86400.0,
		];

		$snapshot = new Snapshot(Snapshot::FLAVOUR_MARIADB, '11.8.8-MariaDB', $status, [], $derived);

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
	 * FLUSH STATUS sets the counters back to zero but not the uptime, so the
	 * uptime gate does not catch it.  A ratio over a counter that is still zero
	 * says nothing about the server and must not raise an alert.
	 *
	 * @param array<string, scalar|null> $status
	 */
	#[DataProvider('zeroDenominatorProvider')]
	public function testRatioSkippedOnZeroDenominator(string $ruleId, array $status): void {
		$result = $this->resultFor($ruleId, $status);

		$this->assertSame(RuleResult::STATUS_SKIPPED, $result->status);
		$this->assertStringContainsString('Not enough data', (string)$result->skipReason);
		$this->assertNull($result->value);
	}

	/**
	 * @return array<string, array{string, array<string, scalar|null>}>
	 */
	public static function zeroDenominatorProvider(): array {
		return [
			'ratio' => ['Table_locks_waited', ['Table_locks_waited' => 0, 'Table_locks_immediate' => 0]],
			'ratio with a non-zero numerator' => ['Sort_merge_passes', ['Sort_merge_passes' => 3, 'Sort_scan' => 0]],
			'hit rate, subtracted from 100' => [
				'Innodb_buffer_pool_hit_rate',
				['Innodb_buffer_pool_reads' => 0, 'Innodb_buffer_pool_read_requests' => 0],
			],
		];
	}

	/**
	 * Once the denominator counts something, the same ratio is judged again.
	 */
	public function testRatioFailsOnNonZeroDenominator(): void {
		$result = $this->resultFor('Table_locks_waited', ['Table_locks_waited' => 5, 'Table_locks_immediate' => 100]);

		$this->assertSame(RuleResult::STATUS_FAIL, $result->status);
		$this->assertSame(5.0, $result->value);
	}
}
