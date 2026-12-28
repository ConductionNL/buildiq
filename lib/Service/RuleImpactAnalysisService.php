<?php

/**
 * Buildiq RuleImpactAnalysisService
 *
 * Analyses which apps and users have called a RuleSet in the past 30 days
 * (REQ-BRE-010). When a RuleSet is about to be activated, the operator can
 * call `analyzeImpactOnActivation()` to get a report of all consuming apps
 * so they can be notified of the change. This supports AVG art. 22
 * transparency: downstream consumers know when the rules that affect them
 * change.
 *
 * The analysis is purely read-based: it queries the RuleExecutionLog schema
 * (written by RuleEngineService on every evaluation) and groups records by
 * the `userId` and `ruleSetId` fields. No side-effects are produced by the
 * analysis itself — the caller is responsible for dispatching notifications
 * (e.g. via OR's x-openregister-notifications or a Nextcloud notification
 * service) using the returned recipient list.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#7.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Impact-analysis service: report which apps consumed a RuleSet in the last 30 days.
 *
 * Return shape of analyzeImpactOnActivation():
 *   [
 *     'ruleSetId'    => string,
 *     'windowDays'   => int,
 *     'consumerApps' => [
 *       ['appId' => string, 'callCount' => int, 'lastCallAt' => string],
 *       ...
 *     ],
 *     'notification_recipients' => string[],
 *   ]
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#7.1
 */
class RuleImpactAnalysisService {

	/**
	 * How many days of log history to look back.
	 */
	public const WINDOW_DAYS = 30;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Analyse which apps/users have called a RuleSet in the last 30 days.
	 *
	 * Queries RuleExecutionLog entries for the given `$ruleSetId`, groups them
	 * by `userId` (treated as the app identifier in single-tenant usage; in
	 * multi-tenant setups the consuming app registers its own userId). Returns
	 * an ImpactReport array suitable for displaying to an operator before
	 * activating a new RuleSet version.
	 *
	 * @param string $ruleSetId The slug of the RuleSet to analyse.
	 * @param int $windowDays Number of days to look back (default 30).
	 *
	 * @return array{ruleSetId:string,windowDays:int,consumerApps:array<int,array{appId:string,callCount:int,lastCallAt:string}>,notification_recipients:string[]}
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#7.1
	 */
	public function analyzeImpactOnActivation(string $ruleSetId, int $windowDays = self::WINDOW_DAYS): array {
		$logs = $this->fetchLogs(ruleSetId: $ruleSetId, windowDays: $windowDays);
		$grouped = $this->groupByApp(logs: $logs);
		$apps = $this->buildConsumerApps(grouped: $grouped);
		$uniqueIds = array_unique(array_column($apps, 'appId'));
		$recipients = array_values(array_filter($uniqueIds, fn (string $id): bool => $id !== ''));

		return [
			'ruleSetId' => $ruleSetId,
			'windowDays' => $windowDays,
			'consumerApps' => $apps,
			'notification_recipients' => $recipients,
		];

	}//end analyzeImpactOnActivation()

	/**
	 * Fetch RuleExecutionLog records for a RuleSet within the look-back window.
	 *
	 * @param string $ruleSetId The RuleSet slug.
	 * @param int $windowDays Number of days to look back.
	 *
	 * @return array<int,array<string,mixed>>
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function fetchLogs(string $ruleSetId, int $windowDays): array {
		$since = gmdate('Y-m-d\TH:i:s\Z', strtotime("-{$windowDays} days"));

		$logs = [];
		foreach ($this->logRows(ruleSetId: $ruleSetId) as $row) {
			$entry = ObjectRecord::toArray(object: $row);
			// Filter: only include entries within the window.
			if (self::isWithinWindow(entry: $entry, since: $since) === true) {
				$logs[] = $entry;
			}
		}

		return $logs;
	}//end fetchLogs()

	/**
	 * Whether a log entry is non-empty and not older than the window start (an undated entry counts as inside).
	 *
	 * @param array<string, mixed> $entry The log entry.
	 * @param string               $since The window start, ISO 8601 UTC.
	 *
	 * @return bool
	 */
	private static function isWithinWindow(array $entry, string $since): bool {
		if ($entry === []) {
			return false;
		}

		$timestamp = (string)($entry['timestamp'] ?? '');
		return $timestamp === '' || $timestamp >= $since;
	}//end isWithinWindow()

	/**
	 * Every execution log row of a rule set; none when they cannot be read.
	 *
	 * @param string $ruleSetId The RuleSet slug.
	 *
	 * @return iterable<mixed>
	 */
	private function logRows(string $ruleSetId): iterable {
		$filters = [
			'register' => RuleEngineService::REGISTER_SLUG,
			'schema' => RuleEngineService::EXECUTION_LOG_SCHEMA,
			'ruleSetId' => $ruleSetId,
		];
		try {
			return $this->objectService->findAll(config: ['filters' => $filters]);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: RuleImpactAnalysisService cannot fetch logs', ['ruleSetId' => $ruleSetId, 'exception' => $e->getMessage()]);
			return [];
		}
	}//end logRows()

	/**
	 * Group log entries by the userId / appId field.
	 *
	 * @param array<int,array<string,mixed>> $logs The raw log entries.
	 *
	 * @return array<string,array{callCount:int,lastCallAt:string}>
	 */
	private function groupByApp(array $logs): array {
		$grouped = [];
		foreach ($logs as $entry) {
			$grouped = self::tally(grouped: $grouped, entry: $entry);
		}

		// Sort by callCount descending so the most active consumer is first.
		uasort($grouped, fn (array $a, array $b): int => $b['callCount'] <=> $a['callCount']);

		return $grouped;
	}//end groupByApp()

	/**
	 * Count one log entry against its app and keep the app's latest call time.
	 *
	 * @param array<string,array{callCount: int, lastCallAt: string}> $grouped The tally so far.
	 * @param array<string,mixed>                                     $entry   The log entry.
	 *
	 * @return array<string,array{callCount: int, lastCallAt: string}>
	 */
	private static function tally(array $grouped, array $entry): array {
		$appId = (string)($entry['userId'] ?? '');
		$timestamp = (string)($entry['timestamp'] ?? '');
		if (isset($grouped[$appId]) === false) {
			$grouped[$appId] = ['callCount' => 0, 'lastCallAt' => $timestamp];
		}

		$grouped[$appId]['callCount']++;
		if ($timestamp > $grouped[$appId]['lastCallAt']) {
			$grouped[$appId]['lastCallAt'] = $timestamp;
		}

		return $grouped;
	}//end tally()

	/**
	 * Convert the grouped map into the consumerApps list format.
	 *
	 * @param array<string,array{callCount:int,lastCallAt:string}> $grouped Grouped entries.
	 *
	 * @return array<int,array{appId:string,callCount:int,lastCallAt:string}>
	 */
	private function buildConsumerApps(array $grouped): array {
		$apps = [];
		foreach ($grouped as $appId => $data) {
			$apps[] = [
				'appId' => $appId,
				'callCount' => $data['callCount'],
				'lastCallAt' => $data['lastCallAt'],
			];
		}

		return $apps;
	}//end buildConsumerApps()
}//end class
