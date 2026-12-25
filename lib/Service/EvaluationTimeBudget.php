<?php

/**
 * EvaluationTimeBudget
 *
 * The time budget of one rule evaluation: the action dispatcher that stops
 * running side-effecting actions once the budget is used, and the answer
 * with its duration and a timeout error when it ran over.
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
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use RuntimeException;

/**
 * The time budget of one rule evaluation (spec REQ-BRE-006 'Evaluation timeout error').
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */
final class EvaluationTimeBudget {

	/**
	 * The action dispatcher behind the evaluation's time budget.
	 *
	 * Once the evaluation has used its budget, no further side-effecting action is
	 * run: the dispatch throws instead, which the executor records as that action's
	 * error (no action is executed after the timeout).
	 *
	 * @param callable $dispatcher The dispatcher that runs an action.
	 * @param float    $startedAt  When the evaluation started.
	 *
	 * @return callable(string, array<string,mixed>, array<string,mixed>): mixed
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
	 */
	public static function dispatcher(callable $dispatcher, float $startedAt): callable {
		return static function (string $type, array $params, array $payload) use ($dispatcher, $startedAt): mixed {
			if (self::elapsedMs(startedAt: $startedAt) > RuleEngineServiceInterface::TIMEOUT_MS) {
				throw new RuntimeException(RuleEngineServiceInterface::TIMED_OUT . ': the ' . $type . ' action was not run.', 408);
			}

			return $dispatcher($type, $params, $payload);
		};
	}//end dispatcher()

	/**
	 * The evaluation answer with its duration, flagging a run over the time budget.
	 *
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,errors:array<int,string>} $answer    What the evaluators answered.
	 * @param float                                                                                       $startedAt When the evaluation started.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
	 */
	public static function outcome(array $answer, float $startedAt): array {
		$durationMs = self::elapsedMs(startedAt: $startedAt);

		$errors = $answer['errors'];
		if ($durationMs > RuleEngineServiceInterface::TIMEOUT_MS) {
			$errors[] = RuleEngineServiceInterface::TIMED_OUT . ' after ' . $durationMs . 'ms (budget ' . RuleEngineServiceInterface::TIMEOUT_MS . 'ms).';
		}

		return [
			'result' => $answer['result'],
			'triggeredRules' => $answer['triggeredRules'],
			'executionTime' => $durationMs,
			'errors' => $errors,
		];
	}//end outcome()

	/**
	 * Milliseconds since the evaluation started.
	 *
	 * @param float $startedAt When the evaluation started.
	 *
	 * @return int
	 */
	private static function elapsedMs(float $startedAt): int {
		return (int)round((microtime(true) - $startedAt) * 1000.0);
	}//end elapsedMs()
}//end class
