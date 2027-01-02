<?php

/**
 * Buildiq InsightsAuditMetricsTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://buildiq.app
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Service\InsightsAuditMetrics;
use OCA\OpenRegister\Db\AuditTrailMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Pins the audit-trail figures behind the application insights.
 */
final class InsightsAuditMetricsTest extends TestCase {

	/**
	 * The audit-trail mapper.
	 *
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper $mapper;

	/**
	 * The figures under test.
	 *
	 * @var InsightsAuditMetrics
	 */
	private InsightsAuditMetrics $metrics;

	/**
	 * Build the figures over a mocked mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper  = $this->createMock(AuditTrailMapper::class);
		$this->metrics = new InsightsAuditMetrics(auditTrailMapper: $this->mapper, logger: $this->createMock(LoggerInterface::class));
	}//end setUp()

	/**
	 * An empty schema-set has no active users and no timeline, without asking the mapper.
	 *
	 * @return void
	 */
	public function testAnEmptySchemaSetHasNoUsersAndNoTimeline(): void {
		$this->mapper->expects($this->never())->method('getActionChartData');

		self::assertSame(0, $this->metrics->activeUsers(schemaIds: [], hours: 24));
		self::assertSame([], $this->metrics->activityTimeline(schemaIds: [], hours: 24));
	}//end testAnEmptySchemaSetHasNoUsersAndNoTimeline()

	/**
	 * The timeline adds the series of every schema per day and lists the days in order.
	 *
	 * @return void
	 */
	public function testTheTimelineSumsEverySchemaPerDayInOrder(): void {
		$this->mapper->method('getActionChartData')->willReturnOnConsecutiveCalls(
			['labels' => ['2026-12-02', '2026-12-01'], 'series' => [['data' => [2, 1]]]],
			['labels' => ['2026-12-01', ''], 'series' => [['data' => [4, 9]], 'junk']]
		);

		$timeline = $this->metrics->activityTimeline(schemaIds: [1, 2], hours: 48);

		self::assertSame(
			[
				['timestamp' => '2026-12-01T00:00:00Z', 'eventCount' => 5],
				['timestamp' => '2026-12-02T00:00:00Z', 'eventCount' => 2],
			],
			$timeline
		);
	}//end testTheTimelineSumsEverySchemaPerDayInOrder()

	/**
	 * A mapper failure leaves the timeline empty instead of failing the insights.
	 *
	 * @return void
	 */
	public function testAFailingMapperLeavesTheTimelineEmpty(): void {
		$this->mapper->method('getActionChartData')->willThrowException(new \RuntimeException('down'));

		self::assertSame([], $this->metrics->activityTimeline(schemaIds: [3], hours: 24));
	}//end testAFailingMapperLeavesTheTimelineEmpty()
}//end class
