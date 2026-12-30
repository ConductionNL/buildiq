<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for AutomationFlowBuilder's schedule trigger, unknown triggers, empty
 * FEEL conditions and unknown record operations.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationShapeException;
use OCA\Buildiq\Service\Automation\AiStepNodes;
use OCA\Buildiq\Service\Automation\AutomationFlowBuilder;
use OCA\Buildiq\Service\Automation\CompileInput;
use OCA\Buildiq\Service\Automation\RuleDecisionNodes;
use OCA\Buildiq\Service\Automation\RunAutomationNodes;
use OCA\Buildiq\Service\Automation\ScriptStepNodes;
use OCA\Buildiq\Service\FeelParser;
use OCA\Buildiq\Service\FeelTokenStream;
use OCA\Buildiq\Service\FeelToJsonLogic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The schedule trigger node, an unknown trigger, a blank FEEL condition and a "delete" record step.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(AutomationFlowBuilder::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\ActionStepConfig::class)]
#[UsesClass(AiStepNodes::class)]
#[UsesClass(CompileInput::class)]
#[UsesClass(FeelParser::class)]
#[UsesClass(FeelTokenStream::class)]
#[UsesClass(FeelToJsonLogic::class)]
#[UsesClass(RuleDecisionNodes::class)]
#[UsesClass(RunAutomationNodes::class)]
#[UsesClass(ScriptStepNodes::class)]
#[UsesClass(UnsupportedAutomationShapeException::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\FlowBuildScope::class)]
final class AutomationFlowBuilderTriggersCoverageTest extends TestCase {

	/**
	 * Build the flow of one automation.
	 *
	 * @param array<string, mixed> $trigger   The trigger.
	 * @param array<string, mixed> $action    The one action.
	 * @param mixed                $condition The condition.
	 *
	 * @return array<string, mixed>
	 */
	private function build(array $trigger, array $action, mixed $condition = null): array {
		$input = new CompileInput(automation: ['slug' => 'nightly', 'trigger' => $trigger, 'actions' => [$action], 'condition' => $condition]);

		return (new AutomationFlowBuilder(feel: new FeelToJsonLogic(parser: new FeelParser())))->build(
			input: $input,
			register: 'permits',
			schemas: ['inspectie']
		);

	}//end build()

	/**
	 * A record step.
	 *
	 * @param string $operation The operation.
	 *
	 * @return array<string, mixed>
	 */
	private static function step(string $operation = 'create'): array {
		return ['type' => 'object-op', 'operation' => $operation, 'schema' => 'inspectie', 'fieldMapping' => ['status' => 'open']];

	}//end step()

	/**
	 * A schedule trigger becomes a schedule node carrying its cron; a blank FEEL condition adds no filter.
	 *
	 * @return void
	 */
	public function testScheduleTriggerAndBlankFeelCondition(): void {
		$flow = $this->build(['type' => 'schedule', 'cron' => '0 3 * * *'], self::step(), ['type' => 'feel', 'expression' => '  ']);

		$this->assertSame(
			['id' => 'trigger', 'type' => 'openregister.trigger-schedule', 'config' => ['cron' => '0 3 * * *']],
			$flow['nodes'][0]
		);
		$this->assertCount(2, $flow['nodes']);
		$this->assertSame('aut-nightly', $flow['name']);

	}//end testScheduleTriggerAndBlankFeelCondition()

	/**
	 * A trigger type nothing knows is refused, naming it.
	 *
	 * @return void
	 */
	public function testUnknownTriggerIsRefused(): void {
		$this->expectException(UnsupportedAutomationShapeException::class);
		$this->expectExceptionMessage('Unknown or unsupported trigger type "on-sunrise".');

		$this->build(['type' => 'on-sunrise'], self::step());

	}//end testUnknownTriggerIsRefused()

	/**
	 * A record step that would delete is refused, naming the operation.
	 *
	 * @return void
	 */
	public function testUnknownRecordOperationIsRefused(): void {
		$this->expectException(UnsupportedAutomationShapeException::class);
		$this->expectExceptionMessage('A record step can create or update a record, not "delete".');

		$this->build(['type' => 'schedule', 'cron' => '0 3 * * *'], self::step('delete'));

	}//end testUnknownRecordOperationIsRefused()

}//end class
