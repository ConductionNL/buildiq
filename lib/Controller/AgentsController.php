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
use OCA\Buildiq\Service\AgentRunReader;
use OCA\Buildiq\Service\CallerContext;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller serving the Agent run-history read surface.
 *
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
 */
class AgentsController extends Controller {
	/**
	 * Roles allowed to view an agent's run history — matches
	 * `CopilotService::assertWriteRoleOnApp()`'s posture for anything
	 * execute-adjacent (design.md Open Questions).
	 *
	 * @var array<int,string>
	 */
	private const READ_ROLES = ['owners', 'editors'];

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request.
	 * @param LoggerInterface $logger PSR logger.
	 * @param AgentRunReader $reader Reads the agent, its app and its run history from OpenRegister.
	 * @param CallerContext $caller The caller's session, group memberships and the shared permission matcher.
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly AgentRunReader $reader,
		private readonly CallerContext $caller,
	) {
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
		$user = $this->caller->userSession->getUser();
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
		$agent = $this->reader->loadAgent(uuid: $uuid);
		if ($agent === null) {
			return $this->error(code: 'not_found', detail: 'Agent ' . $uuid . ' not found', status: Http::STATUS_NOT_FOUND);
		}

		$applicationSlug = (string)($agent['applicationSlug'] ?? '');
		$refusal = $this->refuseRunsRead(applicationSlug: $applicationSlug, user: $user);
		if ($refusal !== null) {
			return $refusal;
		}

		$this->logAdminBypass(user: $user, applicationSlug: $applicationSlug);
		$runs = $this->reader->runsForAgent(agentUuid: (string)($agent['id'] ?? $agent['uuid'] ?? $uuid));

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
		$application = $this->reader->loadApplication(slug: $applicationSlug);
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
		return $this->caller->permissionResolver->matchesCaller(
			permissions: $this->orArray(value: $application['permissions'] ?? null),
			caller: $user,
			userGroups: $this->caller->permissionResolver->resolveUserGroups(user: $user),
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
		if ($this->caller->groupManager->isAdmin($user->getUID()) === true) {
			$this->logger->info(
				'Buildiq AgentsController: rbac.admin_bypass',
				['actor' => $user->getUID(), 'applicationSlug' => $applicationSlug]
			);
		}
	}//end logAdminBypass()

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
