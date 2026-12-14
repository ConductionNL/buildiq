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
	 * @param array<string, array<string, mixed>> $subFlowTargets The named automations, by uuid.
	 * @param array<string, mixed>|null           $codeNodeEntry  The catalogue's entry for the code step, or null when it has none.
	 *
	 * @return self A copy; this builder is unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 */
	public function withLookups(array $subFlowTargets, ?array $codeNodeEntry = null): self {
		$copy = clone $this;
		$copy->subFlowTargets = $subFlowTargets;
		$copy->codeNodeEntry = $codeNodeEntry;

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
	 * @param array<string, mixed>|null           $schemaProperties The trigger schema's properties, which an AI
	 *                                                              classify step checks its labels against.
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
	public function build(CompileInput $input, string $register, array $schemas, array $ruleSets = [], ?array $schemaProperties = null): array {
		$this->assertNoOwnBackend(input: $input);
		$schema = (string)($input->trigger['schema'] ?? '');
		$aiSteps = new AiStepNodes(register: $register, schema: $schema, properties: $schemaProperties);
		$trigger = $aiSteps->updateTriggerNode(triggerType: $input->triggerType, actions: $input->actions);
		$nodes = [$trigger ?? $this->triggerNode(input: $input, register: $register)];

		array_push($nodes, ...$this->conditionNodes(condition: $input->condition, ruleSets: $ruleSets));

		$decisions = new RuleDecisionNodes(register: $register, schema: $schema, ruleSets: $ruleSets);
		$subFlows = new RunAutomationNodes(automation: $input->automation, targets: $this->subFlowTargets);
		$scripts = new ScriptStepNodes(catalogueEntry: $this->codeNodeEntry);
		// The steps that build more than one node, or need more than the action, by kind.
		$stepBuilders = [
			'rule-decision' => static fn (array $action, int $index): array => $decisions->build(action: $action, index: $index),
			AiStepNodes::ACTION => static fn (array $action, int $index): array => $aiSteps->stepNodes(
				action: $action,
				index: $index,
				triggerType: $input->triggerType
			),
			RunAutomationNodes::ACTION => static fn (array $action, int $index): array => [$subFlows->build(action: $action, index: $index)],
			ScriptSteps::ACTION => static fn (array $action, int $index): array => [$scripts->build(action: $action, index: $index)],
		];
		foreach ($input->actions as $index => $action) {
			$action = (array)$action;
			$stepBuilder = ($stepBuilders[(string)($action['type'] ?? '')] ?? null);
			if ($stepBuilder !== null) {
				array_push($nodes, ...$stepBuilder($action, (int)$index));
				continue;
			}

			$nodes[] = $this->actionNode(action: $action, index: (int)$index, register: $register, schemas: $schemas);
		}

		$edges = [];
		$count = count($nodes);
		for ($i = 1; $i < $count; $i++) {
			$edges[] = ['id' => 'e' . $i, 'from' => [$nodes[($i - 1)]['id']], 'to' => [$nodes[$i]['id']]];
		}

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
		if ($editTrigger !== null) {
			$nodes[] = $editTrigger;
			$edges[] = ['id' => 'e-edit', 'from' => ['trigger-edit'], 'to' => [$nodes[1]['id']]];
		}

		return ['name' => 'aut-' . $input->slug, 'nodes' => $nodes, 'edges' => $edges];
	}//end build()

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
	 */
	private function actionNode(array $action, int $index, string $register, array $schemas): array {
		$type = (string)($action['type'] ?? '');
		$id = 'step-' . ($index + 1);

		return match ($type) {
			'object-op' => [
				'id' => $id,
				'type' => 'openregister.object-write',
				'config' => $this->recordConfig(action: $action, register: $register, schemas: $schemas),
			],
			'webhook' => ['id' => $id, 'type' => 'openconnector.source-call', 'config' => self::sourceCallConfig(action: $action)],
			'send-notification' => ['id' => $id, 'type' => 'openregister.send-notification', 'config' => self::notificationConfig(action: $action)],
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


	/**
	 * The `openregister.send-notification` config of a notification step, in
	 * the keys that node reads: `recipients`, `title`, `message`.
	 *
	 * The step's subject is a `{nl,en}` map (or a plain string); it becomes the
	 * title, and the message too when the action names none, because the node
	 * refuses a notification without a message. `channels` is not a key the node
	 * reads (the step type is the channel), so it is not written.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException When the step names nobody a flow can reach.
	 */
	private static function notificationConfig(array $action): array {
		$title = self::localizedText(value: ($action['subject'] ?? ''));
		$message = self::localizedText(value: ($action['message'] ?? ''));
		if ($message === '') {
			$message = $title;
		}

		return [
			'recipients' => self::notificationRecipients(recipients: ($action['recipients'] ?? [])),
			'title' => $title,
			'message' => $message,
		];
	}//end notificationConfig()

	/**
	 * The text of a `{nl,en}` map (English first, then Dutch) or of a plain string.
	 *
	 * @param mixed $value The localized map or string.
	 *
	 * @return string
	 */
	private static function localizedText(mixed $value): string {
		if (is_array($value) === true) {
			$text = ($value['nl'] ?? '');
			if (trim((string)($value['en'] ?? '')) !== '') {
				$text = $value['en'];
			}

			$value = $text;
		}

		if (is_scalar($value) === false) {
			$value = '';
		}

		return trim((string)$value);
	}//end localizedText()

	/**
	 * The recipients of a notification step as the flow node reads them: user
	 * or group ids, or a `{{ field }}` placeholder.
	 *
	 * A string passes through; a `{kind: user|group, id}` record becomes its id.
	 * A record that derives people from the object's access list (`object-acl`)
	 * has no flow equivalent, so the step is refused at compile time rather than
	 * published to fail at run time.
	 *
	 * @param mixed $recipients The action's recipients.
	 *
	 * @return list<string>
	 *
	 * @throws UnsupportedAutomationCombinationException When nobody is named a flow can reach.
	 */
	private static function notificationRecipients(mixed $recipients): array {
		$ids = [];
		$entries = [$recipients];
		if (is_array($recipients) === true) {
			$entries = $recipients;
		}

		foreach ($entries as $entry) {
			if (is_array($entry) === true && in_array(($entry['kind'] ?? ''), ['user', 'group'], true) === true) {
				$entry = ($entry['id'] ?? '');
			}

			if (is_string($entry) === true && trim($entry) !== '') {
				$ids[] = trim($entry);
			}
		}

		if ($ids === []) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A notification step in a flow needs users or groups to tell; "the people who can manage the record" cannot be reached from a flow yet.'
			);
		}

		return array_values(array_unique($ids));
	}//end notificationRecipients()

	/**
	 * The `openregister.object-write` config of a record step, limited to the
	 * app version's schemas (D4). An update names the fields that find the
	 * record to change; without them it is refused rather than guessed. A
	 * step that writes no field is refused too: OpenRegister's node refuses
	 * an object-write with nothing to write, so it could never publish.
	 *
	 * @param array<string, mixed> $action   The action.
	 * @param string               $register The register.
	 * @param array<int, string>   $schemas  The app's schemas.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For a foreign schema, an unknown operation, no field to write or an update without a match.
	 */
	private function recordConfig(array $action, string $register, array $schemas): array {
		$config = [
			'register' => $register,
			'schema' => self::recordSchema(action: $action, schemas: $schemas),
			'operation' => self::recordOperation(action: $action),
			'fields' => self::templated(mapping: (array)($action['fieldMapping'] ?? [])),
		];
		if ($config['fields'] === []) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A record step needs at least one field to write; map a value onto a field of "' . $config['schema'] . '".'
			);
		}

		if ($config['operation'] === 'update') {
			$config['match'] = self::recordMatch(action: $action);
		}

		return $config;
	}//end recordConfig()

	/**
	 * The schema a record step writes to, when it is one of the app's.
	 *
	 * @param array<string, mixed> $action  The action.
	 * @param array<int, string>   $schemas The app's schemas.
	 *
	 * @return string
	 *
	 * @throws UnsupportedAutomationCombinationException For a foreign schema.
	 */
	private static function recordSchema(array $action, array $schemas): string {
		$schema = (string)($action['schema'] ?? '');
		if (in_array($schema, $schemas, true) === false) {
			throw new UnsupportedAutomationCombinationException(
				message: 'The record step writes to "' . $schema . '", which is not a schema of this app.'
			);
		}

		return $schema;
	}//end recordSchema()

	/**
	 * The operation of a record step: create (the default) or update.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return string
	 *
	 * @throws UnsupportedAutomationCombinationException For an unknown operation.
	 */
	private static function recordOperation(array $action): string {
		$operation = (string)($action['operation'] ?? 'create');
		if (in_array($operation, ['create', 'update'], true) === false) {
			throw new UnsupportedAutomationCombinationException(message: 'A record step can create or update a record, not "' . $operation . '".');
		}

		return $operation;
	}//end recordOperation()

	/**
	 * The templated fields that find the record an update step changes.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For an update without a match.
	 */
	private static function recordMatch(array $action): array {
		$match = (array)($action['match'] ?? []);
		if ($match === []) {
			throw new UnsupportedAutomationCombinationException(message: 'An update step must say which record it changes.');
		}

		return self::templated(mapping: $match);
	}//end recordMatch()

	/**
	 * The `openconnector.source-call` config of a webhook step (D5).
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For a webhook without a source.
	 */
	private static function sourceCallConfig(array $action): array {
		$source = trim((string)($action['source'] ?? ''));
		if ($source === '') {
			throw new UnsupportedAutomationCombinationException(message: self::BARE_URL_REFUSAL);
		}

		return [
			'source' => $source,
			'endpoint' => (string)($action['path'] ?? '/'),
			'method' => 'POST',
			'body' => (array)($action['payloadTemplate'] ?? []),
		];
	}//end sourceCallConfig()

	/**
	 * A field mapping with `{{field}}` read from the triggering record. An
	 * object-write step resolves each placeholder against the item's record
	 * itself (OpenRegister docs/features/flows.md: `{{ title }}` reads the
	 * item's `title`), so a placeholder keeps its field name; a `json.` prefix
	 * (the earlier D4 reading) is dropped, because it would look for a `json`
	 * field inside the record and never resolve. `{{uuid}}` names the record's
	 * own identifier and compiles to {@see self::RECORD_ID}. Values without a
	 * placeholder stay as they are.
	 *
	 * @param array<string, mixed> $mapping The mapping.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	private static function templated(array $mapping): array {
		$out = [];
		foreach ($mapping as $field => $value) {
			if (is_string($value) === true) {
				$value = preg_replace('/\{\{\s*(?:json\.)?uuid\s*\}\}/', self::RECORD_ID, $value);
				$value = preg_replace('/\{\{\s*(?:json\.)?([A-Za-z0-9_.@-]+)\s*\}\}/', '{{$1}}', $value);
			}

			$out[(string)$field] = $value;
		}

		ksort($out);

		return $out;
	}//end templated()
}//end class
