<?php

/**
 * Unit tests for ConditionActionExecutor.
 *
 * Covers REQ-BRE-003 / REQ-BRE-004: priority/salience ordering, action
 * execution, dry-run suppression of side effects, and continueOnError.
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
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see ConditionActionExecutor}.
 */
final class ConditionActionExecutorTest extends TestCase {

	/**
	 * The executor under test.
	 *
	 * @var ConditionActionExecutor
	 */
	private ConditionActionExecutor $executor;

	/**
	 * Build a fresh executor before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->executor = new ConditionActionExecutor(new ExpressionEvaluator());

	}//end setUp()

	/**
	 * Rules fire in prioriteit DESC, then salience DESC, then order.
	 *
	 * @return void
	 */
	public function testPriorityAndSalienceOrdering(): void {
		$rules = [
			['name' => 'C', 'priority' => 100, 'salience' => 5, 'condition' => '', 'actions' => []],
			['name' => 'A', 'priority' => 200, 'salience' => 0, 'condition' => '', 'actions' => []],
			['name' => 'B', 'priority' => 100, 'salience' => 10, 'condition' => '', 'actions' => []],
		];
		$result = $this->executor->execute($rules, []);
		$order = array_column($result['triggeredRules'], 'name');
		$this->assertSame(['A', 'B', 'C'], $order);

	}//end testPriorityAndSalienceOrdering()

	/**
	 * A matching condition runs a set-field action that mutates the payload.
	 *
	 * @return void
	 */
	public function testSetFieldAction(): void {
		$rules = [
			[
				'name' => 'escalate',
				'condition' => "severity == 'critical'",
				'actions' => [['type' => 'set-field', 'parameters' => ['field' => 'escalated', 'value' => true]]],
			],
		];
		$result = $this->executor->execute($rules, ['severity' => 'critical']);
		$this->assertTrue($result['result']['escalated']);
		$this->assertCount(1, $result['triggeredRules']);

	}//end testSetFieldAction()

	/**
	 * A non-matching condition fires no rule.
	 *
	 * @return void
	 */
	public function testConditionNotMet(): void {
		$rules = [
			['name' => 'x', 'condition' => 'amount > 5000', 'actions' => [['type' => 'set-field', 'parameters' => ['field' => 'big', 'value' => true]]]],
		];
		$result = $this->executor->execute($rules, ['amount' => 100]);
		$this->assertEmpty($result['triggeredRules']);
		$this->assertArrayNotHasKey('big', $result['result']);

	}//end testConditionNotMet()

	/**
	 * Dry-run records but does not dispatch side-effecting actions.
	 *
	 * @return void
	 */
	public function testDryRunSkipsSideEffects(): void {
		$dispatched = 0;
		$dispatcher = static function () use (&$dispatched): void {
			++$dispatched;
		};
		$rules = [
			[
				'name' => 'notify',
				'condition' => '',
				'actions' => [['type' => 'send-notification', 'parameters' => ['recipient' => 'x']]],
			],
		];
		$result = $this->executor->execute($rules, [], true, $dispatcher);
		$this->assertSame(0, $dispatched);
		$this->assertStringContainsString('dry-run', $result['triggeredRules'][0]['actions_executed'][0]);

	}//end testDryRunSkipsSideEffects()

	/**
	 * automation-approval-steps REQ-AUTD-007: an `approval` action in a
	 * dry-run synthetic rule is marked "dry-run, skipped" (no "unknown
	 * action type" error, no ApprovalStep created — this executor never
	 * touches OR's approval tables at all).
	 *
	 * @return void
	 */
	public function testDryRunSkipsApprovalAction(): void {
		$rules = [
			[
				'name' => 'route-for-approval',
				'condition' => '',
				'actions' => [['type' => 'approval', 'parameters' => ['assigneeGroup' => 'permit-reviewers']]],
			],
		];

		$result = $this->executor->execute($rules, [], true, null);

		$this->assertEmpty($result['errors']);
		$this->assertStringContainsString('dry-run', $result['triggeredRules'][0]['actions_executed'][0]);
		$this->assertStringContainsString('approval', $result['triggeredRules'][0]['actions_executed'][0]);

	}//end testDryRunSkipsApprovalAction()

	/**
	 * Live mode dispatches side-effecting actions through the dispatcher.
	 *
	 * @return void
	 */
	public function testLiveModeDispatches(): void {
		$dispatched = [];
		$dispatcher = static function (string $type) use (&$dispatched): void {
			$dispatched[] = $type;
		};
		$rules = [
			['name' => 'notify', 'condition' => '', 'actions' => [['type' => 'send-notification', 'parameters' => []]]],
		];
		$this->executor->execute($rules, [], false, $dispatcher);
		$this->assertSame(['send-notification'], $dispatched);

	}//end testLiveModeDispatches()

	/**
	 * An inactive rule is skipped.
	 *
	 * @return void
	 */
	public function testInactiveRuleSkipped(): void {
		$rules = [
			['name' => 'off', 'active' => false, 'condition' => '', 'actions' => []],
		];
		$result = $this->executor->execute($rules, []);
		$this->assertEmpty($result['triggeredRules']);

	}//end testInactiveRuleSkipped()

	/**
	 * A condition that cannot be evaluated is reported by rule name, and the next rule still runs.
	 *
	 * @return void
	 */
	public function testAConditionThatCannotBeEvaluatedIsReportedAndSkipped(): void {
		$rules = [
			['name' => 'broken', 'priority' => 20, 'condition' => '((', 'actions' => [['type' => 'set-field', 'parameters' => ['field' => 'a', 'value' => 1]]]],
			['name' => 'fine', 'priority' => 10, 'condition' => '', 'actions' => [['type' => 'set-field', 'parameters' => ['field' => 'b', 'value' => 2]]]],
		];

		$result = $this->executor->execute($rules, []);

		$this->assertCount(1, $result['errors']);
		$this->assertStringStartsWith('Condition error in rule "broken": ', $result['errors'][0]);
		$this->assertSame(['fine'], array_column($result['triggeredRules'], 'name'));
		$this->assertArrayNotHasKey('a', $result['result']);
		$this->assertSame(2, $result['result']['b']);
	}//end testAConditionThatCannotBeEvaluatedIsReportedAndSkipped()
}//end class
