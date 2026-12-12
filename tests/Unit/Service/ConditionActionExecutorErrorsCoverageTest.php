<?php

/**
 * ConditionActionExecutor error-path coverage test.
 *
 * An unknown action type is reported and skipped; an action whose dispatcher
 * throws is reported and stops the rule, unless the rule says to continue on
 * error.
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

use OCA\Buildiq\Service\ConditionActionExecutor;
use OCA\Buildiq\Service\ExpressionEvaluator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers ConditionActionExecutor's action error handling.
 */
#[CoversClass(ConditionActionExecutor::class)]
final class ConditionActionExecutorErrorsCoverageTest extends TestCase {

	/**
	 * The executor; conditions are empty so the evaluator is never asked.
	 *
	 * @return ConditionActionExecutor
	 */
	private function executor(): ConditionActionExecutor {
		$evaluator = $this->createMock(ExpressionEvaluator::class);
		$evaluator->expects($this->never())->method('evaluateExpression');
		return new ConditionActionExecutor($evaluator);
	}//end executor()

	/**
	 * A rule with these actions.
	 *
	 * @param list<array<string, mixed>> $actions         The actions.
	 * @param bool                       $continueOnError Whether to keep going after a failure.
	 *
	 * @return array<string, mixed>
	 */
	private static function rule(array $actions, bool $continueOnError=false): array {
		return ['name' => 'r1', 'condition' => '', 'actions' => $actions, 'continueOnError' => $continueOnError];
	}//end rule()

	/**
	 * An unknown action type is reported, and the next action still runs.
	 *
	 * @return void
	 */
	public function testAnUnknownActionIsReportedAndSkipped(): void {
		$out = $this->executor()->execute(
			rules: [self::rule([
				['type' => 'teleport'],
				['type' => 'set-field', 'parameters' => ['field' => 'status', 'value' => 'done']],
			])],
			payload: ['status' => 'new']
		);

		$this->assertSame(['Unknown action type "teleport" in rule "r1".'], $out['errors']);
		$this->assertSame(['set-field'], $out['triggeredRules'][0]['actions_executed']);
		$this->assertSame(['status' => 'done'], $out['result']);
	}//end testAnUnknownActionIsReportedAndSkipped()

	/**
	 * A failing side effect stops the rule by default.
	 *
	 * @return void
	 */
	public function testAFailingActionStopsTheRule(): void {
		$calls = [];
		$dispatcher = static function (string $type, mixed $params, array $payload) use (&$calls): void {
			$calls[] = [$type, $params, $payload];
			throw new RuntimeException('smtp down');
		};

		$out = $this->executor()->execute(
			rules: [self::rule([
				['type' => 'send-notification', 'parameters' => ['to' => 'alice']],
				['type' => 'set-field', 'parameters' => ['field' => 'status', 'value' => 'done']],
			])],
			payload: ['status' => 'new'],
			dispatcher: $dispatcher
		);

		$this->assertSame([['send-notification', ['to' => 'alice'], ['status' => 'new']]], $calls);
		$this->assertSame(['Action "send-notification" failed in rule "r1": smtp down'], $out['errors']);
		$this->assertSame([], $out['triggeredRules'][0]['actions_executed']);
		$this->assertSame(['status' => 'new'], $out['result']);
	}//end testAFailingActionStopsTheRule()

	/**
	 * With continueOnError the following actions still run.
	 *
	 * @return void
	 */
	public function testContinueOnErrorRunsTheRemainingActions(): void {
		$dispatcher = static function (string $type): void {
			if ($type === 'webhook') {
				throw new RuntimeException('timeout');
			}
		};

		$out = $this->executor()->execute(
			rules: [self::rule(
				[
					['type' => 'webhook'],
					['type' => 'start-workflow'],
					['type' => 'set-field', 'parameters' => ['field' => 'status', 'value' => 'done']],
				],
				continueOnError: true
			)],
			payload: [],
			dispatcher: $dispatcher
		);

		$this->assertSame(['Action "webhook" failed in rule "r1": timeout'], $out['errors']);
		$this->assertSame(['start-workflow', 'set-field'], $out['triggeredRules'][0]['actions_executed']);
		$this->assertSame(['status' => 'done'], $out['result']);
	}//end testContinueOnErrorRunsTheRemainingActions()
}//end class
