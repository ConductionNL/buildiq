<?php

/**
 * Buildiq InsightsAuditMetrics
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The audit-trail side of the application insights: the distinct-actor count,
 * the audit-event count and the activity timeline. Split out of
 * ApplicationInsightsService, which keeps the RBAC gate, the record lookups and
 * the object and file counts.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://buildiq.app
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use DateTime;
use OCA\OpenRegister\Db\AuditTrailMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the audit-trail figures of the schema-set behind one application version.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
 */
class InsightsAuditMetrics {
	/**
	 * Constructor.
	 *
	 * @param AuditTrailMapper $auditTrailMapper OpenRegister's audit-trail mapper.
	 * @param LoggerInterface  $logger            PSR-3 logger.
	 */
	public function __construct(
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Active-users KPI: distinct actor UIDs in audit-trail rows scoped to
	 * the schema-set within the window (REQ-OBAI-004).
	 *
	 * Defensively `method_exists` guarded so the controller keeps a 200
	 * response (with `activeUsers: 0`) when running against an OR floor
	 * that has not yet landed the `openregister-distinct-actor-aggregation`
	 * change.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return int Distinct actor count, or 0 when the aggregation API is unavailable.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 */
	public function activeUsers(array $schemaIds, int $hours): int {
		if (empty($schemaIds) === true) {
			return 0;
		}

		if (method_exists($this->auditTrailMapper, 'getDistinctActorCount') === false) {
			$this->logger->debug(
				'Buildiq: getDistinctActorCount not available on AuditTrailMapper — '
				. 'degrade to 0 (depends on openregister-distinct-actor-aggregation)'
			);
			return 0;
		}

		try {
			return (int)$this->auditTrailMapper->getDistinctActorCount($schemaIds, $hours);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: getDistinctActorCount failed: {message}',
				['message' => $e->getMessage()]
			);
			return 0;
		}
	}//end activeUsers()

	/**
	 * Audit-events KPI: total audit-trail rows scoped to the schema-set
	 * within the window (REQ-OBAI-004).
	 *
	 * Sums `getActionChartData` across actions, per schema.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return int Audit-event count.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 */
	public function eventCount(array $schemaIds, int $hours): int {
		if (empty($schemaIds) === true) {
			return 0;
		}

		try {
			$from = new DateTime(sprintf('-%d hours', $hours));
			$till = new DateTime();

			$total = 0;
			foreach ($schemaIds as $schemaId) {
				$chart = $this->auditTrailMapper->getActionChartData(
					from: $from,
					till: $till,
					registerId: null,
					schemaId: $schemaId
				);
				$total += $this->sumChartSeries(chart: $chart);
			}

			return $total;
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: audit-event count failed: {message}',
				['message' => $e->getMessage()]
			);
			return 0;
		}//end try
	}//end eventCount()

	/**
	 * Sum every numeric data point in every series of a getActionChartData
	 * payload. Defensively typed — accepts arbitrary input and returns 0
	 * when any expected key is missing.
	 *
	 * Split out from {@see eventCount()} to keep that method below
	 * PHPMD's cyclomatic-complexity threshold.
	 *
	 * @param mixed $chart The chart payload.
	 *
	 * @return int
	 */
	public function sumChartSeries(mixed $chart): int {
		if (is_array($chart) === false) {
			return 0;
		}

		$series = ($chart['series'] ?? []);
		if (is_array($series) === false) {
			return 0;
		}

		$total = 0;
		foreach ($series as $seriesEntry) {
			if (is_array($seriesEntry) === false) {
				continue;
			}

			$data = ($seriesEntry['data'] ?? []);
			if (is_array($data) === false) {
				continue;
			}

			foreach ($data as $count) {
				$total += (int)$count;
			}
		}

		return $total;
	}//end sumChartSeries()

	/**
	 * Activity timeline (REQ-OBAI-005): one bucket per (date, total-events)
	 * pair sourced from `AuditTrailMapper::getActionChartData`.
	 *
	 * Returns an empty array when the schema-set is empty.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return array<int, array{timestamp: string, eventCount: int}>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-20
	 */
	public function activityTimeline(array $schemaIds, int $hours): array {
		if (empty($schemaIds) === true) {
			return [];
		}

		try {
			return $this->timelineOf(buckets: $this->auditBuckets(schemaIds: $schemaIds, hours: $hours));
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: buildActivityTimeline failed: {message}',
				['message' => $e->getMessage()]
			);
			return [];
		}//end try
	}//end activityTimeline()

	/**
	 * Total audit events per date across the schemas.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return array<string, int> Date string → total event count.
	 */
	private function auditBuckets(array $schemaIds, int $hours): array {
		$from = new DateTime(sprintf('-%d hours', $hours));
		$till = new DateTime();

		$merged = [];
		foreach ($schemaIds as $schemaId) {
			$chart = $this->auditTrailMapper->getActionChartData(
				$from,
				$till,
				null,
				$schemaId
			);

			$this->mergeChartIntoBuckets(chart: $chart, buckets: $merged);
		}

		return $merged;
	}//end auditBuckets()

	/**
	 * One timeline entry per date bucket, in date order.
	 *
	 * @param array<string, int> $buckets Date string → total event count.
	 *
	 * @return array<int, array{timestamp: string, eventCount: int}>
	 */
	private function timelineOf(array $buckets): array {
		ksort($buckets);

		$timeline = [];
		foreach ($buckets as $date => $count) {
			$timeline[] = [
				'timestamp' => sprintf('%sT00:00:00Z', $date),
				'eventCount' => (int)$count,
			];
		}

		return $timeline;
	}//end timelineOf()

	/**
	 * Merge one `getActionChartData` payload's series rows into the
	 * accumulating date-keyed bucket map.
	 *
	 * @param mixed $chart The chart payload (or anything else —
	 *                     defensively typed).
	 * @param array<string, int> $buckets Accumulator: date string → total event
	 *                                    count.
	 *
	 * @return void
	 */
	public function mergeChartIntoBuckets(mixed $chart, array &$buckets): void {
		if (is_array($chart) === false) {
			return;
		}

		$labels = ($chart['labels'] ?? []);
		$series = ($chart['series'] ?? []);
		if (is_array($labels) === false || is_array($series) === false) {
			return;
		}

		foreach ($series as $seriesEntry) {
			$this->mergeSeriesData(seriesEntry: $seriesEntry, labels: $labels, buckets: $buckets);
		}
	}//end mergeChartIntoBuckets()

	/**
	 * Add one chart-series' `data[]` rows into the accumulating bucket map.
	 *
	 * Split out from {@see mergeChartIntoBuckets()} to keep that method
	 * below PHPMD's cyclomatic-complexity threshold.
	 *
	 * @param mixed $seriesEntry The series entry (or non-array junk).
	 * @param array<int, mixed> $labels Label list parallel to series data.
	 * @param array<string, int> $buckets Accumulator (mutated by reference).
	 *
	 * @return void
	 */
	private function mergeSeriesData(mixed $seriesEntry, array $labels, array &$buckets): void {
		if (is_array($seriesEntry) === false) {
			return;
		}

		$data = ($seriesEntry['data'] ?? []);
		if (is_array($data) === false) {
			return;
		}

		foreach ($data as $idx => $count) {
			$label = ($labels[$idx] ?? null);
			if (is_string($label) === false || $label === '') {
				continue;
			}

			$buckets[$label] = ($buckets[$label] ?? 0) + (int)$count;
		}
	}//end mergeSeriesData()
}//end class
