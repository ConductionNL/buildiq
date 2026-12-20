<?php

/**
 * Buildiq AutomationCompilerService
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Compiles a stored `Automation` declarative object (design.md Decision 1 of
 * the automation-designer change) to Buildiq's EXISTING declarative
 * primitives, and nothing else (ADR-031 — no new imperative engine):
 *
 *   - Dialect backend — event/lifecycle-transition triggers + `send-notification`
 *     compile to an `x-openregister-notifications` entry on the target schema
 *     (the shape verified live at `lib/Settings/register.d/10-business-rules.json:153`);
 *     lifecycle-transition + `object-op`/`webhook` compile to typed
 *     `related-object-upsert`/`webhook-dispatch` records appended to that
 *     transition's `x-openregister-lifecycle` actions.
 *   - Schedules backend — `schedule` trigger + `run-synchronization` compiles
 *     to a `manifest.schedules[]` entry using the existing
 *     `openconnector:synchronization` action (validated shape:
 *     `src/services/manifestValidation/schedules.js`).
 *   - Rules backend — `manual` trigger compiles condition + actions to a
 *     namespaced RuleSet (`aut-<uuid8>`) plus one ConditionActionRule
 *     evaluated by the existing {@see RuleEngineService}.
 *
 * The v1 compilation matrix (design.md Decision 2, extended by design.md
 * Decision 1 of the automation-approval-steps change) is enforced fail-closed
 * — {@see compile()} throws {@see UnsupportedAutomationCombinationException}
 * naming the unsupported trigger/action/condition combination; nothing is
 * ever stubbed, silently dropped, or partially compiled.
 *
 *   - Approval backend — `object-created|object-updated|object-deleted|
 *     lifecycle-transition` + `approval` compiles to an OpenRegister
 *     approval-chain DECLARATION on the schema (one approver, `role` = the
 *     assignee group), written to `x-openregister-approval-chains` under the
 *     `aut-<slug>` provenance name and compiled into a task template on demand.
 *     Opening a task sequence against a fired object's uuid happens OUT of this pure
 *     compiler, in {@see \OCA\Buildiq\Listener\AutomationApprovalTriggerListener}
 *     — consume-not-rebuild (ADR-022): Buildiq never implements an approval
 *     engine, only a compiler that provisions OR's existing one. On-approve/
 *     on-reject follow-up actions are NOT compiled into a separate artifact —
 *     they stay on the `Automation` object's own `actions[].onApprove/
 *     onReject` and are dispatched by
 *     {@see \OCA\Buildiq\Listener\ApprovalOutcomeListener} at outcome time
 *     via the shared {@see RuleActionDispatcher}, exactly mirroring how the
 *     rules backend's `manual` trigger dispatches its own actions.
 *
 *   - Document-generation backend (automation-document-action) — the same
 *     four triggers + `generateDocument` require NO compile-time upsert
 *     (unlike `approval`'s `ApprovalChain`) — Docudesk's
 *     `correspondence/generate` route is stateless, so {@see compile()} only
 *     validates the action's config (`templateId` present, `output` a
 *     known, non-empty set, `notify` never alone) and, when Docudesk is
 *     absent at compile time, throws
 *     {@see UnsupportedAutomationCombinationException} naming the missing
 *     dependency (mirrors `docudesk-document-templates` REQ-DDT-005's
 *     editor-side degradation). Dispatching the actual owner-impersonated
 *     Docudesk call against a concretely fired object is an imperative,
 *     per-event side effect realized OUT of this pure compiler, in
 *     {@see \OCA\Buildiq\Listener\DocumentGenerationListener} →
 *     {@see \OCA\Buildiq\Service\DocumentGenerationService} — the same
 *     compile/dispatch split the approval backend above already uses.
 *
 * DEVIATION FROM design.md (documented, not silent — tasks.md apply-notes
 * instruct flagging rather than inventing a runner): design.md's Decision 2
 * matrix table marks `manual` + `run-synchronization` as a ✅ "rules backend"
 * cell. No primitive to invoke an OpenConnector synchronization on demand
 * exists anywhere in buildiq's `lib/` (the ONLY existing trigger for a
 * synchronization run is the AppHost schedules reconciler); the rules
 * engine's typed action vocabulary
 * ({@see ConditionActionExecutor::SIDE_EFFECT_ACTIONS}) has no
 * `run-synchronization` action and inventing an ad-hoc HTTP call into
 * OpenConnector without a verified contract would be worse than declining
 * the cell. This compiler therefore treats `manual` + `run-synchronization`
 * as ⛔ (blocked fail-closed) pending a verified OpenConnector "run now" API
 * — a v1.1 follow-up, not a v1 regression (no scenario in
 * `specs/automation-designer/spec.md` REQ-AUTD-002/004 exercises this cell).
 *
 * Compilation is deterministic (identical input → identical plan + hash),
 * idempotent (recompiling an unchanged automation changes nothing) and
 * reversible (delete removes exactly the provenance-listed artifacts). Every
 * compiled artifact id/key carries the `aut-` prefix so hand-authored
 * entries are never touched.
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
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.1
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 * @spec openspec/specs/automation-designer/spec.md#requirement-an-automation-is-managed-as-one-unit-with-provenance-req-autd-005
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.1
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.2
 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.1
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.2
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.3
 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\AiStepNodes;
use OCA\Buildiq\Service\Automation\ApprovalFormDeclaration;
use OCA\Buildiq\Service\Automation\ApprovalHoldDeclaration;
use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Service\Automation\AutomationFlowBackend;
use OCA\Buildiq\Service\Automation\AutomationFlowBuilder;
use OCA\Buildiq\Service\Automation\AutomationRuleSets;
use OCA\Buildiq\Service\Automation\AutomationSubFlowTargets;
use OCA\Buildiq\Service\Automation\CompileInput;
use OCA\Buildiq\Service\Automation\FlowNodeAvailability;
use OCA\Buildiq\Service\Automation\InboundTriggerDeclarations;
use OCA\Buildiq\Service\Automation\RunAutomationNodes;
use OCA\Buildiq\Service\Automation\ScriptStepNodes;
use OCA\Buildiq\Service\Automation\ScriptSteps;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Pure compile() + I/O-performing apply()/remove()/status().
 *
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.1
 */
class AutomationCompilerService implements AutomationCompilerServiceInterface {

	/**
	 * The v1 compilation matrix: trigger type → allowed action types.
	 *
	 * See the class docblock for the one documented deviation from
	 * design.md's table (`manual` + `run-synchronization`).
	 *
	 * @var array<string,array<int,string>>
	 */
	private const MATRIX = [
		'object-created' => ['send-notification', 'approval', 'generateDocument', 'ai-step'],
		'object-updated' => ['send-notification', 'approval', 'generateDocument', 'ai-step'],
		'object-deleted' => ['send-notification', 'approval', 'generateDocument'],
		'lifecycle-transition' => ['send-notification', 'object-op', 'webhook', 'approval', 'generateDocument'],
		'schedule' => ['run-flow', 'run-synchronization'],
		// Logic-script-step D1: a script step runs on the flow triggers, and the
		// flow builder refuses it until it compiles to OpenRegister's code step.
		'manual' => ['send-notification', 'object-op', 'webhook', 'ai-step', 'script-step'],
		// Logic-email-and-webhook-triggers D1: flow actions only, compiled through the flow backend.
		'email-received' => ['send-notification', 'object-op', 'webhook', 'rule-decision', 'script-step'],
		'webhook-called' => ['send-notification', 'object-op', 'webhook', 'rule-decision', 'script-step'],
	];

	/**
	 * Docudesk app id — presence-checked at compile time for a
	 * `generateDocument` action (design.md Decision 3 of automation-document-
	 * action, mirrors `docudesk-document-templates` REQ-DDT-005's
	 * missing-dependency posture).
	 */
	/**
	 * The schema-annotation key an approval chain is declared under.
	 *
	 * OpenRegister #3302 retired the ApprovalChain row; the declaration now
	 * lives on the schema and is compiled into a task template on demand.
	 *
	 * @var string
	 */
	private const APPROVAL_CHAINS_KEY = 'x-openregister-approval-chains';

	/**
	 * OpenRegister's reader of an approval position's form: present when
	 * OpenRegister carries a position's form into the tasks it opens
	 * (approval-position-task-form). Named as a string so this class loads
	 * without OpenRegister.
	 *
	 * @var string
	 */
	private const APPROVAL_POSITION_FORM_CLASS = 'OCA\\OpenRegister\\Service\\Task\\ApprovalPositionForm';

	/**
	 * The OpenRegister class that holds a change behind an approval chain (records-change-held-for-approval).
	 *
	 * @var string
	 */
	private const CHANGE_GATE_CLASS = 'OCA\\OpenRegister\\Listener\\ChangeGateListener';

	/**
	 * OpenRegister's approval chain installer, which names a chain's task template.
	 */
	private const CHAIN_INSTALLER_CLASS = 'OCA\\OpenRegister\\Service\\ApprovalChainAnnotationInstaller';

	/**
	 * OpenRegister's task sequence mapper, which finds a template's newest run.
	 */
	private const TASK_SEQUENCE_MAPPER_CLASS = 'OCA\\OpenRegister\\Db\\TaskSequenceMapper';

	/**
	 * Canonical id of the document app (`docudesk` renamed to `filinq`).
	 *
	 * Never compared against `IAppManager` directly: both ids are in the
	 * field at once, so a literal answers false on half the fleet and the
	 * compile fails claiming the app is absent when it is installed.
	 * {@see FleetAppId} resolves which of the two this instance has.
	 *
	 * @var string
	 */
	private const DOCUDESK_APP_ID = 'filinq';

	/**
	 * Valid `generateDocument` `output` values (matches
	 * {@see \OCA\Buildiq\Service\DocumentGenerationService::OUTPUT_MODES}
	 * — kept as an independent literal rather than a cross-class constant
	 * reference so the compiler never has to construct/inject
	 * `DocumentGenerationService` merely to validate config, mirroring how
	 * `RuleActionDispatcher`'s side-effect action list is documented, not
	 * imported, in {@see mapActionToRuleAction()}).
	 *
	 * @var array<int,string>
	 */
	private const GENERATE_DOCUMENT_OUTPUT_MODES = ['attach', 'download-link', 'notify'];

	/**
	 * Trigger types on which a condition is v1-supported (design.md Decision 2
	 * — the rules backend is the only existing primitive that evaluates FEEL).
	 *
	 * @var array<int,string>
	 */
	private const CONDITION_ALLOWED_TRIGGERS = ['manual'];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's task-engine
	 *                                    collaborators at USE time — a hard
	 *                                    constructor type on a cross-app class
	 *                                    is what made buildiq#651 an outage.
	 * @param ObjectServiceInterface $objectService OpenRegister object service (ADR-022 boundary).
	 * @param SchemaMapper $schemaMapper OR schema mapper — mutates schema
	 *                                   `configuration` (`x-openregister-notifications` /
	 *                                   `x-openregister-lifecycle`).
	 * @param IAppManager $appManager Nextcloud app manager — asks whether an
	 *                                optional integration app is installed.
	 * @param LoggerInterface $logger PSR logger.
	 * @param AutomationFlowBackend|null $flowBackend Saves, binds and removes the flow of an
	 *                                                automation (logic-automation-actions-that-run D2);
	 *                                                resolved from the container when null.
	 * @param AutomationFlowBuilder|null $flowBuilder Builds that flow; a default one when null.
	 * @param AutomationRuleSets|null $ruleSets Resolves the rule sets of rule-decision steps;
	 *                                          resolved from the container when null.
	 * @param InboundTriggerDeclarations|null $inbound Writes the integriq declarations of the
	 *                                                 email and webhook triggers; resolved from
	 *                                                 the container when null.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ObjectServiceInterface $objectService,
		private readonly SchemaMapper $schemaMapper,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly ?AutomationFlowBackend $flowBackend = null,
		private readonly ?AutomationFlowBuilder $flowBuilder = null,
		private readonly ?AutomationRuleSets $ruleSets = null,
		private readonly ?InboundTriggerDeclarations $inbound = null,
	) {

	}//end __construct()

	/**
	 * The flow builder (logic-automation-actions-that-run D1-D6).
	 *
	 * @return AutomationFlowBuilder
	 */
	private function flowBuilder(): AutomationFlowBuilder {
		return ($this->flowBuilder ?? new AutomationFlowBuilder(feel: new FeelToJsonLogic(parser: new FeelParser())));
	}//end flowBuilder()

	/**
	 * The flow backend, resolved at use time like the task-engine collaborators.
	 *
	 * @return AutomationFlowBackend
	 */
	private function flowBackend(): AutomationFlowBackend {
		return ($this->flowBackend ?? $this->container->get(AutomationFlowBackend::class));
	}//end flowBackend()

	/**
	 * The integriq declarations of the inbound triggers, resolved at use time
	 * (logic-email-and-webhook-triggers D2, D3).
	 *
	 * @return InboundTriggerDeclarations
	 */
	private function inbound(): InboundTriggerDeclarations {
		return ($this->inbound ?? $this->container->get(InboundTriggerDeclarations::class));
	}//end inbound()

	/**
	 * Return `$value` when it is an array, otherwise `$default`.
	 *
	 * PHPCS in this codebase disallows inline ternaries; this single helper
	 * replaces the repeated `is_array($x) === true ? $x : $default` idiom
	 * used throughout compile()/apply()/remove()/status().
	 *
	 * @param mixed $value The candidate value.
	 * @param array<mixed> $default The fallback when `$value` is not an array.
	 *
	 * @return array<mixed>
	 */
	private function orArray(mixed $value, array $default = []): array {
		if (is_array($value) === true) {
			return $value;
		}

		return $default;
	}//end orArray()

	/**
	 * Return `$value` when it is a non-empty string, otherwise null.
	 *
	 * @param mixed $value The candidate value.
	 *
	 * @return string|null
	 */
	private function orNullString(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end orNullString()

	/**
	 * Return `$value` when it is an array, otherwise null.
	 *
	 * @param mixed $value The candidate value.
	 *
	 * @return array<mixed>|null
	 */
	private function orNullArray(mixed $value): ?array {
		if (is_array($value) === true) {
			return $value;
		}

		return null;
	}//end orNullArray()

	/**
	 * Compile an automation to its CompiledPlan (pure — no I/O).
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 *
	 * @return array{notifications:array<int,array<string,mixed>>,lifecycleActions:array<int,array<string,mixed>>,schedules:array<int,array<string,mixed>>,ruleSet:?array<string,mixed>,conditionActionRule:?array<string,mixed>,approvalChain:?array<string,mixed>,hash:string}
	 *
	 * @throws UnsupportedAutomationCombinationException When the matrix (or condition placement) rejects the shape.
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.1
	 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	#[\Override]
	public function compile(array $automation): array {
		$input = new CompileInput(automation: $automation);

		// Logic-automation-actions-that-run D1: a manual trigger or any flow
		// action compiles to ONE OpenRegister flow, refused by the builder when
		// a trigger, step or condition cannot run in one.
		if ($this->flowBuilder()->wantsFlow(input: $input) === true) {
			return $this->compileFlowBackend(input: $input);
		}

		$this->assertMatrix(triggerType: $input->triggerType, condition: $input->condition, actions: $input->actions);
		$this->assertGenerateDocumentActions(actions: $input->actions);
		// Logic-approval-task-form D2/D3: the fields an approver fills in are
		// checked against the trigger schema, and refused when the installed
		// OpenRegister cannot carry a form into the task it opens.
		$schemaSlug = (string)($input->trigger['schema'] ?? '');
		(new ApprovalFormDeclaration(
			schemaSlug: $schemaSlug,
			properties: fn (): ?array => $this->loadSchema(slug: $schemaSlug)?->getProperties(),
			carried: static fn (): bool => class_exists(self::APPROVAL_POSITION_FORM_CLASS)
		))->check(actions: $input->actions);
		// Automation-approval-holds-the-change D3: a hold OpenRegister cannot apply is refused.
		(new ApprovalHoldDeclaration(
			triggerType: $input->triggerType,
			properties: fn (): ?array => $this->loadSchema(slug: $schemaSlug)?->getProperties(),
			gated: static fn (): bool => class_exists(self::CHANGE_GATE_CLASS)
		))->check(actions: $input->actions);

		$plan = [
			'notifications' => [],
			'lifecycleActions' => [],
			'schedules' => [],
			'ruleSet' => null,
			'conditionActionRule' => null,
			'approvalChain' => null,
		];

		$dialectTriggers = ['object-created', 'object-updated', 'object-deleted', 'lifecycle-transition'];
		if (in_array($input->triggerType, $dialectTriggers, true) === true) {
			$this->compileDialectBackend(input: $input, plan: $plan);
		} elseif ($input->triggerType === 'schedule') {
			$this->compileSchedulesBackend(input: $input, plan: $plan);
		} elseif ($input->triggerType === 'manual') {
			$this->compileRulesBackend(input: $input, plan: $plan);
		}

		$plan['hash'] = $this->hashPlan(plan: $plan);
		return $plan;
	}//end compile()

	/**
	 * Compile an automation to its flow (logic-automation-actions-that-run D1-D6).
	 *
	 * The other backends stay empty, so applying the plan also removes the
	 * artefacts an earlier compile of the same automation left on them.
	 *
	 * @param CompileInput $input The automation.
	 *
	 * @return array<string,mixed> The plan, with `flow` the flow document.
	 *
	 * @throws UnsupportedAutomationCombinationException When the shape cannot run in a flow.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
	 *
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AiStepNodes::holdsAiStep(), RunAutomationNodes::targetUuids() and
	 * ScriptStepNodes::holdsScriptStep() are pure checks of the actions.
	 */
	private function compileFlowBackend(CompileInput $input): array {
		// The register and schemas are read only when a node needs them, so a
		// shape the builder refuses anyway is refused without any I/O.
		$scope = ['register' => '', 'schemas' => []];
		if ($this->flowNeedsScope(input: $input) === true) {
			$scope = $this->flowBackend()->scope(versionUuid: (string)($input->automation['versionUuid'] ?? ''));
		}

		$plan = [
			'notifications' => [],
			'lifecycleActions' => [],
			'schedules' => [],
			'ruleSet' => null,
			'conditionActionRule' => null,
			'approvalChain' => null,
			'flow' => [],
		];

		$ruleSets = [];
		$slugs = $this->flowBuilder()->ruleSetSlugs(input: $input);
		if ($slugs !== []) {
			$ruleSets = ($this->ruleSets ?? $this->container->get(AutomationRuleSets::class))->ruleSets(slugs: $slugs);
		}

		// Ai-llm-steps-and-computed-fields D4: a classify step checks its labels
		// against the trigger schema's choice list.
		$properties = null;
		if (AiStepNodes::holdsAiStep(actions: $input->actions) === true) {
			$properties = $this->loadSchema(slug: (string)($input->trigger['schema'] ?? ''))?->getProperties();
		}

		// Logic-shared-flows-and-automations D4: a step that runs another
		// automation runs that automation's compiled flow.
		$subFlowTargets = [];
		$targetUuids = RunAutomationNodes::targetUuids(actions: $input->actions);
		if ($targetUuids !== []) {
			$subFlowTargets = $this->container->get(AutomationSubFlowTargets::class)->targets(uuids: $targetUuids);
		}

		// Logic-script-step D2: a script step compiles to the code step the node
		// catalogue serves, and is refused when it serves none.
		$codeNodeEntry = null;
		if (ScriptStepNodes::holdsScriptStep(actions: $input->actions) === true) {
			$codeNodeEntry = (new FlowNodeAvailability(container: $this->container))->catalogueEntry(type: ScriptStepNodes::CODE_NODE);
		}

		$plan['flow'] = $this->flowBuilder()->withLookups(subFlowTargets: $subFlowTargets, codeNodeEntry: $codeNodeEntry)->build(
			input: $input,
			register: $scope['register'],
			schemas: $scope['schemas'],
			ruleSets: $ruleSets,
			schemaProperties: $properties
		);
		$plan['hash'] = $this->hashPlan(plan: $plan);

		// D7: which version of each rule set the flow runs, for provenance. Not
		// hashed: the table is referenced, not copied, so a new version changes
		// what runs without changing the flow.
		$plan['ruleSetVersions'] = [];
		foreach ($slugs as $slug) {
			$plan['ruleSetVersions'][] = ['slug' => $slug, 'version' => (string)($ruleSets[$slug]['version'] ?? '')];
		}

		return $plan;
	}//end compileFlowBackend()

	/**
	 * Whether the flow names the app's register: an object trigger or a record step.
	 *
	 * @param CompileInput $input The automation.
	 *
	 * @return bool
	 */
	private function flowNeedsScope(CompileInput $input): bool {
		if (in_array($input->triggerType, ['object-created', 'object-updated', 'object-deleted'], true) === true) {
			return true;
		}

		foreach ($input->actions as $action) {
			if (is_array($action) === true && in_array(($action['type'] ?? ''), ['object-op', AiStepNodes::ACTION], true) === true) {
				return true;
			}
		}

		return false;
	}//end flowNeedsScope()

	/**
	 * Apply a compiled plan: idempotent upsert of every artifact, removing
	 * any prior-provenance artifact no longer present in the new plan.
	 *
	 * @param array<string,mixed> $automation The Automation object (must carry an `id`/`uuid`).
	 * @param array<string,mixed> $plan The CompiledPlan from {@see compile()}.
	 * @param array<string,mixed> $priorProvenance The automation's PREVIOUS `provenance` block (empty on first compile).
	 *
	 * @return array<string,mixed> The new `provenance` block.
	 *
	 * @throws UnsupportedAutomationCombinationException When the plan runs an AI step and the engine lacks Hermiq's node.
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
	 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-ai-steps-need-the-hermiq-node-req-bqls-005
	 *
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 *
	 */
	#[\Override]
	public function apply(array $automation, array $plan, array $priorProvenance = []): array {
		$this->assertFlowNodesPresent(plan: $plan);

		$slug = (string)($automation['slug'] ?? '');
		$versionUuid = (string)($automation['versionUuid'] ?? '');

		// Logic-email-and-webhook-triggers D6: refuse before anything is written
		// when integriq cannot take the trigger's declarations.
		if (in_array((string)($automation['trigger']['type'] ?? ''), InboundTriggerDeclarations::TRIGGERS, true) === true) {
			$this->inbound()->assertReady(trigger: (array)$automation['trigger']);
		}

		$notificationKeys = $this->applyNotifications(
			planned: $plan['notifications'],
			priorKeys: $this->orArray(value: $priorProvenance['notificationKeys'] ?? null)
		);

		$lifecycleActions = $this->applyLifecycleActions(
			slug: $slug,
			planned: $plan['lifecycleActions'],
			priorActions: $this->orArray(value: $priorProvenance['lifecycleActions'] ?? null)
		);

		$scheduleIds = $this->applySchedules(
			versionUuid: $versionUuid,
			plannedEntries: $plan['schedules'],
			priorScheduleIds: $this->orArray(value: $priorProvenance['scheduleIds'] ?? null)
		);

		$ruleSetSlug = $this->applyRuleSet(
			ruleSet: $plan['ruleSet'],
			conditionActionRule: $plan['conditionActionRule'],
			priorRuleSetSlug: $this->orNullString(value: $priorProvenance['ruleSetSlug'] ?? null)
		);

		$approvalChainName = $this->applyApprovalChain(
			planned: $plan['approvalChain'],
			priorName: $this->orNullString(value: $priorProvenance['approvalChainName'] ?? null),
			fallbackSchemaSlug: (string)($automation['trigger']['schema'] ?? '')
		);

		$provenance = [
			'notificationKeys' => $notificationKeys,
			'lifecycleActions' => $lifecycleActions,
			'scheduleIds' => $scheduleIds,
			'openconnectorObjects' => [],
			'compiledHash' => (string)$plan['hash'],
		];

		$flowUuid = $this->applyFlow(
			automation: $automation,
			planned: $this->orNullArray(value: $plan['flow'] ?? null),
			priorUuid: $this->orNullString(value: $priorProvenance['flowUuid'] ?? null)
		);
		if ($flowUuid !== null) {
			$provenance['flowUuid'] = $flowUuid;
		}

		// Logic-email-and-webhook-triggers D2/D3: the integriq objects that start
		// the flow from a mailbox or a webhook call, and removal of the prior ones.
		$provenance = $this->withInbound(provenance: $provenance, automation: $automation, flowUuid: $flowUuid, priorProvenance: $priorProvenance);

		if (($plan['ruleSetVersions'] ?? []) !== []) {
			$provenance['ruleSetVersions'] = $plan['ruleSetVersions'];
		}

		return self::withNames(provenance: $provenance, ruleSetSlug: $ruleSetSlug, approvalChainName: $approvalChainName);
	}//end apply()

	/**
	 * Refuse a plan whose flow runs a node the engine does not offer: Hermiq's
	 * agent step, or OpenRegister's code step while its runner is away. Checked
	 * before anything is written.
	 *
	 * @param array<string,mixed> $plan The CompiledPlan.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException When a node is missing.
	 *
	 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-ai-steps-need-the-hermiq-node-req-bqls-005
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AiStepNodes::flowRunsAgent() and ScriptStepNodes::flowRunsCode() are pure checks of the compiled flow.
	 */
	private function assertFlowNodesPresent(array $plan): void {
		// Ai-llm-steps-and-computed-fields D6: an AI step needs Hermiq's node in
		// the engine; checked again here, before anything is written.
		$flowNodes = new FlowNodeAvailability(container: $this->container);
		if (AiStepNodes::flowRunsAgent(flow: $this->orArray(value: $plan['flow'] ?? null)) === true
			&& $flowNodes->has(type: AiStepNodes::AGENT_NODE) === false
		) {
			throw new UnsupportedAutomationCombinationException(message: AiStepNodes::MISSING_NODE_REFUSAL);
		}

		// Logic-script-step D2: the code runner can go away between compile and
		// apply; checked again here, before anything is written.
		if (ScriptStepNodes::flowRunsCode(flow: $this->orArray(value: $plan['flow'] ?? null)) === true
			&& $flowNodes->catalogueEntry(type: ScriptStepNodes::CODE_NODE) === null
		) {
			throw new UnsupportedAutomationCombinationException(message: ScriptStepNodes::MISSING_NODE_REFUSAL);
		}
	}//end assertFlowNodesPresent()

	/**
	 * The provenance with the rule set and approval chain names, each only when it is set.
	 *
	 * @param array<string,mixed> $provenance        The provenance so far.
	 * @param string|null         $ruleSetSlug       The applied rule set, or null.
	 * @param string|null         $approvalChainName The applied approval chain, or null.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
	 */
	private static function withNames(array $provenance, ?string $ruleSetSlug, ?string $approvalChainName): array {
		// `ruleSetSlug` and `approvalChainName` are declared `"type": "string"`
		// in 40-automations.json even though both descriptions say "or null",
		// and both applyX() helpers legitimately return null — approvalChainName
		// for every automation without an approval action, which is the common
		// case. OpenRegister validates strictly and rejects a null against a
		// `string` property, so emitting the key with a null value made
		// POST /api/automations/{uuid}/compile fail with a 500
		// ("Property 'provenance.approvalChainName' should be type 'string' but
		// is 'null'") for essentially every automation. The dialog then stayed
		// open on "Could not save the automation" even though the automation
		// object itself had already been created.
		//
		// OMIT the key rather than sending null.
		//
		// DO NOT "tidy" this back into `'ruleSetSlug' => $ruleSetSlug` with a
		// null value for readability — that is the obvious later cleanup and it
		// silently re-breaks compile with a 500. This is a fleet-wide
		// OpenRegister trap, not a local quirk: OpenRegister rejects BOTH
		// `null` AND `{}` for a nested typed property. Omitting the key is the
		// only accepted shape. Every reader of these two fields already goes
		// through `?? null` / `?? ''`, so an absent key is what they all expect.
		if ($ruleSetSlug !== null) {
			$provenance['ruleSetSlug'] = $ruleSetSlug;
		}

		if ($approvalChainName !== null) {
			$provenance['approvalChainName'] = $approvalChainName;
		}

		return $provenance;
	}//end withNames()

	/**
	 * The provenance with the integriq declarations of an inbound automation,
	 * written or replaced; the prior ones are removed when it is no longer inbound.
	 *
	 * @param array<string,mixed> $provenance      The provenance so far.
	 * @param array<string,mixed> $automation      The Automation object.
	 * @param string|null         $flowUuid        The compiled flow, or null without one.
	 * @param array<string,mixed> $priorProvenance The provenance of the last apply, whose `inbound` entry is replaced.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-email-and-webhook-triggers/specs/automation-inbound-triggers/spec.md#requirement-a-webhook-starts-the-automations-flow-req-bqtr-003
	 */
	private function withInbound(array $provenance, array $automation, ?string $flowUuid, array $priorProvenance): array {
		$prior = $this->orArray(value: $priorProvenance['inbound'] ?? null);
		$isInbound = in_array((string)($automation['trigger']['type'] ?? ''), InboundTriggerDeclarations::TRIGGERS, true);
		if ($prior === [] && $isInbound === false) {
			return $provenance;
		}

		$inbound = $this->inbound()->apply(automation: $automation, flowUuid: $flowUuid, prior: $prior);
		if ($inbound !== []) {
			$provenance['inbound'] = $inbound;
		}

		return $provenance;
	}//end withInbound()

	/**
	 * Remove exactly the provenance-listed artifacts (design.md Decision 4 —
	 * hand-authored non-`aut-` entries are never touched).
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
	 * @spec openspec/specs/automation-designer/spec.md#requirement-an-automation-is-managed-as-one-unit-with-provenance-req-autd-005
	 */
	#[\Override]
	public function remove(array $automation, array $provenance): void {
		$this->removeDeclared(automation: $automation, provenance: $provenance);

		$ruleSetSlug = self::nonEmptyString(value: $provenance['ruleSetSlug'] ?? null);
		if ($ruleSetSlug !== null) {
			$this->removeRuleSet(ruleSetSlug: $ruleSetSlug);
		}

		$approvalChainName = self::nonEmptyString(value: $provenance['approvalChainName'] ?? null);
		if ($approvalChainName !== null) {
			$this->removeApprovalChain(
				name: $approvalChainName,
				schemaSlug: (string)($automation['trigger']['schema'] ?? '')
			);
		}

		$this->removeRuntime(automation: $automation, provenance: $provenance);
	}//end remove()

	/**
	 * Remove the notifications, lifecycle actions and schedules the provenance lists.
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return void
	 */
	private function removeDeclared(array $automation, array $provenance): void {
		$this->applyNotifications(planned: [], priorKeys: $this->orArray(value: $provenance['notificationKeys'] ?? null));
		$this->applyLifecycleActions(
			slug: (string)($automation['slug'] ?? ''),
			planned: [],
			priorActions: $this->orArray(value: $provenance['lifecycleActions'] ?? null)
		);
		$this->applySchedules(
			versionUuid: (string)($automation['versionUuid'] ?? ''),
			plannedEntries: [],
			priorScheduleIds: $this->orArray(value: $provenance['scheduleIds'] ?? null)
		);
	}//end removeDeclared()

	/**
	 * Remove the inbound triggers and the flow the provenance lists.
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return void
	 */
	private function removeRuntime(array $automation, array $provenance): void {
		$inbound = $this->orArray(value: $provenance['inbound'] ?? null);
		if ($inbound !== []) {
			$this->inbound()->remove(prior: $inbound);
		}

		$flowUuid = self::nonEmptyString(value: $provenance['flowUuid'] ?? null);
		if ($flowUuid !== null) {
			$this->flowBackend()->remove(flowUuid: $flowUuid, versionUuid: (string)($automation['versionUuid'] ?? ''));
		}
	}//end removeRuntime()

	/**
	 * The value when it is a non-empty string, else null.
	 *
	 * @param mixed $value A provenance entry.
	 *
	 * @return string|null
	 */
	private static function nonEmptyString(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end nonEmptyString()

	/**
	 * Save, enable or disable and bind the planned flow, removing the prior one
	 * when the automation no longer compiles to a flow (D2).
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed>|null $planned The planned flow document, or null.
	 * @param string|null $priorUuid The flow the last compile produced.
	 *
	 * @return string|null The flow uuid, or null without a flow.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	private function applyFlow(array $automation, ?array $planned, ?string $priorUuid): ?string {
		$versionUuid = (string)($automation['versionUuid'] ?? '');
		if ($planned === null) {
			if ($priorUuid !== null) {
				$this->flowBackend()->remove(flowUuid: $priorUuid, versionUuid: $versionUuid);
			}

			return null;
		}

		return $this->flowBackend()->apply(
			flow: $planned,
			priorUuid: $priorUuid,
			enabled: (bool)($automation['enabled'] ?? true),
			versionUuid: $versionUuid
		);
	}//end applyFlow()

	/**
	 * Recompute drift: compare the live artifacts against the last-applied
	 * `provenance.compiledHash` (design.md Decision 4).
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return array{drift:bool,compiledHash:?string,liveHash:?string}
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
	 * @spec openspec/specs/automation-designer/spec.md#requirement-an-automation-is-managed-as-one-unit-with-provenance-req-autd-005
	 */
	#[\Override]
	public function status(array $automation, array $provenance): array {
		$expectedHash = (string)($provenance['compiledHash'] ?? '');
		if ($expectedHash === '') {
			return ['drift' => false, 'compiledHash' => null, 'liveHash' => null];
		}

		try {
			$live = $this->fetchLivePlan(automation: $automation, provenance: $provenance);
		} catch (Throwable $e) {
			// A fetch failure means live state cannot be confirmed —
			// fail safe by reporting drift so the operator is prompted to
			// recompile rather than trusting a possibly-stale badge.
			$this->logger->warning('Buildiq: AutomationCompilerService::status() live fetch failed: ' . $e->getMessage());
			return ['drift' => true, 'compiledHash' => $expectedHash, 'liveHash' => null];
		}//end try

		$liveHash = $this->hashPlan(plan: $live);

		return [
			'drift' => ($liveHash !== $expectedHash),
			'compiledHash' => $expectedHash,
			'liveHash' => $liveHash,
		];

	}//end status()

	/**
	 * Aggregate state of the automation's most recently initialised approval
	 * chain instantiation (spec REQ-AUTD-007 / task 5.1).
	 *
	 * Reads the compiled `ApprovalChain` (by provenance name + the
	 * automation's own `trigger.schema`) and returns the status of the
	 * most-recently-created `ApprovalStep` on it. v1 compiles exactly one
	 * step per `approval` action (design.md Decision 1), so that step's own
	 * `pending|approved|rejected` status IS the aggregate state.
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return string One of `none|pending|approved|rejected`.
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#5.1
	 * @spec openspec/specs/automation-designer/spec.md#requirement-dry-run-test-panel-evaluates-an-automation-without-side-effects-req-autd-007
	 */
	#[\Override]
	public function approvalState(array $automation, array $provenance): string {
		$chainName = (string)($provenance['approvalChainName'] ?? '');
		if ($chainName === '') {
			return 'none';
		}

		$chain = $this->resolveApprovalChainForState(
			schemaSlug: (string)($automation['trigger']['schema'] ?? ''),
			chainName: $chainName
		);
		if ($chain === null) {
			return 'none';
		}

		$sequence = $this->newestSequenceFor(
			schemaId: (int)($chain['schemaId'] ?? 0),
			chainName: $chainName
		);
		if ($sequence === null) {
			return 'none';
		}

		// TaskSequence's four statuses collapse onto this aggregate's three
		// decided values. `terminated` deliberately reads as `none`: the sequence
		// was closed without anyone deciding, so reporting it as rejected would
		// invent an outcome nobody chose.
		return match ((string)($sequence->getStatus() ?? '')) {
			'running' => 'pending',
			'completed' => 'approved',
			'rejected' => 'rejected',
			default => 'none',
		};
	}//end approvalState()

	/**
	 * Resolve the compiled `ApprovalChain` entity for {@see approvalState()},
	 * or null when the schema/chain cannot be resolved.
	 *
	 * @param string $schemaSlug The automation's `trigger.schema`.
	 * @param string $chainName The `provenance.approvalChainName`.
	 *
	 * @return array<string, mixed>|null The declared chain, or null.
	 */
	private function resolveApprovalChainForState(string $schemaSlug, string $chainName): ?array {
		$declared = $this->declaredApprovalChains(schemaSlug: $schemaSlug);
		if ($declared === null) {
			return null;
		}

		[$schemaId, $chains] = $declared;
		if (is_array($chains) === false || is_array(($chains[$chainName] ?? null)) === false) {
			return null;
		}

		return ['name' => $chainName, 'schemaId' => $schemaId];

	}//end resolveApprovalChainForState()

	/**
	 * Enforce the v1 matrix fail-closed.
	 *
	 * @param string $triggerType The trigger type.
	 * @param mixed $condition The condition block (or null).
	 * @param array<int,mixed> $actions The action records.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException
	 */
	private function assertMatrix(string $triggerType, mixed $condition, array $actions): void {
		$allowedActions = (self::MATRIX[$triggerType] ?? null);
		if ($allowedActions === null) {
			throw new UnsupportedAutomationCombinationException(message: 'Unknown or unsupported trigger type "' . $triggerType . '".');
		}

		foreach ($actions as $action) {
			$type = '';
			if (is_array($action) === true) {
				$type = (string)($action['type'] ?? '');
			}

			if (in_array($type, $allowedActions, true) === false) {
				throw new UnsupportedAutomationCombinationException(
					message: 'Trigger "' . $triggerType . '" + action "' . $type . '" is not yet expressible declaratively.'
				);
			}
		}

		if (is_array($condition) === true && in_array($triggerType, self::CONDITION_ALLOWED_TRIGGERS, true) === false) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A condition is only supported on the "manual" trigger in v1 (trigger "' . $triggerType . '" given).'
			);
		}

	}//end assertMatrix()

	/**
	 * Compile-time validation for every `generateDocument` action
	 * (automation-document-action tasks 1.2/1.3 — no compile-time Docudesk
	 * upsert, config validation only): `templateId` present, `output` a
	 * known non-empty set with `notify` never alone, and Docudesk present on
	 * this instance.
	 *
	 * @param array<int,mixed> $actions The automation's action records (already matrix-checked).
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException On any invalid `generateDocument` config
	 *                                                   or when Docudesk is absent.
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.2
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.3
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) FleetAppId is a stateless
	 *  resolver over a constant map, with no state to inject and nothing to
	 *  substitute in a test. Injecting it would add a constructor argument
	 *  to every consumer to no end.
	 */
	private function assertGenerateDocumentActions(array $actions): void {
		$generateDocumentActions = array_values(
			array_filter(
				$actions,
				static fn ($action): bool => is_array($action) === true && ($action['type'] ?? '') === 'generateDocument'
			)
		);

		if ($generateDocumentActions === []) {
			return;
		}

		if (FleetAppId::isEnabledForUser(appManager: $this->appManager, canonical: self::DOCUDESK_APP_ID) === false) {
			throw new UnsupportedAutomationCombinationException(
				message: 'The "generateDocument" action requires the "' . self::DOCUDESK_APP_ID . '" app, '
				. 'which is not installed or enabled on this instance.'
			);
		}

		foreach ($generateDocumentActions as $action) {
			$this->assertGenerateDocumentAction(action: $action);
		}

	}//end assertGenerateDocumentActions()

	/**
	 * Validate one `generateDocument` action: a template and at least one output mode.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException On a missing template or output, or `notify` alone.
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.2
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.3
	 */
	private function assertGenerateDocumentAction(array $action): void {
		$templateId = (string)($action['templateId'] ?? '');
		if ($templateId === '') {
			throw new UnsupportedAutomationCombinationException(
				message: 'A "generateDocument" action is missing a required "templateId".'
			);
		}

		$outputModes = $this->normaliseGenerateDocumentOutput(raw: $action['output'] ?? null);
		if ($outputModes === []) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A "generateDocument" action must set "output" to one or more of "'
				. implode('", "', self::GENERATE_DOCUMENT_OUTPUT_MODES) . '".'
			);
		}

		self::assertNotifyHasDelivery(outputModes: $outputModes);
	}//end assertGenerateDocumentAction()

	/**
	 * `notify` only tells someone about a document that is attached or linked, so it never stands alone.
	 *
	 * @param array<int, string> $outputModes The action's normalised output modes.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException When `notify` is set without `attach` or `download-link`.
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.2
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#1.3
	 */
	private static function assertNotifyHasDelivery(array $outputModes): void {
		$hasNotify = in_array('notify', $outputModes, true);
		$hasDeliveryMode = in_array('attach', $outputModes, true) === true || in_array('download-link', $outputModes, true) === true;
		if ($hasNotify === true && $hasDeliveryMode === false) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A "generateDocument" action with "output: notify" must also set "attach" '
				. 'and/or "download-link" — "notify" alone is incomplete.'
			);
		}
	}//end assertNotifyHasDelivery()

	/**
	 * Normalise a `generateDocument` action's `output` field to a
	 * deduplicated list of known modes (tolerates the single-string
	 * shorthand shown in design.md's seed data example).
	 *
	 * @param mixed $raw The action's raw `output` value.
	 *
	 * @return array<int,string>
	 */
	private function normaliseGenerateDocumentOutput(mixed $raw): array {
		$modes = [];
		if (is_array($raw) === true) {
			$modes = $raw;
		} elseif (is_string($raw) === true && $raw !== '') {
			$modes = [$raw];
		}

		return array_values(
			array_unique(
				array_filter(
					$modes,
					static fn ($m): bool => is_string($m) === true && in_array($m, self::GENERATE_DOCUMENT_OUTPUT_MODES, true) === true
				)
			)
		);

	}//end normaliseGenerateDocumentOutput()

	/**
	 * Dialect backend: event/lifecycle-transition triggers.
	 *
	 * @param CompileInput $input The automation being compiled.
	 * @param array<string,mixed> $plan The plan being built (by reference).
	 *
	 * @return void
	 */
	private function compileDialectBackend(CompileInput $input, array &$plan): void {
		$notifIndex    = 0;
		$outcomeKeys   = new AutomationOutcomeKeys();
		$automationKey = $outcomeKeys->forAutomation(automation: $input->automation);

		foreach ($input->actions as $action) {
			$type = (string)($action['type'] ?? '');

			if ($type === 'send-notification') {
				$notifIndex++;
				$plan['notifications'][] = [
					'schema' => (string)($input->trigger['schema'] ?? ''),
					'key' => 'aut-' . $input->slug . '-' . $notifIndex,
					'entry' => self::withOutcomeKey(
						entry: $this->notificationEntry(input: $input, action: $action),
						key: $outcomeKeys->notification(automationKey: $automationKey, position: $notifIndex)
					),
				];
				continue;
			}

			if ($type === 'approval') {
				// One `ApprovalChain` per automation (design.md Decision 2 of
				// automation-approval-steps) — a second `approval` action in
				// the same automation would overwrite this entry, matching
				// the "exactly one step per approval action" v1 scope.
				$plan['approvalChain'] = self::plannedApprovalChain(input: $input, action: $action);
				continue;
			}

			// A `generateDocument` action has no compile-time plan entry
			// (design.md Decision 2 of automation-document-action — Docudesk's
			// generate route is stateless; already config-validated by
			// {@see assertGenerateDocumentActions()}). The owner-impersonated
			// Docudesk call happens at trigger-fire time in
			// {@see \OCA\Buildiq\Listener\DocumentGenerationListener}, reading the
			// action straight off the stored `Automation` object.
			$lifecycleAction = $this->lifecycleActionEntry(input: $input, action: $action);
			if ($lifecycleAction !== null) {
				$plan['lifecycleActions'][] = $lifecycleAction;
			}
		}//end foreach

	}//end compileDialectBackend()

	/**
	 * The notifications-dialect entry for one `send-notification` action.
	 *
	 * @param CompileInput $input The automation being compiled.
	 * @param array<string,mixed> $action The action record.
	 *
	 * @return array<string,mixed>
	 */
	private function notificationEntry(CompileInput $input, array $action): array {
		$dialectTrigger = ['type' => $this->dialectEventType(triggerType: $input->triggerType)];
		if ($input->triggerType === 'lifecycle-transition') {
			$dialectTrigger = ['type' => 'transition', 'action' => (string)($input->trigger['transition'] ?? '')];
		}

		return [
			'trigger' => $dialectTrigger,
			'enabled' => $input->enabled,
			'channels' => array_values((array)($action['channels'] ?? ['nc-notification'])),
			'recipients' => array_values((array)($action['recipients'] ?? [])),
			'subject' => (array)($action['subject'] ?? []),
		];
	}//end notificationEntry()

	/**
	 * The lifecycle-dialect entry for one `object-op` or `webhook` action on a
	 * `lifecycle-transition` trigger, or null for any other trigger or action
	 * (the matrix already blocked those for object-* triggers).
	 *
	 * @param CompileInput $input The automation being compiled.
	 * @param array<string,mixed> $action The action record.
	 *
	 * @return array<string,mixed>|null
	 */
	private function lifecycleActionEntry(CompileInput $input, array $action): ?array {
		if ($input->triggerType !== 'lifecycle-transition') {
			return null;
		}

		$marker = 'aut-' . $input->slug;
		$body = $this->lifecycleActionBody(action: $action, marker: $marker);
		if ($body === null) {
			return null;
		}

		return [
			'schema' => (string)($input->trigger['schema'] ?? ''),
			'transition' => (string)($input->trigger['transition'] ?? ''),
			'marker' => $marker,
			'action' => self::withOutcomeKey(entry: $body, key: (new AutomationOutcomeKeys())->forAutomation(automation: $input->automation)),
		];
	}//end lifecycleActionEntry()

	/**
	 * A compiled notification or lifecycle action with the key OpenRegister
	 * records its outcomes under, or unchanged without one.
	 *
	 * @param array<string,mixed> $entry The compiled entry.
	 * @param string              $key   The outcome key, or ''.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#scenario-a-notifications-runs-come-from-openregisters-record
	 */
	private static function withOutcomeKey(array $entry, string $key): array {
		if ($key !== '') {
			$entry['key'] = $key;
		}

		return $entry;
	}//end withOutcomeKey()

	/**
	 * Map an object-event trigger type to the notifications dialect's event
	 * name (verified shape: `10-business-rules.json` uses `transition`; ADR-031
	 * documents `created|updated|deleted` as the dialect's event types).
	 *
	 * @param string $triggerType The automation trigger type.
	 *
	 * @return string
	 */
	private function dialectEventType(string $triggerType): string {
		return match ($triggerType) {
			'object-created' => 'created',
			'object-updated' => 'updated',
			'object-deleted' => 'deleted',
			default => $triggerType,
		};

	}//end dialectEventType()

	/**
	 * Schedules backend: `schedule` trigger + `run-flow` (an OpenRegister flow)
	 * or the classic `run-synchronization` (ADR-092 retires it; kept for
	 * automations that already use it).
	 *
	 * @param CompileInput $input The automation being compiled.
	 * @param array<string,mixed> $plan The plan being built (by reference).
	 *
	 * @return void
	 */
	private function compileSchedulesBackend(CompileInput $input, array &$plan): void {
		$index = 0;
		foreach ($input->actions as $action) {
			$call = $this->scheduleCall(action: $action);
			if ($call === null) {
				continue;
			}

			$index++;
			$entry = [
				'id' => 'aut-' . $input->slug . '-' . $index,
				'enabled' => $input->enabled,
				'action' => $call['action'],
				'arguments' => $call['arguments'],
			];

			$cron = (string)($input->trigger['cron'] ?? '');
			if ($cron !== '') {
				$entry['cron'] = $cron;
			} else {
				$entry['interval'] = (int)($input->trigger['interval'] ?? 86400);
			}

			$plan['schedules'][] = $entry;
		}//end foreach

	}//end compileSchedulesBackend()

	/**
	 * The manifest schedule action and arguments an automation action runs.
	 *
	 * @param array<string,mixed> $action The automation action.
	 *
	 * @return array{action: string, arguments: array<string,string>}|null Null for
	 *         an action a schedule does not run.
	 */
	private function scheduleCall(array $action): ?array {
		return match ((string)($action['type'] ?? '')) {
			'run-flow' => [
				'action' => 'openregister:flow',
				'arguments' => ['flowId' => (string)($action['flowId'] ?? '')],
			],
			'run-synchronization' => [
				'action' => 'openconnector:synchronization',
				'arguments' => ['synchronizationId' => (string)($action['synchronizationId'] ?? '')],
			],
			default => null,
		};

	}//end scheduleCall()

	/**
	 * Rules backend: `manual` trigger.
	 *
	 * @param CompileInput $input The automation being compiled (the full object gives name, applicationSlug and uuid).
	 * @param array<string,mixed> $plan The plan being built (by reference).
	 *
	 * @return void
	 */
	private function compileRulesBackend(CompileInput $input, array &$plan): void {
		$automation = $input->automation;
		$ruleSetSlug = 'aut-' . $this->shortUuid(automation: $automation);
		['condition' => $compiledCondition, 'actions' => $mappedActions] = $this->buildConditionAndActions(
			condition: $input->condition,
			actions: $input->actions
		);

		$plan['ruleSet'] = [
			'slug' => $ruleSetSlug,
			'name' => (string)($automation['name'] ?? $input->slug),
			'version' => '1.0.0',
			'status' => 'active',
			'ruleType' => 'condition-action',
			'ownerApp' => (string)($automation['applicationSlug'] ?? ''),
		];

		$plan['conditionActionRule'] = [
			'ruleSetId' => $ruleSetSlug,
			'name' => (string)($automation['name'] ?? $input->slug),
			'condition' => $compiledCondition,
			'actions' => $mappedActions,
			'active' => $input->enabled,
		];

	}//end compileRulesBackend()

	/**
	 * Compile an automation IN-MEMORY to a rules-backend-shaped
	 * ConditionActionRule for the dry-run test panel (design.md Decision 9) —
	 * unlike {@see compile()}, this does NOT enforce the matrix by trigger
	 * type and never mints/persists a RuleSet: every matrix cell's actions
	 * map 1:1 onto the executor's typed action records so the SAME dry-run
	 * panel works for every trigger, without requiring a persisted RuleSet
	 * (event/schedule automations never have one).
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 *
	 * @return array<string,mixed> A synthetic ConditionActionRule-shaped record.
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#3.1
	 * @spec openspec/specs/automation-designer/spec.md#requirement-dry-run-test-panel-evaluates-an-automation-without-side-effects-req-autd-007
	 */
	#[\Override]
	public function compileDryRunRule(array $automation): array {
		$condition = ($automation['condition'] ?? null);
		$actions = array_values($this->orArray(value: $automation['actions'] ?? null));

		['condition' => $compiledCondition, 'actions' => $mappedActions] = $this->buildConditionAndActions(condition: $condition, actions: $actions);

		return [
			'name' => (string)($automation['name'] ?? ($automation['slug'] ?? '')),
			'condition' => $compiledCondition,
			'actions' => $mappedActions,
			'active' => true,
			'priority' => 0,
			'salience' => 0,
		];

	}//end compileDryRunRule()

	/**
	 * Shared condition→`condition` + actions→`actions` mapping used by both the
	 * rules backend and the dry-run panel.
	 *
	 * @param mixed $condition Condition block (or null).
	 * @param array<int,mixed> $actions Automation action records.
	 *
	 * @return array{condition:string,actions:array<int,array<string,mixed>>}
	 */
	private function buildConditionAndActions(mixed $condition, array $actions): array {
		$compiledCondition = '';
		$mappedActions = [];

		if (is_array($condition) === true) {
			$conditionType = (string)($condition['type'] ?? '');
			if ($conditionType === 'feel') {
				$compiledCondition = (string)($condition['expression'] ?? '');
			} elseif ($conditionType === 'rule-set') {
				$refSlug = (string)($condition['ruleSetSlug'] ?? '');
				if ($refSlug !== '') {
					// No existing primitive gates our own actions on a
					// referenced RuleSet's boolean result (documented v1
					// simplification) — the reference is dispatched
					// fire-and-forget ahead of the mapped actions, which
					// always run unconditionally in this shape.
					$mappedActions[] = ['type' => 'call-rule-set', 'parameters' => ['ruleSetSlug' => $refSlug]];
				}
			}
		}

		foreach ($actions as $action) {
			$mappedActions[] = $this->mapActionToRuleAction(action: $this->orArray(value: $action));
		}

		return ['condition' => $compiledCondition, 'actions' => $mappedActions];
	}//end buildConditionAndActions()

	/**
	 * Map one Automation action record to a ConditionActionRule typed action.
	 *
	 * PUBLIC (not merely an internal compile-time helper): also reused by
	 * {@see \OCA\Buildiq\Listener\ApprovalOutcomeListener} to map an
	 * `approval` action's `onApprove`/`onReject` follow-up action records to
	 * the SAME typed-action shape {@see \OCA\Buildiq\Service\RuleActionDispatcher}
	 * already dispatches — the follow-up fires once per approval outcome
	 * through the identical dispatch mechanism the rules backend uses, per
	 * design.md Decision 3 of automation-approval-steps ("through the same
	 * dialect/notification compilation the automation already uses").
	 *
	 * @param array<string,mixed> $action The Automation action record.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#2.1
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 */
	#[\Override]
	public function mapActionToRuleAction(array $action): array {
		$type = (string)($action['type'] ?? '');

		return match ($type) {
			'send-notification' => [
				'type' => 'send-notification',
				'parameters' => [
					'subject' => $this->subjectText(action: $action),
					'recipientUid' => (string)($action['recipientUid'] ?? ''),
				],
			],
			'object-op' => [
				'type' => 'object-op',
				'parameters' => [
					'schema' => (string)($action['schema'] ?? ''),
					'operation' => (string)($action['operation'] ?? 'create'),
					'object' => (array)($action['fieldMapping'] ?? []),
					'register' => self::REGISTER_SLUG,
				],
			],
			'webhook' => [
				'type' => 'webhook',
				'parameters' => [
					'url' => (string)($action['url'] ?? ''),
					'payload' => (array)($action['payloadTemplate'] ?? []),
				],
			],
			'approval' => [
				'type' => 'approval',
				'parameters' => [
					'assigneeGroup' => (string)($action['assigneeGroup'] ?? ''),
				],
			],
			'generateDocument' => [
				'type' => 'generateDocument',
				'parameters' => [
					'templateId' => (string)($action['templateId'] ?? ''),
					'output' => $this->normaliseGenerateDocumentOutput(raw: $action['output'] ?? null),
				],
			],
			// Logic-script-step D5: the dry run names where the script runs and
			// never carries, let alone runs, its code.
			ScriptSteps::ACTION => [
				'type' => ScriptSteps::ACTION,
				'parameters' => [
					'runsIn' => 'code-runner',
					'summary' => 'runs in the code runner',
					'note' => (string)($action['note'] ?? ''),
				],
			],
			default => ['type' => $type, 'parameters' => []],
		};// End match.

	}//end mapActionToRuleAction()

	/**
	 * Resolve a send-notification action's subject text: the English
	 * localized subject when `subject` is a `{nl,en}` map, or the raw value
	 * when it is a plain string.
	 *
	 * @param array<string,mixed> $action The Automation action record.
	 *
	 * @return string
	 */
	private function subjectText(array $action): string {
		$subject = ($action['subject'] ?? '');
		if (is_array($subject) === true) {
			return (string)($subject['en'] ?? '');
		}

		return (string)$subject;
	}//end subjectText()

	/**
	 * Derive the first 8 hex characters of the automation's own uuid
	 * (design.md Decision 6 — rule-set slugs are keyed off the automation
	 * object uuid so version clones get distinct rule sets).
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When the automation has no persisted id/uuid yet.
	 */
	private function shortUuid(array $automation): string {
		$id = (string)($automation['id'] ?? $automation['uuid'] ?? '');
		if ($id === '') {
			throw new RuntimeException('Automation must be persisted (have an id) before it can be compiled.');
		}

		$hex = str_replace('-', '', $id);
		return substr($hex, 0, 8);
	}//end shortUuid()

	/**
	 * Canonical-JSON sha256 hash of the four compiled backends (excludes the
	 * `hash` key itself).
	 *
	 * @param array<string,mixed> $plan The plan (or a live-fetched equivalent).
	 *
	 * @return string `sha256:<hex>`
	 */
	private function hashPlan(array $plan): string {
		$hashable = [
			'notifications' => ($plan['notifications'] ?? []),
			'lifecycleActions' => ($plan['lifecycleActions'] ?? []),
			'schedules' => ($plan['schedules'] ?? []),
			'ruleSet' => ($plan['ruleSet'] ?? null),
			'conditionActionRule' => ($plan['conditionActionRule'] ?? null),
			'approvalChain' => ($plan['approvalChain'] ?? null),
		];

		// Only a flow plan carries `flow`, so every other plan keeps the hash it
		// had before flows existed and shows no drift after an upgrade.
		if (array_key_exists('flow', $plan) === true) {
			$hashable['flow'] = $plan['flow'];
		}

		return 'sha256:' . hash(algo: 'sha256', data: $this->canonicalise(value: $hashable));
	}//end hashPlan()

	/**
	 * Recursively key-sort associative arrays for a byte-stable JSON string;
	 * list arrays keep their order (it is semantically meaningful).
	 *
	 * @param mixed $value The value to canonicalise.
	 *
	 * @return string Canonical JSON.
	 */
	private function canonicalise(mixed $value): string {
		return json_encode($this->canonicaliseValue(value: $value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}//end canonicalise()

	/**
	 * Recursive helper for {@see canonicalise()}.
	 *
	 * @param mixed $value The value to canonicalise.
	 *
	 * @return mixed
	 */
	private function canonicaliseValue(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		$isList = array_is_list($value);
		if ($isList === true) {
			return array_map(fn ($v) => $this->canonicaliseValue(value: $v), $value);
		}

		ksort($value);
		$out = [];
		foreach ($value as $k => $v) {
			$out[$k] = $this->canonicaliseValue(value: $v);
		}

		return $out;
	}//end canonicaliseValue()

	/**
	 * Upsert planned notification entries onto their target schemas, removing
	 * any prior-provenance key no longer planned.
	 *
	 * @param array<int,array<string,mixed>> $planned Planned `{schema,key,entry}` records.
	 * @param array<int,array<string,mixed>> $priorKeys Prior-provenance `{schema,key}` records.
	 *
	 * @return array<int,array<string,mixed>> The new provenance `notificationKeys` list.
	 */
	private function applyNotifications(array $planned, array $priorKeys): array {
		$bySchema = [];
		foreach ($planned as $entry) {
			$bySchema[(string)$entry['schema']][] = $entry;
		}

		$priorBySchema = [];
		foreach ($priorKeys as $entry) {
			$priorBySchema[(string)($entry['schema'] ?? '')][] = (string)($entry['key'] ?? '');
		}

		$result = [];
		$schemas = array_unique(array_merge(array_keys($bySchema), array_keys($priorBySchema)));

		foreach ($schemas as $schemaSlug) {
			$target = $this->configuredSchema(slug: $schemaSlug);
			if ($target === null) {
				continue;
			}

			[$schema, $config] = $target;
			$config['x-openregister-notifications'] = self::notificationMap(
				map: $this->orArray(value: $config['x-openregister-notifications'] ?? null),
				planned: ($bySchema[$schemaSlug] ?? []),
				priorKeys: ($priorBySchema[$schemaSlug] ?? [])
			);
			foreach (($bySchema[$schemaSlug] ?? []) as $entry) {
				$result[] = ['schema' => $schemaSlug, 'key' => $entry['key']];
			}

			$schema->setConfiguration($config);
			$this->schemaMapper->update($schema);
		}//end foreach

		return $result;
	}//end applyNotifications()

	/**
	 * Upsert planned lifecycle actions onto their target schemas/transitions,
	 * stripping every marker-tagged action first (handles a transition change
	 * between compiles) then re-adding the planned ones.
	 *
	 * @param string $slug Automation slug (derives the `aut-<slug>` marker).
	 * @param array<int,array<string,mixed>> $planned Planned `{schema,transition,marker,action}` records.
	 * @param array<int,array<string,mixed>> $priorActions Prior-provenance `{schema,transition,marker}` records.
	 *
	 * @return array<int,array<string,mixed>> The new provenance `lifecycleActions` list.
	 */
	private function applyLifecycleActions(string $slug, array $planned, array $priorActions): array {
		$marker = 'aut-' . $slug;

		$plannedBySchema = [];
		foreach ($planned as $entry) {
			$plannedBySchema[(string)$entry['schema']][] = $entry;
		}

		$schemas = array_unique(
			array_merge(
				array_keys($plannedBySchema),
				array_map(static fn (array $entry): string => (string)($entry['schema'] ?? ''), $priorActions)
			)
		);

		$result = [];
		foreach ($schemas as $schemaSlug) {
			array_push(
				$result,
				...$this->applyLifecycleToSchema(
					schemaSlug: $schemaSlug,
					plan: ['marker' => $marker, 'entries' => ($plannedBySchema[$schemaSlug] ?? [])]
				)
			);
		}

		return $result;
	}//end applyLifecycleActions()

	/**
	 * Re-add one schema's planned lifecycle actions after stripping its marker-tagged ones, and save the schema.
	 *
	 * @param string                                                                  $schemaSlug The target schema slug.
	 * @param array{marker: string, entries: array<int, array<string, mixed>>} $plan       The marker and the planned entries.
	 *
	 * @return array<int, array<string, string>> The provenance records of the actions added.
	 */
	private function applyLifecycleToSchema(string $schemaSlug, array $plan): array {
		$target = $this->configuredSchema(slug: $schemaSlug);
		if ($target === null) {
			return [];
		}

		[$schema, $config] = $target;
		$lifecycle = $this->orNullArray(value: $config['x-openregister-lifecycle'] ?? null);
		if ($lifecycle === null) {
			return [];
		}

		$transitions = $this->withoutMarkedActions(
			transitions: $this->orArray(value: $lifecycle['transitions'] ?? null),
			marker: $plan['marker']
		);
		$added       = $this->withPlannedActions(transitions: $transitions, entries: $plan['entries']);

		$lifecycle['transitions'] = $added['transitions'];
		$config['x-openregister-lifecycle'] = $lifecycle;
		$schema->setConfiguration($config);
		$this->schemaMapper->update($schema);

		return array_map(
			static fn (string $tName): array => ['schema' => $schemaSlug, 'transition' => $tName, 'marker' => $plan['marker']],
			$added['added']
		);
	}//end applyLifecycleToSchema()

	/**
	 * The transitions with every action carrying this marker removed.
	 *
	 * @param array<string, mixed> $transitions The schema's lifecycle transitions.
	 * @param string               $marker      The automation's marker.
	 *
	 * @return array<string, mixed>
	 */
	private function withoutMarkedActions(array $transitions, string $marker): array {
		foreach ($transitions as $tName => $t) {
			$actions = $this->orArray(value: $t['actions'] ?? null);
			$transitions[$tName]['actions'] = array_values(
				array_filter(
					$actions,
					static fn ($a): bool => is_array($a) === false || ($a['marker'] ?? null) !== $marker
				)
			);
		}

		return $transitions;
	}//end withoutMarkedActions()

	/**
	 * The transitions with the planned actions added; an entry for a transition the schema lacks is skipped.
	 *
	 * @param array<string, mixed>             $transitions The schema's lifecycle transitions.
	 * @param array<int, array<string, mixed>> $entries     The planned `{transition, action}` entries.
	 *
	 * @return array{transitions: array<string, mixed>, added: array<int, string>} The transitions and the names the actions went to.
	 */
	private function withPlannedActions(array $transitions, array $entries): array {
		$added = [];
		foreach ($entries as $entry) {
			$tName = (string)$entry['transition'];
			if (isset($transitions[$tName]) === false) {
				continue;
			}

			$actions = $this->orArray(value: $transitions[$tName]['actions'] ?? null);
			$actions[] = $entry['action'];
			$transitions[$tName]['actions'] = $actions;
			$added[] = $tName;
		}

		return ['transitions' => $transitions, 'added' => $added];
	}//end withPlannedActions()

	/**
	 * Upsert planned schedules entries into the target ApplicationVersion's
	 * manifest, removing any prior-provenance id no longer planned.
	 *
	 * @param string $versionUuid Target ApplicationVersion uuid.
	 * @param array<int,array<string,mixed>> $plannedEntries Planned schedules entries.
	 * @param array<int,string> $priorScheduleIds Prior-provenance schedule ids.
	 *
	 * @return array<int,string> The new provenance `scheduleIds` list.
	 */
	private function applySchedules(string $versionUuid, array $plannedEntries, array $priorScheduleIds): array {
		if ($plannedEntries === [] && $priorScheduleIds === []) {
			return [];
		}

		$version = $this->loadApplicationVersion(uuid: $versionUuid);
		if ($version === null) {
			$this->logger->warning('Buildiq: AutomationCompilerService could not load ApplicationVersion "' . $versionUuid . '" to apply schedules.');
			return [];
		}

		$manifest = $this->orArray(value: $version['manifest'] ?? null);
		$schedules = $this->orArray(value: $manifest['schedules'] ?? null);

		$plannedIds = array_map(static fn (array $e): string => (string)$e['id'], $plannedEntries);
		$schedules = $this->mergeScheduleEntries(
			schedules: $schedules,
			plannedEntries: $plannedEntries,
			priorScheduleIds: $priorScheduleIds
		);

		$version['manifest'] = self::withSchedules(manifest: $manifest, schedules: $schedules);
		$this->saveScheduledVersion(version: $version, versionUuid: $versionUuid);

		return $plannedIds;
	}//end applySchedules()

	/**
	 * Merge planned schedule entries into a manifest's schedules list: drop every
	 * prior-provenance id that is no longer planned, replace the row with the same
	 * id as a planned entry, and append planned entries that are new. Rows that are
	 * not this automation's are kept as they are, in their order.
	 *
	 * @param array<int|string,mixed>          $schedules        The manifest's current schedules rows.
	 * @param array<int,array<string,mixed>>   $plannedEntries   Planned schedules entries.
	 * @param array<int,string>                $priorScheduleIds Prior-provenance schedule ids.
	 *
	 * @return array<int,mixed> The merged rows.
	 */
	private function mergeScheduleEntries(array $schedules, array $plannedEntries, array $priorScheduleIds): array {
		$plannedIds = array_map(static fn (array $e): string => (string)$e['id'], $plannedEntries);

		$schedules = array_values(
			array_filter(
				$schedules,
				static function ($scheduleRow) use ($priorScheduleIds, $plannedIds): bool {
					$id = '';
					if (is_array($scheduleRow) === true) {
						$id = (string)($scheduleRow['id'] ?? '');
					}

					return in_array($id, $priorScheduleIds, true) === false || in_array($id, $plannedIds, true) === true;
				}
			)
		);

		foreach ($plannedEntries as $entry) {
			$idx = $this->scheduleRowIndex(schedules: $schedules, id: $entry['id']);
			if ($idx !== null) {
				$schedules[$idx] = $entry;
			} else {
				$schedules[] = $entry;
			}
		}

		return $schedules;
	}//end mergeScheduleEntries()

	/**
	 * The index of the schedules row whose id is exactly the given id.
	 *
	 * @param array<int,mixed> $schedules The schedules rows.
	 * @param mixed            $id        The planned entry's id.
	 *
	 * @return int|null The index, or null when no row carries it.
	 */
	private function scheduleRowIndex(array $schedules, mixed $id): ?int {
		foreach ($schedules as $i => $scheduleRow) {
			$rowId = null;
			if (is_array($scheduleRow) === true) {
				$rowId = ($scheduleRow['id'] ?? null);
			}

			if ($rowId === $id) {
				return $i;
			}
		}

		return null;
	}//end scheduleRowIndex()

	/**
	 * Upsert the compiled RuleSet + ConditionActionRule (manual trigger), or
	 * remove a prior one when the automation no longer compiles to the rules
	 * backend.
	 *
	 * @param array<string,mixed>|null $ruleSet Planned RuleSet fields, or null.
	 * @param array<string,mixed>|null $conditionActionRule Planned ConditionActionRule fields, or null.
	 * @param string|null $priorRuleSetSlug Prior-provenance RuleSet slug, if any.
	 *
	 * @return string|null The applied RuleSet slug, or null.
	 */
	private function applyRuleSet(?array $ruleSet, ?array $conditionActionRule, ?string $priorRuleSetSlug): ?string {
		if ($ruleSet === null || $conditionActionRule === null) {
			if ($priorRuleSetSlug !== null && $priorRuleSetSlug !== '') {
				$this->removeRuleSet(ruleSetSlug: $priorRuleSetSlug);
			}

			return null;
		}

		$this->saveRuleSet(ruleSet: $ruleSet);
		$this->saveConditionActionRule(conditionActionRule: $conditionActionRule, ruleSetSlug: (string)$ruleSet['slug']);

		return (string)$ruleSet['slug'];
	}//end applyRuleSet()

	/**
	 * Create the compiled RuleSet, or update the one with the same slug.
	 *
	 * A failed save is logged, never thrown.
	 *
	 * @param array<string,mixed> $ruleSet Planned RuleSet fields.
	 *
	 * @return void
	 */
	private function saveRuleSet(array $ruleSet): void {
		$existingRuleSet = $this->findOneObject(schema: RuleEngineService::RULE_SET_SCHEMA, filters: ['slug' => $ruleSet['slug']]);
		try {
			if ($existingRuleSet !== null) {
				$id = (string)($existingRuleSet['id'] ?? $existingRuleSet['uuid'] ?? '');
				$this->objectService->saveObject(
					object: $ruleSet,
					options: new ObjectSaveOptions(
						target: new ObjectFindTarget(
								register: self::REGISTER_SLUG,
								schema: RuleEngineService::RULE_SET_SCHEMA
							),
						uuid: $id
					)
				);
			} else {
				$this->objectService->saveObject(
					object: $ruleSet,
					options: new ObjectSaveOptions(
						target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: RuleEngineService::RULE_SET_SCHEMA)
					)
				);
			}
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: AutomationCompilerService failed to save RuleSet "' . $ruleSet['slug'] . '": ' . $e->getMessage());
		}
	}//end saveRuleSet()

	/**
	 * Create the ConditionActionRule of a RuleSet, or update the one it already has.
	 *
	 * A failed save is logged, never thrown.
	 *
	 * @param array<string,mixed> $conditionActionRule Planned ConditionActionRule fields.
	 * @param string              $ruleSetSlug         The slug of its RuleSet.
	 *
	 * @return void
	 */
	private function saveConditionActionRule(array $conditionActionRule, string $ruleSetSlug): void {
		$existingRule = $this->findOneObject(schema: RuleEngineService::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => $ruleSetSlug]);
		try {
			if ($existingRule !== null) {
				$id = (string)($existingRule['id'] ?? $existingRule['uuid'] ?? '');
				$this->objectService->saveObject(
					object: $conditionActionRule,
					options: new ObjectSaveOptions(
						target: new ObjectFindTarget(
								register: self::REGISTER_SLUG,
								schema: RuleEngineService::CONDITION_RULE_SCHEMA
							),
						uuid: $id
					)
				);
			} else {
				$this->objectService->saveObject(
					object: $conditionActionRule,
					options: new ObjectSaveOptions(target: new ObjectFindTarget(
							register: self::REGISTER_SLUG,
							schema: RuleEngineService::CONDITION_RULE_SCHEMA
						))
				);
			}
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: AutomationCompilerService failed to save ConditionActionRule for "' . $ruleSetSlug . '": ' . $e->getMessage()
			);
		}//end try
	}//end saveConditionActionRule()

	/**
	 * Delete the RuleSet + its ConditionActionRule by slug.
	 *
	 * @param string $ruleSetSlug The RuleSet slug to remove.
	 *
	 * @return void
	 */
	private function removeRuleSet(string $ruleSetSlug): void {
		$rule = $this->findOneObject(schema: RuleEngineService::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => $ruleSetSlug]);
		if ($rule !== null) {
			$id = (string)($rule['id'] ?? $rule['uuid'] ?? '');
			if ($id !== '') {
				$this->deleteObjectQuietly(uuid: $id, schema: RuleEngineService::CONDITION_RULE_SCHEMA);
			}
		}

		$ruleSet = $this->findOneObject(schema: RuleEngineService::RULE_SET_SCHEMA, filters: ['slug' => $ruleSetSlug]);
		if ($ruleSet !== null) {
			$id = (string)($ruleSet['id'] ?? $ruleSet['uuid'] ?? '');
			if ($id !== '') {
				$this->deleteObjectQuietly(uuid: $id, schema: RuleEngineService::RULE_SET_SCHEMA);
			}
		}

	}//end removeRuleSet()

	/**
	 * Upsert the compiled `ApprovalChain` (event/lifecycle-transition +
	 * `approval`), or remove a prior one when the automation no longer
	 * compiles an approval action.
	 *
	 * Mirrors {@see applyRuleSet()}'s find-then-write shape, but the chain is
	 * not an object OR a row: since openregister #3302 it is a DECLARATION in
	 * the schema's `configuration`, the same place this service already writes
	 * `x-openregister-notifications` and `x-openregister-lifecycle`. OR compiles
	 * it into a task template on demand (ADR-022 consume-not-rebuild — buildiq
	 * declares, it does not run an approval engine).
	 *
	 * @param array<string,mixed>|null $planned Planned `{name,schema,assigneeGroup,enabled}`, or null.
	 * @param string|null $priorName Prior-provenance `ApprovalChain` name, if any.
	 * @param string $fallbackSchemaSlug The automation's CURRENT `trigger.schema` — used to
	 *                                   resolve `$priorName`'s schema when `$planned` is null
	 *                                   (automation edited to drop the approval action) or when
	 *                                   the name itself changed (slug rename).
	 *
	 * @return string|null The applied `ApprovalChain` name, or null.
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.2
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.4
	 */
	private function applyApprovalChain(?array $planned, ?string $priorName, string $fallbackSchemaSlug): ?string {
		if ($planned === null) {
			$this->removePriorApprovalChain(priorName: $priorName, schemaSlug: $fallbackSchemaSlug);
			return null;
		}

		$schemaSlug = (string)($planned['schema'] ?? '');
		$schema = $this->loadSchema(slug: $schemaSlug);
		if ($schema === null) {
			$this->logger->warning(
				'Buildiq: AutomationCompilerService could not load schema "' . $schemaSlug . '" to apply approval chain "' . $planned['name'] . '".'
			);
			return null;
		}

		$schemaId = $schema->getId();
		if ($schemaId === null) {
			return null;
		}

		$payload = self::approvalChainPayload(planned: $planned, schemaId: (int)$schemaId);
		$this->upsertApprovalChain(payload: $payload, schemaId: (int)$schemaId);
		$this->cleanupStaleApprovalChain(priorName: $priorName, currentName: $payload['name'], schemaSlug: $schemaSlug);

		return $payload['name'];
	}//end applyApprovalChain()

	/**
	 * The chain's single step for a planned approval: its group, and its form when it has one.
	 *
	 * @param array<string,mixed> $planned The planned approval chain.
	 *
	 * @return array<string,mixed> `{order, role}` plus `form`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/specs/automation-approval-action/spec.md#requirement-the-form-is-compiled-into-the-approval-chain-or-refused-req-bqtf-002
	 */
	private static function approvalStep(array $planned): array {
		$step = ['order' => 1, 'role' => (string)($planned['assigneeGroup'] ?? '')];
		if (is_array($planned['form'] ?? null) === true) {
			$step['form'] = $planned['form'];
		}

		return $step;
	}//end approvalStep()

	/**
	 * The declared `approvers` entry for one step: its role, and its form when it has one.
	 *
	 * @param string              $role The step's group.
	 * @param array<string,mixed> $step The step.
	 *
	 * @return array<string,mixed> `{role}` plus `form`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/specs/automation-approval-action/spec.md#requirement-the-form-is-compiled-into-the-approval-chain-or-refused-req-bqtf-002
	 */
	private static function approverEntry(string $role, array $step): array {
		$entry = ['role' => $role];
		if (is_array($step['form'] ?? null) === true) {
			$entry['form'] = $step['form'];
		}

		return $entry;
	}//end approverEntry()

	/**
	 * Find-then-create/update the `ApprovalChain` row for one compiled plan.
	 *
	 * @param array<string,mixed> $payload The chain payload (`name`,`schemaId`,`steps`,`enabled`).
	 * @param int $schemaId The owning schema id.
	 *
	 * @return void
	 */
	private function upsertApprovalChain(array $payload, int $schemaId): void {
		$schema = $this->loadSchemaById(schemaId: $schemaId);
		if ($schema === null) {
			return;
		}

		$config = ($schema->getConfiguration() ?? []);
		$chains = ($config[self::APPROVAL_CHAINS_KEY] ?? []);
		if (is_array($chains) === false) {
			$chains = [];
		}

		$approvers = self::declaredApprovers(steps: (array)($payload['steps'] ?? []));
		if ($approvers === []) {
			$this->logger->warning(
				'Buildiq: AutomationCompilerService declared no approver role for approval chain "' . $payload['name'] . '".'
			);
			return;
		}

		$chains[(string)$payload['name']] = self::declaredChain(approvers: $approvers, payload: $payload);
		$config[self::APPROVAL_CHAINS_KEY] = $chains;

		$this->saveSchemaConfiguration(
			schema: $schema,
			config: $config,
			what: 'approval chain "' . $payload['name'] . '"'
		);

	}//end upsertApprovalChain()

	/**
	 * Remove a prior-provenance chain whose name/schema changed since the
	 * last apply (automation slug or trigger.schema was edited) so recompile
	 * never leaves an orphan (design.md Decision 4 "managed as one unit").
	 *
	 * @param string|null $priorName Prior-provenance `ApprovalChain` name, if any.
	 * @param string $currentName The just-applied chain name.
	 * @param string $schemaSlug The schema slug the chain is scoped to.
	 *
	 * @return void
	 */
	private function cleanupStaleApprovalChain(?string $priorName, string $currentName, string $schemaSlug): void {
		if ($priorName === null || $priorName === '' || $priorName === $currentName) {
			return;
		}

		$this->removeApprovalChain(name: $priorName, schemaSlug: $schemaSlug);

	}//end cleanupStaleApprovalChain()

	/**
	 * Delete an `ApprovalChain` by schema + name. Best-effort — logs but
	 * never throws (mirrors {@see deleteObjectQuietly()}).
	 *
	 * @param string $name The `ApprovalChain` name (`aut-<slug>`).
	 * @param string $schemaSlug The schema slug the chain is scoped to.
	 *
	 * @return void
	 */
	private function removeApprovalChain(string $name, string $schemaSlug): void {
		$schema = $this->loadSchema(slug: $schemaSlug);
		if ($schema === null) {
			return;
		}

		$schemaId = $schema->getId();
		if ($schemaId === null) {
			return;
		}

		$config = ($schema->getConfiguration() ?? []);
		$chains = ($config[self::APPROVAL_CHAINS_KEY] ?? []);
		if (is_array($chains) === false || array_key_exists($name, $chains) === false) {
			return;
		}

		unset($chains[$name]);
		if ($chains === []) {
			unset($config[self::APPROVAL_CHAINS_KEY]);
		} else {
			$config[self::APPROVAL_CHAINS_KEY] = $chains;
		}

		$this->saveSchemaConfiguration(
			schema: $schema,
			config: $config,
			what: 'the removal of approval chain "' . $name . '"'
		);

	}//end removeApprovalChain()

	/**
	 * Best-effort object delete — logs but never throws.
	 *
	 * @param string $uuid The object uuid.
	 * @param string $schema The schema slug.
	 *
	 * @return void
	 */
	private function deleteObjectQuietly(string $uuid, string $schema): void {
		try {
			$this->objectService->deleteObject(
				new ObjectDeletion(uuid: $uuid, target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: $schema))
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: AutomationCompilerService failed to delete ' . $schema . ' "' . $uuid . '": ' . $e->getMessage());
		}

	}//end deleteObjectQuietly()

	/**
	 * Fetch the live notification entries for a set of provenance keys.
	 *
	 * @param array<int,array<string,mixed>> $keys `{schema,key}` records.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fetchLiveNotifications(array $keys): array {
		$result = [];
		foreach ($keys as $k) {
			$schemaSlug = (string)($k['schema'] ?? '');
			$key = (string)($k['key'] ?? '');
			if ($key === '') {
				continue;
			}

			$target = $this->configuredSchema(slug: $schemaSlug);
			if ($target === null) {
				continue;
			}

			$config = $target[1];
			$map = $this->orArray(value: $config['x-openregister-notifications'] ?? null);

			$result[] = ['schema' => $schemaSlug, 'key' => $key, 'entry' => ($map[$key] ?? null)];
		}

		return $result;
	}//end fetchLiveNotifications()

	/**
	 * Fetch the live marker-tagged lifecycle actions.
	 *
	 * @param string $slug Automation slug.
	 * @param array<int,array<string,mixed>> $marked `{schema,transition}` records.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fetchLiveLifecycleActions(string $slug, array $marked): array {
		$marker = 'aut-' . $slug;
		$result = [];
		foreach ($marked as $m) {
			$schemaSlug = (string)($m['schema'] ?? '');
			$tName = (string)($m['transition'] ?? '');
			if ($tName === '') {
				continue;
			}

			$actions = $this->liveTransitionActions(schemaSlug: $schemaSlug, transition: $tName);
			foreach ($actions as $a) {
				if (is_array($a) === true && ($a['marker'] ?? null) === $marker) {
					$result[] = ['schema' => $schemaSlug, 'transition' => $tName, 'marker' => $marker, 'action' => $a];
				}
			}
		}//end foreach

		return $result;
	}//end fetchLiveLifecycleActions()

	/**
	 * Fetch the live schedules entries for a set of provenance ids.
	 *
	 * @param string $versionUuid Target ApplicationVersion uuid.
	 * @param array<int,string> $ids Provenance schedule ids.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fetchLiveSchedules(string $versionUuid, array $ids): array {
		if ($ids === []) {
			return [];
		}

		$version = $this->loadApplicationVersion(uuid: $versionUuid);
		if ($version === null) {
			return [];
		}

		$manifest = $this->orArray(value: $version['manifest'] ?? null);
		$schedules = $this->orArray(value: $manifest['schedules'] ?? null);

		return array_values(
			array_filter(
				$schedules,
				static fn (mixed $schedule): bool => in_array(self::scheduleId(schedule: $schedule), $ids, true)
			)
		);
	}//end fetchLiveSchedules()

	/**
	 * Fetch the live RuleSet's comparable fields.
	 *
	 * @param mixed $ruleSetSlug Provenance RuleSet slug, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	private function fetchLiveRuleSet(mixed $ruleSetSlug): ?array {
		if (is_string($ruleSetSlug) === false || $ruleSetSlug === '') {
			return null;
		}

		$ruleSet = $this->findOneObject(schema: RuleEngineService::RULE_SET_SCHEMA, filters: ['slug' => $ruleSetSlug]);
		if ($ruleSet === null) {
			return null;
		}

		return self::stringFields(row: $ruleSet, keys: ['slug', 'name', 'version', 'status', 'ruleType', 'ownerApp']);

	}//end fetchLiveRuleSet()

	/**
	 * Fetch the live ConditionActionRule's comparable fields.
	 *
	 * @param mixed $ruleSetSlug Provenance RuleSet slug, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	private function fetchLiveConditionActionRule(mixed $ruleSetSlug): ?array {
		if (is_string($ruleSetSlug) === false || $ruleSetSlug === '') {
			return null;
		}

		$rule = $this->findOneObject(schema: RuleEngineService::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => $ruleSetSlug]);
		if ($rule === null) {
			return null;
		}

		return [
			'ruleSetId' => (string)($rule['ruleSetId'] ?? ''),
			'name' => (string)($rule['name'] ?? ''),
			'condition' => (string)($rule['condition'] ?? ''),
			'actions' => (array)($rule['actions'] ?? []),
			'active' => (bool)($rule['active'] ?? true),
		];

	}//end fetchLiveConditionActionRule()

	/**
	 * Fetch the live `ApprovalChain`'s comparable fields (drift detection).
	 *
	 * @param string $schemaSlug The schema slug the chain is scoped to.
	 * @param mixed $name Provenance `ApprovalChain` name, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	private function fetchLiveApprovalChain(string $schemaSlug, mixed $name): ?array {
		if (is_string($name) === false || $name === '') {
			return null;
		}

		$spec = $this->declaredChainSpec(schemaSlug: $schemaSlug, name: $name);
		if ($spec === null) {
			return null;
		}

		return self::liveChainRow(name: $name, spec: $spec);
	}//end fetchLiveApprovalChain()

	/**
	 * The ordered role steps of a live chain, read back from its declared approvers.
	 *
	 * @param array<string,mixed> $spec The live chain's spec.
	 *
	 * @return list<array{order: int, role: string}> The steps, numbered from 1.
	 */
	private static function liveApprovalSteps(array $spec): array {
		$steps = [];
		$order = 1;
		foreach ((array)($spec['approvers'] ?? []) as $approver) {
			$role = trim((string)($approver['role'] ?? ''));
			if ($role !== '') {
				$steps[] = ['order' => $order, 'role' => $role];
				$order++;
			}
		}

		return $steps;
	}//end liveApprovalSteps()

	/**
	 * The first position's form of a live chain, read back in the compiled shape.
	 *
	 * Logic-approval-task-form D3: so a form changed outside buildiq shows as drift.
	 *
	 * @param array<string,mixed> $spec The live chain's spec.
	 *
	 * @return array<string,mixed>|null The form, or null when the position has none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/specs/automation-approval-action/spec.md#requirement-the-form-is-compiled-into-the-approval-chain-or-refused-req-bqtf-002
	 */
	private static function liveApprovalForm(array $spec): ?array {
		$first = ($spec['approvers'][0] ?? null);
		if (is_array($first) === false || is_array($first['form'] ?? null) === false) {
			return null;
		}

		if (($first['form']['kind'] ?? null) !== 'fields') {
			return $first['form'];
		}

		return (ApprovalFormDeclaration::chainForm(action: ['form' => $first['form']]) ?? ['kind' => 'fields', 'fields' => []]);
	}//end liveApprovalForm()

	/**
	 * The newest approval sequence opened from a chain's compiled template.
	 *
	 * Resolved through the container behind class_exists rather than
	 * constructor-injected: these are OpenRegister's classes, and a hard
	 * constructor type on a cross-app class is what turned #3302's deletions
	 * into an instance-wide outage (buildiq#651). Reached this way, an instance
	 * without the task engine degrades to "no run recorded".
	 *
	 * The template id is a pure function of schema + chain key, so the same
	 * declaration always resolves to the same template without storing anything.
	 *
	 * @param int    $schemaId  The schema the chain is declared on.
	 * @param string $chainName The chain key.
	 *
	 * @return object|null The newest sequence, or null when none has run.
	 */
	private function newestSequenceFor(int $schemaId, string $chainName): ?object {
		if ($schemaId === 0 || class_exists(self::CHAIN_INSTALLER_CLASS) === false || class_exists(self::TASK_SEQUENCE_MAPPER_CLASS) === false) {
			return null;
		}

		try {
			return $this->findNewestSequence(schemaId: $schemaId, chainName: $chainName);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: AutomationCompilerService could not read the approval state of "' . $chainName . '": ' . $e->getMessage()
			);

			return null;
		}

	}//end newestSequenceFor()

	/**
	 * Load a schema by its numeric id.
	 *
	 * @param int $schemaId The schema id.
	 *
	 * @return Schema|null The schema, or null when it cannot be loaded.
	 */
	private function loadSchemaById(int $schemaId): ?Schema {
		try {
			return $this->schemaMapper->find($schemaId, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: AutomationCompilerService could not load schema id ' . $schemaId . ': ' . $e->getMessage()
			);
			return null;
		}

	}//end loadSchemaById()

	/**
	 * Persist a schema's configuration, logging rather than throwing.
	 *
	 * A compile runs inside a write, so a failure here must not propagate: the
	 * automation is then simply not armed, instead of the user's save failing.
	 *
	 * @param Schema               $schema The schema to save.
	 * @param array<string, mixed> $config The configuration to write.
	 * @param string               $what   What is being written, for the log line.
	 *
	 * @return void
	 */
	private function saveSchemaConfiguration(Schema $schema, array $config, string $what): void {
		try {
			$schema->setConfiguration($config);
			$this->schemaMapper->update($schema);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: AutomationCompilerService failed to write ' . $what . ': ' . $e->getMessage()
			);
		}

	}//end saveSchemaConfiguration()

	/**
	 * Load a schema entity by slug.
	 *
	 * @param string $slug The schema slug.
	 *
	 * @return Schema|null
	 */
	private function loadSchema(string $slug): ?Schema {
		try {
			return $this->schemaMapper->find($slug, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: AutomationCompilerService could not load schema "' . $slug . '": ' . $e->getMessage());
			return null;
		}

	}//end loadSchema()

	/**
	 * A target schema and its configuration, by slug.
	 *
	 * An empty slug names no schema and is never looked up; a schema that
	 * cannot be loaded is reported by {@see loadSchema()} and skipped.
	 *
	 * @param string $slug The schema slug.
	 *
	 * @return array{0: Schema, 1: array<string, mixed>}|null The schema and its configuration, or null.
	 */
	private function configuredSchema(string $slug): ?array {
		if ($slug === '') {
			return null;
		}

		$schema = $this->loadSchema(slug: $slug);
		if ($schema === null) {
			return null;
		}

		return [$schema, ($schema->getConfiguration() ?? [])];
	}//end configuredSchema()

	/**
	 * The approval chains a schema declares, with the schema's id.
	 *
	 * @param string $schemaSlug The schema slug.
	 *
	 * @return array{0: int, 1: mixed}|null The schema id and its declared chains, or null when the schema or its id is missing.
	 */
	private function declaredApprovalChains(string $schemaSlug): ?array {
		$schema = $this->loadSchema(slug: $schemaSlug);
		if ($schema === null) {
			return null;
		}

		$schemaId = $schema->getId();
		if ($schemaId === null) {
			return null;
		}

		$config = ($schema->getConfiguration() ?? []);
		return [(int)$schemaId, ($config[self::APPROVAL_CHAINS_KEY] ?? [])];
	}//end declaredApprovalChains()

	/**
	 * Load an ApplicationVersion by uuid.
	 *
	 * @param string $uuid The ApplicationVersion uuid.
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadApplicationVersion(string $uuid): ?array {
		if ($uuid === '') {
			return null;
		}

		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: 'applicationVersion')
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: AutomationCompilerService could not load ApplicationVersion "' . $uuid . '": ' . $e->getMessage());
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadApplicationVersion()

	/**
	 * Find a single object by schema + filters in the shared register.
	 *
	 * @param string $schema The schema slug.
	 * @param array<string,mixed> $filters Equality filters.
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findOneObject(string $schema, array $filters): ?array {
		try {
			$results = $this->objectService->findAll(
				config: ['filters' => array_merge(['register' => self::REGISTER_SLUG, 'schema' => $schema], $filters), 'limit' => 1]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: AutomationCompilerService findOneObject failed for schema "' . $schema . '": ' . $e->getMessage());
			return null;
		}

		if ($results === []) {
			return null;
		}

		return ObjectRecord::toArray(object: $results[0]);
	}//end findOneObject()

	/**
	 * The declared spec of one approval chain on a schema.
	 *
	 * @param string $schemaSlug The schema slug the chain is scoped to.
	 * @param string $name The chain name.
	 *
	 * @return array<string,mixed>|null Null when the schema declares no such chain.
	 */
	private function declaredChainSpec(string $schemaSlug, string $name): ?array {
		$declared = $this->declaredApprovalChains(schemaSlug: $schemaSlug);
		if ($declared === null || is_array($declared[1]) === false) {
			return null;
		}

		$spec = ($declared[1][$name] ?? null);
		if (is_array($spec) === false) {
			return null;
		}

		return $spec;
	}//end declaredChainSpec()

	/**
	 * A declared chain reported in the retired row's shape, so every caller and
	 * every drift-comparison keeps working: `approvers` is the declared form of
	 * what used to be the chain's `steps` column.
	 *
	 * @param string $name The chain name.
	 * @param array<string,mixed> $spec The declared chain spec.
	 *
	 * @return array<string,mixed>
	 */
	private static function liveChainRow(string $name, array $spec): array {
		$live = [
			'name' => $name,
			'steps' => self::liveApprovalSteps(spec: $spec),
			'enabled' => (bool)($spec['enabled'] ?? true),
		];
		$form = self::liveApprovalForm(spec: $spec);
		if ($form !== null) {
			$live['form'] = $form;
		}

		// A gate changed outside buildiq shows as drift.
		if (is_array($spec['gate']['change'] ?? null) === true) {
			$live['hold'] = ['change' => $spec['gate']['change']];
		}

		return $live;
	}//end liveChainRow()

	/**
	 * Remove the chain an automation used to declare, when it named one.
	 *
	 * @param string|null $priorName The chain name from the prior provenance.
	 * @param string $schemaSlug The schema slug the chain was scoped to.
	 *
	 * @return void
	 */
	private function removePriorApprovalChain(?string $priorName, string $schemaSlug): void {
		if ($priorName !== null && $priorName !== '') {
			$this->removeApprovalChain(name: $priorName, schemaSlug: $schemaSlug);
		}
	}//end removePriorApprovalChain()

	/**
	 * The approval-chain payload for a planned approval on a schema.
	 *
	 * @param array<string,mixed> $planned The planned approval.
	 * @param int $schemaId The schema id the chain is scoped to.
	 *
	 * @return array<string,mixed>
	 */
	private static function approvalChainPayload(array $planned, int $schemaId): array {
		$payload = [
			'name' => (string)$planned['name'],
			'schemaId' => $schemaId,
			'steps' => [self::approvalStep(planned: $planned)],
			'enabled' => (bool)($planned['enabled'] ?? true),
		];
		if (is_array($planned['hold'] ?? null) === true) {
			$payload['gate'] = $planned['hold'];
		}

		return $payload;
	}//end approvalChainPayload()

	/**
	 * A schema's notification map with the stale prior entries removed and the
	 * planned ones written.
	 *
	 * @param array<string,mixed> $map The schema's current notification map.
	 * @param array<int,array<string,mixed>> $planned The planned entries for this schema.
	 * @param array<int,string> $priorKeys The keys this automation wrote before.
	 *
	 * @return array<string,mixed>
	 */
	private static function notificationMap(array $map, array $planned, array $priorKeys): array {
		$keepKeys = array_map(static fn (array $entry): string => (string)$entry['key'], $planned);
		foreach ($priorKeys as $oldKey) {
			if (in_array($oldKey, $keepKeys, true) === false) {
				unset($map[$oldKey]);
			}
		}

		foreach ($planned as $entry) {
			$map[$entry['key']] = $entry['entry'];
		}

		return $map;
	}//end notificationMap()

	/**
	 * The declared shape ApprovalChainAnnotationInstaller::compile() reads:
	 * one `approvers` entry per ordered position, each carrying a role. The
	 * compiler assigns `order` itself, so it is not written here.
	 *
	 * @param array<mixed> $steps The chain payload's steps.
	 *
	 * @return array<int,array<string,mixed>> One entry per step with a role.
	 */
	private static function declaredApprovers(array $steps): array {
		$approvers = [];
		foreach ($steps as $step) {
			$role = trim((string)($step['role'] ?? ''));
			if ($role !== '') {
				$approvers[] = self::approverEntry(role: $role, step: (array)$step);
			}
		}

		return $approvers;
	}//end declaredApprovers()

	/**
	 * One declared chain entry. Automation-approval-holds-the-change D2: with a
	 * gate the write waits for the chain, and approval applies it.
	 *
	 * @param array<int,array<string,mixed>> $approvers The declared approvers.
	 * @param array<string,mixed> $payload The chain payload.
	 *
	 * @return array<string,mixed>
	 */
	private static function declaredChain(array $approvers, array $payload): array {
		$chain = [
			'approvers' => $approvers,
			'enabled' => (bool)($payload['enabled'] ?? true),
		];
		if (is_array($payload['gate'] ?? null) === true) {
			$chain['gate'] = $payload['gate'];
			$chain['onApprove'] = 'applyChange';
		}

		return $chain;
	}//end declaredChain()

	/**
	 * A manifest carrying these schedules; an empty list drops the key.
	 *
	 * @param array<string,mixed> $manifest The version manifest.
	 * @param array<mixed> $schedules The merged schedule entries.
	 *
	 * @return array<string,mixed>
	 */
	private static function withSchedules(array $manifest, array $schedules): array {
		unset($manifest['schedules']);
		if ($schedules !== []) {
			$manifest['schedules'] = array_values($schedules);
		}

		return $manifest;
	}//end withSchedules()

	/**
	 * Save an ApplicationVersion whose schedules changed; a failure is logged.
	 *
	 * @param array<string,mixed> $version The version data.
	 * @param string $versionUuid The version UUID.
	 *
	 * @return void
	 */
	private function saveScheduledVersion(array $version, string $versionUuid): void {
		try {
			$this->objectService->saveObject(
				object: $version,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: 'applicationVersion'),
					uuid: $versionUuid
				)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: AutomationCompilerService failed to save schedules onto ApplicationVersion "' . $versionUuid . '": ' . $e->getMessage()
			);
		}
	}//end saveScheduledVersion()

	/**
	 * The planned approval chain of one `approval` action.
	 *
	 * @param CompileInput $input The compile input.
	 * @param array<string,mixed> $action The approval action.
	 *
	 * @return array<string,mixed>
	 * @SuppressWarnings(PHPMD.StaticAccess) ApprovalFormDeclaration and ApprovalHoldDeclaration are pure readers.
	 */
	private static function plannedApprovalChain(CompileInput $input, array $action): array {
		$chain = [
			'name' => 'aut-' . $input->slug,
			'schema' => (string)($input->trigger['schema'] ?? ''),
			'assigneeGroup' => (string)($action['assigneeGroup'] ?? ''),
			'enabled' => $input->enabled,
		];
		// Logic-approval-task-form D3: the form rides on the chain's
		// single position, and so in the compiled hash.
		$form = ApprovalFormDeclaration::chainForm(action: $action);
		if ($form !== null) {
			$chain['form'] = $form;
		}

		// Automation-approval-holds-the-change D2: a hold rides on the chain as its change gate.
		$gate = ApprovalHoldDeclaration::gate(action: $action, triggerType: $input->triggerType);
		if ($gate !== null) {
			$chain['hold'] = $gate;
		}

		return $chain;
	}//end plannedApprovalChain()

	/**
	 * The live artifacts of an automation, in the shape its compiled hash was taken over.
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return array<string,mixed>
	 */
	private function fetchLivePlan(array $automation, array $provenance): array {
		$live = $this->liveConfigArtifacts(automation: $automation, provenance: $provenance) + [
			'ruleSet' => $this->fetchLiveRuleSet(ruleSetSlug: ($provenance['ruleSetSlug'] ?? null)),
			'conditionActionRule' => $this->fetchLiveConditionActionRule(ruleSetSlug: ($provenance['ruleSetSlug'] ?? null)),
			'approvalChain' => $this->fetchLiveApprovalChain(
				schemaSlug: (string)($automation['trigger']['schema'] ?? ''),
				name: ($provenance['approvalChainName'] ?? null)
			),
		];

		$flowUuid = $this->orNullString(value: $provenance['flowUuid'] ?? null);
		if ($flowUuid !== null) {
			$live['flow'] = $this->flowBackend()->live(flowUuid: $flowUuid);
		}

		return $live;
	}//end fetchLivePlan()

	/**
	 * The dialect body of one `object-op` or `webhook` lifecycle action, or null for any other action type.
	 *
	 * @param array<string,mixed> $action The action record.
	 * @param string $marker The automation's marker.
	 *
	 * @return array<string,mixed>|null
	 */
	private function lifecycleActionBody(array $action, string $marker): ?array {
		return match ((string)($action['type'] ?? '')) {
			'object-op' => self::objectOpBody(action: $action) + ['marker' => $marker],
			'webhook' => self::webhookBody(action: $action) + ['marker' => $marker],
			default => null,
		};
	}//end lifecycleActionBody()

	/**
	 * The actions a configured schema's lifecycle carries on one transition, or none when the schema is not configured.
	 *
	 * @param string $schemaSlug The schema slug.
	 * @param string $transition The transition name.
	 *
	 * @return array<mixed>
	 */
	private function liveTransitionActions(string $schemaSlug, string $transition): array {
		$target = $this->configuredSchema(slug: $schemaSlug);
		if ($target === null) {
			return [];
		}

		$lifecycle = $this->orArray(value: $target[1]['x-openregister-lifecycle'] ?? null);
		$transitions = $this->orArray(value: $lifecycle['transitions'] ?? null);
		return $this->orArray(value: $transitions[$transition]['actions'] ?? null);
	}//end liveTransitionActions()

	/**
	 * The named fields of a row as strings, an absent field as the empty string.
	 *
	 * @param array<string,mixed> $row The row.
	 * @param array<int,string> $keys The field names, in output order.
	 *
	 * @return array<string,string>
	 */
	private static function stringFields(array $row, array $keys): array {
		$fields = [];
		foreach ($keys as $key) {
			$fields[$key] = (string)($row[$key] ?? '');
		}

		return $fields;
	}//end stringFields()

	/**
	 * The live notifications, lifecycle actions and schedules an automation's provenance names.
	 *
	 * @param array<string,mixed> $automation The Automation object.
	 * @param array<string,mixed> $provenance The automation's `provenance` block.
	 *
	 * @return array<string,mixed>
	 */
	private function liveConfigArtifacts(array $automation, array $provenance): array {
		return [
			'notifications' => $this->fetchLiveNotifications(keys: $this->orArray(value: $provenance['notificationKeys'] ?? null)),
			'lifecycleActions' => $this->fetchLiveLifecycleActions(
				slug: (string)($automation['slug'] ?? ''),
				marked: $this->orArray(value: $provenance['lifecycleActions'] ?? null)
			),
			'schedules' => $this->fetchLiveSchedules(
				versionUuid: (string)($automation['versionUuid'] ?? ''),
				ids: $this->orArray(value: $provenance['scheduleIds'] ?? null)
			),
		];
	}//end liveConfigArtifacts()

	/**
	 * The dialect body of an `object-op` lifecycle action, without its marker.
	 *
	 * @param array<string,mixed> $action The action record.
	 *
	 * @return array<string,mixed>
	 */
	private static function objectOpBody(array $action): array {
		return [
			'type' => 'related-object-upsert',
			'operation' => (string)($action['operation'] ?? 'create'),
			'schema' => (string)($action['schema'] ?? ''),
			'fieldMapping' => (array)($action['fieldMapping'] ?? []),
		];
	}//end objectOpBody()

	/**
	 * The dialect body of a `webhook` lifecycle action, without its marker.
	 *
	 * @param array<string,mixed> $action The action record.
	 *
	 * @return array<string,mixed>
	 */
	private static function webhookBody(array $action): array {
		return [
			'type' => 'webhook-dispatch',
			'url' => (string)($action['url'] ?? ''),
			'payloadTemplate' => (array)($action['payloadTemplate'] ?? []),
		];
	}//end webhookBody()

	/**
	 * The newest task sequence of a chain's template, asked of OpenRegister's installer and mapper.
	 *
	 * @param int    $schemaId  The schema the chain is declared on.
	 * @param string $chainName The chain key.
	 *
	 * @return object|null The newest sequence, or null when none has run.
	 *
	 * @throws Throwable When OpenRegister cannot answer.
	 */
	private function findNewestSequence(int $schemaId, string $chainName): ?object {
		// Narrowed through locals rather than chained off get(): the
		// container returns `object`, so a chained call is unverifiable and
		// phpstan says so. assert() rather than a docblock, matching
		// AutomationApprovalTriggerListener — phpcs forbids an inline doc
		// block in a method body, and assert costs nothing in production.
		$compiler = $this->container->get(self::CHAIN_INSTALLER_CLASS);
		assert(is_object($compiler) && method_exists($compiler, 'templateIdFor'));
		// Positional, not named: phpstan narrows a container `get()` result to
		// stdClass, and named arguments on a method it cannot resolve are an
		// error rather than a warning.
		$templateId = (string)$compiler->templateIdFor($schemaId, $chainName);

		$sequences = $this->container->get(self::TASK_SEQUENCE_MAPPER_CLASS);
		assert(is_object($sequences) && method_exists($sequences, 'findNewestForTemplate'));
		$found = $sequences->findNewestForTemplate($templateId);

		if (is_object($found) === false) {
			return null;
		}

		return $found;
	}//end findNewestSequence()

	/**
	 * A manifest schedule's id, or null when it has no string id.
	 *
	 * @param mixed $schedule The schedule entry.
	 *
	 * @return string|null
	 */
	private static function scheduleId(mixed $schedule): ?string {
		$id = null;
		if (is_array($schedule) === true) {
			$id = ($schedule['id'] ?? null);
		}

		if (is_string($id) === true) {
			return $id;
		}

		return null;
	}//end scheduleId()
}//end class
