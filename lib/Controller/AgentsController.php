<?php

/**
 * Buildiq AgentsController
 *
 * REST surface for the agent-workspace change (spec `agent-workspace`).
 * Agent CRUD itself goes through OpenRegister's generic REST surface
 * (`/apps/openregister/api/objects/buildiq/buildAgent`, ADR-022 — mirrors
 * `AutomationsController`'s posture for the `automation` object), because
 * Agent create/edit/delete carries no Buildiq-specific side effect. This
 * controller owns exactly the one row-level-RBAC-sensitive read the generic
 * OR REST surface cannot safely serve:
 *
 *   GET /api/agents/{uuid}/runs — an agent's transparent run-history list.
 *
 * `AgentRun` visibility is owners/editors-only on the agent's parent
 * Application (design.md Open Questions — "matching the existing
 * buildiq-rbac posture for anything execute-adjacent"), enforced
 * server-side here BEFORE any row is read. Without this per-object guard, a
 * `#[NoAdminRequired]` endpoint returning another Application's AgentRun
 * rows by uuid alone would be a textbook IDOR (hydra-gate-no-admin-idor) —
 * the same shape `routes.php`'s `applications#listMine` comment documents
 * for the Application list, and exactly why AgentRun rows are never served
 * through the generic OR REST surface either.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller serving the Agent run-history read surface.
 *
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
 */
class AgentsController extends Controller {
	/**
	 * Shared Buildiq register slug.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * Schema slug of the Agent object.
	 */
	private const AGENT_SCHEMA = 'buildAgent';

	/**
	 * Schema slug of the AgentRun object.
	 */
	private const AGENT_RUN_SCHEMA = 'agentRun';

	/**
	 * Roles allowed to view an agent's run history — matches
	 * `CopilotService::assertWriteRoleOnApp()`'s posture for anything
	 * execute-adjacent (design.md Open Questions).
	 *
	 * @var array<int,string>
	 */
	private const READ_ROLES = ['owners', 'editors'];

	/**
	 * OpenRegister object service.
	 *
	 * @var ObjectServiceInterface
	 */
	private readonly ObjectServiceInterface $objectService;

	/**
	 * Resolves register slugs to ids.
	 *
	 * @var RegisterMapper
	 */
	private readonly RegisterMapper $registerMapper;

	/**
	 * Resolves schema slugs to ids.
	 *
	 * @var SchemaMapper
	 */
	private readonly SchemaMapper $schemaMapper;

	/**
	 * Current user session.
	 *
	 * @var IUserSession
	 */
	private readonly IUserSession $userSession;

	/**
	 * Group manager (admin bypass logging).
	 *
	 * @var IGroupManager
	 */
	private readonly IGroupManager $groupManager;

	/**
	 * Shared permission-grammar resolver.
	 *
	 * @var PermissionResolverInterface
	 */
	private readonly PermissionResolverInterface $permissionResolver;

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request.
	 * @param LoggerInterface $logger PSR logger.
	 * @param RegisterStore $store OpenRegister's object service, register and schema mappers and audit trail.
	 * @param CallerContext $caller The caller's session, group memberships and the shared permission matcher.
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		RegisterStore $store,
		private readonly CallerContext $caller,
	) {
		$this->objectService = $store->objectService;
		$this->registerMapper = $store->registerMapper;
		$this->schemaMapper = $store->schemaMapper;
		$this->userSession = $caller->userSession;
		$this->groupManager = $caller->groupManager;
		$this->permissionResolver = $caller->permissionResolver;
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * GET /api/agents/{uuid}/runs — an agent's transparent run-history list,
	 * newest first (agent-workspace spec "Every agent run is transparently
	 * logged and reviewable").
	 *
	 * @param string $uuid The Agent object uuid.
	 *
	 * @return JSONResponse 200 with the ordered `AgentRun` list, or an error envelope.
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	#[NoAdminRequired]
	public function runs(string $uuid): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->error(code: 'unauthenticated', detail: null, status: Http::STATUS_UNAUTHORIZED);
		}

		try {
			return $this->runsFor(uuid: $uuid, user: $user);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: AgentsController::runs failed for ' . $uuid . ': ' . $e->getMessage(), ['exception' => $e]);
			return $this->error(code: 'internal_error', detail: $e->getMessage(), status: Http::STATUS_INTERNAL_SERVER_ERROR);
		}//end try
	}//end runs()

	/**
	 * Answer an agent's runs once the caller may see its app and read it.
	 *
	 * @param string $uuid The Agent object uuid.
	 * @param IUser  $user The signed-in user.
	 *
	 * @return JSONResponse The run list, or the refusal.
	 */
	private function runsFor(string $uuid, IUser $user): JSONResponse {
		$agent = $this->loadAgent(uuid: $uuid);
		if ($agent === null) {
			return $this->error(code: 'not_found', detail: 'Agent ' . $uuid . ' not found', status: Http::STATUS_NOT_FOUND);
		}

		$applicationSlug = (string)($agent['applicationSlug'] ?? '');
		$refusal = $this->refuseRunsRead(applicationSlug: $applicationSlug, user: $user);
		if ($refusal !== null) {
			return $refusal;
		}

		$this->logAdminBypass(user: $user, applicationSlug: $applicationSlug);
		$runs = $this->loadRunsForAgent(agentUuid: (string)($agent['id'] ?? $agent['uuid'] ?? $uuid));

		return new JSONResponse(data: $runs, statusCode: Http::STATUS_OK);
	}//end runsFor()

	/**
	 * Why the caller may not read the runs of an agent of this app, or null when they may.
	 *
	 * @param string $applicationSlug The agent's app slug.
	 * @param IUser  $user            The signed-in user.
	 *
	 * @return JSONResponse|null The 404 or 403, or null.
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	private function refuseRunsRead(string $applicationSlug, IUser $user): ?JSONResponse {
		$application = $this->loadApplication(slug: $applicationSlug);
		// Organisation scope before any role, admins included: another
		// organisation's scoped app answers as an unknown one (REQ-BQOS-002).
		if ($application === null || $this->caller->seesApplication(application: $application) === false) {
			return $this->error(code: 'not_found', detail: 'Application ' . $applicationSlug . ' not found', status: Http::STATUS_NOT_FOUND);
		}

		if ($this->mayReadRuns(application: $application, user: $user) === false) {
			return $this->error(code: 'insufficient_permission', detail: null, status: Http::STATUS_FORBIDDEN);
		}

		return null;
	}//end refuseRunsRead()

	/**
	 * Whether the user holds a read role on the app (admin bypass allowed).
	 *
	 * @param array<string,mixed> $application The app object.
	 * @param IUser               $user        The signed-in user.
	 *
	 * @return bool True when a read role matches.
	 */
	private function mayReadRuns(array $application, IUser $user): bool {
		return $this->permissionResolver->matchesCaller(
			permissions: $this->orArray(value: $application['permissions'] ?? null),
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups(user: $user),
			allowAdminBypass: true,
			roles: self::READ_ROLES
		);
	}//end mayReadRuns()

	/**
	 * Log an admin reading an app's runs through the RBAC bypass.
	 *
	 * @param IUser  $user            The signed-in user.
	 * @param string $applicationSlug The app slug.
	 *
	 * @return void
	 */
	private function logAdminBypass(IUser $user, string $applicationSlug): void {
		if ($this->groupManager->isAdmin($user->getUID()) === true) {
			$this->logger->info(
				'Buildiq AgentsController: rbac.admin_bypass',
				['actor' => $user->getUID(), 'applicationSlug' => $applicationSlug]
			);
		}
	}//end logAdminBypass()

	/**
	 * Load every `AgentRun` row belonging to the given agent uuid, newest first.
	 *
	 * OR's `searchObjects` does not reliably filter by relation-string
	 * equality on the `agentId` field (mirrors the same limitation
	 * `ApplicationVersionsController::index()` documents) — fetch every row
	 * in the `agentRun` schema and filter client-side. Cheap: run volume per
	 * agent is expected to stay small (design.md Risks — retention is a
	 * follow-up, not a v1 blocker).
	 *
	 * PROPAGATION IS DELIBERATE, AND IT IS THE SAFER OF THE TWO OPTIONS.
	 * `RegisterMapper::find()` / `SchemaMapper::find()` throw
	 * `DoesNotExistException` when the `buildiq` register or the `agentRun`
	 * schema is not installed, and `\Exception` when their RBAC check refuses
	 * — both are deployment faults, not "this agent has no runs". Swallowing
	 * them here and returning `[]` would render an empty run list that is
	 * indistinguishable from a genuinely empty history, in the one endpoint
	 * whose whole purpose is that agent runs are "transparently logged and
	 * reviewable". So they travel to `runs()`, whose `catch (Throwable)` logs
	 * the cause and answers HTTP 500 — the honest status for a broken
	 * install. This is why the sibling `loadAgent()` / `loadApplication()`
	 * helpers may return `null` and this one may not: there, `null` is
	 * translated to a 404 the caller can act on.
	 *
	 * @param string $agentUuid The Agent object uuid.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the buildiq register or the agentRun schema is absent.
	 * @throws \Exception When the register/schema RBAC check refuses, or the object search fails.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadRunsForAgent(string $agentUuid): array {
		return $this->runsOfAgent(rows: $this->agentRunRows(), agentUuid: $agentUuid);
	}//end loadRunsForAgent()

	/**
	 * Every agentRun row in the buildiq register, as a list.
	 *
	 * @return array<int, mixed>
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the buildiq register or the agentRun schema is absent.
	 * @throws \Exception When the register/schema RBAC check refuses, or the object search fails.
	 */
	private function agentRunRows(): array {
		$registerId = $this->registerMapper->find(self::REGISTER_SLUG, _multitenancy: false)->getId();
		$schemaId = $this->schemaMapper->find(self::AGENT_RUN_SCHEMA, _multitenancy: false)->getId();

		$rows = $this->objectService->searchObjects(query: ['@self' => ['register' => $registerId, 'schema' => $schemaId]]);

		if (is_array($rows) === true) {
			return $rows;
		}

		return [];
	}//end agentRunRows()

	/**
	 * The rows that belong to one agent, newest first.
	 *
	 * @param array<int, mixed> $rows The agentRun rows.
	 * @param string $agentUuid The Agent object uuid.
	 *
	 * @return array<int, array<string, mixed>>
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function runsOfAgent(array $rows, string $agentUuid): array {
		$matching = [];
		foreach ($rows as $row) {
			$normalised = ObjectRecord::toArray(object: $row);
			if ((string)($normalised['agentId'] ?? '') !== $agentUuid) {
				continue;
			}

			$matching[] = $normalised;
		}

		usort(
			$matching,
			static fn (array $a, array $b): int => strcmp((string)($b['createdAt'] ?? ''), (string)($a['createdAt'] ?? ''))
		);

		// `$matching` is appended to with `[]=` and usort() reindexes in place,
		// so it is already a list.
		return $matching;
	}//end runsOfAgent()

	/**
	 * Load an Agent object by uuid.
	 *
	 * @param string $uuid The Agent object uuid.
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadAgent(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(id: $uuid, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA));
		} catch (Throwable $e) {
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadAgent()

	/**
	 * Load the parent Application by slug.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadApplication(string $slug): ?array {
		if ($slug === '') {
			return null;
		}

		try {
			$entity = $this->objectService->find(id: $slug, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: 'built-app'));
		} catch (Throwable $e) {
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadApplication()

	/**
	 * Return `$value` when it is an array, otherwise an empty array.
	 *
	 * @param mixed $value The candidate value.
	 *
	 * @return array<string,mixed>
	 */
	private function orArray(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		return [];
	}//end orArray()

	/**
	 * Build a uniform error envelope.
	 *
	 * @param string $code Error code.
	 * @param string|null $detail Optional detail.
	 * @param int $status HTTP status code.
	 *
	 * @return JSONResponse
	 */
	private function error(string $code, ?string $detail, int $status): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end error()
}//end class
