<?php

/**
 * Automation Flow Builder
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * The OpenRegister flow one automation compiles to
 * (logic-automation-actions-that-run D1 to D6). Pure: it reads the automation
 * and the app version's register and schemas, and returns the flow document
 * `{name, nodes, edges}` that `FlowService::save()` takes, or refuses the shape
 * with a message that names what cannot run. Saving, binding and enabling the
 * flow is the compiler's apply step; this class does no I/O, so recompiling an
 * unchanged automation yields the same document and the same hash.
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
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

use InvalidArgumentException;
use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\FeelToJsonLogic;

/**
 * Selects, shapes and refuses the flow of an automation.
 *
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) FlowLookups and FlowBuildScope are this builder's
 *   own input value objects, split out so no method takes more than two parameters; they took
 *   the class from 13 to 15.
 */
final class AutomationFlowBuilder {

	/**
	 * The triggering record's identifier as an object-write template reads it:
	 * OpenRegister resolves `{{ }}` against the item's record itself and renders
	 * the uuid there as `id` (there is no `uuid` key). Every update step that
	 * changes the triggering record matches on this.
	 *
	 * @var string
	 */
	public const RECORD_ID = '{{id}}';

	/**
	 * The node that updates the triggering record with the given fields.
	 *
	 * @param string               $id     The node id.
	 * @param array<string, mixed> $target The register, schema and fields to write.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	public static function recordWriteNode(string $id, array $target): array {
		return [
			'id' => $id,
			'type' => 'openregister.object-write',
			'config' => [
				'register' => $target['register'],
				'schema' => $target['schema'],
				'operation' => 'update',
				'match' => ['uuid' => self::RECORD_ID],
				'fields' => $target['fields'],
			],
		];
	}//end recordWriteNode()

	/**
	 * Action kinds that only a flow runs (D1).
	 *
	 * @var array<int, string>
	 */
	public const FLOW_ACTIONS = ['object-op', 'webhook', 'rule-decision', AiStepNodes::ACTION, RunAutomationNodes::ACTION];

	/**
	 * Action kinds that keep their own backend and cannot share a flow (D1).
	 *
	 * @var array<int, string>
	 */
	public const OWN_BACKEND_ACTIONS = ['approval', 'generateDocument'];

	/**
	 * Object-event triggers and their `openregister.trigger-object` event (D3).
	 *
	 * The names are the events OpenRegister's flow engine fires
	 * (`TriggerObjectNode::EVENTS`). The bare `created` / `updated` /
	 * `deleted` are refused there ("Unknown trigger event"), which made every
	 * object-triggered automation fail to compile.
	 *
	 * @var array<string, string>
	 */
	private const OBJECT_EVENTS = [
		'object-created' => 'object.created',
		'object-updated' => 'object.updated',
		'object-deleted' => 'object.deleted',
	];

	/**
	 * The refusal for a flow action on a lifecycle transition (D3).
	 *
	 * @var string
	 */
	public const TRANSITION_REFUSAL = 'Record and webhook steps cannot run on a lifecycle transition yet.';

	/**
	 * The refusal for a webhook without a source (D5).
	 *
	 * @var string
	 */
	public const BARE_URL_REFUSAL = 'Pick a source for this webhook.';

	/**
	 * The automations the run-automation steps name, by uuid (logic-shared-flows-and-automations D4).
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $subFlowTargets = [];

	/**
	 * The node catalogue's entry for OpenRegister's code step, or null when it
	 * has none (logic-script-step D2).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $codeNodeEntry = null;

	/**
	 * The trigger schema's properties, which an AI classify step checks its labels against.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $schemaProperties = null;

	/**
	 * @param FeelToJsonLogic $feel Translates a FEEL condition for the filter node.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-condition-gates-the-actions-req-bqar-004
	 */
	public function __construct(
		private readonly FeelToJsonLogic $feel,
	) {
	}//end __construct()

	/**
	 * A builder with what the compiler looked up: the automations the
	 * run-automation steps name, and the catalogue's code step.
	 *
	 * @param FlowLookups $lookups The automations the run-automation steps name, the catalogue's code step
	 *                             entry and the trigger schema's properties (which an AI classify step checks
	 *                             its labels against).
	 *
	 * @return self A copy; this builder is unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 */
	public function withLookups(FlowLookups $lookups): self {
		$copy = clone $this;
		$copy->subFlowTargets = $lookups->subFlowTargets;
		$copy->codeNodeEntry = $lookups->codeNodeEntry;
		$copy->schemaProperties = $lookups->schemaProperties;

		return $copy;
	}//end withLookups()

	/**
	 * Whether the automation compiles to a flow: a manual trigger, or any
	 * flow action (D1).
	 *
	 * @param CompileInput $input The automation.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	public function wantsFlow(CompileInput $input): bool {
		// Logic-email-and-webhook-triggers D1: the inbound triggers run only as a flow.
		if (in_array($input->triggerType, ['manual', ...InboundTriggerDeclarations::TRIGGERS], true) === true) {
			return true;
		}

		$types = array_map(static fn (mixed $action): string => (string)($action['type'] ?? ''), $input->actions);

		return array_intersect($types, self::FLOW_ACTIONS) !== [];
	}//end wantsFlow()

	/**
	 * The flow document of an automation.
	 *
	 * @param CompileInput                        $input    The automation.
	 * @param string                              $register The app version's register slug.
	 * @param array<int, string>                  $schemas  The app version's schema slugs.
	 * @param array<string, array<string, mixed>> $ruleSets The rule sets the rule-decision steps name, by slug:
	 *                                                      `ruleType`, `tableRef`, `outputs` (D7).
	 *
	 * @return array{name: string, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
	 *
	 * @throws UnsupportedAutomationCombinationException When a trigger, action or condition cannot run in a flow.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-an-ai-step-compiles-to-a-flow-that-writes-the-answer-back-req-bqls-002
	 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 */
	public function build(CompileInput $input, string $register, array $schemas, array $ruleSets = []): array {
		$this->assertNoOwnBackend(input: $input);
		$schema = (string)($input->trigger['schema'] ?? '');
		$aiSteps = new AiStepNodes(register: $register, schema: $schema, properties: $this->schemaProperties);
		$trigger = $aiSteps->updateTriggerNode(triggerType: $input->triggerType, actions: $input->actions);
		$nodes = [$trigger ?? $this->triggerNode(input: $input, register: $register)];

		array_push($nodes, ...$this->conditionNodes(condition: $input->condition, ruleSets: $ruleSets));

		array_push($nodes, ...$this->actionNodes(scope: new FlowBuildScope($input, ['register' => $register, 'schemas' => $schemas], $ruleSets, $aiSteps)));

		$count = count($nodes);
		$edges = $this->chainEdges(nodes: $nodes);

		// The last node ends the automation on purpose. OpenRegister refuses to
		// publish a node with no outgoing edge that is not a terminal step type
		// ("a node a token cannot leave") unless it says `exit: true`. There is
		// always at least the trigger.
		$nodes[($count - 1)]['exit'] = true;

		// An AI field also follows edits of its source fields: a second trigger
		// into the same steps (ai-llm-steps-and-computed-fields REQ-BQLS-004).
		$editTrigger = $aiSteps->editTriggerNode(
			automation: $input->automation,
			triggerType: $input->triggerType,
			actions: $input->actions,
			nodeCount: $count
		);
		[$nodes, $edges] = $this->withEditTrigger(flow: [$nodes, $edges], editTrigger: $editTrigger);

		return ['name' => 'aut-' . $input->slug, 'nodes' => $nodes, 'edges' => $edges];
	}//end build()

	/**
	 * The nodes of the automation's action steps, in order.
	 *
	 * @param FlowBuildScope $scope The automation, its app version and the AI step node builder.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws UnsupportedAutomationCombinationException When an action cannot run in a flow.
	 */
	private function actionNodes(FlowBuildScope $scope): array {
		$stepBuilders = $this->stepBuilders(scope: $scope);
		$nodes = [];
		foreach ($scope->input->actions as $index => $action) {
			$action = (array)$action;
			$stepBuilder = ($stepBuilders[(string)($action['type'] ?? '')] ?? null);
			if ($stepBuilder !== null) {
				array_push($nodes, ...$stepBuilder($action, (int)$index));
				continue;
			}

			$nodes[] = $this->actionNode(action: $action, index: (int)$index, register: $scope->app['register'], schemas: $scope->app['schemas']);
		}

		return $nodes;
	}//end actionNodes()

	/**
	 * The builders of the steps that make more than one node, or need more than the action, by kind.
	 *
	 * @param FlowBuildScope $scope The automation, its app version and the AI step node builder.
	 *
	 * @return array<string, callable(array<string, mixed>, int): list<array<string, mixed>>>
	 */
	private function stepBuilders(FlowBuildScope $scope): array {
		$input = $scope->input;
		$schema = (string)($input->trigger['schema'] ?? '');
		$decisions = new RuleDecisionNodes(register: $scope->app['register'], schema: $schema, ruleSets: $scope->ruleSets);
		$subFlows = new RunAutomationNodes(automation: $input->automation, targets: $this->subFlowTargets);
		$scripts = new ScriptStepNodes(catalogueEntry: $this->codeNodeEntry);
		return [
			'rule-decision' => $this->nodesOf(builder: $decisions),
			AiStepNodes::ACTION => $this->aiStepBuilder(scope: $scope),
			RunAutomationNodes::ACTION => $this->oneNodeOf(builder: $subFlows),
			ScriptStepNodes::ACTION => $this->oneNodeOf(builder: $scripts),
		];
	}//end stepBuilders()

	/**
	 * A step builder that returns the node builder's `build()` list as it is.
	 *
	 * @param object $builder The node builder; its `build()` returns a list of nodes.
	 *
	 * @return callable(array<string, mixed>, int): list<array<string, mixed>>
	 */
	private function nodesOf(object $builder): callable {
		return static fn (array $action, int $index): array => $builder->build(action: $action, index: $index);
	}//end nodesOf()

	/**
	 * A step builder that wraps the one node of the node builder's `build()` in a list.
	 *
	 * @param object $builder The node builder; its `build()` returns one node.
	 *
	 * @return callable(array<string, mixed>, int): list<array<string, mixed>>
	 */
	private function oneNodeOf(object $builder): callable {
		return static fn (array $action, int $index): array => [$builder->build(action: $action, index: $index)];
	}//end oneNodeOf()

	/**
	 * The step builder of an AI step: its nodes depend on the trigger type.
	 *
	 * @param FlowBuildScope $scope The automation, its app version and the AI step node builder.
	 *
	 * @return callable(array<string, mixed>, int): list<array<string, mixed>>
	 */
	private function aiStepBuilder(FlowBuildScope $scope): callable {
		return static fn (array $action, int $index): array => $scope->aiSteps->stepNodes(
			action: $action,
			index: $index,
			triggerType: $scope->input->triggerType
		);
	}//end aiStepBuilder()

	/**
	 * Add the edit trigger, when there is one, feeding the first step after the trigger.
	 *
	 * @param array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} $flow        The flow's nodes and edges.
	 * @param array<string, mixed>|null                                           $editTrigger The edit trigger node, or null.
	 *
	 * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} The nodes and edges.
	 */
	private function withEditTrigger(array $flow, ?array $editTrigger): array {
		[$nodes, $edges] = $flow;
		if ($editTrigger === null) {
			return [$nodes, $edges];
		}

		$nodes[] = $editTrigger;
		$edges[] = ['id' => 'e-edit', 'from' => ['trigger-edit'], 'to' => [$nodes[1]['id']]];

		return [$nodes, $edges];
	}//end withEditTrigger()

	/**
	 * Join the nodes into one chain: each node leads to the next.
	 *
	 * @param list<array<string, mixed>> $nodes The flow's nodes, in order.
	 *
	 * @return list<array<string, mixed>> One edge per consecutive pair.
	 */
	private function chainEdges(array $nodes): array {
		$edges = [];
		$count = count($nodes);
		for ($i = 1; $i < $count; $i++) {
			$edges[] = ['id' => 'e' . $i, 'from' => [$nodes[($i - 1)]['id']], 'to' => [$nodes[$i]['id']]];
		}

		return $edges;
	}//end chainEdges()

	/**
	 * Refuse an approval or document action beside a flow (D1).
	 *
	 * @param CompileInput $input The automation.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException When one is present.
	 */
	private function assertNoOwnBackend(CompileInput $input): void {
		foreach ($input->actions as $action) {
			$type = (string)($action['type'] ?? '');
			if (in_array($type, self::OWN_BACKEND_ACTIONS, true) === true) {
				throw new UnsupportedAutomationCombinationException(
					message: 'A "' . $type . '" step cannot share an automation with record, webhook or rule steps in this version.'
				);
			}
		}
	}//end assertNoOwnBackend()

	/**
	 * The trigger node (D3).
	 *
	 * @param CompileInput $input    The automation.
	 * @param string       $register The register.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For a lifecycle transition or an unknown trigger.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) InboundTriggerDeclarations::check() is a pure settings check with no collaborators.
	 */
	private function triggerNode(CompileInput $input, string $register): array {
		$type = $input->triggerType;
		if (isset(self::OBJECT_EVENTS[$type]) === true) {
			$config = ['event' => self::OBJECT_EVENTS[$type], 'register' => $register, 'schema' => (string)($input->trigger['schema'] ?? '')];
			return ['id' => 'trigger', 'type' => 'openregister.trigger-object', 'config' => $config];
		}

		if ($type === 'manual') {
			return ['id' => 'trigger', 'type' => 'openregister.trigger-manual', 'config' => []];
		}

		// Logic-email-and-webhook-triggers D1: integriq starts the run, with the
		// mail or the request body as input, so the flow itself is started manually.
		// The manual trigger reads no config of its own; OpenRegister refuses keys it never reads.
		if (in_array($type, InboundTriggerDeclarations::TRIGGERS, true) === true) {
			InboundTriggerDeclarations::check(trigger: $input->trigger);
			return ['id' => 'trigger', 'type' => 'openregister.trigger-manual', 'config' => []];
		}

		if ($type === 'schedule') {
			return ['id' => 'trigger', 'type' => 'openregister.trigger-schedule', 'config' => ['cron' => (string)($input->trigger['cron'] ?? '')]];
		}

		if ($type === 'lifecycle-transition') {
			throw new UnsupportedAutomationCombinationException(message: self::TRANSITION_REFUSAL);
		}

		throw new UnsupportedAutomationCombinationException(message: 'Unknown or unsupported trigger type "' . $type . '".');
	}//end triggerNode()

	/**
	 * The nodes that gate the actions, none without a condition (D6).
	 *
	 * A FEEL condition is one filter; a rule-set condition runs its decision
	 * table first and filters on the outcome.
	 *
	 * @param mixed                               $condition The stored condition.
	 * @param array<string, array<string, mixed>> $ruleSets  The resolved rule sets by slug.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws UnsupportedAutomationCombinationException When the condition cannot be translated or its rule set cannot run.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-condition-gates-the-actions-req-bqar-004
	 */
	private function conditionNodes(mixed $condition, array $ruleSets): array {
		if (is_array($condition) === false || $condition === []) {
			return [];
		}

		$kind = (string)($condition['type'] ?? 'feel');
		if ($kind === 'rule-set') {
			return (new RuleSetConditionNodes(ruleSets: $ruleSets))->build(condition: $condition);
		}

		if ($kind !== 'feel') {
			throw new UnsupportedAutomationCombinationException(message: 'Unknown condition type "' . $kind . '".');
		}

		$expression = trim((string)($condition['expression'] ?? ''));
		if ($expression === '') {
			return [];
		}

		try {
			$logic = $this->feel->translate(expression: $expression);
		} catch (InvalidArgumentException $e) {
			throw new UnsupportedAutomationCombinationException(message: 'The condition cannot run in a flow: ' . $e->getMessage(), previous: $e);
		}

		return [['id' => 'condition', 'type' => 'openregister.filter', 'config' => ['condition' => $logic]]];
	}//end conditionNodes()

	/**
	 * The node of one action (D4, D5, D1 for notifications).
	 *
	 * @param array<string, mixed> $action   The action.
	 * @param int                  $index    Its position.
	 * @param string               $register The register.
	 * @param array<int, string>   $schemas  The app's schemas.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For an action a flow cannot run.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ActionStepConfig is pure, with no collaborators.
	 */
	private function actionNode(array $action, int $index, string $register, array $schemas): array {
		$type = (string)($action['type'] ?? '');
		$id = 'step-' . ($index + 1);

		return match ($type) {
			'object-op' => [
				'id' => $id,
				'type' => 'openregister.object-write',
				'config' => ActionStepConfig::recordConfig(action: $action, register: $register, schemas: $schemas),
			],
			'webhook' => ['id' => $id, 'type' => 'openconnector.source-call', 'config' => ActionStepConfig::sourceCallConfig(action: $action)],
			'send-notification' => [
				'id' => $id,
				'type' => 'openregister.send-notification',
				'config' => ActionStepConfig::notificationConfig(action: $action),
			],
			default => throw new UnsupportedAutomationCombinationException(message: 'A "' . $type . '" step cannot run in a flow yet.'),
		};
	}//end actionNode()

	/**
	 * The rule set slugs an automation names: its rule-set condition first, then its rule-decision steps (D6, D7).
	 *
	 * @param CompileInput $input The automation.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-step-decides-with-a-rule-set-req-bqar-005
	 */
	public function ruleSetSlugs(CompileInput $input): array {
		$slugs     = [];
		$condition = $input->condition;
		if (is_array($condition) === true && ($condition['type'] ?? '') === 'rule-set') {
			$slug = trim((string)($condition['ruleSetSlug'] ?? ''));
			if ($slug !== '') {
				$slugs[] = $slug;
			}
		}

		foreach ($input->actions as $action) {
			if (is_array($action) === true && ($action['type'] ?? '') === 'rule-decision') {
				$slug = trim((string)($action['ruleSetSlug'] ?? ''));
				if ($slug !== '' && in_array($slug, $slugs, true) === false) {
					$slugs[] = $slug;
				}
			}
		}

		sort($slugs);

		return $slugs;
	}//end ruleSetSlugs()
}//end class
