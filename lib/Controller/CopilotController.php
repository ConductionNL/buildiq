<?php

/**
 * Buildiq CopilotController
 *
 * REST surface for the AI copilot / prompt-to-app flow (spec `ai-copilot`),
 * extended with optional agent-scoping (spec `agent-workspace`). Four
 * endpoints, all `#[NoAdminRequired]`:
 *
 *   GET  /api/copilot/health  — provider availability probe (REQ-OBAIC-001).
 *   POST /api/copilot/plan    — brief -> validated plan, zero writes (REQ-OBAIC-002/003).
 *   POST /api/copilot/execute — approved plan -> atomic execution (REQ-OBAIC-004/005).
 *   POST /api/copilot/discard — log a discarded proposal's AgentRun (agent-workspace only).
 *
 * `plan`/`execute` additionally accept an optional `agentId` — when present,
 * `CopilotService` resolves the `Agent` server-side and narrows the
 * effective tool allow-list / prefixes its instructions (agent-workspace
 * design.md Decision 1). `discard` exists ONLY for the agent-scoped chat
 * surface — the bare copilot panel never calls it (no request is sent on a
 * bare-copilot discard, unchanged from before this change).
 *
 * Per-object authorization (existing-app RBAC, hybrid-app rejection, plan
 * validation, agent resolution) happens inside CopilotService — this
 * controller only handles auth-session presence, request-payload
 * extraction, and exception-to-HTTP mapping.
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
 * @spec openspec/specs/ai-copilot/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\CopilotServiceInterface;
use OCA\Buildiq\Service\Copilot\CopilotAssistService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller exposing the copilot health/plan/execute endpoints.
 *
 * @spec openspec/specs/ai-copilot/spec.md
 */
class CopilotController extends Controller {
	/**
	 * What each action tells the caller when it fails unexpectedly.
	 */
	private const UNHANDLED_MESSAGES = [
		'plan'    => 'Failed to generate a plan.',
		'execute' => 'Failed to execute the plan.',
		'discard' => 'Failed to log the discarded run.',
		'assist'  => 'The AI help failed.',
	];

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request.
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 * @param CopilotServiceInterface $copilotService Copilot orchestrator.
	 * @param IUserSession $userSession Current Nextcloud user session.
	 * @param CopilotAssistService $assistService The builder assist (ai-copilot-documents-and-code-help).
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly CopilotServiceInterface $copilotService,
		private readonly IUserSession $userSession,
		private readonly CopilotAssistService $assistService,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * GET /api/copilot/health — provider availability probe.
	 *
	 * @return JSONResponse 200 `{status: "ok"}` when available, 503 `{status, reason}` otherwise.
	 *
	 * @spec                 openspec/specs/ai-copilot/spec.md
	 * @no-admin-idor-exempt Server-wide TaskProcessing availability probe — takes no caller-supplied
	 *                       object id and reads no per-object data; there is nothing to gate per-caller.
	 */
	#[NoAdminRequired]
	public function health(): JSONResponse {
		$health = $this->copilotService->health();
		// T08 of ai-agents-knowledge-and-run-trace: the agent editor drops its
		// knowledge budget refusal when knowledge is searched, not read whole.
		$retrieval = $this->copilotService->knowledgeRetrieval();
		if ($health['available'] === true) {
			return new JSONResponse(data: ['status' => 'ok', 'knowledgeRetrieval' => $retrieval], statusCode: Http::STATUS_OK);
		}

		return new JSONResponse(
			data: [
				'status' => 'unavailable',
				'reason' => (string)($health['reason'] ?? 'unsupported_server'),
				'knowledgeRetrieval' => $retrieval,
			],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end health()

	/**
	 * POST /api/copilot/plan — turn a brief into a validated, reviewable plan.
	 *
	 * Body: `{ brief: string, appSlug?: string, agentId?: string, versionSlug?: string, documentFileId?: int }`. Performs
	 * zero builder writes (an agent-scoped rejected plan still writes one
	 * `AgentRun` audit record — see `CopilotService::plan()`).
	 *
	 * @return JSONResponse 200 `{summary, steps, manifests}`, or an error envelope.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	public function plan(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->unauthenticated();
		}

		try {
			return new JSONResponse(data: $this->planFor(userId: $user->getUID()), statusCode: Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->failed(action: 'plan', error: $e);
		}
	}//end plan()

	/**
	 * Read the plan request and ask the service for a plan.
	 *
	 * @param string $userId The signed-in user.
	 *
	 * @return array<string, mixed> The plan.
	 */
	private function planFor(string $userId): array {
		return $this->copilotService->plan(
			brief: (string)$this->request->getParam('brief', ''),
			appSlug: $this->resolveOptionalString(raw: $this->request->getParam('appSlug', null)),
			userId: $userId,
			options: [
				'agentId'        => $this->resolveOptionalString(raw: $this->request->getParam('agentId', null)),
				'versionSlug'    => $this->resolveOptionalString(raw: $this->request->getParam('versionSlug', null)),
				'documentFileId' => $this->resolveOptionalFileId(raw: $this->request->getParam('documentFileId', null)),
			]
		);
	}//end planFor()

	/**
	 * POST /api/copilot/execute — execute a reviewed plan atomically.
	 *
	 * Body: `{ summary: string, steps: array, agentId?: string, prompt?: string }`
	 * — the plan echoed back verbatim. `agentId`/`prompt` are only meaningful
	 * together (the original brief for this turn, needed to write a
	 * complete `AgentRun` record).
	 *
	 * @return JSONResponse 200 `{results}`, or an error envelope.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	public function execute(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->unauthenticated();
		}

		try {
			return new JSONResponse(data: $this->executeFor(userId: $user->getUID()), statusCode: Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->failed(action: 'execute', error: $e);
		}
	}//end execute()

	/**
	 * Read the execute request and run the reviewed plan.
	 *
	 * @param string $userId The signed-in user.
	 *
	 * @return array<string, mixed> The step results.
	 */
	private function executeFor(string $userId): array {
		return $this->copilotService->execute(
			plan: $this->collectPlanPayload(),
			userId: $userId,
			options: [
				'agentId' => $this->resolveOptionalString(raw: $this->request->getParam('agentId', null)),
				'prompt'  => (string)$this->request->getParam('prompt', ''),
				'traceId' => $this->resolveOptionalString(raw: $this->request->getParam('traceId', null)),
			]
		);
	}//end executeFor()

	/**
	 * POST /api/copilot/discard — log a discarded agent-chat proposal.
	 *
	 * Body: `{ agentId: string, prompt: string, summary: string, steps: array }`.
	 * Exists only for the agent-scoped chat surface (agent-workspace spec "A
	 * discarded proposal is still logged") — the bare copilot panel never
	 * calls this endpoint, so a bare-copilot discard remains request-free
	 * exactly as before this change.
	 *
	 * @return JSONResponse 200 `{status: "logged"}`, or an error envelope.
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	public function discard(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->unauthenticated();
		}

		$agentId = (string)$this->request->getParam('agentId', '');
		if ($agentId === '') {
			return $this->agentIdRequired();
		}

		try {
			return $this->discardFor(userId: $user->getUID(), agentId: $agentId);
		} catch (Throwable $e) {
			return $this->failed(action: 'discard', error: $e);
		}
	}//end discard()

	/**
	 * Read the discard request and log the discarded proposal.
	 *
	 * @param string $userId  The signed-in user.
	 * @param string $agentId The agent the proposal belonged to.
	 *
	 * @return JSONResponse 200 `{status: "logged"}`.
	 */
	private function discardFor(string $userId, string $agentId): JSONResponse {
		$this->copilotService->discard(
			agentId: $agentId,
			userId: $userId,
			turn: [
				'prompt'  => (string)$this->request->getParam('prompt', ''),
				'plan'    => $this->collectPlanPayload(),
				'traceId' => $this->resolveOptionalString(raw: $this->request->getParam('traceId', null)),
			]
		);
		return new JSONResponse(data: ['status' => 'logged'], statusCode: Http::STATUS_OK);
	}//end discardFor()

	/**
	 * The 422 answered when a discard names no agent.
	 *
	 * @return JSONResponse The error envelope.
	 */
	private function agentIdRequired(): JSONResponse {
		return new JSONResponse(
			data: ['error' => 'invalid_arguments', 'message' => 'agentId is required.'],
			statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}//end agentIdRequired()

	/**
	 * POST /api/copilot/assist — propose or explain one builder expression.
	 *
	 * Body: `{ target, mode, request, current, appSlug, context }`, where
	 * `context` carries names only (input columns, payload paths, the register
	 * and target/trigger schema slugs). The caller must be an owner or editor
	 * of `appSlug`; a target schema resolves only among that app's registers.
	 * Performs zero writes: the editor's own Save decides what persists.
	 *
	 * @return JSONResponse 200 `{mode, value?, explanation}`, or an error envelope.
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	public function assist(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->unauthenticated();
		}

		try {
			return new JSONResponse(data: $this->assistFor(userId: $user->getUID()), statusCode: Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->failed(action: 'assist', error: $e);
		}
	}//end assist()

	/**
	 * Read the assist request and ask the service to propose or explain an expression.
	 *
	 * @param string $userId The signed-in user.
	 *
	 * @return array<string, mixed> The assist result.
	 */
	private function assistFor(string $userId): array {
		$context = $this->request->getParam('context', []);
		if (is_array($context) === false) {
			$context = [];
		}

		return $this->assistService->assist(
			ask: [
				'target' => $this->stringParam(name: 'target'),
				'mode' => $this->stringParam(name: 'mode'),
				'request' => $this->stringParam(name: 'request'),
				'current' => $this->stringParam(name: 'current'),
			],
			appSlug: $this->stringParam(name: 'appSlug'),
			context: $context,
			userId: $userId
		);
	}//end assistFor()

	/**
	 * The 401 answered when there is no signed-in caller.
	 *
	 * @return JSONResponse The error envelope.
	 */
	private function unauthenticated(): JSONResponse {
		return new JSONResponse(data: ['error' => 'unauthenticated'], statusCode: Http::STATUS_UNAUTHORIZED);
	}//end unauthenticated()

	/**
	 * The response for a failed action: the mapped envelope for a Copilot error, else the generic 500.
	 *
	 * @param string    $action The action name: plan, execute, discard or assist.
	 * @param Throwable $error  What went wrong.
	 *
	 * @return JSONResponse The error envelope.
	 */
	private function failed(string $action, Throwable $error): JSONResponse {
		if ($error instanceof CopilotException) {
			return $this->mapExceptionToResponse(error: $error);
		}

		return $this->unhandled(action: $action, error: $error);
	}//end failed()

	/**
	 * Log an unexpected failure of an action and answer the generic 500.
	 *
	 * @param string    $action The action name: plan, execute, discard or assist.
	 * @param Throwable $error  What went wrong.
	 *
	 * @return JSONResponse The 500 envelope.
	 */
	private function unhandled(string $action, Throwable $error): JSONResponse {
		$this->logger->error('Buildiq Copilot: ' . $action . '() unhandled exception: ' . $error->getMessage(), ['exception' => $error]);
		return new JSONResponse(
			data: ['error' => 'internal_error', 'message' => self::UNHANDLED_MESSAGES[$action] . ' See server logs for details.'],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end unhandled()

	/**
	 * A request param as a string, '' when absent or not a scalar.
	 *
	 * @param string $name The param name.
	 *
	 * @return string
	 */
	private function stringParam(string $name): string {
		$raw = $this->request->getParam($name, '');
		if (is_scalar($raw) === false) {
			return '';
		}

		return (string)$raw;
	}//end stringParam()

	/**
	 * Normalise a raw string request param (`appSlug`, `agentId`) to `null` when absent/blank.
	 *
	 * @param mixed $raw Raw request param value.
	 *
	 * @return string|null
	 */
	private function resolveOptionalString(mixed $raw): ?string {
		if ($raw === null || $raw === '') {
			return null;
		}

		return (string)$raw;
	}//end resolveOptionalString()

	/**
	 * Normalise the optional `documentFileId` param: a positive integer, or null.
	 * A value that is not a file id reads as a file nobody can read (id 0),
	 * so it answers the same 404 as someone else's file.
	 *
	 * @param mixed $raw Raw request param value.
	 *
	 * @return int|null
	 */
	private function resolveOptionalFileId(mixed $raw): ?int {
		if ($raw === null || $raw === '') {
			return null;
		}

		if (self::isWholeNumber(raw: $raw) === true) {
			return (int)$raw;
		}

		return 0;
	}//end resolveOptionalFileId()

	/**
	 * Whether the value is an int or a string of digits only.
	 *
	 * @param mixed $raw The value.
	 *
	 * @return bool
	 */
	private static function isWholeNumber(mixed $raw): bool {
		return is_int($raw) === true || (is_string($raw) === true && ctype_digit($raw) === true);
	}//end isWholeNumber()

	/**
	 * Read the `{summary, steps}` plan payload from the request body.
	 *
	 * @return array<string, mixed>
	 */
	private function collectPlanPayload(): array {
		$summary = (string)$this->request->getParam('summary', '');
		$steps = $this->request->getParam('steps', []);
		if (is_array($steps) === false) {
			$steps = [];
		}

		return ['summary' => $summary, 'steps' => $steps];
	}//end collectPlanPayload()

	/**
	 * Map a CopilotException to its JSONResponse envelope.
	 *
	 * @param CopilotException $error The thrown copilot exception.
	 *
	 * @return JSONResponse
	 */
	private function mapExceptionToResponse(CopilotException $error): JSONResponse {
		$body = [
			'error' => $error->getErrorCode(),
			'message' => $error->getMessage(),
		];

		if ($error->getStepIndex() !== null) {
			$body['stepIndex'] = $error->getStepIndex();
		}

		if ($error->getContext() !== []) {
			$body += $error->getContext();
		}

		if ($error->getHttpStatus() >= Http::STATUS_INTERNAL_SERVER_ERROR) {
			$this->logger->error('Buildiq Copilot: ' . $error->getErrorCode() . ': ' . $error->getMessage(), ['exception' => $error]);
		}

		return new JSONResponse(data: $body, statusCode: $error->getHttpStatus());
	}//end mapExceptionToResponse()
}//end class
