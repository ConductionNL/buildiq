<?php

/**
 * Rule Set Run Steps
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Reads what one wet run of a condition-action rule set did: a step per
 * compiled action, the reason of a skipped run and the first failure.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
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

namespace OCA\Buildiq\Service;

/**
 * The steps and reasons of a rule set run, read from its rules and the engine's errors.
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
 */
final class RuleSetRunSteps {

	/**
	 * One step per compiled action, in rule order.
	 *
	 * @param array<int, mixed>  $rules  The condition-action rules.
	 * @param array<int, string> $errors The engine's errors.
	 *
	 * @return list<array{action: string, outcome: string, message: string}>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
	 */
	public function stepsOf(array $rules, array $errors): array {
		$steps = [];
		foreach ($rules as $rule) {
			if (is_array($rule) === false || ($rule['active'] ?? true) === false) {
				continue;
			}

			array_push($steps, ...$this->stepsOfRule(rule: $rule, errors: $errors));
		}

		return $steps;
	}//end stepsOf()

	/**
	 * The steps of one active rule: after a failure the rest is skipped unless
	 * the rule continues on error.
	 *
	 * @param array<string, mixed> $rule   One condition-action rule.
	 * @param array<int, string>   $errors The engine's errors.
	 *
	 * @return list<array{action: string, outcome: string, message: string}>
	 */
	private function stepsOfRule(array $rule, array $errors): array {
		$steps   = [];
		$stopped = false;
		$context = ['rule' => (string)($rule['name'] ?? ''), 'errors' => $errors];
		foreach ((array)($rule['actions'] ?? []) as $action) {
			$type = $this->actionTypeOf(action: $action);
			if ($stopped === true) {
				$steps[] = ['action' => $type, 'outcome' => 'skipped', 'message' => 'Not run: an earlier action failed.'];
				continue;
			}

			$steps[] = $this->ranStep(type: $type, context: $context);
			$stopped = self::stopsAfter(step: $steps[array_key_last($steps)], rule: $rule);
		}

		return $steps;
	}//end stepsOfRule()

	/**
	 * Whether the rule stops after this step: it failed and the rule does not continue on error.
	 *
	 * @param array<string,mixed> $step The step that ran.
	 * @param array<string,mixed> $rule The rule.
	 *
	 * @return bool
	 */
	private static function stopsAfter(array $step, array $rule): bool {
		return $step['outcome'] === 'failed' && (bool)($rule['continueOnError'] ?? false) === false;
	}//end stopsAfter()

	/**
	 * The step of an action that ran: failed with the executor's message, or succeeded.
	 *
	 * @param string                                         $type    The action type.
	 * @param array{rule: string, errors: array<int, string>} $context The rule name and the engine's errors.
	 *
	 * @return array{action: string, outcome: string, message: string}
	 */
	private function ranStep(string $type, array $context): array {
		$message = $this->failureOf(type: $type, rule: $context['rule'], errors: $context['errors']);
		if ($message === null) {
			return ['action' => $type, 'outcome' => 'succeeded', 'message' => ''];
		}

		return ['action' => $type, 'outcome' => 'failed', 'message' => $message];
	}//end ranStep()

	/**
	 * The type of one compiled action, or '' when the action is not an array.
	 *
	 * @param mixed $action One compiled action.
	 *
	 * @return string The action type.
	 */
	private function actionTypeOf(mixed $action): string {
		if (is_array($action) === false) {
			return '';
		}

		return (string)($action['type'] ?? '');
	}//end actionTypeOf()

	/**
	 * The message the executor gave for a failed action, or null.
	 *
	 * @param string             $type   The action type.
	 * @param string             $rule   The rule name.
	 * @param array<int, string> $errors The engine's errors.
	 *
	 * @return string|null
	 */
	private function failureOf(string $type, string $rule, array $errors): ?string {
		$prefix = 'Action "' . $type . '" failed in rule "' . $rule . '": ';
		foreach ($errors as $error) {
			if (str_starts_with($error, $prefix) === true) {
				return substr($error, strlen($prefix));
			}
		}

		return null;
	}//end failureOf()

	/**
	 * The reason of a skipped run: which condition did not hold.
	 *
	 * @param array<int, mixed> $rules The condition-action rules.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
	 */
	public function falseConditionReason(array $rules): string {
		$conditions = [];
		foreach ($rules as $rule) {
			$condition = self::activeCondition(rule: $rule);
			if ($condition !== '') {
				$conditions[] = $condition;
			}
		}

		if ($conditions === []) {
			return 'No rule of the automation is active.';
		}

		return 'The condition was false: ' . implode('; ', $conditions) . '.';
	}//end falseConditionReason()

	/**
	 * The message of the first failed step, or null.
	 *
	 * @param array<int, array{action: string, outcome: string, message: string}> $steps The steps.
	 *
	 * @return string|null
	 */
	public function firstFailure(array $steps): ?string {
		foreach ($steps as $step) {
			if (($step['outcome'] ?? '') === 'failed') {
				return (string)($step['message'] ?? '');
			}
		}

		return null;
	}//end firstFailure()

	/**
	 * The condition text of a rule that is switched on, or '' for a rule that is off, has none or is no rule.
	 *
	 * @param mixed $rule One rule row.
	 *
	 * @return string
	 */
	private static function activeCondition(mixed $rule): string {
		if (is_array($rule) === false || ($rule['active'] ?? true) === false) {
			return '';
		}

		return (string)($rule['condition'] ?? '');
	}//end activeCondition()
}//end class
