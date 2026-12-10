<?php

/**
 * The compiler's declarative backends that compile() no longer routes to.
 *
 * Since logic-automation-actions-that-run D1 a `manual` trigger and every
 * `object-op` / `webhook` action compile to one OpenRegister flow, so the rules
 * backend, the lifecycle-dialect action entries and a schedule's non-schedule
 * action are reached only through the backend steps themselves. These pin what
 * each step answers, so the steps stay correct while they remain in the class.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\Automation\CompileInput;
use OCA\Buildiq\Service\AutomationCompilerService;
use OCA\Buildiq\Service\AutomationOutcomeKeys;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Pins the rules, lifecycle-action and schedule backend steps.
 */
#[CoversClass(AutomationCompilerService::class)]
#[UsesClass(CompileInput::class)]
#[UsesClass(AutomationOutcomeKeys::class)]
class AutomationCompilerUnroutedBackendsTest extends TestCase {

	/**
	 * The service under test.
	 *
	 * @var AutomationCompilerService
	 */
	private AutomationCompilerService $compiler;

	/**
	 * Build the compiler over inert collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->compiler = new AutomationCompilerService(
			$this->createMock(ContainerInterface::class),
			$this->createMock(ObjectServiceInterface::class),
			$this->createMock(SchemaMapper::class),
			$this->createMock(IAppManager::class),
			$this->createMock(LoggerInterface::class),
		);
	}//end setUp()

	/**
	 * The rules backend names the rule set after the first eight hex digits of the
	 * automation's id and maps the condition and every action onto it.
	 *
	 * @return void
	 */
	public function testRulesBackendBuildsRuleSetKeyedOffTheAutomationId(): void {
		$plan = $this->compilePlan(
			method: 'compileRulesBackend',
			automation: [
				'id' => '1a2b3c4d-5e6f-7081-92a3-b4c5d6e7f809',
				'slug' => 'notify-me',
				'name' => 'Notify me',
				'applicationSlug' => 'permits',
				'enabled' => false,
				'trigger' => ['type' => 'manual'],
				'condition' => ['type' => 'feel', 'expression' => 'amount > 10'],
				'actions' => [['type' => 'webhook', 'url' => 'https://hook.test', 'payloadTemplate' => ['a' => 1]]],
			]
		);

		self::assertSame(
			[
				'slug' => 'aut-1a2b3c4d',
				'name' => 'Notify me',
				'version' => '1.0.0',
				'status' => 'active',
				'ruleType' => 'condition-action',
				'ownerApp' => 'permits',
			],
			$plan['ruleSet']
		);
		self::assertSame(
			[
				'ruleSetId' => 'aut-1a2b3c4d',
				'name' => 'Notify me',
				'condition' => 'amount > 10',
				'actions' => [['type' => 'webhook', 'parameters' => ['url' => 'https://hook.test', 'payload' => ['a' => 1]]]],
				'active' => false,
			],
			$plan['conditionActionRule']
		);
	}//end testRulesBackendBuildsRuleSetKeyedOffTheAutomationId()

	/**
	 * Without a name the slug names the rule set; a uuid stands in for a missing id.
	 *
	 * @return void
	 */
	public function testRulesBackendFallsBackToSlugAndUuid(): void {
		$plan = $this->compilePlan(
			method: 'compileRulesBackend',
			automation: ['uuid' => 'ffee-ddcc-bbaa-9988', 'slug' => 'unnamed', 'trigger' => ['type' => 'manual'], 'actions' => []]
		);

		self::assertSame('aut-ffeeddcc', $plan['ruleSet']['slug']);
		self::assertSame('unnamed', $plan['ruleSet']['name']);
		self::assertSame('', $plan['ruleSet']['ownerApp']);
		self::assertSame('unnamed', $plan['conditionActionRule']['name']);
		self::assertSame('', $plan['conditionActionRule']['condition']);
		self::assertSame([], $plan['conditionActionRule']['actions']);
		self::assertTrue($plan['conditionActionRule']['active']);
	}//end testRulesBackendFallsBackToSlugAndUuid()

	/**
	 * An automation that was never persisted cannot be compiled to a rule set.
	 *
	 * @return void
	 */
	public function testRulesBackendRefusesAnUnpersistedAutomation(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Automation must be persisted (have an id) before it can be compiled.');

		$this->compilePlan(method: 'compileRulesBackend', automation: ['slug' => 'draft', 'trigger' => ['type' => 'manual'], 'actions' => []]);
	}//end testRulesBackendRefusesAnUnpersistedAutomation()

	/**
	 * On a lifecycle transition an object-op and a webhook action become marked
	 * lifecycle-dialect actions carrying the automation's outcome key; any other
	 * action adds nothing.
	 *
	 * @return void
	 */
	public function testDialectBackendCompilesLifecycleActions(): void {
		$plan = $this->compilePlan(
			method: 'compileDialectBackend',
			automation: [
				'id' => 'abc-123',
				'slug' => 'on-approve',
				'trigger' => ['type' => 'lifecycle-transition', 'schema' => 'permit', 'transition' => 'approve'],
				'actions' => [
					['type' => 'object-op', 'operation' => 'update', 'schema' => 'audit', 'fieldMapping' => ['by' => '{{user}}']],
					['type' => 'webhook', 'url' => 'https://hook.test', 'payloadTemplate' => ['id' => '{{id}}']],
					['type' => 'generateDocument', 'templateId' => 't-1'],
				],
			]
		);

		self::assertSame(
			[
				[
					'schema' => 'permit',
					'transition' => 'approve',
					'marker' => 'aut-on-approve',
					'action' => [
						'type' => 'related-object-upsert',
						'operation' => 'update',
						'schema' => 'audit',
						'fieldMapping' => ['by' => '{{user}}'],
						'marker' => 'aut-on-approve',
						'key' => 'aut-abc-123',
					],
				],
				[
					'schema' => 'permit',
					'transition' => 'approve',
					'marker' => 'aut-on-approve',
					'action' => [
						'type' => 'webhook-dispatch',
						'url' => 'https://hook.test',
						'payloadTemplate' => ['id' => '{{id}}'],
						'marker' => 'aut-on-approve',
						'key' => 'aut-abc-123',
					],
				],
			],
			$plan['lifecycleActions']
		);
		self::assertSame([], $plan['notifications']);
	}//end testDialectBackendCompilesLifecycleActions()

	/**
	 * Defaults of a lifecycle action: create, empty mappings, no outcome key without an id.
	 *
	 * @return void
	 */
	public function testLifecycleActionEntryDefaults(): void {
		$input = new CompileInput(automation: ['slug' => 's', 'trigger' => ['type' => 'lifecycle-transition']]);

		$objectOp = $this->call(method: 'lifecycleActionEntry', args: ['input' => $input, 'action' => ['type' => 'object-op']]);
		$webhook = $this->call(method: 'lifecycleActionEntry', args: ['input' => $input, 'action' => ['type' => 'webhook']]);

		self::assertSame(
			[
				'schema' => '',
				'transition' => '',
				'marker' => 'aut-s',
				'action' => ['type' => 'related-object-upsert', 'operation' => 'create', 'schema' => '', 'fieldMapping' => [], 'marker' => 'aut-s'],
			],
			$objectOp
		);
		self::assertSame(['type' => 'webhook-dispatch', 'url' => '', 'payloadTemplate' => [], 'marker' => 'aut-s'], $webhook['action']);
	}//end testLifecycleActionEntryDefaults()

	/**
	 * An object-* trigger, or an action that is not an object-op or webhook, gives no lifecycle action.
	 *
	 * @return void
	 */
	public function testLifecycleActionEntryIsNullOutsideItsShape(): void {
		$created = new CompileInput(automation: ['slug' => 's', 'trigger' => ['type' => 'object-created']]);
		$transition = new CompileInput(automation: ['slug' => 's', 'trigger' => ['type' => 'lifecycle-transition']]);

		self::assertNull($this->call(method: 'lifecycleActionEntry', args: ['input' => $created, 'action' => ['type' => 'webhook']]));
		self::assertNull($this->call(method: 'lifecycleActionEntry', args: ['input' => $transition, 'action' => ['type' => 'approval']]));
		self::assertNull($this->call(method: 'lifecycleActionEntry', args: ['input' => $transition, 'action' => []]));
	}//end testLifecycleActionEntryIsNullOutsideItsShape()

	/**
	 * A schedule skips an action it cannot run without consuming an id.
	 *
	 * @return void
	 */
	public function testSchedulesBackendSkipsActionsAScheduleDoesNotRun(): void {
		$plan = $this->compilePlan(
			method: 'compileSchedulesBackend',
			automation: [
				'slug' => 'nightly',
				'trigger' => ['type' => 'schedule', 'cron' => '0 2 * * *'],
				'actions' => [
					['type' => 'send-notification'],
					['type' => 'run-flow', 'flowId' => 'f-1'],
				],
			]
		);

		self::assertSame(
			[['id' => 'aut-nightly-1', 'enabled' => true, 'action' => 'openregister:flow', 'arguments' => ['flowId' => 'f-1'], 'cron' => '0 2 * * *']],
			$plan['schedules']
		);
	}//end testSchedulesBackendSkipsActionsAScheduleDoesNotRun()

	/**
	 * Run one backend step on an empty plan.
	 *
	 * @param string               $method     The backend step.
	 * @param array<string, mixed> $automation The automation.
	 *
	 * @return array<string, mixed> The plan after the step.
	 */
	private function compilePlan(string $method, array $automation): array {
		$plan = [
			'notifications' => [],
			'lifecycleActions' => [],
			'schedules' => [],
			'ruleSet' => null,
			'conditionActionRule' => null,
			'approvalChain' => null,
		];
		$input = new CompileInput(automation: $automation);
		$step = new ReflectionMethod($this->compiler, $method);
		$step->invokeArgs($this->compiler, [$input, &$plan]);
		return $plan;
	}//end compilePlan()

	/**
	 * Invoke a private compiler step.
	 *
	 * @param string               $method The method.
	 * @param array<string, mixed> $args   Its named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, array $args): mixed {
		return (new ReflectionMethod($this->compiler, $method))->invokeArgs($this->compiler, $args);
	}//end call()
}//end class
