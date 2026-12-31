<?php

/**
 * Scenario tests for condition-action rules (business-rules-engine REQ-BRE-003).
 *
 * The rules and payloads are the ones the spec scenarios name, evaluated by the
 * real expression evaluator; only the action dispatcher is a recorder.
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
use OCA\Buildiq\Service\FeelLexer;
use OCA\Buildiq\Service\FeelParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for {@see ConditionActionExecutor} against the spec's own examples.
 *
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-multiple-rules-with-priority-ordering
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-action-chain-with-notification-workflow
 */
#[CoversClass(ConditionActionExecutor::class)]
#[UsesClass(ExpressionEvaluator::class)]
#[UsesClass(FeelLexer::class)]
#[UsesClass(\OCA\Buildiq\Service\FeelTokenStream::class)]
#[UsesClass(FeelParser::class)]
final class ConditionActionRuleScenariosTest extends TestCase {

	/**
	 * Rule A (200) fires first, then B and C (both 100) in their order; all three act (C logs the invoice).
	 *
	 * @return void
	 */
	public function testRulesFireByPriorityAndAllActWithoutAStop(): void {
		$calls = [];
		$out = (new ConditionActionExecutor(new ExpressionEvaluator()))->execute(
			rules: [
				self::rule(name: 'B', priority: 100, condition: 'invoice.total > 1000', type: 'send-notification', to: 'manager'),
				['name' => 'C', 'priority' => 100, 'condition' => 'true', 'actions' => [['type' => 'set-field', 'parameters' => ['field' => 'logged', 'value' => true]]]],
				self::rule(name: 'A', priority: 200, condition: 'invoice.total > 5000', type: 'send-notification', to: 'finance-director'),
			],
			payload: ['invoice' => ['total' => 6000]],
			dispatcher: self::recorder(calls: $calls)
		);

		$this->assertSame(['A', 'B', 'C'], array_column($out['triggeredRules'], 'name'));
		$this->assertSame(
			[['send-notification', 'finance-director'], ['send-notification', 'manager']],
			$calls
		);
		$this->assertTrue($out['result']['logged']);
		$this->assertSame(['set-field'], $out['triggeredRules'][2]['actions_executed']);
		$this->assertSame([], $out['errors']);
	}//end testRulesFireByPriorityAndAllActWithoutAStop()

	/**
	 * A critical complaint sends the notification first and then starts the workflow.
	 *
	 * @return void
	 */
	public function testTheChainRunsNotificationThenWorkflow(): void {
		$calls = [];
		$out = (new ConditionActionExecutor(new ExpressionEvaluator()))->execute(
			rules: [self::complaintRule()],
			payload: ['complaint' => ['severity' => 'critical']],
			dispatcher: self::recorder(calls: $calls)
		);

		$this->assertSame([['send-notification', 'complaints-manager'], ['start-workflow', 'escalation-chain']], $calls);
		$this->assertSame(['send-notification', 'start-workflow'], $out['triggeredRules'][0]['actions_executed']);
	}//end testTheChainRunsNotificationThenWorkflow()

	/**
	 * A failing notification stops the chain: the workflow is not started.
	 *
	 * @return void
	 */
	public function testAFailedNotificationDoesNotStartTheWorkflow(): void {
		$calls = [];
		$out = (new ConditionActionExecutor(new ExpressionEvaluator()))->execute(
			rules: [self::complaintRule()],
			payload: ['complaint' => ['severity' => 'critical']],
			dispatcher: self::recorder(calls: $calls, failOn: 'send-notification')
		);

		$this->assertSame([['send-notification', 'complaints-manager']], $calls);
		$this->assertSame([], $out['triggeredRules'][0]['actions_executed']);
		$this->assertCount(1, $out['errors']);
	}//end testAFailedNotificationDoesNotStartTheWorkflow()

	/**
	 * A minor complaint matches no rule and nothing is dispatched.
	 *
	 * @return void
	 */
	public function testANonCriticalComplaintRunsNoAction(): void {
		$calls = [];
		$out = (new ConditionActionExecutor(new ExpressionEvaluator()))->execute(
			rules: [self::complaintRule()],
			payload: ['complaint' => ['severity' => 'minor']],
			dispatcher: self::recorder(calls: $calls)
		);

		$this->assertSame([], $calls);
		$this->assertSame([], $out['triggeredRules']);
	}//end testANonCriticalComplaintRunsNoAction()

	/**
	 * A one-action rule.
	 *
	 * @param string $name The rule name.
	 * @param int $priority Its priority.
	 * @param string $condition Its condition.
	 * @param string $type The action type.
	 * @param string $to The action target.
	 *
	 * @return array<string, mixed>
	 */
	private static function rule(string $name, int $priority, string $condition, string $type, string $to): array {
		return ['name' => $name, 'priority' => $priority, 'condition' => $condition, 'actions' => [['type' => $type, 'parameters' => ['to' => $to]]]];
	}//end rule()

	/**
	 * The spec's complaint rule: notify the manager, then start the escalation.
	 *
	 * @return array<string, mixed>
	 */
	private static function complaintRule(): array {
		return [
			'name' => 'critical-complaint',
			'condition' => "complaint.severity == 'critical'",
			'actions' => [
				['type' => 'send-notification', 'parameters' => ['to' => 'complaints-manager']],
				['type' => 'start-workflow', 'parameters' => ['to' => 'escalation-chain']],
			],
		];
	}//end complaintRule()

	/**
	 * A dispatcher that records each call and can fail on one action type.
	 *
	 * @param array<int, array{0: string, 1: string}> $calls The recorded calls.
	 * @param string|null $failOn The action type that throws.
	 *
	 * @return callable
	 */
	private static function recorder(array &$calls, ?string $failOn = null): callable {
		return static function (string $type, mixed $params) use (&$calls, $failOn): void {
			$calls[] = [$type, (string)($params['to'] ?? '')];
			if ($type === $failOn) {
				throw new RuntimeException('down');
			}
		};
	}//end recorder()
}//end class
