<?php

/**
 * Manual Run Reconciler
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Completes the automation runs of manual automations that OpenRegister
 * executed (logic-automation-run-log D2, the flow path). `POST
 * /api/automations/{uuid}/run` queues the automation's flow and records a
 * `waiting` run naming the flow run. Before the run log of an automation is
 * read, each such waiting run whose flow run has ended gets its outcome and
 * one step per action from that flow run.
 *
 * Done on read, not from OpenRegister's FlowRunTerminalEvent: that event is
 * dispatched inside the flow run's own transaction, so a buildiq write that
 * fails there (seen live on PostgreSQL) fails the flow run itself, and design
 * D2 says recording never stops an automation. A flow run that is still
 * running leaves its run waiting; one that no longer exists (retention) is
 * recorded failed with that reason. Never throws.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes finished flow runs onto their waiting automation runs.
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
 */
class ManualRunReconciler {

	/**
	 * The flow run states after which a run does not change any more
	 * (FlowRun::TERMINAL on OpenRegister main).
	 *
	 * @var array<int, string>
	 */
	private const TERMINAL = ['completed', 'stopped', 'dead_letter', 'failed'];

	/**
	 * OpenRegister's flow run mapper, by its service id: resolved at use time
	 * so buildiq loads without OpenRegister.
	 *
	 * @var string
	 */
	public const FLOW_RUN_MAPPER = 'OCA\\OpenRegister\\Db\\FlowRunMapper';

	/**
	 * The reason of a run whose flow run is gone.
	 *
	 * @var string
	 */
	public const GONE = 'The flow run no longer exists.';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface             $container     Resolves OpenRegister's flow run mapper at use time.
	 * @param AutomationRunRecorderInterface $runs          Lists and completes the waiting runs.
	 * @param ObjectServiceInterface         $objectService Reads the automation's actions.
	 * @param LoggerInterface                $logger        Logs a run that cannot be completed.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly AutomationRunRecorderInterface $runs,
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Complete every waiting run of one automation whose flow run has ended.
	 *
	 * @param string $automationUuid The automation.
	 *
	 * @return int How many runs were completed.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
	 */
	public function reconcile(string $automationUuid): int {
		$plan      = null;
		$completed = 0;
		foreach ($this->waitingRuns(automationUuid: $automationUuid) as $run) {
			$result = $this->resultOf(flowRunUuid: (string)$run['flowRun'], plan: $plan, automationUuid: $automationUuid);
			if ($result !== null && $this->runs->completeFromFlowRun(runUuid: (string)$run['id'], result: $result) === true) {
				$completed++;
			}
		}

		return $completed;
	}//end reconcile()

	/**
	 * The automation's runs still waiting on a flow run; none when they cannot be read.
	 *
	 * @param string $automationUuid The automation.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function waitingRuns(string $automationUuid): array {
		try {
			return $this->runs->waitingOnFlowRuns(automationUuid: $automationUuid);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: waiting automation runs could not be read', ['exception' => $e->getMessage()]);
			return [];
		}
	}//end waitingRuns()

	/**
	 * The outcome of one flow run, or null while it is still running.
	 *
	 * @param string                                $flowRunUuid    The flow run.
	 * @param array{actions: array<int, array<string, mixed>>, condition: string}|null $plan The actions and condition, read once.
	 * @param string                                $automationUuid The automation.
	 *
	 * @return array{outcome: string, reason: string|null, durationMs: int|null, steps: list<array<string, string>>}|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) FlowRunOutcome is a pure mapping with no collaborators.
	 */
	private function resultOf(string $flowRunUuid, ?array &$plan, string $automationUuid): ?array {
		try {
			$flowRun = $this->container->get(self::FLOW_RUN_MAPPER)->findByUuid($flowRunUuid);
		} catch (DoesNotExistException) {
			return ['outcome' => 'failed', 'reason' => self::GONE, 'durationMs' => null, 'steps' => []];
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: flow run ' . $flowRunUuid . ' could not be read', ['exception' => $e->getMessage()]);
			return null;
		}

		$status = self::finishedStatus(flowRun: $flowRun);
		if ($status === null) {
			return null;
		}

		if ($plan === null) {
			$plan = $this->planOf(automationUuid: $automationUuid);
		}

		return FlowRunOutcome::fromFlowRun(
			status: $status,
			error: $flowRun->getError(),
			log: (array)($flowRun->getLog() ?? []),
			actions: $plan['actions'],
			condition: $plan['condition']
		);
	}//end resultOf()

	/**
	 * The status a finished flow run reports (its outcome when it has one), or null while it is still running.
	 *
	 * @param object $flowRun The flow run.
	 *
	 * @return string|null
	 */
	private static function finishedStatus(object $flowRun): ?string {
		if (in_array((string)$flowRun->getStatus(), self::TERMINAL, true) === false) {
			return null;
		}

		if (method_exists($flowRun, 'getOutcome') === true) {
			return (string)$flowRun->getOutcome();
		}

		return (string)$flowRun->getStatus();
	}//end finishedStatus()

	/**
	 * The actions of the automation, in order, and its condition as written.
	 *
	 * @param string $automationUuid The automation.
	 *
	 * @return array{actions: array<int, array<string, mixed>>, condition: string}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AutomationRecords is a pure coercion with no collaborators.
	 */
	private function planOf(string $automationUuid): array {
		$none = ['actions' => [], 'condition' => ''];
		try {
			$automation = $this->objectService->find(id: $automationUuid, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return $none;
		}

		if ($automation === null) {
			return $none;
		}

		return self::planFrom(record: AutomationRecords::toArray(object: $automation));
	}//end planOf()

	/**
	 * The action list and condition text of an automation record.
	 *
	 * @param array<string, mixed> $record The automation record.
	 *
	 * @return array{actions: list<array<mixed>>, condition: string}
	 */
	private static function planFrom(array $record): array {
		$actions = ($record['actions'] ?? []);
		if (is_array($actions) === false) {
			$actions = [];
		}

		return [
			'actions' => array_values(array_filter($actions, 'is_array')),
			'condition' => self::conditionText(condition: ($record['condition'] ?? null)),
		];
	}//end planFrom()

	/**
	 * A stored condition as a person wrote it: the FEEL expression, or the rule set it names.
	 *
	 * @param mixed $condition The stored condition.
	 *
	 * @return string The text, '' for none.
	 */
	private static function conditionText(mixed $condition): string {
		if (is_array($condition) === false) {
			return '';
		}

		if (($condition['type'] ?? 'feel') === 'rule-set') {
			return self::ruleSetText(condition: $condition);
		}

		return trim((string)($condition['expression'] ?? ''));
	}//end conditionText()

	/**
	 * How a rule-set condition reads: "rule set <slug>", or '' without a slug.
	 *
	 * @param array<string,mixed> $condition The condition.
	 *
	 * @return string
	 */
	private static function ruleSetText(array $condition): string {
		$slug = trim((string)($condition['ruleSetSlug'] ?? ''));
		if ($slug === '') {
			return '';
		}

		return 'rule set ' . $slug;
	}//end ruleSetText()
}//end class
