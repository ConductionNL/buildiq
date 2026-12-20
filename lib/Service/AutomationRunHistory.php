<?php

/**
 * Buildiq AutomationRunHistory
 *
 * The runs of one automation as the runs endpoint answers them: those the run
 * log recorded, and what OpenRegister recorded for the automation's
 * notifications and lifecycle actions, turned into runs.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-a-step-that-openregister-executes-is-labelled-never-invented-req-bqrl-004
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;

/**
 * The run log and the runs OpenRegister executed for an automation (logic-automation-run-log, design D4).
 *
 * Each outcome record is one run with one step. Nothing is invented: an
 * automation OpenRegister recorded nothing for answers the run log's own page,
 * unchanged. Without a reader (no OpenRegister outcome records) it is only the
 * run log.
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-a-step-that-openregister-executes-is-labelled-never-invented-req-bqrl-004
 */
final class AutomationRunHistory {

	/**
	 * Where a run read from OpenRegister comes from.
	 */
	public const SOURCE = 'openregister';

	/**
	 * The step of a notification run.
	 */
	public const NOTIFICATION_STEP = 'send-notification';

	/**
	 * The step of a lifecycle action run.
	 */
	public const LIFECYCLE_STEP = 'lifecycle-action';

	/**
	 * The most recorded runs merged with OpenRegister's (the recorder's own read bound).
	 */
	public const RECORDED_LIMIT = 1000;

	/**
	 * The action types OpenRegister executes and records on a non-manual trigger.
	 */
	private const RECORDED_IN_OPENREGISTER = ['send-notification', 'webhook', 'object-op'];

	/**
	 * OpenRegister's outcomes in the run log's terms.
	 */
	private const OUTCOMES = [
		'sent' => 'succeeded',
		'done' => 'succeeded',
		'partial' => 'failed',
		'failed' => 'failed',
		'skipped' => 'skipped',
	];

	/**
	 * Constructor.
	 *
	 * @param AutomationRunRecorderInterface           $recorder The run log.
	 * @param OpenRegisterAutomationOutcomeReader|null $reader   Reads OpenRegister's outcome records; null reads none.
	 * @param AutomationOutcomeKeys                    $keys     Builds and matches the outcome keys.
	 * @param AutomationRunPage                        $page     Orders, filters and summarises runs.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-a-step-that-openregister-executes-is-labelled-never-invented-req-bqrl-004
	 */
	public function __construct(
		private readonly AutomationRunRecorderInterface $recorder,
		private readonly ?OpenRegisterAutomationOutcomeReader $reader = null,
		private readonly AutomationOutcomeKeys $keys = new AutomationOutcomeKeys(),
		private readonly AutomationRunPage $page = new AutomationRunPage(),
	) {
	}//end __construct()

	/**
	 * The runs OpenRegister recorded for the automation, newest first.
	 *
	 * OpenRegister is asked only when the automation has an action it executes:
	 * a notification, a webhook or an object operation on a trigger other than
	 * manual. Outcomes of another automation whose key merely shares the prefix
	 * are left out.
	 *
	 * @param array<string, mixed> $automation The automation.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#scenario-a-notifications-runs-come-from-openregisters-record
	 */
	public function runsFor(array $automation): array {
		$key = $this->keys->forAutomation(automation: $automation);
		if ($this->hasRecordedRuns(automation: $automation, key: $key) === false) {
			return [];
		}

		$runs = [];
		foreach ($this->reader->outcomes(keyPrefix: $key) as $outcome) {
			if ($this->keys->belongsTo(key: (string)($outcome['key'] ?? ''), automationKey: $key) === false) {
				continue;
			}

			$runs[] = self::runOf(automation: $automation, outcome: $outcome);
		}

		return $this->page->newestFirst(runs: $runs);
	}//end runsFor()

	/**
	 * Whether OpenRegister holds recorded runs for this automation: a reader is
	 * wired, the automation has a key and it runs inside OpenRegister.
	 *
	 * @param array<string,mixed> $automation The automation.
	 * @param string              $key        The automation's run key.
	 *
	 * @return bool
	 */
	private function hasRecordedRuns(array $automation, string $key): bool {
		return $this->reader !== null && $key !== '' && self::executesInOpenRegister(automation: $automation) === true;
	}//end hasRecordedRuns()

	/**
	 * One page of an automation's runs: those the run log recorded and those OpenRegister recorded.
	 *
	 * @param array<string, mixed> $automation The automation.
	 * @param array{uuid: string, filters: array<string, string>, limit: int, offset: int} $query The page asked for.
	 *
	 * @return array{
	 *     results: list<array<string, mixed>>,
	 *     total: int,
	 *     summary: array{lastRunAt: string|null, lastOutcome: string|null, lastError: string|null}
	 * }
	 *
	 * @spec openspec/specs/automation-designer/spec.md#scenario-a-notifications-runs-come-from-openregisters-record
	 */
	public function pageFor(array $automation, array $query): array {
		$outcomeRuns = $this->runsFor(automation: $automation);
		if ($outcomeRuns === []) {
			return $this->recorder->runsOf(automationUuid: $query['uuid'], filters: $query['filters'], limit: $query['limit'], offset: $query['offset']);
		}

		return $this->pageOf(
			runs: array_merge($this->recorder->runsOf(automationUuid: $query['uuid'], limit: self::RECORDED_LIMIT)['results'], $outcomeRuns),
			query: $query
		);
	}//end pageFor()

	/**
	 * The last run of an automation, over the run log's runs and OpenRegister's.
	 *
	 * @param array<string, mixed> $automation The automation.
	 * @param string               $uuid       The automation uuid.
	 *
	 * @return array{lastRunAt: string|null, lastOutcome: string|null, lastError: string|null}
	 *
	 * @spec openspec/specs/automation-designer/spec.md#scenario-a-notifications-runs-come-from-openregisters-record
	 */
	public function summaryFor(array $automation, string $uuid): array {
		$outcomeRuns = $this->runsFor(automation: $automation);
		if ($outcomeRuns === []) {
			return $this->recorder->summaryOf(automationUuid: $uuid);
		}

		$runs = array_merge($this->recorder->runsOf(automationUuid: $uuid, limit: self::RECORDED_LIMIT)['results'], $outcomeRuns);

		return $this->page->summary(runs: $this->page->newestFirst(runs: $runs));
	}//end summaryFor()

	/**
	 * One page of runs from both sources, newest first, filtered, with the summary of all.
	 *
	 * @param list<array<string, mixed>>                                         $runs  The runs of both sources.
	 * @param array{filters: array<string, string>, limit: int, offset: int} $query The page asked for.
	 *
	 * @return array{
	 *     results: list<array<string, mixed>>,
	 *     total: int,
	 *     summary: array{lastRunAt: string|null, lastOutcome: string|null, lastError: string|null}
	 * }
	 */
	private function pageOf(array $runs, array $query): array {
		$ordered  = $this->page->newestFirst(runs: $runs);
		$selected = $this->page->select(runs: $ordered, filters: $query['filters']);

		return [
			'results' => array_slice($selected, max(0, $query['offset']), max(0, $query['limit'])),
			'total' => count($selected),
			'summary' => $this->page->summary(runs: $ordered),
		];
	}//end pageOf()

	/**
	 * Whether OpenRegister executes and records an action of the automation.
	 *
	 * @param array<string, mixed> $automation The automation.
	 *
	 * @return bool
	 */
	private static function executesInOpenRegister(array $automation): bool {
		$trigger = $automation['trigger'] ?? [];
		if (is_array($trigger) === false || (string)($trigger['type'] ?? 'manual') === 'manual') {
			return false;
		}

		return self::hasRecordedAction(actions: ($automation['actions'] ?? []));
	}//end executesInOpenRegister()

	/**
	 * Whether one of the actions is a kind OpenRegister records a run of.
	 *
	 * @param mixed $actions The automation's actions.
	 *
	 * @return bool
	 */
	private static function hasRecordedAction(mixed $actions): bool {
		if (is_array($actions) === false) {
			return false;
		}

		foreach ($actions as $action) {
			if (is_array($action) === true && in_array((string)($action['type'] ?? ''), self::RECORDED_IN_OPENREGISTER, true) === true) {
				return true;
			}
		}

		return false;
	}//end hasRecordedAction()

	/**
	 * One outcome as a run with one step.
	 *
	 * The subject keeps the automation's schema slug, so the dialog links the
	 * object the same way as for a run buildiq recorded. A notification's step
	 * carries how many people it reached.
	 *
	 * @param array<string, mixed> $automation The automation.
	 * @param array<string, mixed> $outcome    The outcome.
	 *
	 * @return array<string, mixed>
	 */
	private static function runOf(array $automation, array $outcome): array {
		$result = self::resultOf(outcome: $outcome);
		$reason = trim((string)($outcome['reason'] ?? ''));
		$run    = array_merge(
			['id' => self::runId(outcome: $outcome), 'source' => self::SOURCE],
			self::automationFields(automation: $automation, objectId: self::objectIdOf(outcome: $outcome)),
			self::timingFields(outcome: $outcome, result: $result)
		);
		if ($reason !== '' && $result !== 'succeeded') {
			$run['reason'] = $reason;
		}

		return $run;
	}//end runOf()

	/**
	 * When a run started, how it ended and its one step.
	 *
	 * @param array<string,mixed> $outcome The recorded outcome.
	 * @param string              $result  The run's result.
	 *
	 * @return array<string,mixed>
	 */
	private static function timingFields(array $outcome, string $result): array {
		return [
			'startedAt' => (string)($outcome['at'] ?? ''),
			'durationMs' => null,
			'outcome' => $result,
			'steps' => [self::stepOf(outcome: $outcome, result: $result)],
		];
	}//end timingFields()

	/**
	 * The id of the object an outcome is about, or '' when it names none.
	 *
	 * @param array<string, mixed> $outcome The outcome.
	 *
	 * @return string
	 */
	private static function objectIdOf(array $outcome): string {
		$subject = ($outcome['subject'] ?? []);
		if (is_array($subject) === false) {
			return '';
		}

		return (string)($subject['id'] ?? '');
	}//end objectIdOf()

	/**
	 * The run outcome an OpenRegister outcome maps to; an unknown one is kept as is.
	 *
	 * @param array<string, mixed> $outcome The outcome.
	 *
	 * @return string
	 */
	private static function resultOf(array $outcome): string {
		$stored = (string)($outcome['outcome'] ?? '');

		return (self::OUTCOMES[$stored] ?? $stored);
	}//end resultOf()

	/**
	 * A stable run id from the outcome's kind, key, time and object.
	 *
	 * @param array<string, mixed> $outcome The outcome.
	 *
	 * @return string
	 */
	private static function runId(array $outcome): string {
		$parts = [
			(string)($outcome['kind'] ?? ''),
			(string)($outcome['key'] ?? ''),
			(string)($outcome['at'] ?? ''),
			self::objectIdOf(outcome: $outcome),
		];

		return self::SOURCE . ':' . sha1(implode('|', $parts));
	}//end runId()

	/**
	 * The run's one step; a notification's step carries how many people it reached.
	 *
	 * @param array<string, mixed> $outcome The outcome.
	 * @param string               $result  The run outcome.
	 *
	 * @return array<string, mixed>
	 */
	private static function stepOf(array $outcome, string $result): array {
		$step = ['action' => self::LIFECYCLE_STEP, 'outcome' => $result, 'message' => trim((string)($outcome['reason'] ?? ''))];
		if ((string)($outcome['kind'] ?? '') === 'notification') {
			$step['action']     = self::NOTIFICATION_STEP;
			$step['recipients'] = (int)($outcome['recipients'] ?? 0);
		}

		return $step;
	}//end stepOf()

	/**
	 * The automation, its trigger type and the subject (the trigger's schema and the object).
	 *
	 * @param array<string, mixed> $automation The automation.
	 * @param string               $objectId   The object the outcome is about.
	 *
	 * @return array<string, mixed>
	 */
	private static function automationFields(array $automation, string $objectId): array {
		$trigger = (array)($automation['trigger'] ?? []);

		return [
			'automation' => self::automationId(automation: $automation),
			'trigger' => (string)($trigger['type'] ?? ''),
			'subject' => ['schema' => (string)($trigger['schema'] ?? ''), 'uuid' => $objectId],
		];
	}//end automationFields()

	/**
	 * The automation's id, or its uuid when it has no id.
	 *
	 * @param array<string, mixed> $automation The automation.
	 *
	 * @return string
	 */
	private static function automationId(array $automation): string {
		return (string)($automation['id'] ?? ($automation['uuid'] ?? ''));
	}//end automationId()
}//end class
