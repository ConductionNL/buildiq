<?php

/**
 * Buildiq ConditionActionExecutor
 *
 * Evaluates a chain of ConditionActionRules against a payload and executes the
 * actions of each rule whose FEEL condition is true. Rules fire in
 * priority DESC, then salience DESC, then declaration order (design.md
 * Decision 4). Actions run synchronously in declaration order; a failing action
 * aborts the rule's remaining actions unless `continueOnError` is set. In
 * dry-run mode side-effecting actions (send-notification, start-workflow,
 * call-rule-set, object-op, webhook) are recorded but NOT dispatched;
 * `set-field` always mutates the working payload because it is in-memory and
 * side-effect-free.
 *
 * Side-effect dispatch (NC notifications, n8n workflows) is delegated to an
 * optional ActionDispatcher callable so this evaluator stays pure and unit
 * testable; the RuleEngineService wires the live dispatcher.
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
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#5.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\ConditionActionExecutorInterface;
use Throwable;

/**
 * Synchronous condition-action rule chain executor.
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#5.2
 *
 * @phpstan-type RunState array{
 *     payload: array<string,mixed>,
 *     dryRun: bool,
 *     dispatcher: callable|null,
 *     triggered: array<int,array<string,mixed>>,
 *     errors: array<int,string>
 * }
 * @psalm-type RunState = array{
 *     payload: array<string,mixed>,
 *     dryRun: bool,
 *     dispatcher: callable|null,
 *     triggered: array<int,array<string,mixed>>,
 *     errors: array<int,string>
 * }
 */
class ConditionActionExecutor implements ConditionActionExecutorInterface {

	/**
	 * Action types that mutate external state and are skipped on dry-run.
	 *
	 * `object-op` and `webhook` were added by the automation-designer change
	 * (spec REQ-AUTD-010) to complete the ADR-031 §Exceptions typed-action
	 * vocabulary — `object-op` writes via OpenRegister's ObjectService,
	 * `webhook` POSTs the compiler-materialised target config. Both are
	 * dispatched exactly like the pre-existing side-effect actions: skipped
	 * (dry-run, skipped) when `$dryRun` is true, otherwise forwarded to the
	 * wired `RuleActionDispatcher`.
	 *
	 * `approval` was added by the automation-approval-steps change (spec
	 * REQ-AUTD-007) so {@see \OCA\Buildiq\Service\AutomationCompilerService::compileDryRunRule()}'s
	 * synthetic rule marks it "dry-run, skipped" instead of an "unknown
	 * action type" error. The real compile path never hands this executor a
	 * ConditionActionRule containing an `approval` action — it is blocked on
	 * the `manual` trigger the rules backend serves — so the dry-run panel is
	 * the only caller that ever reaches this branch for `approval`.
	 *
	 * @var array<int,string>
	 */
	private const SIDE_EFFECT_ACTIONS = ['send-notification', 'start-workflow', 'call-rule-set', 'object-op', 'webhook', 'approval'];

	/**
	 * Constructor.
	 *
	 * @param ExpressionEvaluator $expressionEvaluator Resolves rule conditions.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ExpressionEvaluator $expressionEvaluator,
	) {

	}//end __construct()

	/**
	 * Execute a set of condition-action rules, side effects included.
	 *
	 * @param array<int,array<string,mixed>> $rules The ConditionActionRule objects.
	 * @param array<string,mixed> $payload The input payload.
	 * @param callable|null $dispatcher Optional fn(string $type, array $params, array $payload): mixed.
	 *
	 * @return array{triggeredRules:array<int,array<string,mixed>>,result:array<string,mixed>,errors:array<int,string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
	 */
	#[\Override]
	public function execute(array $rules, array $payload, ?callable $dispatcher = null): array {
		return $this->evaluate(rules: $rules, run: ['payload' => $payload, 'dryRun' => false, 'dispatcher' => $dispatcher]);

	}//end execute()

	/**
	 * Run a set of condition-action rules without their side effects.
	 *
	 * @param array<int,array<string,mixed>> $rules The ConditionActionRule objects.
	 * @param array<string,mixed> $payload The input payload.
	 * @param callable|null $dispatcher Optional fn(string $type, array $params, array $payload): mixed.
	 *
	 * @return array{triggeredRules:array<int,array<string,mixed>>,result:array<string,mixed>,errors:array<int,string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
	 */
	#[\Override]
	public function preview(array $rules, array $payload, ?callable $dispatcher = null): array {
		return $this->evaluate(rules: $rules, run: ['payload' => $payload, 'dryRun' => true, 'dispatcher' => $dispatcher]);

	}//end preview()

	/**
	 * Order the rules, run each matching one and collect what fired.
	 *
	 * @param array<int,array<string,mixed>>                                              $rules The ConditionActionRule objects.
	 * @param array{payload: array<string,mixed>, dryRun: bool, dispatcher: callable|null} $run   Payload, dry run, dispatcher.
	 *
	 * @return array{triggeredRules:array<int,array<string,mixed>>,result:array<string,mixed>,errors:array<int,string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
	 */
	private function evaluate(array $rules, array $run): array {
		$state = $run + ['triggered' => [], 'errors' => []];
		foreach ($this->sortRules(rules: $rules) as $rule) {
			if (($rule['active'] ?? true) === false) {
				continue;
			}

			$state = $this->evaluateRule(rule: $rule, state: $state);
		}

		return [
			'triggeredRules' => $state['triggered'],
			'result' => $state['payload'],
			'errors' => $state['errors'],
		];

	}//end evaluate()

	/**
	 * Run one active rule when its condition holds, and fold what it did into the run so far.
	 *
	 * @param array<string,mixed> $rule  The rule.
	 * @param RunState            $state The run so far.
	 *
	 * @return RunState The run after this rule.
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
	 */
	private function evaluateRule(array $rule, array $state): array {
		$match = $this->conditionMatch(rule: $rule, payload: $state['payload']);
		if ($match['error'] !== null) {
			$state['errors'][] = $match['error'];
			return $state;
		}

		if ($match['matches'] === false) {
			return $state;
		}

		$outcome = $this->runActions(rule: $rule, payload: $state['payload'], dryRun: $state['dryRun'], dispatcher: $state['dispatcher']);
		$state['payload'] = $outcome['payload'];
		$state['errors'] = array_merge($state['errors'], $outcome['errors']);
		$state['triggered'][] = self::triggered(rule: $rule, executed: $outcome['executed']);
		return $state;
	}//end evaluateRule()

	/**
	 * The entry a fired rule leaves in `triggeredRules`.
	 *
	 * @param array<string,mixed> $rule     The rule that fired.
	 * @param array<int,string>   $executed The actions it ran.
	 *
	 * @return array{id: string, name: string, actions_executed: array<int,string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#4.1
	 */
	private static function triggered(array $rule, array $executed): array {
		return [
			'id' => (string)($rule['name'] ?? ($rule['ruleSetId'] ?? 'rule')),
			'name' => (string)($rule['name'] ?? ''),
			'actions_executed' => $executed,
		];
	}//end triggered()

	/**
	 * Whether a rule's condition holds on the payload; a condition that cannot be evaluated is an error.
	 *
	 * @param array<string, mixed> $rule    The rule.
	 * @param array<string, mixed> $payload The payload so far.
	 *
	 * @return array{matches: bool, error: string|null}
	 */
	private function conditionMatch(array $rule, array $payload): array {
		$condition = (string)($rule['condition'] ?? '');
		try {
			$matches = ($condition === '' || (bool)$this->expressionEvaluator->evaluateExpression($condition, $payload) === true);
		} catch (Throwable $e) {
			return ['matches' => false, 'error' => 'Condition error in rule "' . (string)($rule['name'] ?? '') . '": ' . $e->getMessage()];
		}

		return ['matches' => $matches, 'error' => null];
	}//end conditionMatch()

	/**
	 * Run a single rule's actions in declaration order.
	 *
	 * @param array<string,mixed> $rule The rule.
	 * @param array<string,mixed> $payload The working payload.
	 * @param bool $dryRun Whether side effects are suppressed.
	 * @param callable|null $dispatcher Optional dispatcher callable.
	 *
	 * @return array{payload:array<string,mixed>,executed:array<int,string>,errors:array<int,string>}
	 */
	private function runActions(array $rule, array $payload, bool $dryRun, ?callable $dispatcher): array {
		$continueOnError = (bool)($rule['continueOnError'] ?? false);
		$executed = [];
		$errors = [];
		$working = $payload;

		foreach (($rule['actions'] ?? []) as $action) {
			$type = (string)($action['type'] ?? '');

			try {
				$outcome = $this->applyAction(
					action: $action,
					run: ['payload' => $working, 'dryRun' => $dryRun, 'dispatcher' => $dispatcher]
				);
				$working = $outcome['payload'];
				if ($outcome['executed'] === null) {
					$errors[] = 'Unknown action type "' . $type . '" in rule "' . (string)($rule['name'] ?? '') . '".';
					continue;
				}

				$executed[] = $outcome['executed'];
			} catch (Throwable $e) {
				$errors[] = 'Action "' . $type . '" failed in rule "' . (string)($rule['name'] ?? '') . '": ' . $e->getMessage();
				if ($continueOnError === false) {
					break;
				}
			}//end try
		}//end foreach

		return [
			'payload' => $working,
			'executed' => $executed,
			'errors' => $errors,
		];

	}//end runActions()

	/**
	 * Apply one action to the working payload: `set-field` writes a field, a
	 * side-effect action goes to the dispatcher (skipped in a dry run).
	 *
	 * @param mixed                                                                   $action The action: `{type, parameters}`.
	 * @param array{payload: array<string,mixed>, dryRun: bool, dispatcher: callable|null} $run    The payload, dry run, dispatcher.
	 *
	 * @return array{payload: array<string,mixed>, executed: string|null} The payload after the action and what ran; null for an unknown type.
	 */
	private function applyAction(mixed $action, array $run): array {
		$type   = (string)($action['type'] ?? '');
		$params = ($action['parameters'] ?? []);
		if ($type === 'set-field') {
			return ['payload' => self::withField(payload: $run['payload'], params: $params), 'executed' => $type];
		}

		if (in_array($type, self::SIDE_EFFECT_ACTIONS, true) === false) {
			return ['payload' => $run['payload'], 'executed' => null];
		}

		if ($run['dryRun'] === true) {
			return ['payload' => $run['payload'], 'executed' => $type . ' (dry-run, skipped)'];
		}

		if ($run['dispatcher'] !== null) {
			($run['dispatcher'])($type, $params, $run['payload']);
		}

		return ['payload' => $run['payload'], 'executed' => $type];
	}//end applyAction()

	/**
	 * The payload with a `set-field` action's field set; a nameless field changes nothing.
	 *
	 * @param array<string,mixed> $payload The working payload.
	 * @param mixed               $params  The action's parameters: `{field, value}`.
	 *
	 * @return array<string,mixed>
	 */
	private static function withField(array $payload, mixed $params): array {
		$field = (string)($params['field'] ?? '');
		if ($field !== '') {
			$payload[$field] = ($params['value'] ?? null);
		}

		return $payload;
	}//end withField()

	/**
	 * Sort rules by priority DESC, salience DESC, declaration order.
	 *
	 * @param array<int,array<string,mixed>> $rules The rules to sort.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function sortRules(array $rules): array {
		$indexed = [];
		foreach (array_values($rules) as $position => $rule) {
			$indexed[] = ['position' => $position, 'rule' => $rule];
		}

		usort(
			$indexed,
			static function (array $a, array $b): int {
				$prioA = (int)($a['rule']['priority'] ?? 0);
				$prioB = (int)($b['rule']['priority'] ?? 0);
				if ($prioA !== $prioB) {
					return ($prioB <=> $prioA);
				}

				$salA = (int)($a['rule']['salience'] ?? 0);
				$salB = (int)($b['rule']['salience'] ?? 0);
				if ($salA !== $salB) {
					return ($salB <=> $salA);
				}

				return ($a['position'] <=> $b['position']);
			}
		);

		return array_map(static fn (array $entry): array => $entry['rule'], $indexed);
	}//end sortRules()
}//end class
