<?php

/**
 * Buildiq CopilotService
 *
 * Orchestrates the prompt-to-app copilot: probes LLM availability, turns a
 * natural-language brief into a validated JSON plan restricted to the
 * Buildiq MCP tool catalogue, predicts the manifest impact of that plan,
 * and executes an approved plan atomically through the exact same handler
 * classes the MCP surface uses (`BuildiqToolProvider::invokeTool()`) — no
 * duplicated builder logic (design.md Decision 1).
 *
 * LLM access rides Nextcloud's Task Processing API (`OCP\TaskProcessing`,
 * `TextToText` task type, NC 30+, design.md Decision 2). The interface is
 * resolved lazily through the DI container and guarded by
 * `interface_exists()` so this class loads cleanly on NC 28/29, where the
 * copilot is simply unavailable (503).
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
 * @spec openspec/specs/ai-copilot/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Kernel\Contracts\BuildiqToolProviderInterface;
use OCA\Buildiq\Kernel\Contracts\CopilotServiceInterface;
use OCA\Buildiq\Service\Copilot\AgentKnowledgeReader;
use OCA\Buildiq\Service\Copilot\CopilotDocumentReader;
use OCA\Buildiq\Service\Copilot\CopilotOptionalServices;
use OCA\Buildiq\Service\Copilot\CopilotPlanTools;
use OCA\Buildiq\Service\Copilot\CopilotPlanValidator;
use OCA\Buildiq\Service\Copilot\CopilotPromptBuilder;
use OCA\Buildiq\Service\Copilot\CopilotTextTask;
use OCA\Buildiq\Service\Copilot\ModelStep;
use OCA\Buildiq\Support\ApplicationStories;
use OCA\Buildiq\Support\ManifestEntryList;
use OCA\Buildiq\Support\ManifestPageShape;
use OCA\Buildiq\Support\ManifestRoute;
use OCA\Buildiq\Support\ManifestWidgetShape;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\WidgetSpec;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use OCA\Buildiq\Support\SlugSearch;

/**
 * Prompt-to-app copilot orchestrator (REQ-OBAIC-001 through REQ-OBAIC-007).
 *
 * @spec openspec/specs/ai-copilot/spec.md
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-002
 */
class CopilotService implements CopilotServiceInterface {

	private const REGISTER_SLUG = 'buildiq';

	private const APPLICATION_SCHEMA = 'built-app';

	private const APPLICATION_VERSION_SCHEMA = 'applicationVersion';

	private const AGENT_SCHEMA = 'buildAgent';

	/**
	 * Task type id for `OCP\TaskProcessing\TaskTypes\TextToText::ID`.
	 *
	 * Kept as a local string constant (rather than referencing the class
	 * directly at the top of the file) so this class stays loadable on
	 * NC 28/29, where the `OCP\TaskProcessing` namespace does not exist.
	 *
	 * @var string
	 */
	private const TEXT_TO_TEXT_TASK_TYPE_ID = 'core:text2text';

	/**
	 * Roles that grant write access to an Application (mirrors AbstractToolHandler).
	 *
	 * @var array<int, string>
	 */
	private const WRITE_ROLES = ['owners', 'editors'];

	/**
	 * Manifest-mutating tools whose predicted impact is tracked by
	 * {@see predictManifests()}.
	 *
	 * @var array<int, string>
	 */
	private const MANIFEST_MUTATING_TOOLS = ['buildiq.upsertPage', 'buildiq.addWidget', 'buildiq.upsertMenuItem'];

	/**
	 * Tools that write into one version of an app, and therefore take a
	 * `versionSlug` argument.
	 *
	 * @var array<int, string>
	 */
	private const VERSION_SCOPED_TOOLS = [
		'buildiq.upsertSchema',
		'buildiq.upsertPage',
		'buildiq.addWidget',
		'buildiq.upsertMenuItem',
	];

	/**
	 * Tools that require an existing-app RBAC check at execute time (every
	 * write tool except createApp, which creates its own app and grants the
	 * caller ownership instead).
	 *
	 * @var array<int, string>
	 */
	private const EXISTING_APP_WRITE_TOOLS = [
		'buildiq.upsertSchema',
		'buildiq.upsertPage',
		'buildiq.addWidget',
		'buildiq.upsertMenuItem',
		'buildiq.promoteVersion',
	];

	/**
	 * The model steps of the plan request in progress (REQ-BQAG-004).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $modelSteps = [];

	/**
	 * The text-to-text task seam shared with the builder assist.
	 *
	 * @var CopilotTextTask
	 */
	private readonly CopilotTextTask $textTask;

	/**
	 * Reads an agent's knowledge files into its plan prompt (REQ-BQAG-002).
	 *
	 * @var AgentKnowledgeReader
	 */
	private readonly AgentKnowledgeReader $knowledgeReader;

	/**
	 * Structural plan validator.
	 *
	 * @var CopilotPlanValidator
	 */
	private readonly CopilotPlanValidator $planValidator;

	/**
	 * System-prompt builder.
	 *
	 * @var CopilotPromptBuilder
	 */
	private readonly CopilotPromptBuilder $promptBuilder;

	/**
	 * Compensates a plan-created app on rollback.
	 *
	 * @var ApplicationDeletionService
	 */
	private readonly ApplicationDeletionService $appDeletionService;

	/**
	 * Persists the transparent AgentRun record for every agent-scoped turn.
	 *
	 * @var AgentRunLogger
	 */
	private readonly AgentRunLogger $agentRunLogger;

	/**
	 * Optional OR audit-trail writer for admin-bypass parity (L2).
	 *
	 * @var AuditTrailMapper|null
	 */
	private readonly ?AuditTrailMapper $auditTrailMapper;

	/**
	 * Reads a picked requirements document as the user; null when none is given.
	 *
	 * @var CopilotDocumentReader|null
	 */
	private readonly ?CopilotDocumentReader $documentReader;

	/**
	 * The knowledge files the plan request in progress puts in its prompt (REQ-BQAG-002).
	 *
	 * @var array<int, array{fileName: string, text: string}>
	 */
	private array $knowledge = [];

	/**
	 * The trace id the execute request in progress echoes back (REQ-BQAG-004).
	 *
	 * @var string|null
	 */
	private ?string $traceId = null;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container DI container, used to lazily resolve
	 *                                      `OCP\TaskProcessing\IManager` (NC
	 *                                      30+ only).
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 * @param ObjectServiceInterface $objectService OpenRegister object surface (reads only
	 *                                              — writes flow through
	 *                                              `invokeTool()`).
	 * @param IUserManager $userManager Resolves a uid string to an `IUser` for RBAC.
	 * @param IGroupManager $groupManager Group manager (admin bypass logging).
	 * @param PermissionResolver $permissionResolver Shared permission-grammar resolver.
	 * @param BuildiqToolProviderInterface $toolProvider MCP dispatcher — the
	 *                                          single execution path.
	 * @param CopilotPlanTools $plan The plan validator, prompt builder, app deletion service and agent run logger.
	 * @param CopilotOptionalServices|null $optional The audit-trail writer, text task, document reader and knowledge
	 *                                              reader; each is built or skipped when absent.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly PermissionResolver $permissionResolver,
		private readonly BuildiqToolProviderInterface $toolProvider,
		CopilotPlanTools $plan,
		?CopilotOptionalServices $optional=null,
	) {
		$this->planValidator      = $plan->planValidator;
		$this->promptBuilder      = $plan->promptBuilder;
		$this->appDeletionService = $plan->appDeletionService;
		$this->agentRunLogger     = $plan->agentRunLogger;
		$this->auditTrailMapper   = $optional?->auditTrailMapper;
		$this->documentReader     = $optional?->documentReader;
		$this->textTask           = ($optional->textTask ?? new CopilotTextTask(container: $container, logger: $logger));
		$this->knowledgeReader    = ($optional->knowledgeReader ?? new AgentKnowledgeReader(container: $container, logger: $logger));
	}//end __construct()

	/**
	 * Probe copilot availability.
	 *
	 * @return array{available: bool, reason?: string}
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	#[\Override]
	public function health(): array {
		if (interface_exists('OCP\\TaskProcessing\\IManager') === false) {
			return ['available' => false, 'reason' => 'unsupported_server'];
		}

		$manager = $this->resolveTaskProcessingManager();
		if ($manager === null) {
			return ['available' => false, 'reason' => 'unsupported_server'];
		}

		try {
			$taskTypes = $manager->getAvailableTaskTypes();
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq Copilot: getAvailableTaskTypes failed: ' . $e->getMessage());
			return ['available' => false, 'reason' => 'no_provider'];
		}

		if (is_array($taskTypes) === false || isset($taskTypes[self::TEXT_TO_TEXT_TASK_TYPE_ID]) === false) {
			return ['available' => false, 'reason' => 'no_provider'];
		}

		return ['available' => true];
	}//end health()

	/**
	 * Whether an agent's knowledge is searched for the passages that match a
	 * request rather than read whole under the budget (ai-agents-knowledge-and-run-trace T08).
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-ai-agents-knowledge-and-run-trace/specs/agent-knowledge-base/spec.md#requirement-a-maker-attaches-knowledge-files-to-an-agent-req-bqag-001
	 */
	#[\Override]
	public function knowledgeRetrieval(): bool {
		return $this->knowledgeReader->retrievalAvailable();
	}//end knowledgeRetrieval()

	/**
	 * Turn a natural-language brief into a validated plan. Performs zero
	 * builder writes (an agent-scoped rejected plan still writes exactly
	 * one `AgentRun` audit record — never an Application/ApplicationVersion/
	 * schema/manifest write).
	 *
	 * @param string $brief User's natural-language brief (1-2000 chars).
	 * @param string|null $appSlug Optional target app slug. Ignored (overridden by the resolved
	 *                             agent's `applicationSlug`) when `$agentId` is given — an agent's
	 *                             app scope is never taken from client input (agent-workspace
	 *                             design.md "scoped to the Application the agent belongs to").
	 * @param string $userId Acting user's UID.
	 * @param array{agentId?: string|null, versionSlug?: string|null, documentFileId?: int|null} $options Optional
	 *        `agentId` (an `Agent` id narrowing the effective tool allow-list and prefixing the agent's
	 *        instructions onto the system prompt, agent-workspace design.md Decision 1); `versionSlug`
	 *        (the version the caller is editing, named in the prompt and filled in on any step that
	 *        leaves `versionSlug` out, so a plan lands on the version the user is looking at rather
	 *        than on the tools' `development` default); `documentFileId` (a Files id of a requirements
	 *        document, read as the user; with one the typed brief may be empty).
	 *
	 * @return array{summary: string, stories: array<int, array<string, mixed>>, steps: array<int, array<string, mixed>>,
	 *               manifests: array<string, array{current: array, predicted: array}>,
	 *               document?: array{fileId: int, name: string}}
	 *
	 * @throws CopilotException On unavailability, invalid input, RBAC denial, an unknown agent, an unreadable document, or an unparsable/invalid plan.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-the-wizard-reads-a-document-from-files-req-bqch-005
	 */
	#[\Override]
	public function plan(
		string $brief,
		?string $appSlug,
		string $userId,
		array $options = [],
	): array {
		$documentFileId = $options['documentFileId'] ?? null;
		$this->assertAvailable();
		[$document, $promptBrief] = $this->prepareBrief(request: compact('brief', 'documentFileId', 'userId'));

		$agent = $this->planAgent(agentId: $options['agentId'] ?? null);
		$appSlug = $this->planAppSlug(agent: $agent, appSlug: $appSlug);

		$request = compact('appSlug', 'userId') + ['brief' => $promptBrief, 'userBrief' => $brief, 'versionSlug' => ($options['versionSlug'] ?? null)];

		return $this->runPlan(request: $request, held: ['agent' => $agent, 'document' => $document]);
	}//end plan()

	/**
	 * The agent a plan is made for, or null for the bare copilot.
	 *
	 * @param string|null $agentId The `Agent` id, when the plan is agent-scoped.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @throws CopilotException On an unknown agent.
	 */
	private function planAgent(?string $agentId): ?array {
		if ($agentId === null || $agentId === '') {
			return null;
		}

		return $this->requireAgent(agentId: $agentId);
	}//end planAgent()

	/**
	 * The app a plan targets: the agent's own app when there is an agent, else the one asked for.
	 *
	 * @param array<string, mixed>|null $agent   The resolved agent, or null.
	 * @param string|null               $appSlug The app asked for.
	 *
	 * @return string|null
	 */
	private function planAppSlug(?array $agent, ?string $appSlug): ?string {
		if ($agent === null) {
			return $appSlug;
		}

		return (string)($agent['applicationSlug'] ?? '');
	}//end planAppSlug()

	/**
	 * Plan within the agent's scope, log a rejection on the agent's history and remember the trace for the run.
	 *
	 * @param array<string, mixed> $request The prompt `brief`, `appSlug`, `userId`, `versionSlug` and the user's own `userBrief`.
	 * @param array<string, mixed> $held    The resolved `agent` (or null) and the `document` read (or null).
	 *
	 * @return array<string, mixed> The plan result.
	 *
	 * @throws CopilotException On an unparsable or invalid plan.
	 */
	private function runPlan(array $request, array $held): array {
		$agent = $held['agent'];
		$this->modelSteps = $this->knowledge = [];
		try {
			$result = $this->planWithinContext(request: $request, agent: $agent);
			$result = $this->withDocument(result: $result, document: $held['document']);
		} catch (CopilotException $e) {
			$this->logRejectedPlan(agent: $agent, rejected: ['userId' => $request['userId'], 'brief' => $request['userBrief']]);
			throw $e;
		}//end try

		// REQ-BQAG-004: the steps wait for the run under an id the client echoes back.
		if ($agent !== null) {
			$result['traceId'] = $this->agentRunLogger->rememberTrace(agent: $agent, userId: $request['userId'], trace: $this->currentTrace());
		}

		return $result;
	}//end runPlan()

	/**
	 * Write the one `AgentRun` audit record of an agent-scoped plan that was
	 * rejected; the bare copilot path logs nothing.
	 *
	 * @param array<string, mixed>|null           $agent    The resolved `Agent` record, or null.
	 * @param array{userId: string, brief: string} $rejected Acting user's UID and the user's brief.
	 *
	 * @return void
	 */
	private function logRejectedPlan(?array $agent, array $rejected): void {
		if ($agent === null) {
			return;
		}

		$this->agentRunLogger->log(
			agent: $agent,
			userId: $rejected['userId'],
			run: ['prompt' => $rejected['brief'], 'plan' => [], 'toolCalls' => [], 'outcome' => 'plan-rejected', 'trace' => $this->currentTrace()]
		);
	}//end logRejectedPlan()

	/**
	 * Read the picked requirements document as the user (when one is given),
	 * check the brief against it and build the brief the prompt carries.
	 *
	 * @param array{brief: string, documentFileId: int|null, userId: string} $request Brief, optional Files id, acting UID.
	 *
	 * @return array{0: array<string, mixed>|null, 1: string} The document (or null) and the prompt brief.
	 *
	 * @throws CopilotException On an unreadable document or an invalid brief.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-the-wizard-reads-a-document-from-files-req-bqch-005
	 */
	private function prepareBrief(array $request): array {
		$brief = (string)$request['brief'];
		$document = null;
		if ($request['documentFileId'] !== null) {
			$document = $this->readDocument(fileId: (int)$request['documentFileId'], userId: (string)$request['userId']);
		}

		// A document can carry the request on its own, so next to one an empty brief is fine.
		$this->assertValidBrief(brief: $brief, minimumLength: (int)($document === null));

		return [$document, $this->briefWithDocument(brief: $brief, document: $document)];
	}//end prepareBrief()

	/**
	 * Name the document a plan was made from on the plan result.
	 *
	 * @param array<string, mixed>      $result   The plan result.
	 * @param array<string, mixed>|null $document The document read, or null.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-the-wizard-reads-a-document-from-files-req-bqch-005
	 */
	private function withDocument(array $result, ?array $document): array {
		if ($document !== null) {
			$result['document'] = ['fileId' => $document['fileId'], 'name' => $document['name']];
		}

		return $result;
	}//end withDocument()

	/**
	 * Resolve a virtual app by slug and require the caller to be one of its
	 * owners or editors, with the same check and admin-bypass audit the plan
	 * runs. The builder assist calls this before it schedules any text task.
	 *
	 * @param string $appSlug Target app slug.
	 * @param string $userId  Acting user's UID.
	 *
	 * @return array<string, mixed> The Application record.
	 *
	 * @throws CopilotException (404 not_found, 422 unsupported_target, 403 forbidden).
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
	 */
	public function requireWritableApp(string $appSlug, string $userId): array {
		$app = $this->requireExistingVirtualApp(appSlug: $appSlug);
		$this->assertWriteRoleOnApp(app: $app, userId: $userId);

		return $app;
	}//end requireWritableApp()

	/**
	 * The model steps of the plan request just made, as a run keeps them.
	 *
	 * @return array{modelSteps: array<int, array<string, mixed>>, knowledgeUsed: array<int, string>, durationMs: int}
	 *
	 * @spec openspec/changes/archive/2026-11-20-ai-agents-knowledge-and-run-trace/specs/agent-workspace/spec.md#requirement-a-run-keeps-its-model-steps-req-bqag-004
	 */
	private function currentTrace(): array {
		return [
			'modelSteps' => $this->modelSteps,
			'knowledgeUsed' => array_column($this->knowledge, 'fileName'),
			'durationMs' => array_sum(array_column($this->modelSteps, 'durationMs')),
		];
	}//end currentTrace()

	/**
	 * Core plan logic, wrapped by {@see plan()} so an agent-scoped failure
	 * can be logged exactly once regardless of which validation layer rejects it.
	 *
	 * @param array{brief: string, appSlug: string|null, userId: string, versionSlug: string|null} $request The brief, the resolved
	 *                             target app slug (already
	 *                             overridden from the agent when `$agent` is non-null), the acting user's UID and the version being edited.
	 * @param array<string, mixed>|null $agent The resolved `Agent` record, or null for the bare copilot path.
	 *
	 * @return array{summary: string, stories: array<int, array<string, mixed>>, steps: array<int, array<string, mixed>>,
	 *               manifests: array<string, array{current: array, predicted: array}>}
	 *
	 * @throws CopilotException On RBAC denial or an unparsable/invalid/over-cap plan.
	 */
	private function planWithinContext(array $request, ?array $agent): array {
		['brief' => $brief, 'appSlug' => $appSlug, 'userId' => $userId, 'versionSlug' => $versionSlug] = $request;
		$targetContext = null;
		if ($appSlug !== null && $appSlug !== '') {
			$app = $this->requireExistingVirtualApp(appSlug: $appSlug);
			$this->assertWriteRoleOnApp(app: $app, userId: $userId);
			$targetContext = [
				'appSlug' => $appSlug,
				'versionSlug' => ($versionSlug ?? ''),
				'manifestSummary' => $this->summariseManifest(manifest: (array)($app['manifest'] ?? [])),
			];
		}

		// REQ-BQAG-002: the agent's knowledge is read only after the caller's role on its app is confirmed above.
		[$effectiveDescriptors, $instructionsPrefix] = $this->agentScope(agent: $agent, brief: $brief);

		$plan = $this->requestPlanFromLlm(
			brief: $brief,
			appSlug: $appSlug,
			userId: $userId,
			promptContext: [
				'targetContext' => $targetContext,
				'toolDescriptors' => $effectiveDescriptors,
				'instructionsPrefix' => $instructionsPrefix,
			]
		);

		$plan = $this->applyTargetVersion(plan: $plan, versionSlug: $versionSlug);
		$plan = $this->normalisePlan(plan: $plan);

		$this->assertPlanValid(plan: $plan, toolDescriptors: $effectiveDescriptors);
		if ($agent !== null) {
			$this->assertWithinMaxActionsPerRun(agent: $agent, plan: $plan);
		}

		$plan = $this->attachStoriesToCreateApp(plan: $plan);
		$manifests = $this->predictManifests(plan: $plan, appSlug: $appSlug);

		return [
			'summary' => (string)($plan['summary'] ?? ''),
			'stories' => array_values((array)($plan['stories'] ?? [])),
			'steps' => (array)($plan['steps'] ?? []),
			'manifests' => $manifests,
		];
	}//end planWithinContext()

	/**
	 * The tool descriptors and instructions prefix a plan request runs with: every
	 * tool and no prefix for the bare copilot; for an agent its enabled tools and
	 * its instructions, and its knowledge passages matching the brief (T08, with
	 * OpenRegister's vector facade) are loaded.
	 *
	 * @param array<string, mixed>|null $agent The resolved `Agent` record, or null.
	 * @param string                    $brief The user's brief.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: string|null}
	 */
	private function agentScope(?array $agent, string $brief): array {
		$descriptors = $this->toolProvider->getToolDescriptors();
		if ($agent === null) {
			return [$descriptors, null];
		}

		$this->knowledge = $this->knowledgeReader->read(agent: $agent, query: $brief);

		return [
			$this->narrowDescriptors(descriptors: $descriptors, enabledTools: (array)($agent['enabledTools'] ?? [])),
			(string)($agent['instructions'] ?? ''),
		];
	}//end agentScope()

	/**
	 * Refuse a plan the validator finds violations in, naming the first.
	 *
	 * @param array<string, mixed>             $plan            The normalised plan.
	 * @param array<int, array<string, mixed>> $toolDescriptors The tools the plan may use.
	 *
	 * @return void
	 *
	 * @throws CopilotException With `plan_invalid` (422) and every violation.
	 */
	private function assertPlanValid(array $plan, array $toolDescriptors): void {
		$violations = $this->planValidator->validate(plan: $plan, toolDescriptors: $toolDescriptors);
		if ($violations === []) {
			return;
		}

		throw new CopilotException(
			errorCode: 'plan_invalid',
			message: (string)($violations[0]['message'] ?? 'The generated plan is invalid.'),
			httpStatus: 422,
			context: ['violations' => $violations]
		);
	}//end assertPlanValid()

	/**
	 * Give the plan's `buildiq.createApp` step the plan's stories, with each
	 * `servedBy` index named as the schema or page it points at, so the created
	 * Application keeps them. A plan without stories or without a createApp
	 * step is returned as it came.
	 *
	 * @param array<string, mixed> $plan The validated plan.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ApplicationStories is a pure conversion with no collaborators.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-the-created-app-keeps-its-stories-req-bqch-007
	 */
	private function attachStoriesToCreateApp(array $plan): array {
		$stories = (array)($plan['stories'] ?? []);
		if ($stories === []) {
			return $plan;
		}

		$steps = array_values((array)($plan['steps'] ?? []));
		foreach ($steps as $index => $step) {
			if (is_array($step) === true && ($step['tool'] ?? '') === 'buildiq.createApp') {
				$steps[$index]['arguments'] = (array)($step['arguments'] ?? []);
				$steps[$index]['arguments']['stories'] = ApplicationStories::fromPlan(stories: array_values($stories), steps: $steps);
				$plan['steps'] = $steps;
				return $plan;
			}
		}

		return $plan;
	}//end attachStoriesToCreateApp()

	/**
	 * Discard a reviewed proposal without executing it — still writes a transparent
	 * `AgentRun` record (agent-workspace spec "A discarded proposal is still logged").
	 * Only meaningful for the agent-scoped chat surface: the bare copilot panel
	 * never calls this (D3 — omitted agent props, zero behavioural change).
	 *
	 * @param string $agentId The `Agent` id this turn belongs to.
	 * @param string $userId Acting user's UID.
	 * @param array{prompt?: string, plan?: array<string, mixed>, traceId?: string|null} $turn The turn: the user's
	 *        natural-language `prompt`, the reviewed-and-discarded `plan` `{summary, steps[]}`, and the `traceId`
	 *        the plan returned, so the run keeps its model steps (REQ-BQAG-004).
	 *
	 * @return array<string, mixed> The persisted `AgentRun` record.
	 *
	 * @throws CopilotException On an unknown agent or RBAC denial.
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	#[\Override]
	public function discard(string $agentId, string $userId, array $turn): array {
		$agent = $this->requireAgent(agentId: $agentId);
		$appSlug = (string)($agent['applicationSlug'] ?? '');
		if ($appSlug !== '') {
			$app = $this->requireExistingVirtualApp(appSlug: $appSlug);
			$this->assertWriteRoleOnApp(app: $app, userId: $userId);
		}

		return $this->agentRunLogger->log(agent: $agent, userId: $userId, run: $this->discardedRun(turn: $turn));
	}//end discard()

	/**
	 * The run-history entry of a discarded plan.
	 *
	 * @param array<string, mixed> $turn The discarded turn: `prompt`, `plan` and `traceId`.
	 *
	 * @return array<string, mixed>
	 */
	private function discardedRun(array $turn): array {
		return [
			'prompt' => (string)($turn['prompt'] ?? ''),
			'plan' => (array)($turn['plan'] ?? []),
			'toolCalls' => [],
			'outcome' => 'discarded',
			'traceId' => $turn['traceId'] ?? null,
		];
	}//end discardedRun()

	/**
	 * Fill in the version the caller is editing on every step that left
	 * `versionSlug` out.
	 *
	 * The builder tools default an absent `versionSlug` to `development`, which
	 * is the right default for a misfired tool call and the wrong one for a
	 * person editing `production` in the page designer: the plan applies, the
	 * designer reloads, and nothing they can see has changed. Naming the
	 * version in the prompt is not enough on its own, because a model that
	 * omits the argument would silently fall back to that default.
	 *
	 * @param array<string, mixed> $plan Decoded plan `{summary, steps[]}`.
	 * @param string|null $versionSlug The version the caller is editing, or null.
	 *
	 * @return array<string, mixed> The plan, with every step's target version settled.
	 */
	private function applyTargetVersion(array $plan, ?string $versionSlug): array {
		if ($versionSlug === null || $versionSlug === '') {
			return $plan;
		}

		$steps = (array)($plan['steps'] ?? []);
		foreach ($steps as $index => $step) {
			$tool = (string)($step['tool'] ?? '');
			if (in_array(needle: $tool, haystack: self::VERSION_SCOPED_TOOLS, strict: true) === true) {
				$steps[$index]['arguments'] = self::withDefaultVersion(args: (array)($step['arguments'] ?? []), versionSlug: $versionSlug);
			}
		}

		$plan['steps'] = $steps;

		return $plan;
	}//end applyTargetVersion()

	/**
	 * Bring every step's arguments into the shape the handlers accept, before
	 * the plan is validated, predicted, reviewed or executed.
	 *
	 * Two things a reasonable model writes were accepted at review and then
	 * refused or ignored at execute, which is the worst possible order:
	 *
	 *  - a page's `route` written as a bare id (`tools`), where the manifest
	 *    wants a path. That is rooted here;
	 *  - a page's `config.register` / `config.schema` (and a widget's, one
	 *    level in) written as the short names the model asked `upsertSchema`
	 *    for. `upsertSchema` namespaces what it creates, nothing rewrote the
	 *    page, and the app came out with every list page empty.
	 *
	 * Normalising here rather than rejecting is the deliberate choice: the
	 * review screen then shows the routes and bindings that will actually be
	 * stored, so what the reader approves is what they get. What a model
	 * cannot be normalised out of — a route naming a scheme or a host — stays
	 * refused by the handler's own guard.
	 *
	 * A MENU ITEM's route is deliberately not touched: it names a route rather
	 * than a path, the runtime names every route after its page id, and
	 * `UpsertMenuItemHandler` now accepts both spellings. Rooting it was the
	 * original refusal's mistake repeated one layer up.
	 *
	 * @param array<string, mixed> $plan Decoded plan `{summary, steps[]}`.
	 *
	 * @return array<string, mixed> The plan, with every step's arguments settled.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-an-approved-plan-executes-atomically-through-the-mcp-handler-layer
	 */
	private function normalisePlan(array $plan): array {
		$steps = (array)($plan['steps'] ?? []);
		$authoredSchemas = $this->authoredSchemaSlugs(steps: $steps);
		$dataRegisters = $this->dataRegistersByApp(steps: $steps);

		foreach ($steps as $index => $step) {
			if (is_array($step) === false) {
				continue;
			}

			$args = ($step['arguments'] ?? []);
			if (is_array($args) === false) {
				continue;
			}

			$steps[$index]['arguments'] = $this->normaliseStepArguments(
				step: ['tool' => (string)($step['tool'] ?? ''), 'args' => $args],
				plan: ['authoredSchemas' => $authoredSchemas, 'dataRegisters' => $dataRegisters]
			);
		}

		$plan['steps'] = $steps;

		return $plan;
	}//end normalisePlan()

	/**
	 * The register slugs each existing target app binds in `dataRegisters`,
	 * keyed by app slug.
	 *
	 * A page or widget on one of those registers reads shared data somebody
	 * else owns, so the data binding must leave its register and schema alone
	 * (REQ-BQDB-004). An app this plan creates binds none yet, so it is not
	 * looked up.
	 *
	 * @param array<int, mixed> $steps The plan's steps.
	 *
	 * @return array<string, array<int, string>>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestDataBinding is a pure rule
	 * with no collaborators and no state.
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generated-pages-keep-the-database-register-req-bqdb-004
	 */
	private function dataRegistersByApp(array $steps): array {
		$created = $this->collectCreatedAppSlugs(steps: $steps);
		$byApp = [];
		foreach ($steps as $step) {
			$appSlug = self::bindingStepAppSlug(step: $step);
			if ($appSlug === '' || isset($byApp[$appSlug]) === true || isset($created[$appSlug]) === true) {
				continue;
			}

			$app = $this->resolveApplicationBySlug(appSlug: $appSlug);
			$byApp[$appSlug] = ManifestDataBinding::dataRegisterSlugs(bindings: ($app['dataRegisters'] ?? []));
		}

		return $byApp;
	}//end dataRegistersByApp()

	/**
	 * The app slug of a step whose config the data binding rewrites, or ''.
	 *
	 * @param mixed $step One plan step.
	 *
	 * @return string
	 */
	private static function bindingStepAppSlug(mixed $step): string {
		if (is_array($step) === false || in_array((string)($step['tool'] ?? ''), ['buildiq.upsertPage', 'buildiq.addWidget'], true) === false) {
			return '';
		}

		$args = ($step['arguments'] ?? null);
		if (is_array($args) === false) {
			return '';
		}

		return (string)($args['appSlug'] ?? '');
	}//end bindingStepAppSlug()

	/**
	 * The short schema slugs this plan authors, keyed by `appSlug@versionSlug`,
	 * each carrying the property names that schema declares required.
	 *
	 * Only what the plan itself says, so nothing here is a guess about what
	 * already exists on the instance.
	 *
	 * @param array<int, mixed> $steps The plan's steps.
	 *
	 * @return array<string, array<string, array{required: array<int, string>}>>
	 */
	private function authoredSchemaSlugs(array $steps): array {
		$slugs = [];
		foreach ($steps as $step) {
			if (is_array($step) === false || (string)($step['tool'] ?? '') !== 'buildiq.upsertSchema') {
				continue;
			}

			$args = (array)($step['arguments'] ?? []);
			$slug = strtolower(trim((string)($args['slug'] ?? '')));
			$appSlug = (string)($args['appSlug'] ?? '');
			if ($slug === '' || $appSlug === '') {
				continue;
			}

			$slugs[$appSlug . '@' . self::versionSlugOf(args: $args)][$slug] = ['required' => self::requiredNames(args: $args)];
		}

		return $slugs;
	}//end authoredSchemaSlugs()

	/**
	 * The property names an `upsertSchema` step declares required.
	 *
	 * @param array<string, mixed> $args The step's arguments.
	 *
	 * @return array<int, string>
	 */
	private static function requiredNames(array $args): array {
		$names = [];
		foreach ((array)($args['required'] ?? []) as $name) {
			if (is_string($name) === true && trim($name) !== '') {
				$names[] = trim($name);
			}
		}

		return $names;
	}//end requiredNames()

	/**
	 * The version a step's write will land on.
	 *
	 * @param array<string, mixed> $args The step's arguments.
	 *
	 * @return string
	 */
	private static function targetVersionSlug(array $args): string {
		// An absent versionSlug lands on `development` in every handler, so the
		// binding has to name the same version the write will land on.
		$versionSlug = (string)($args['versionSlug'] ?? 'development');
		if ($versionSlug === '') {
			return 'development';
		}

		return $versionSlug;
	}//end targetVersionSlug()

	/**
	 * Turn a `submitHandler` that names one of the plan's own schemas into the
	 * page's data binding.
	 *
	 * A form page must name exactly one place to post to. The model wrote
	 * `"submitHandler": "loan"` on the live plan of 2026-09-18, and `loan` is
	 * the schema it had just asked `upsertSchema` for, not a handler anyone
	 * registered. The rendered page said so and posted nothing:
	 * `CnFormPage: handler "loan" not registered`.
	 *
	 * Naming the schema on the page instead lets
	 * {@see FormPageConfig::normalise()} point the form at the
	 * collection it belongs to, which is what it already does for a form that
	 * named no destination at all. Proven on the deployed instance: the same
	 * page with its schema named posted 201 Created and the record appeared on
	 * the app's own Loans page.
	 *
	 * Nothing happens unless the value matches a schema THIS PLAN creates, so
	 * a genuine registered handler is never touched.
	 *
	 * @param array<string, mixed> $config The form page's config block.
	 * @param array<string, array{required: array<int, string>}> $authored Short schema slugs this plan authors for this version.
	 *
	 * @return array<string, mixed>
	 */
	private function resolveSubmitHandler(array $config, array $authored): array {
		$handler = $config['submitHandler'] ?? null;
		if (is_string($handler) === false || trim($handler) === '') {
			return $config;
		}

		if (isset($authored[strtolower(trim($handler))]) === false) {
			return $config;
		}

		$schema = ($config['schema'] ?? null);
		if (is_string($schema) === true && trim($schema) !== '') {
			// The page already says which collection it belongs to, so the
			// handler name adds nothing but the error the reader saw.
			unset($config['submitHandler']);
			return $config;
		}

		$config['schema'] = trim($handler);
		unset($config['submitHandler']);

		return $config;
	}//end resolveSubmitHandler()

	/**
	 * Mark a form's fields required where the schema this plan authored says
	 * they are.
	 *
	 * The two halves were written by different steps and never compared.
	 * `upsertSchema` carries `required: ["member", "dueDate"]`, `upsertPage`
	 * carries `fields[]`, and nothing carried the first into the second. The
	 * form therefore rendered every field as optional, with no asterisk and no
	 * client-side check, and OpenRegister rejected the submit with a 400 naming
	 * a field the user was never told about. Measured on the live instance on
	 * 2026-09-19 while filming the demo.
	 *
	 * A field whose `validation.required` the plan already set is left alone,
	 * in either direction: the model saying `false` is a decision, not an
	 * omission. Only the absent key is filled in.
	 *
	 * @param array<string, mixed> $config The form page's config block.
	 * @param array<string, array{required: array<int, string>}> $authored Short schema slugs this plan authors for this version.
	 *
	 * @return array<string, mixed>
	 */
	private static function withRequiredFields(array $config, array $authored): array {
		$slug = strtolower(trim((string)($config['schema'] ?? '')));
		$fields = ($config['fields'] ?? null);
		if (is_array($fields) === false) {
			return $config;
		}

		$required = (array)($authored[$slug]['required'] ?? []);
		if ($required === []) {
			return $config;
		}

		foreach ($fields as $index => $field) {
			$validation = self::requiredValidation(field: $field, required: $required);
			if ($validation !== null) {
				$fields[$index]['validation'] = $validation;
			}
		}

		$config['fields'] = $fields;

		return $config;
	}//end withRequiredFields()

	/**
	 * One field's validation block with `required` filled in, or null when
	 * this field is not one the schema requires or already states its own.
	 *
	 * @param mixed $field One `fields[]` entry.
	 * @param array<int, string> $required Property names the schema requires.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function requiredValidation(mixed $field, array $required): ?array {
		if (is_array($field) === false || in_array((string)($field['key'] ?? ''), $required, true) === false) {
			return null;
		}

		$validation = ($field['validation'] ?? []);
		if (is_array($validation) === false || array_key_exists('required', $validation) === true) {
			return null;
		}

		$validation['required'] = true;

		return $validation;
	}//end requiredValidation()

	/**
	 * Normalise one step's arguments. Split out of {@see normalisePlan()} to
	 * keep both within the project's PHPMD complexity thresholds.
	 *
	 * @param array{tool: string, args: array<string, mixed>} $step The step's tool id and arguments.
	 * @param array<string, array<string, mixed>> $plan `authoredSchemas`: short schema slugs this plan authors, keyed
	 *                                                  `appSlug@versionSlug`; `dataRegisters`: register slugs each
	 *                                                  target app binds, keyed by app slug.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute and
	 * ManifestDataBinding are pure rules with no collaborators and no state.
	 */
	private function normaliseStepArguments(array $step, array $plan): array {
		$args = self::withRootedPageRoute(tool: $step['tool'], args: $step['args']);

		$bindKey = $this->bindKeyOf(tool: $step['tool']);
		$config = ($args[$bindKey] ?? null);
		if ($bindKey === '' || is_array($config) === false) {
			return $args;
		}

		$appSlug = (string)($args['appSlug'] ?? '');
		$versionSlug = self::targetVersionSlug(args: $args);

		$config = $this->withFormConfig(config: $config, source: ['args' => $args, 'plan' => $plan]);
		$registers = ($plan['dataRegisters'][$appSlug] ?? []);
		$args[$bindKey] = ManifestDataBinding::bindBlock(config: $config, appSlug: $appSlug, versionSlug: $versionSlug, dataRegisters: $registers);

		return $args;
	}//end normaliseStepArguments()

	/**
	 * The step argument that carries a manifest config block, or '' when the tool has none.
	 *
	 * @param string $tool The step's tool id.
	 *
	 * @return string
	 */
	private function bindKeyOf(string $tool): string {
		return match ($tool) {
			'buildiq.upsertPage' => 'config',
			'buildiq.addWidget' => 'widgetConfig',
			default => '',
		};
	}//end bindKeyOf()

	/**
	 * A form step's config with its submit handler resolved and its required fields set; any other step's config is returned as it is.
	 *
	 * @param array<string, mixed> $config The page or widget config.
	 * @param array<string, mixed> $source The step's `args` and the `plan` (its `authoredSchemas` are read).
	 *
	 * @return array<string, mixed>
	 */
	private function withFormConfig(array $config, array $source): array {
		$args = $source['args'];
		if ((string)($args['type'] ?? '') !== 'form') {
			return $config;
		}

		$key = (string)($args['appSlug'] ?? '') . '@' . self::targetVersionSlug(args: $args);

		return $this->formConfig(config: $config, authored: (array)($source['plan']['authoredSchemas'][$key] ?? []));
	}//end withFormConfig()

	/**
	 * A form page's config with its submit handler resolved and its required fields set.
	 *
	 * @param array<string, mixed> $config   The page or widget config.
	 * @param array<string, mixed> $authored The schemas the plan authors for this version.
	 *
	 * @return array<string, mixed>
	 */
	private function formConfig(array $config, array $authored): array {
		$config = $this->resolveSubmitHandler(config: $config, authored: $authored);

		return self::withRequiredFields(config: $config, authored: $authored);
	}//end formConfig()

	/**
	 * Root a PAGE step's route, and leave every other step's alone.
	 *
	 * Only a page's route is a path. A menu item's route names a route, and the
	 * runtime names routes after page ids, so rooting one would break exactly
	 * the entries that were right: `borrow-tool` is a page id and resolves,
	 * `/borrow-tool` is a path that page does not have.
	 *
	 * @param string $tool The step's tool id.
	 * @param array<string, mixed> $args The step's arguments.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute is a pure rule with
	 * no collaborators and no state.
	 */
	private static function withRootedPageRoute(string $tool, array $args): array {
		if ($tool !== 'buildiq.upsertPage' || is_string(($args['route'] ?? null)) === false) {
			return $args;
		}

		$args['route'] = ManifestRoute::normalise(route: $args['route']);

		return $args;
	}//end withRootedPageRoute()

	/**
	 * Predict the manifest impact of a plan without writing anything.
	 *
	 * Applies every manifest-mutating step (upsertPage, addWidget,
	 * upsertMenuItem) to an in-memory copy of each touched version's
	 * manifest and enforces the manifest caps on the predicted result.
	 *
	 * @param array<string, mixed> $plan Decoded plan `{summary, steps[]}`.
	 * @param string|null $appSlug Optional top-level target app slug (steps may override via `appSlug`).
	 *
	 * @return array<string, array{current: array<string, mixed>, predicted: array<string, mixed>}>
	 *
	 * @throws CopilotException (422 plan_invalid) When a predicted manifest exceeds a cap.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	public function predictManifests(array $plan, ?string $appSlug): array {
		$steps = (array)($plan['steps'] ?? []);
		$createdAppSlugs = $this->collectCreatedAppSlugs(steps: $steps);
		$manifests = [];

		foreach ($steps as $step) {
			$tool = (string)($step['tool'] ?? '');
			if (in_array(needle: $tool, haystack: self::MANIFEST_MUTATING_TOOLS, strict: true) === false) {
				continue;
			}

			$args = (array)($step['arguments'] ?? []);
			$targetSlug = (string)($args['appSlug'] ?? ($appSlug ?? ''));
			$versionSlug = (string)($args['versionSlug'] ?? 'development');
			$key = $targetSlug . '@' . $versionSlug;

			if (isset($manifests[$key]) === false) {
				$baseline = $this->loadBaselineManifest(
					appSlug: self::slugUnlessCreated(slug: $targetSlug, createdAppSlugs: $createdAppSlugs),
					versionSlug: $versionSlug
				);
				$manifests[$key] = ['current' => $baseline, 'predicted' => $baseline];
			}

			$predicted = $this->applyStepToManifest(step: $step, manifest: $manifests[$key]['predicted']);

			$this->assertWithinManifestCaps(manifest: $predicted, pageId: (string)($args['pageId'] ?? ''));
			$manifests[$key]['predicted'] = $predicted;
		}//end foreach

		return $manifests;
	}//end predictManifests()

	/**
	 * Execute an approved plan atomically through the MCP handler layer.
	 *
	 * Re-validates the plan (the server never trusts the client's review),
	 * snapshots every touched version's manifest, dispatches each step in
	 * order (createApp first, promoteVersion last) through
	 * `BuildiqToolProvider::invokeTool()`, and on any step failure rolls
	 * every snapshot back and deletes a plan-created application. When
	 * `$agentId` is given, the resolved agent's tool allow-list is
	 * re-applied to the revalidation and a transparent `AgentRun` record is
	 * persisted regardless of outcome (agent-workspace design.md Decision 2).
	 *
	 * @param array<string, mixed> $plan The reviewed plan `{summary, steps[]}`, echoed back verbatim.
	 * @param string $userId Acting user's UID.
	 * @param array{agentId?: string|null, prompt?: string, traceId?: string|null} $options Optional: the `Agent` id
	 *        this plan was planned with (re-resolved server-side, never trusted beyond the id), the original user
	 *        `prompt` echoed into the `AgentRun` record (ignored without an agent), and the `traceId` the plan
	 *        returned, so the run keeps its model steps (REQ-BQAG-004).
	 *
	 * @return array{results: array<int, array<string, mixed>>}
	 *
	 * @throws CopilotException On revalidation failure, an unknown agent, RBAC denial, or a mid-plan step failure.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
	 */
	#[\Override]
	public function execute(array $plan, string $userId, array $options = []): array {
		// The server never trusts the client's review, so it re-normalises for
		// the same reason it re-validates: a plan posted straight at this
		// endpoint gets the routes and data bindings the review screen showed.
		$plan = $this->normalisePlan(plan: $plan);
		$agentId = $options['agentId'] ?? null;
		$prompt = (string)($options['prompt'] ?? '');
		$this->traceId = $options['traceId'] ?? null;

		$agent = $this->resolveAgentForExecute(
			turn: ['plan' => $plan, 'userId' => $userId, 'prompt' => $prompt],
			agentId: $agentId
		);

		$checked = $this->checkedSteps(plan: $plan, userId: $userId);

		return $this->dispatchOrderedSteps(
			ordered: $checked['ordered'],
			turn: ['snapshots' => $checked['snapshots'], 'agent' => $agent, 'userId' => $userId, 'prompt' => $prompt, 'plan' => $plan]
		);
	}//end execute()

	/**
	 * Check a plan's manifest caps and RBAC, snapshot what it will touch and order its steps.
	 *
	 * @param array<string, mixed> $plan   The reviewed plan.
	 * @param string               $userId Acting user's UID.
	 *
	 * @return array{snapshots: array<int, array<string, mixed>>, ordered: array<int, array<string, mixed>>}
	 *
	 * @throws CopilotException On a cap or RBAC violation.
	 */
	private function checkedSteps(array $plan, string $userId): array {
		$steps = (array)($plan['steps'] ?? []);

		// Re-run predictManifests() for its manifest-cap check (design.md
		// Decision 4 step 1: "re-runs validation layers 2-3").
		$this->predictManifests(plan: $plan, appSlug: null);

		$createdAppSlugs = $this->collectCreatedAppSlugs(steps: $steps);
		$this->assertExecuteRbac(steps: $steps, userId: $userId);

		return [
			'snapshots' => $this->snapshotTouchedVersions(steps: $steps, createdAppSlugs: $createdAppSlugs),
			'ordered' => $this->orderSteps(steps: $steps),
		];
	}//end checkedSteps()

	/**
	 * Resolve+revalidate the optional agent scope for an execute() call
	 * (narrowed allow-list re-check, `maxActionsPerRun` re-check), logging a
	 * `plan-rejected` AgentRun on any rejection before rethrowing. Split out
	 * of {@see execute()} to keep its own complexity within the project's
	 * PHPMD thresholds.
	 *
	 * @param array<string, mixed> $turn The turn: the reviewed `plan` `{summary, steps[]}`, the acting `userId`
	 *                                  and the original user `prompt` (for the AgentRun log).
	 * @param string|null $agentId Optional `Agent` id this plan was planned with.
	 *
	 * @return array<string, mixed>|null The resolved `Agent` record, or null for the bare copilot path.
	 *
	 * @throws CopilotException On an unknown agent or a revalidation failure.
	 */
	private function resolveAgentForExecute(array $turn, ?string $agentId): ?array {
		$agent = null;
		if ($agentId !== null && $agentId !== '') {
			$agent = $this->requireAgent(agentId: $agentId);
		}

		try {
			$this->assertPlanValidFor(plan: $turn['plan'], agent: $agent);
		} catch (CopilotException $e) {
			$this->logRejectedExecutePlan(turn: $turn, agent: $agent);
			throw $e;
		}

		return $agent;
	}//end resolveAgentForExecute()

	/**
	 * Dispatch every ordered step through `invokeTool()`, collecting results
	 * + tool calls, and on any failure roll back every snapshot. When
	 * `$agent` is non-null, persists the transparent `AgentRun` record
	 * (outcome `applied` or `rolled-back`). Split out of {@see execute()} to
	 * keep its own complexity within the project's PHPMD thresholds.
	 *
	 * @param array<int, array<string, mixed>> $ordered Plan steps in dispatch order.
	 * @param array<string, mixed>             $turn    The turn: `snapshots` to restore on failure, the resolved
	 *                                                  `agent` (null for the bare copilot path), the acting
	 *                                                  `userId`, and the `prompt` and `plan` for the AgentRun log.
	 *
	 * @return array{results: array<int, array<string, mixed>>}
	 *
	 * @throws CopilotException On a mid-plan step failure.
	 */
	private function dispatchOrderedSteps(array $ordered, array $turn): array {
		$dispatch = ['results' => [], 'toolCalls' => [], 'createdAppUuid' => null, 'createdAppSlug' => null];

		try {
			foreach ($ordered as $index => $step) {
				$call = $this->invokeStep(step: $step);
				$dispatch['toolCalls'][] = $call;

				if (($call['result']['isError'] ?? false) === true) {
					throw new CopilotException(
						errorCode: 'execution_failed',
						message: (string)($call['result']['message'] ?? 'A plan step failed.'),
						httpStatus: 422,
						stepIndex: $index,
						context: ['step' => $step, 'handler' => $call['result']]
					);
				}

				$dispatch = self::withStepResult(dispatch: $dispatch, call: $call);
			}//end foreach

			$this->logAgentRun(turn: $turn + ['toolCalls' => $dispatch['toolCalls']], outcome: 'applied');

			return ['results' => $dispatch['results']];
		} catch (Throwable $e) {
			$rollback = $this->rollback(snapshots: $turn['snapshots'], dispatch: $dispatch);

			$this->logAgentRun(turn: $turn + ['toolCalls' => $dispatch['toolCalls']], outcome: 'rolled-back');

			throw $this->dispatchFailure(error: $e, rollback: $rollback);
		}//end try
	}//end dispatchOrderedSteps()

	/**
	 * Invoke one plan step's tool.
	 *
	 * @param array<string, mixed> $step The plan step: `{tool, arguments}`.
	 *
	 * @return array{tool: string, arguments: array<mixed>, result: mixed} The call as the AgentRun log records it.
	 */
	private function invokeStep(array $step): array {
		$tool = (string)($step['tool'] ?? '');
		$args = (array)($step['arguments'] ?? []);

		return ['tool' => $tool, 'arguments' => $args, 'result' => $this->toolProvider->invokeApprovedTool($tool, $args)];
	}//end invokeStep()

	/**
	 * The dispatch with a succeeded step's result added; a created app is remembered for the rollback.
	 *
	 * @param array<string, mixed>                                         $dispatch The dispatch so far: `results`,
	 *                                                                               `toolCalls`, `createdAppUuid`, `createdAppSlug`.
	 * @param array{tool: string, arguments: array<mixed>, result: mixed} $call     The succeeded call.
	 *
	 * @return array<string, mixed> The dispatch with the step recorded.
	 */
	private static function withStepResult(array $dispatch, array $call): array {
		if ($call['tool'] === 'buildiq.createApp') {
			$dispatch['createdAppUuid'] = (string)($call['result']['app']['uuid'] ?? '');
			$dispatch['createdAppSlug'] = (string)($call['result']['app']['slug'] ?? ($call['arguments']['slug'] ?? ''));
		}

		$dispatch['results'][] = $call['result'];

		return $dispatch;
	}//end withStepResult()

	/**
	 * Persist the transparent `AgentRun` record of a turn that ran through an agent.
	 *
	 * @param array<string, mixed> $turn    The turn: `agent` (or null), `userId`, `prompt`, `plan` and `toolCalls`.
	 * @param string               $outcome `applied` or `rolled-back`.
	 *
	 * @return void
	 */
	private function logAgentRun(array $turn, string $outcome): void {
		if ($turn['agent'] === null) {
			return;
		}

		$this->agentRunLogger->log(
			agent: $turn['agent'],
			userId: $turn['userId'],
			run: ['prompt' => $turn['prompt'], 'plan' => $turn['plan'], 'toolCalls' => $turn['toolCalls'], 'outcome' => $outcome, 'traceId' => $this->traceId]
		);
	}//end logAgentRun()

	/**
	 * The exception a failed dispatch ends in, carrying what the rollback did.
	 *
	 * @param Throwable            $error    What stopped the dispatch.
	 * @param array<string, mixed> $rollback The rollback's report.
	 *
	 * @return CopilotException
	 */
	private function dispatchFailure(Throwable $error, array $rollback): CopilotException {
		if ($error instanceof CopilotException) {
			// The reader is told what the rollback removed and, when
			// something resisted, exactly which resource is still there —
			// the names come from the plan, so they are known, not guessed.
			return $error->withContext(extra: ['rollback' => $rollback]);
		}

		$this->logger->error('Buildiq Copilot: execute failed: ' . $error->getMessage(), ['exception' => $error]);

		return new CopilotException(
			errorCode: 'execution_failed',
			message: 'Failed to execute the plan. See server logs for details.',
			httpStatus: 422,
			context: ['rollback' => $rollback],
			previous: $error
		);
	}//end dispatchFailure()

	/**
	 * Assert the copilot is available, throwing the health-mapped exception otherwise.
	 *
	 * @return void
	 *
	 * @throws CopilotException (503) When unavailable.
	 */
	private function assertAvailable(): void {
		$health = $this->health();
		if ($health['available'] === true) {
			return;
		}

		throw new CopilotException(
			errorCode: (string)($health['reason'] ?? 'unsupported_server'),
			message: 'The AI copilot is not available on this server.',
			httpStatus: 503
		);
	}//end assertAvailable()

	/**
	 * Validate the brief length (1-2000 chars; 0-2000 next to a document).
	 *
	 * @param string $brief         The user's brief.
	 * @param int    $minimumLength The shortest brief allowed: 1, or 0 when a document carries the request.
	 *
	 * @return void
	 *
	 * @throws CopilotException (422) When the brief is empty or too long.
	 */
	private function assertValidBrief(string $brief, int $minimumLength = 1): void {
		$length = mb_strlen($brief);
		if ($length < $minimumLength || $length > 2000) {
			throw new CopilotException(
				errorCode: 'invalid_arguments',
				message: 'Brief must be between 1 and 2000 characters.',
				httpStatus: 422
			);
		}
	}//end assertValidBrief()

	/**
	 * Read a picked requirements document as the user.
	 *
	 * @param int    $fileId The picked file's id.
	 * @param string $userId Acting user's UID.
	 *
	 * @return array{fileId: int, name: string, text: string}
	 *
	 * @throws CopilotException (404 when no reader or the user cannot read it, 422 for a refused type or size).
	 */
	private function readDocument(int $fileId, string $userId): array {
		if ($this->documentReader === null) {
			throw new CopilotException(errorCode: 'not_found', message: 'The document could not be found.', httpStatus: 404);
		}

		return $this->documentReader->read(fileId: $fileId, userId: $userId);
	}//end readDocument()

	/**
	 * The brief the prompt carries: the typed brief, then the document text under its name.
	 *
	 * @param string                                             $brief    The typed brief.
	 * @param array{fileId: int, name: string, text: string}|null $document The read document, if any.
	 *
	 * @return string
	 */
	private function briefWithDocument(string $brief, ?array $document): string {
		if ($document === null) {
			return $brief;
		}

		$lead = trim($brief);
		if ($lead === '') {
			$lead = 'Build the app this requirements document describes.';
		}

		return $lead . "\n\nRequirements document \"" . $document['name'] . "\":\n" . $document['text'];
	}//end briefWithDocument()

	/**
	 * Resolve an existing virtual (non-hybrid) app by slug, or throw.
	 *
	 * @param string $appSlug Target app slug.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws CopilotException (404 not_found / 422 unsupported_target).
	 */
	private function requireExistingVirtualApp(string $appSlug): array {
		$app = $this->resolveApplicationBySlug(appSlug: $appSlug);
		if ($app === null) {
			throw new CopilotException(
				errorCode: 'not_found',
				message: "No virtual app found for slug '{$appSlug}'.",
				httpStatus: 404
			);
		}

		if ((string)($app['appType'] ?? 'virtual') === 'hybrid') {
			throw new CopilotException(
				errorCode: 'unsupported_target',
				message: "Application '{$appSlug}' is a hybrid app; the copilot only edits virtual apps.",
				httpStatus: 422
			);
		}

		return $app;
	}//end requireExistingVirtualApp()

	/**
	 * Resolve an Application by slug via OR's object surface.
	 *
	 * @param string $appSlug Application slug.
	 *
	 * @return array<string, mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveApplicationBySlug(string $appSlug): ?array {
		$apps = (new SlugSearch(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA))->run(
			objectService: $this->objectService,
			filters: ['slug' => $appSlug],
			rbac: true,
			multitenancy: false
		);

		if (is_array($apps) === false || $apps === []) {
			return null;
		}

		return ObjectRecord::castArray(object: $apps[0]);
	}//end resolveApplicationBySlug()

	/**
	 * Resolve an `Agent` by id server-side, or throw. Never trusts anything
	 * about the agent beyond the id the client supplied — every other field
	 * (`applicationSlug`, `enabledTools`, `instructions`, `maxActionsPerRun`)
	 * is read from the resolved record (agent-workspace design.md Decision 1).
	 *
	 * @param string $agentId The `Agent` object id/uuid.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws CopilotException (404 not_found) When no such agent exists.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function requireAgent(string $agentId): array {
		try {
			$entity = $this->objectService->find(id: $agentId, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA));
		} catch (Throwable $e) {
			$entity = null;
		}

		if ($entity === null) {
			throw new CopilotException(
				errorCode: 'not_found',
				message: "No agent found for id '{$agentId}'.",
				httpStatus: 404
			);
		}

		return ObjectRecord::castArray(object: $entity);
	}//end requireAgent()

	/**
	 * Narrow the full tool catalogue to the server-side intersection with an
	 * agent's `enabledTools` — the ONLY place the effective allow-list is
	 * computed. Can only ever shrink the catalogue, never add to it
	 * (agent-workspace design.md Decision 1 / spec "An agent's tool scope
	 * can never exceed the base copilot catalogue").
	 *
	 * @param array<int, array<string, mixed>> $descriptors Full tool catalogue.
	 * @param array<int, mixed> $enabledTools Agent's `enabledTools` list.
	 *
	 * @return array<int, array<string, mixed>> The narrowed descriptor list.
	 */
	private function narrowDescriptors(array $descriptors, array $enabledTools): array {
		$enabledSet = array_flip(array_map('strval', $enabledTools));

		return array_values(
			array_filter(
				$descriptors,
				static fn (array $descriptor): bool => isset($enabledSet[(string)($descriptor['id'] ?? '')]) === true
			)
		);
	}//end narrowDescriptors()

	/**
	 * Enforce `maxActionsPerRun` at plan-acceptance time (agent-workspace
	 * design.md Decision 4) — the same 422-with-named-violated-cap shape the
	 * existing manifest-cap rejection uses.
	 *
	 * @param array<string, mixed> $agent The resolved `Agent` record.
	 * @param array<string, mixed> $plan Decoded plan `{summary, steps[]}`.
	 *
	 * @return void
	 *
	 * @throws CopilotException (422 plan_invalid) When the step count exceeds the cap.
	 */
	private function assertWithinMaxActionsPerRun(array $agent, array $plan): void {
		$cap = (int)($agent['maxActionsPerRun'] ?? 10);
		$steps = (array)($plan['steps'] ?? []);
		if ($cap > 0 && count($steps) > $cap) {
			throw new CopilotException(
				errorCode: 'plan_invalid',
				message: "Plan exceeds this agent's cap of {$cap} action(s) per run (max_actions_per_run).",
				httpStatus: 422,
				context: ['violatedCap' => 'max_actions_per_run']
			);
		}
	}//end assertWithinMaxActionsPerRun()

	/**
	 * Verify the caller holds an owners/editors role on the Application
	 * (admin bypass permitted and logged, mirroring `AbstractToolHandler::requireWriteRole`).
	 *
	 * @param array<string, mixed> $app Application data.
	 * @param string $userId Acting user's UID.
	 *
	 * @return void
	 *
	 * @throws CopilotException (403) On denial.
	 */
	private function assertWriteRoleOnApp(array $app, string $userId): void {
		$caller = $this->userManager->get($userId);
		if ($caller instanceof IUser === false) {
			throw new CopilotException(errorCode: 'forbidden', message: 'You must be signed in.', httpStatus: 403);
		}

		$this->assertSeesApp(app: $app, caller: $caller);

		$permissions = (array)($app['permissions'] ?? []);
		$userGroups = $this->permissionResolver->resolveUserGroups(user: $caller);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $caller,
			userGroups: $userGroups,
			allowAdminBypass: true,
			roles: self::WRITE_ROLES
		);

		if ($allowed === false) {
			throw new CopilotException(
				errorCode: 'forbidden',
				message: "You do not have owner or editor access to application '" . (string)($app['slug'] ?? '') . "'.",
				httpStatus: 403
			);
		}

		// Record only a *genuine* admin bypass: an admin who would NOT pass the
		// owner/editor check without admin-group membership. An admin who also
		// holds a real role is exercising a legitimate grant, not a bypass —
		// auditing it would produce false compliance records
		// (harden-rules-authz-and-audit-parity, L2 / #5).
		$genuineBypass = $this->groupManager->isAdmin($userId) === true
			&& $this->permissionResolver->matchesCaller(
				permissions: $permissions,
				caller: $caller,
				userGroups: $userGroups,
				allowAdminBypass: false,
				roles: self::WRITE_ROLES
			) === false;

		if ($genuineBypass === true) {
			$this->recordCopilotBypass(app: $app, userId: $userId);
		}
	}//end assertWriteRoleOnApp()

	/**
	 * Another organisation's scoped app is not found, before any role and for
	 * administrators too (REQ-BQOS-002).
	 *
	 * @param array<string, mixed> $app    The Application.
	 * @param IUser                $caller The caller.
	 *
	 * @return void
	 *
	 * @throws CopilotException (404 not_found) When the caller may not see the app.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private function assertSeesApp(array $app, IUser $caller): void {
		if ($this->permissionResolver->seesApplication(application: $app, caller: $caller) === false) {
			throw new CopilotException(
				errorCode: 'not_found',
				message: "Application '" . (string)($app['slug'] ?? '') . "' does not exist.",
				httpStatus: 404
			);
		}
	}//end assertSeesApp()

	/**
	 * Record a genuine admin bypass to the OpenRegister audit trail, or to the
	 * log when the audit trail cannot take it.
	 *
	 * @param array<string, mixed> $app    Application data.
	 * @param string               $userId Acting user's UID.
	 *
	 * @return void
	 */
	private function recordCopilotBypass(array $app, string $userId): void {
		$context = [
			'event' => 'rbac.admin_bypass',
			'actor' => $userId,
			'appSlug' => (string)($app['slug'] ?? ''),
			'channel' => 'copilot',
		];

		// Audit-trail parity with the HTTP/MCP paths (REQ-OBRBAC-007): record
		// the bypass to the OR per-object audit trail when the mapper + app
		// entity are available; fail soft to a PSR log otherwise
		// (harden-rules-authz-and-audit-parity, L2).
		$entity = null;
		try {
			$entity = $this->objectService->find((string)($app['uuid'] ?? ($app['id'] ?? '')));
		} catch (\Throwable $e) {
			$entity = null;
		}

		if ($this->auditTrailMapper !== null && $entity instanceof ObjectEntity) {
			try {
				$this->auditTrailMapper->recordObjectEvent(
					event: new ObjectAuditEvent(object: $entity, action: 'rbac.admin_bypass', context: $context)
				);
				$this->logger->info('Buildiq Copilot: rbac.admin_bypass', $context);
				return;
			} catch (\Throwable $e) {
				$this->logger->critical(
					'Buildiq Copilot: rbac.admin_bypass audit-trail write failed',
					array_merge($context, ['exception' => $e->getMessage()])
				);
				return;
			}
		}//end if

		$this->logger->info('Buildiq Copilot: rbac.admin_bypass', $context);
	}//end recordCopilotBypass()

	/**
	 * Resolve `OCP\TaskProcessing\IManager` from the container, or null when unavailable.
	 *
	 * @return object|null
	 */
	private function resolveTaskProcessingManager(): ?object {
		return $this->textTask->manager();
	}//end resolveTaskProcessingManager()

	/**
	 * Request a plan from the LLM, with exactly one repair round-trip on parse failure.
	 *
	 * @param string $brief User's brief.
	 * @param string|null $appSlug Optional target app slug (for the task's customId).
	 * @param string $userId Acting user's UID.
	 * @param array<string, mixed> $promptContext Optional prompt inputs: `targetContext` (target-app context),
	 *                                         `toolDescriptors` (narrowed tool catalogue, agent-workspace
	 *                                         design.md Decision 1; full catalogue when null) and
	 *                                         `instructionsPrefix` (agent instructions put before the prompt).
	 *
	 @return array<string, mixed> Decoded plan.
	 *
	 * @throws CopilotException (422 plan_invalid) When both attempts fail to parse.
	 */
	private function requestPlanFromLlm(
		string $brief,
		?string $appSlug,
		string $userId,
		array $promptContext = [],
	): array {
		$targetContext = $promptContext['targetContext'] ?? null;
		$toolDescriptors = $promptContext['toolDescriptors'] ?? null;
		$instructionsPrefix = $promptContext['instructionsPrefix'] ?? null;
		$manager = $this->resolveTaskProcessingManager();
		if ($manager === null) {
			throw new CopilotException(errorCode: 'unsupported_server', message: 'The AI copilot is not available.', httpStatus: 503);
		}

		// REQ-BQAG-002: the agent's knowledge files go after its instructions.
		$builder = $this->promptBuilder->withKnowledge(knowledge: $this->knowledge);
		$prompt = $builder->build(
			brief: $brief,
			targetContext: $targetContext,
			toolDescriptors: $toolDescriptors,
			instructionsPrefix: $instructionsPrefix
		);
		[$plan, $raw, $parseError] = $this->recordedPlanAttempt(
			step: new ModelStep(attempt: 1, prompt: $prompt),
			run: fn (): array => $this->runPlanAttempt(manager: $manager, request: ['prompt' => $prompt, 'userId' => $userId, 'appSlug' => $appSlug])
		);
		if ($plan !== null) {
			return $plan;
		}

		// Exactly one repair round-trip (spec REQ-OBAIC-002) — never a third LLM call.
		$repairPrompt = $builder->buildRepairPrompt(
			brief: $brief,
			previous: ['output' => $raw, 'error' => $parseError],
			context: ['targetContext' => $targetContext, 'toolDescriptors' => $toolDescriptors, 'instructionsPrefix' => $instructionsPrefix]
		);
		[$plan, , $parseError] = $this->recordedPlanAttempt(
			step: new ModelStep(attempt: 2, prompt: $repairPrompt),
			run: fn (): array => $this->runPlanAttempt(manager: $manager, request: ['prompt' => $repairPrompt, 'userId' => $userId, 'appSlug' => $appSlug])
		);
		if ($plan !== null) {
			return $plan;
		}

		throw new CopilotException(
			errorCode: 'plan_invalid',
			message: 'The AI could not produce a valid plan. Please rephrase your request.',
			httpStatus: 422
		);
	}//end requestPlanFromLlm()

	/**
	 * Run one plan attempt and keep its model step (REQ-BQAG-004).
	 *
	 * A failed first attempt is `repair-needed` (a repair follows), a failed
	 * second one `failed`. A provider error is kept as `error` before it is
	 * rethrown, so a rejected run still shows where the model call stopped.
	 *
	 * @param ModelStep $step The step record, started just before the call.
	 * @param callable  $run  Runs the attempt; returns `[plan|null, rawOutput, parseError]`.
	 *
	 * @return array{0: array<string, mixed>|null, 1: string, 2: string} `[plan|null, rawOutput, parseError]`.
	 *
	 * @throws CopilotException When the provider fails.
	 *
	 * @spec openspec/changes/archive/2026-11-20-ai-agents-knowledge-and-run-trace/specs/agent-workspace/spec.md#requirement-a-run-keeps-its-model-steps-req-bqag-004
	 */
	private function recordedPlanAttempt(ModelStep $step, callable $run): array {
		try {
			$result = $run();
		} catch (CopilotException $e) {
			$this->modelSteps[] = $step->error(message: $e->getMessage());
			throw $e;
		}

		$this->modelSteps[] = $step->answered(result: $result);

		return $result;
	}//end recordedPlanAttempt()

	/**
	 * Run a single LLM call attempt and try to decode the result as a plan object.
	 *
	 * @param object                                                        $manager `OCP\TaskProcessing\IManager` instance.
	 * @param array{prompt: string, userId: string, appSlug?: string|null} $request Prompt, acting user, optional app slug (the task customId).
	 *
	 * @return array{0: array<string, mixed>|null, 1: string, 2: string} `[plan|null, rawOutput, parseError]`.
	 */
	private function runPlanAttempt(object $manager, array $request): array {
		$raw = $this->runTaskOrRefuse(manager: $manager, request: $request);
		try {
			$decoded = json_decode($this->stripCodeFences(text: $raw), associative: true, flags: JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			return [null, $raw, $e->getMessage()];
		}

		if (is_array($decoded) === false || isset($decoded['steps']) === false) {
			return [null, $raw, 'Decoded JSON is not a plan object with a "steps" array.'];
		}

		return [$decoded, $raw, ''];
	}//end runPlanAttempt()

	/**
	 * Run the text task, turning a failure that is not already a copilot error into a provider error.
	 *
	 * @param object                                                        $manager `OCP\TaskProcessing\IManager` instance.
	 * @param array{prompt: string, userId: string, appSlug?: string|null} $request Prompt, acting user, optional app slug.
	 *
	 * @return string The model's raw output.
	 *
	 * @throws CopilotException On a provider or transport failure.
	 */
	private function runTaskOrRefuse(object $manager, array $request): string {
		try {
			return $this->runTextToTextTask(
				manager: $manager,
				prompt: $request['prompt'],
				userId: $request['userId'],
				options: ['appSlug' => ($request['appSlug'] ?? null)]
			);
		} catch (CopilotException $e) {
			// A provider/transport failure is NOT a parse failure: the model was
			// never reached, so a repair round-trip would only wait a second time
			// and then blame the user's wording. Surface it as-is.
			throw $e;
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq Copilot: LLM task failed: ' . $e->getMessage());
			throw $this->providerError(failure: $e);
		}
	}//end runTaskOrRefuse()

	/**
	 * The copilot error for an LLM task that failed.
	 *
	 * @param Throwable $failure What the task threw.
	 *
	 * @return CopilotException
	 */
	private function providerError(Throwable $failure): CopilotException {
		return new CopilotException(
			errorCode: 'provider_error',
			message: 'The AI provider could not answer. Ask an administrator to check the AI settings.',
			httpStatus: 502,
			context: ['providerMessage' => $failure->getMessage()]
		);
	}//end providerError()

	/**
	 * Run a `TextToText` TaskProcessing task and return its output text.
	 *
	 * A synchronous provider (the common case: every in-process NC provider
	 * implements `ISynchronousProvider`) is run INLINE through
	 * `IManager::runTask()`, which processes the task in this request. The
	 * former `scheduleTask()` + poll path handed the work to the
	 * `SynchronousBackgroundJob` instead, so the answer only arrived when
	 * cron next ran that job: measured on this instance on 2026-09-18 a
	 * scheduled task was still untouched after 6 minutes, while the poll loop
	 * gave up at 120s and the panel then blamed the user's wording.
	 *
	 * An asynchronous (ExApp) provider still has to be scheduled and polled,
	 * because nothing can run it in-process. That path keeps the 120s deadline
	 * and now CANCELS the task it gave up on, so an abandoned request cannot
	 * be picked up an hour later and billed to the provider.
	 *
	 * @param object $manager `OCP\TaskProcessing\IManager` instance.
	 * @param string $prompt The prompt to send as task input.
	 * @param string $userId Acting user's UID.
	 * @param array $options Optional `appSlug` (carried as the task's customId) and `timeoutSeconds`
	 *                       (defaults to {@see CopilotTextTask::TIMEOUT_SECONDS}). Only a test passes
	 *                       the timeout, so the give-up path can be exercised without waiting.
	 *
	 * @return string The task's `output` text.
	 *
	 * @throws CopilotException (502) On provider failure, cancellation, or timeout.
	 */
	private function runTextToTextTask(object $manager, string $prompt, string $userId, array $options = []): string {
		return $this->textTask->run(manager: $manager, prompt: $prompt, userId: $userId, options: $options);
	}//end runTextToTextTask()

	/**
	 * Strip ```json ... ``` / ``` ... ``` code fences from an LLM response, if present.
	 *
	 * @param string $text Raw LLM output.
	 *
	 * @return string
	 */
	private function stripCodeFences(string $text): string {
		$trimmed = trim($text);
		if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches) === 1) {
			return trim($matches[1]);
		}

		return $trimmed;
	}//end stripCodeFences()

	/**
	 * Build a compact manifest summary for the prompt (counts only — never the full blob).
	 *
	 * @param array<string, mixed> $manifest Current manifest.
	 *
	 * @return array{pageCount: int, menuCount: int, pageIds: array<int, string>}
	 */
	private function summariseManifest(array $manifest): array {
		$pages = (array)($manifest['pages'] ?? []);
		$menu = (array)($manifest['menu'] ?? []);

		return [
			'pageCount' => count($pages),
			'menuCount' => count($menu),
			'pageIds' => array_values(
				array_filter(array_map(static fn ($page): string => (string)($page['id'] ?? ''), $pages))
			),
		];
	}//end summariseManifest()

	/**
	 * Collect the slugs of apps this plan itself would create.
	 *
	 * @param array<int, array<string, mixed>> $steps Plan steps.
	 *
	 * @return array<string, bool> Set of created app slugs.
	 */
	private function collectCreatedAppSlugs(array $steps): array {
		$slugs = [];
		foreach ($steps as $step) {
			if ((string)($step['tool'] ?? '') === 'buildiq.createApp') {
				$slug = (string)($step['arguments']['slug'] ?? '');
				if ($slug !== '') {
					$slugs[$slug] = true;
				}
			}
		}

		return $slugs;
	}//end collectCreatedAppSlugs()

	/**
	 * The slug, or null when the plan creates that app itself (there is no stored manifest to load).
	 *
	 * @param string $slug Target app slug.
	 * @param array<string, bool> $createdAppSlugs Slugs created earlier in this same plan.
	 *
	 * @return string|null
	 */
	private static function slugUnlessCreated(string $slug, array $createdAppSlugs): ?string {
		if (isset($createdAppSlugs[$slug]) === true) {
			return null;
		}

		return $slug;
	}//end slugUnlessCreated()

	/**
	 * Load the baseline manifest for a (appSlug, versionSlug) pair — an empty
	 * scaffold for a plan-created app, or the persisted current manifest otherwise.
	 *
	 * @param string|null $appSlug Target app slug, or null when the app is created earlier in the same plan.
	 * @param string $versionSlug Target version slug.
	 *
	 * @return array<string, mixed>
	 */
	private function loadBaselineManifest(?string $appSlug, string $versionSlug): array {
		if ($appSlug === null) {
			return ['version' => '1.0.0', 'menu' => [], 'pages' => []];
		}

		$version = $this->loadRawVersion(appSlug: $appSlug, versionSlug: $versionSlug);
		if ($version === null) {
			return ['version' => '1.0.0', 'menu' => [], 'pages' => []];
		}

		return (array)($version['manifest'] ?? ['version' => '1.0.0', 'menu' => [], 'pages' => []]);
	}//end loadBaselineManifest()

	/**
	 * Load a raw ApplicationVersion by (appSlug, versionSlug), or null when not found.
	 *
	 * @param string $appSlug Application slug.
	 * @param string $versionSlug ApplicationVersion slug.
	 *
	 * @return array<string, mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadRawVersion(string $appSlug, string $versionSlug): ?array {
		$app = $this->resolveApplicationBySlug(appSlug: $appSlug);
		if ($app === null) {
			return null;
		}

		$appUuid = $this->extractUuid(item: $app);
		$versions = (new SlugSearch(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA))->run(
			objectService: $this->objectService,
			filters: ['application' => $appUuid, 'slug' => $versionSlug],
			rbac: true,
			multitenancy: false
		);

		if (is_array($versions) === false || $versions === []) {
			return null;
		}

		return ObjectRecord::castArray(object: $versions[0]);
	}//end loadRawVersion()

	/**
	 * Apply one manifest-mutating tool step to an in-memory manifest copy.
	 *
	 * @param array<string, mixed> $step Plan step: `tool` id and its `arguments`.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed> The mutated manifest.
	 */
	private function applyStepToManifest(array $step, array $manifest): array {
		$args = (array)($step['arguments'] ?? []);

		return match ((string)($step['tool'] ?? '')) {
			'buildiq.upsertPage' => $this->applyUpsertPage(args: $args, manifest: $manifest),
			'buildiq.addWidget' => $this->applyAddWidget(args: $args, manifest: $manifest),
			'buildiq.upsertMenuItem' => $this->applyUpsertMenuItem(args: $args, manifest: $manifest),
			default => $manifest,
		};
	}//end applyStepToManifest()

	/**
	 * Predict an `upsertPage` step (mirrors UpsertPageHandler's case-insensitive upsert).
	 *
	 * @param array<string, mixed> $args Step arguments.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestPageShape is a pure shape
	 * builder with no collaborators and no state.
	 */
	private function applyUpsertPage(array $args, array $manifest): array {
		$pageId = (string)($args['pageId'] ?? '');
		// Shared with UpsertPageHandler so the page reviewed and the page
		// stored are the same one.
		$newPage = ManifestPageShape::normalise(page: [
			'id' => $pageId,
			'route' => (string)($args['route'] ?? ''),
			'type' => (string)($args['type'] ?? ''),
			'title' => (string)($args['title'] ?? ''),
			'config' => (array)($args['config'] ?? []),
		]);

		$pages = new ManifestEntryList(entries: (array)($manifest['pages'] ?? []));
		$pages->upsert(entry: $newPage);

		$manifest['pages'] = array_values($pages->entries());
		return $manifest;
	}//end applyUpsertPage()

	/**
	 * Predict an `addWidget` step (mirrors AddWidgetHandler's append-to-page semantics).
	 *
	 * @param array<string, mixed> $args Step arguments.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestWidgetShape is a pure shape
	 * builder with no collaborators and no state.
	 */
	private function applyAddWidget(array $args, array $manifest): array {
		$pageId = (string)($args['pageId'] ?? '');
		$pages = (array)($manifest['pages'] ?? []);

		$index = self::pageIndex(pages: $pages, pageId: $pageId);
		if ($index !== null) {
			$page = $pages[$index];
			// Shared with AddWidgetHandler so the manifest shown on the review
			// screen and the manifest that gets stored cannot disagree about
			// the widget's id, title or placement.
			[$page] = ManifestWidgetShape::appendTo(
				page: $page,
				spec: new WidgetSpec(
					type: (string)($args['widgetType'] ?? ''),
					config: (array)($args['widgetConfig'] ?? []),
					id: (string)($args['widgetId'] ?? ''),
					title: (string)($args['title'] ?? '')
				)
			);
			$pages[$index] = $page;
		}

		$manifest['pages'] = $pages;
		return $manifest;
	}//end applyAddWidget()

	/**
	 * Predict an `upsertMenuItem` step (mirrors UpsertMenuItemHandler's case-insensitive upsert).
	 *
	 * @param array<string, mixed> $args Step arguments.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed>
	 */
	private function applyUpsertMenuItem(array $args, array $manifest): array {
		$id = (string)($args['id'] ?? '');
		$newItem = [
			'id' => $id,
			'label' => (string)($args['label'] ?? ''),
			'icon' => (string)($args['icon'] ?? ''),
			'route' => (string)($args['route'] ?? ''),
			'order' => (int)($args['order'] ?? 100),
		];

		$menu = new ManifestEntryList(entries: (array)($manifest['menu'] ?? []));
		$menu->upsert(entry: $newItem);

		$manifest['menu'] = array_values($menu->entries());
		return $manifest;
	}//end applyUpsertMenuItem()

	/**
	 * Check a predicted manifest against the H4 caps (256 KB / 100 pages / 30 menu
	 * items / 50 widgets per page — mirrors AbstractToolHandler::checkManifestCaps()).
	 *
	 * @param array<string, mixed> $manifest Predicted manifest.
	 * @param string $pageId Page id touched by the current step (widgets cap), or ''.
	 *
	 * @return string|null Violation message, or null when all caps pass.
	 */
	private function manifestCapViolation(array $manifest, string $pageId): ?string {
		$json = json_encode($manifest);
		if ($json !== false && strlen($json) > (256 * 1024)) {
			return 'Manifest exceeds maximum size of 256 KB.';
		}

		$pages = (array)($manifest['pages'] ?? []);
		if (count($pages) > 100) {
			return 'Manifest exceeds maximum of 100 pages.';
		}

		$menu = (array)($manifest['menu'] ?? []);
		if (count($menu) > 30) {
			return 'Manifest exceeds maximum of 30 menu items.';
		}

		return $this->widgetCapViolation(pages: $pages, pageId: $pageId);
	}//end manifestCapViolation()

	/**
	 * Check the 50-widgets-per-page cap for one page (split out of
	 * {@see manifestCapViolation()} to keep its cyclomatic complexity down).
	 *
	 * @param array<int, mixed> $pages Manifest pages.
	 * @param string $pageId Page id touched by the current step, or ''.
	 *
	 * @return string|null Violation message, or null when the cap passes (or no page is targeted).
	 */
	private function widgetCapViolation(array $pages, string $pageId): ?string {
		if ($pageId === '') {
			return null;
		}

		$index = self::pageIndex(pages: $pages, pageId: $pageId);
		if ($index !== null && count((array)($pages[$index]['config']['widgets'] ?? [])) > 50) {
			return 'Page exceeds maximum of 50 widgets.';
		}

		return null;
	}//end widgetCapViolation()

	/**
	 * Assert RBAC for every existing-app-targeting step in the plan (design.md Decision 6).
	 *
	 * @param array<int, array<string, mixed>> $steps Plan steps.
	 * @param string $userId Acting user's UID.
	 *
	 * @return void
	 *
	 * @throws CopilotException (404/422/403).
	 */
	private function assertExecuteRbac(array $steps, string $userId): void {
		$createdAppSlugs = $this->collectCreatedAppSlugs(steps: $steps);
		$checked = [];
		foreach ($steps as $step) {
			$targetSlug = $this->existingAppWriteTarget(step: $step);
			if ($targetSlug === '' || isset($createdAppSlugs[$targetSlug]) === true || isset($checked[$targetSlug]) === true) {
				continue;
			}

			$app = $this->requireExistingVirtualApp(appSlug: $targetSlug);
			$this->assertWriteRoleOnApp(app: $app, userId: $userId);
			$checked[$targetSlug] = true;
		}//end foreach
	}//end assertExecuteRbac()

	/**
	 * The app slug a step writes to when its tool writes to an existing app, else ''.
	 *
	 * @param array<string, mixed> $step A plan step.
	 *
	 * @return string
	 */
	private function existingAppWriteTarget(array $step): string {
		if (in_array(needle: (string)($step['tool'] ?? ''), haystack: self::EXISTING_APP_WRITE_TOOLS, strict: true) === false) {
			return '';
		}

		$args = (array)($step['arguments'] ?? []);

		return (string)($args['appSlug'] ?? '');
	}//end existingAppWriteTarget()

	/**
	 * Snapshot the current manifest of every EXISTING (appSlug, versionSlug) pair
	 * a manifest-mutating step touches, so a failed execute can restore them.
	 *
	 * @param array<int, array<string, mixed>> $steps Plan steps.
	 * @param array<string, bool> $createdAppSlugs Slugs created earlier in this same plan (nothing to snapshot).
	 *
	 * @return array<int, array{appSlug: string, versionSlug: string, version: array<string, mixed>|null, manifest: array<string, mixed>|null}>
	 */
	private function snapshotTouchedVersions(array $steps, array $createdAppSlugs): array {
		$seen = [];
		$snapshots = [];

		foreach ($steps as $step) {
			$tool = (string)($step['tool'] ?? '');
			if (in_array(needle: $tool, haystack: self::MANIFEST_MUTATING_TOOLS, strict: true) === false) {
				continue;
			}

			$args = (array)($step['arguments'] ?? []);
			$targetSlug = (string)($args['appSlug'] ?? '');
			$versionSlug = (string)($args['versionSlug'] ?? 'development');
			$key = $targetSlug . '@' . $versionSlug;

			if ($targetSlug === '' || isset($createdAppSlugs[$targetSlug]) === true || isset($seen[$key]) === true) {
				continue;
			}

			$seen[$key] = true;
			$snapshots[] = $this->snapshotOf(appSlug: $targetSlug, versionSlug: $versionSlug);
		}//end foreach

		return $snapshots;
	}//end snapshotTouchedVersions()

	/**
	 * Order steps so `createApp` (when present) runs first and `promoteVersion` last.
	 *
	 * @param array<int, array<string, mixed>> $steps Plan steps in original order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function orderSteps(array $steps): array {
		$createSteps = [];
		$promoteSteps = [];
		$otherSteps = [];

		foreach ($steps as $step) {
			$tool = (string)($step['tool'] ?? '');
			if ($tool === 'buildiq.createApp') {
				$createSteps[] = $step;
				continue;
			}

			if ($tool === 'buildiq.promoteVersion') {
				$promoteSteps[] = $step;
				continue;
			}

			$otherSteps[] = $step;
		}

		return array_values(array_merge($createSteps, $otherSteps, $promoteSteps));
	}//end orderSteps()

	/**
	 * Restore every snapshotted manifest and delete a plan-created application (best-effort).
	 *
	 * @param array<int, array<string, mixed>> $snapshots Manifest snapshots, each
	 *                                                    `{appSlug, versionSlug, version, manifest}`
	 *                                                    (see {@see snapshotTouchedVersions()}).
	 * @param array<string, mixed> $dispatch The dispatch state: `createdAppUuid` and `createdAppSlug` name an
	 *                                       app created by this plan, if any.
	 *
	 * @return array{deletedApp: string, restoreFailures: array<int, string>, orphaned: array<int, string>}
	 *         What the rollback removed, and what it could not.
	 */
	private function rollback(array $snapshots, array $dispatch): array {
		$createdAppUuid = $dispatch['createdAppUuid'] ?? null;
		$report = ['deletedApp' => '', 'restoreFailures' => $this->restoreSnapshots(snapshots: $snapshots), 'orphaned' => []];

		if ($createdAppUuid === null || $createdAppUuid === '') {
			return $report;
		}

		return $this->deleteCreatedApp(report: $report, created: ['uuid' => $createdAppUuid, 'slug' => $dispatch['createdAppSlug'] ?? null]);
	}//end rollback()

	/**
	 * Restore every snapshotted manifest (best-effort).
	 *
	 * @param array<int, array<string, mixed>> $snapshots Manifest snapshots, each `{appSlug, versionSlug, version, manifest}`.
	 *
	 * @return array<int, string> The `app@version` of every manifest that could not be restored.
	 */
	private function restoreSnapshots(array $snapshots): array {
		$failures = [];

		foreach ($snapshots as $snapshot) {
			$version = $snapshot['version'];
			if ($version === null || $snapshot['manifest'] === null) {
				continue;
			}

			try {
				$versionUuid = $this->extractUuid(item: $version);
				$payload = $version;
				$payload['manifest'] = $snapshot['manifest'];
				unset($payload['@self'], $payload['id'], $payload['uuid']);

				$this->objectService->saveObject(
					object: $payload,
					options: new ObjectSaveOptions(
						target: new ObjectFindTarget(
								register: self::REGISTER_SLUG,
								schema: self::APPLICATION_VERSION_SCHEMA
							),
						uuid: $versionUuid
					)
				);
			} catch (Throwable $e) {
				$target = $snapshot['appSlug'] . '@' . $snapshot['versionSlug'];
				$failures[] = $target;
				$this->logger->error(
					'Buildiq Copilot: rollback failed to restore manifest for '
						. $target . ': ' . $e->getMessage()
				);
			}//end try
		}//end foreach

		return $failures;
	}//end restoreSnapshots()

	/**
	 * Delete the application a failed plan created, with everything under it (best-effort).
	 *
	 * @param array{deletedApp: string, restoreFailures: array<int, string>, orphaned: array<int, string>} $report  The rollback's report so far.
	 * @param array{uuid: string, slug: string|null}                                                    $created The created application.
	 *
	 * @return array{deletedApp: string, restoreFailures: array<int, string>, orphaned: array<int, string>}
	 */
	private function deleteCreatedApp(array $report, array $created): array {
		try {
			// Note deleteData: TRUE. Everything under a plan-created app was
			// made by this same plan seconds ago: its per-version registers by
			// `createApp`, the schemas inside them by `upsertSchema` — so there
			// is no user data here to preserve, which is the only reason the
			// flag defaults to false for the delete button in the UI. With it
			// false the app row went and the registers and schemas stayed: a
			// failed run left `openbuild-<slug>-development`,
			// `openbuild-<slug>-production` and every schema behind with no app
			// to reach them by, against a spec that says in as many words that
			// a failed plan leaves no plan-created state behind.
			$report['orphaned'] = $this->appDeletionService->deleteApplicationAndData(
				appUuid: $created['uuid'],
				appSlug: (string)$created['slug']
			);
			$report['deletedApp'] = (string)$created['slug'];
		} catch (Throwable $e) {
			$report['orphaned'][] = 'application ' . (string)$created['slug'];
			$this->logger->error('Buildiq Copilot: rollback failed to delete created app ' . $created['uuid'] . ': ' . $e->getMessage());
		}

		return $report;
	}//end deleteCreatedApp()

	/**
	 * Extract a UUID from a normalised OR object array.
	 *
	 * @param array<string, mixed> $item Normalised OR object as an associative array.
	 *
	 * @return string
	 */
	private function extractUuid(array $item): string {
		$uuid = $item['uuid'] ?? $item['id'] ?? ($item['@self']['uuid'] ?? ($item['@self']['id'] ?? ''));
		return (string)$uuid;
	}//end extractUuid()

	/**
	 * Validate a plan against the tools the agent (or the bare copilot) may use,
	 * and against the agent's action cap.
	 *
	 * @param array<string, mixed> $plan The reviewed plan.
	 * @param array<string, mixed>|null $agent The resolved agent, or null.
	 *
	 * @return void
	 *
	 * @throws CopilotException On an invalid plan or one over the agent's cap.
	 */
	private function assertPlanValidFor(array $plan, ?array $agent): void {
		$violations = $this->planValidator->validate(plan: $plan, toolDescriptors: $this->effectiveDescriptors(agent: $agent));
		if ($violations !== []) {
			throw new CopilotException(
				errorCode: 'plan_invalid',
				message: (string)($violations[0]['message'] ?? 'The plan is invalid.'),
				httpStatus: 422,
				context: ['violations' => $violations]
			);
		}

		if ($agent !== null) {
			$this->assertWithinMaxActionsPerRun(agent: $agent, plan: $plan);
		}
	}//end assertPlanValidFor()

	/**
	 * The tool descriptors a plan is validated against: all of them, or the ones the agent enables.
	 *
	 * @param array<string, mixed>|null $agent The resolved agent, or null.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function effectiveDescriptors(?array $agent): array {
		$descriptors = $this->toolProvider->getToolDescriptors();
		if ($agent === null) {
			return $descriptors;
		}

		return $this->narrowDescriptors(descriptors: $descriptors, enabledTools: (array)($agent['enabledTools'] ?? []));
	}//end effectiveDescriptors()

	/**
	 * Log a rejected plan on the agent's run history; the bare copilot keeps none.
	 *
	 * @param array<string, mixed> $turn The turn: the rejected `plan`, the acting `userId` and the `prompt`.
	 * @param array<string, mixed>|null $agent The resolved agent, or null.
	 *
	 * @return void
	 */
	private function logRejectedExecutePlan(array $turn, ?array $agent): void {
		if ($agent === null) {
			return;
		}

		$this->agentRunLogger->log(agent: $agent, userId: (string)$turn['userId'], run: $this->rejectedRun(turn: $turn));
	}//end logRejectedExecutePlan()

	/**
	 * The run-history entry of a rejected plan.
	 *
	 * @param array<string, mixed> $turn The turn: the rejected `plan` and the `prompt`.
	 *
	 * @return array<string, mixed>
	 */
	private function rejectedRun(array $turn): array {
		return [
			'prompt' => (string)$turn['prompt'],
			'plan' => (array)$turn['plan'],
			'toolCalls' => [],
			'outcome' => 'plan-rejected',
			'traceId' => $this->traceId,
		];
	}//end rejectedRun()

	/**
	 * The restorable snapshot of one existing (appSlug, versionSlug) pair.
	 *
	 * @param string $appSlug The application slug.
	 * @param string $versionSlug The version slug.
	 *
	 * @return array{appSlug: string, versionSlug: string, version: array<string, mixed>|null, manifest: array<string, mixed>|null}
	 */
	private function snapshotOf(string $appSlug, string $versionSlug): array {
		$version = $this->loadRawVersion(appSlug: $appSlug, versionSlug: $versionSlug);

		$snapshotManifest = null;
		if ($version !== null) {
			$snapshotManifest = (array)($version['manifest'] ?? []);
		}

		return [
			'appSlug' => $appSlug,
			'versionSlug' => $versionSlug,
			'version' => $version,
			'manifest' => $snapshotManifest,
		];
	}//end snapshotOf()

	/**
	 * Refuse a predicted manifest that breaks a manifest cap.
	 *
	 * @param array<string, mixed> $manifest The predicted manifest.
	 * @param string $pageId The page the step touched, '' for none.
	 *
	 * @return void
	 *
	 * @throws CopilotException (422) When a cap is exceeded.
	 */
	private function assertWithinManifestCaps(array $manifest, string $pageId): void {
		$capMessage = $this->manifestCapViolation(manifest: $manifest, pageId: $pageId);
		if ($capMessage !== null) {
			throw new CopilotException(errorCode: 'plan_invalid', message: $capMessage, httpStatus: 422);
		}
	}//end assertWithinManifestCaps()

	/**
	 * The key of the first page whose id matches, ignoring case, or null when none does.
	 *
	 * @param array<int|string, mixed> $pages Manifest pages.
	 * @param string $pageId The page id.
	 *
	 * @return int|string|null
	 */
	private static function pageIndex(array $pages, string $pageId): int|string|null {
		$pageIdLc = strtolower($pageId);
		foreach ($pages as $index => $page) {
			if (is_array($page) === true && strtolower((string)($page['id'] ?? '')) === $pageIdLc) {
				return $index;
			}
		}

		return null;
	}//end pageIndex()

	/**
	 * The version a step's arguments target, `development` when they name none.
	 *
	 * @param array<string, mixed> $args The step's arguments.
	 *
	 * @return string
	 */
	private static function versionSlugOf(array $args): string {
		$versionSlug = (string)($args['versionSlug'] ?? '');
		if ($versionSlug === '') {
			return 'development';
		}

		return $versionSlug;
	}//end versionSlugOf()

	/**
	 * A step's arguments with a version filled in when they name none.
	 *
	 * @param array<string, mixed> $args The step's arguments.
	 * @param string $versionSlug The version to fill in.
	 *
	 * @return array<string, mixed>
	 */
	private static function withDefaultVersion(array $args, string $versionSlug): array {
		if (($args['versionSlug'] ?? '') === '') {
			$args['versionSlug'] = $versionSlug;
		}

		return $args;
	}//end withDefaultVersion()
}//end class
