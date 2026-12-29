<?php

/**
 * EvaluationTimeBudget unit test.
 *
 * Inside the budget an action runs and the outcome carries no timeout error;
 * past the budget the action is refused with a 408 and the outcome names the
 * overrun next to the errors the evaluation already had.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\Buildiq\Service\EvaluationTimeBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(EvaluationTimeBudget::class)]
final class EvaluationTimeBudgetTest extends TestCase {

	/**
	 * A start time far enough in the past that the budget is spent.
	 *
	 * @return float
	 */
	private function spentStart(): float {
		return microtime(true) - ((RuleEngineServiceInterface::TIMEOUT_MS / 1000.0) + 5.0);
	}//end spentStart()

	/**
	 * Inside the budget the wrapped dispatcher runs with the same arguments and its answer is returned.
	 *
	 * @return void
	 */
	public function testDispatcherRunsTheActionInsideTheBudget(): void {
		$seen = [];
		$inner = static function (string $type, array $params, array $payload) use (&$seen): string {
			$seen = [$type, $params, $payload];
			return 'ran';
		};

		$wrapped = EvaluationTimeBudget::dispatcher($inner, microtime(true));

		$this->assertSame('ran', $wrapped('notify', ['to' => 'admin'], ['id' => 7]));
		$this->assertSame(['notify', ['to' => 'admin'], ['id' => 7]], $seen);
	}//end testDispatcherRunsTheActionInsideTheBudget()

	/**
	 * Past the budget the action is not run and a 408 names the action type.
	 *
	 * @return void
	 */
	public function testDispatcherRefusesTheActionPastTheBudget(): void {
		$ran = false;
		$inner = static function () use (&$ran): string {
			$ran = true;
			return 'ran';
		};

		$wrapped = EvaluationTimeBudget::dispatcher($inner, $this->spentStart());

		try {
			$wrapped('webhook', [], []);
			$this->fail('A spent budget must refuse the action.');
		} catch (RuntimeException $e) {
			$this->assertSame(408, $e->getCode());
			$this->assertSame(RuleEngineServiceInterface::TIMED_OUT . ': the webhook action was not run.', $e->getMessage());
		}

		$this->assertFalse($ran);
	}//end testDispatcherRefusesTheActionPastTheBudget()

	/**
	 * Inside the budget the outcome keeps the answer and the errors as they were.
	 *
	 * @return void
	 */
	public function testOutcomeInsideTheBudgetAddsNoError(): void {
		$answer = [
			'result' => ['approved' => true],
			'triggeredRules' => ['r1'],
			'errors' => ['earlier'],
		];

		$outcome = EvaluationTimeBudget::outcome($answer, microtime(true));

		$this->assertSame(['approved' => true], $outcome['result']);
		$this->assertSame(['r1'], $outcome['triggeredRules']);
		$this->assertSame(['earlier'], $outcome['errors']);
		$this->assertIsInt($outcome['executionTime']);
		$this->assertGreaterThanOrEqual(0, $outcome['executionTime']);
		$this->assertLessThanOrEqual(RuleEngineServiceInterface::TIMEOUT_MS, $outcome['executionTime']);
		$this->assertSame(['result', 'triggeredRules', 'executionTime', 'errors'], array_keys($outcome));
	}//end testOutcomeInsideTheBudgetAddsNoError()

	/**
	 * Past the budget the outcome appends one timeout error with the duration and the budget.
	 *
	 * @return void
	 */
	public function testOutcomePastTheBudgetAppendsTheTimeout(): void {
		$answer = [
			'result' => null,
			'triggeredRules' => [],
			'errors' => ['earlier'],
		];

		$outcome = EvaluationTimeBudget::outcome($answer, $this->spentStart());

		$this->assertGreaterThan(RuleEngineServiceInterface::TIMEOUT_MS, $outcome['executionTime']);
		$this->assertCount(2, $outcome['errors']);
		$this->assertSame('earlier', $outcome['errors'][0]);
		$this->assertSame(
			RuleEngineServiceInterface::TIMED_OUT . ' after ' . $outcome['executionTime'] . 'ms (budget ' . RuleEngineServiceInterface::TIMEOUT_MS . 'ms).',
			$outcome['errors'][1]
		);
	}//end testOutcomePastTheBudgetAppendsTheTimeout()
}//end class
