<?php

/**
 * Buildiq GitHubSyncController
 *
 * Owner-gated HTTP surface for the GitHub owner round-trip (github-app-sync).
 * Four endpoints, all `#[NoAdminRequired]` with a per-object owner/viewer guard in
 * the method body (no-admin-idor: each loads the Application by `{slug}` — 404 when
 * absent — and requires the caller be an OWNER of that Application for the write
 * operations; a Nextcloud admin NOT listed in `permissions.owners` also gets 403,
 * matching the release endpoint — admin power does not auto-grant a GitHub write):
 *   - POST /api/applications/{slug}/github/link   — store the repo linkage.
 *   - POST /api/applications/{slug}/github/push   — serialize + broker-routed push.
 *   - POST /api/applications/{slug}/github/pull   — fetch + parse → new draft version.
 *   - GET  /api/applications/{slug}/github/status — viewer-readable feature/status.
 *
 * Every GitHub write is broker-routed by the service (the token never enters
 * Buildiq); a broker denial / moved head / parse failure surfaces as a generic,
 * hint-bearing outcome.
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
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubAppSyncServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\SyncRequestParamsInterface;
use OCA\Buildiq\Service\HelperFactory;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Owner-gated controller for the GitHub link/push/pull/status endpoints.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
class GitHubSyncController extends Controller {
	/**
	 * Safe git-ref pattern.
	 */
	private const REF_PATTERN = '/^[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * Safe credential-id pattern (UUID-ish; no path/query metacharacters).
	 */
	private const CREDENTIAL_PATTERN = '/^[A-Za-z0-9._-]{1,128}$/';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request.
	 * @param IUserSession $userSession Current NC user session.
	 * @param GitHubAppSyncServiceInterface $syncService The link/push/pull service.
	 * @param PermissionResolverInterface $permissionResolver Shared RBAC grammar resolver.
	 * @param ConnectionReporterInterface|null $connectionReporter Tells integriq what a push or pull met, or nothing when absent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly GitHubAppSyncServiceInterface $syncService,
		private readonly PermissionResolverInterface $permissionResolver,
		private readonly ?ConnectionReporterInterface $connectionReporter = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Link the app to a GitHub repository (owner-only).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return JSONResponse 200 with the stored linkage; 400/401/403/404 on failure.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[NoAdminRequired]
	public function link(string $slug): JSONResponse {
		$gate = $this->requireOwner(slug: $slug);
		if ($gate instanceof JSONResponse) {
			return $gate;
		}

		$refusal = $this->linkParamsRefusal();
		if ($refusal !== null) {
			return $refusal;
		}

		$linkage = $this->syncService->link(
			application: $gate,
			repo: $this->params()->linkRepo(actingUserId: $this->uid())
		);

		return new JSONResponse(data: $linkage, statusCode: Http::STATUS_OK);
	}//end link()

	/**
	 * The 400 refusal when the link request's owner, name or optional org is malformed, else null.
	 *
	 * @return JSONResponse|null
	 */
	private function linkParamsRefusal(): ?JSONResponse {
		if ($this->isRepoPart(param: 'owner') === false || $this->isRepoPart(param: 'name') === false) {
			return $this->error(code: 'invalid_repo', status: Http::STATUS_BAD_REQUEST);
		}

		return $this->orgRefusal();
	}//end linkParamsRefusal()

	/**
	 * The 400 refusal when an optional org parameter is given but malformed, else null.
	 *
	 * @return JSONResponse|null
	 */
	private function orgRefusal(): ?JSONResponse {
		if ((string)($this->request->getParam('org') ?? '') !== '' && $this->isRepoPart(param: 'org') === false) {
			return $this->error(code: 'invalid_org', status: Http::STATUS_BAD_REQUEST);
		}

		return null;
	}//end orgRefusal()

	/**
	 * Whether the named request parameter matches the owner/repo name pattern.
	 *
	 * @param string $param The request parameter name.
	 *
	 * @return bool
	 */
	private function isRepoPart(string $param): bool {
		$value = (string)($this->request->getParam($param) ?? '');

		return preg_match(SyncRequestParamsInterface::OWNER_REPO_PATTERN, $value) === 1;
	}//end isRepoPart()

	/**
	 * Publish (push) the chosen version to GitHub through the broker (owner-only).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return JSONResponse 200 with the commit sha; 401/403/404/422 or a generic outcome on failure.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	#[NoAdminRequired]
	public function push(string $slug): JSONResponse {
		$gate = $this->requireOwner(slug: $slug);
		if ($gate instanceof JSONResponse) {
			return $gate;
		}

		$credentialId = $this->params()->credential();
		if ($credentialId === null || preg_match(self::CREDENTIAL_PATTERN, $credentialId) !== 1) {
			return $this->error(code: 'invalid_credential', status: Http::STATUS_BAD_REQUEST);
		}

		$result = $this->pushAndReport(application: $gate, credentialId: $credentialId);

		return $this->outcomeResponse(result: $result, okStatus: Http::STATUS_OK);
	}//end push()

	/**
	 * Push the application and report the outcome to the connection reporter.
	 *
	 * @param array<string,mixed> $application  The owner-checked application.
	 * @param string              $credentialId The validated credential id.
	 *
	 * @return array<string,mixed> The service result.
	 */
	private function pushAndReport(array $application, string $credentialId): array {
		$result = $this->syncService->push(
			application: $application,
			request: $this->params()->pushRequest(credentialId: $credentialId, actingUserId: $this->uid())
		);
		$this->connectionReporter?->reportGitHubSync(outcome: (string)($result['outcome'] ?? GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE));

		return $result;
	}//end pushAndReport()

	/**
	 * Pull a ref into a new draft version (owner-only, never overwrites production).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return JSONResponse 200 with the draft version; 401/403/404/422 or a generic outcome on failure.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	#[NoAdminRequired]
	public function pull(string $slug): JSONResponse {
		$gate = $this->requireOwner(slug: $slug);
		if ($gate instanceof JSONResponse) {
			return $gate;
		}

		$params = $this->pullParams();
		if ($params instanceof JSONResponse) {
			return $params;
		}

		return $this->runPull(application: $gate, params: $params);
	}//end pull()

	/**
	 * The pull's ref and optional credential id from the request, or the 400
	 * refusal when either is malformed.
	 *
	 * @return array{ref: string, credentialId: string|null}|JSONResponse
	 */
	private function pullParams(): array|JSONResponse {
		$ref = (string)($this->request->getParam('ref') ?? '');
		if (preg_match(self::REF_PATTERN, $ref) !== 1) {
			return $this->error(code: 'invalid_ref', status: Http::STATUS_BAD_REQUEST);
		}

		$credentialId = $this->params()->credential();
		if ($credentialId !== null && preg_match(self::CREDENTIAL_PATTERN, $credentialId) !== 1) {
			return $this->error(code: 'invalid_credential', status: Http::STATUS_BAD_REQUEST);
		}

		return ['ref' => $ref, 'credentialId' => $credentialId];
	}//end pullParams()

	/**
	 * Pull the linked repository into the application and answer the outcome;
	 * a repository that does not parse answers 422 with the parse findings.
	 *
	 * @param array<string, mixed>                           $application The owner-checked application.
	 * @param array{ref: string, credentialId: string|null} $params      The validated ref and credential id.
	 *
	 * @return JSONResponse
	 */
	private function runPull(array $application, array $params): JSONResponse {
		try {
			$result = $this->syncService->pull(
				application: $application,
				ref: $params['ref'],
				credentialId: $params['credentialId'],
				actingUserId: $this->uid()
			);
		} catch (AppRepoParseException $e) {
			return new JSONResponse(data: $e->toArray(), statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		$this->connectionReporter?->reportGitHubSync(outcome: (string)($result['outcome'] ?? GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE));

		return $this->outcomeResponse(result: $result, okStatus: Http::STATUS_OK);
	}//end runPull()

	/**
	 * Report linkage, provenance, and feature-detection flags (viewer-readable).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return JSONResponse 200 with the status; 401/403/404 on failure.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[NoAdminRequired]
	public function status(string $slug): JSONResponse {
		$application = $this->requireRole(slug: $slug, roles: ['owners', 'editors', 'viewers']);
		if ($application instanceof JSONResponse) {
			return $application;
		}

		return new JSONResponse(data: $this->statusData(application: $application), statusCode: Http::STATUS_OK);
	}//end status()

	/**
	 * The sync status of one application.
	 *
	 * @param array<string,mixed> $application The application.
	 *
	 * @return array<string,mixed>
	 */
	private function statusData(array $application): array {
		$brokerAvailable = $this->syncService->isBrokerAvailable();

		return [
			'githubRepo' => ($application['githubRepo'] ?? null),
			'githubDefaultBranch' => ($application['githubDefaultBranch'] ?? null),
			// Production pushes to the default branch, every other version to its own (lifecycle-git-branches).
			'productionVersion' => ($application['productionVersion'] ?? null),
			'lastPushedSha' => $this->syncSha(application: $application, field: 'lastPushedSha'),
			'lastPulledSha' => $this->syncSha(application: $application, field: 'lastPulledSha'),
			'brokerCredentialAvailable' => $brokerAvailable,
			'publishAvailable' => $brokerAvailable,
		];
	}//end statusData()

	/**
	 * Owner-gate helper: load the app (404) then require the OWNER role (403).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,mixed>|JSONResponse The Application object, or an error response.
	 */
	private function requireOwner(string $slug): array|JSONResponse {
		return $this->requireRole(slug: $slug, roles: ['owners']);
	}//end requireOwner()

	/**
	 * Load the app (404) and require the caller hold any of the given roles (403).
	 * Admin power does NOT auto-grant (allowAdminBypass=false), matching REQ-OBV-110.
	 *
	 * @param string $slug The Application slug.
	 * @param array<int,string> $roles The role buckets that authorise the call.
	 *
	 * @return array<string,mixed>|JSONResponse The Application object, or an error response.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private function requireRole(string $slug, array $roles): array|JSONResponse {
		$caller = $this->userSession->getUser();
		if ($caller === null) {
			return $this->error(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$application = $this->syncService->loadApplicationBySlug(slug: $slug);
		// Another organisation's scoped app answers like an unknown one, before any role (REQ-BQOS-002).
		if ($application === null || $this->permissionResolver->seesApplication(application: $application, caller: $caller) === false) {
			return $this->error(code: 'application_not_found', status: Http::STATUS_NOT_FOUND);
		}

		$allowed = $this->roleAllowed(application: $application, roles: $roles);
		if ($allowed === false) {
			return $this->error(code: 'forbidden', status: Http::STATUS_FORBIDDEN);
		}

		return $application;
	}//end requireRole()

	/**
	 * Whether the signed-in caller holds one of the roles on the application (no admin bypass).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<int,string>   $roles       The role buckets that authorise the call.
	 *
	 * @return bool
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) LiveVersionWriteGuard::permissionsOf is a pure read of the permissions block.
	 */
	private function roleAllowed(array $application, array $roles): bool {
		$caller = $this->userSession->getUser();
		if ($caller === null) {
			return false;
		}

		return $this->permissionResolver->matchesCaller(
			permissions: LiveVersionWriteGuard::permissionsOf(application: $application),
			caller: $caller,
			userGroups: $this->permissionResolver->resolveUserGroups(user: $caller),
			allowAdminBypass: false,
			roles: $roles
		);
	}//end roleAllowed()

	/**
	 * Map a service outcome array to a JSONResponse (ok → okStatus, else 4xx).
	 *
	 * @param array<string,mixed> $result The service result carrying `outcome`.
	 * @param int $okStatus The status for a successful outcome.
	 *
	 * @return JSONResponse
	 */
	private function outcomeResponse(array $result, int $okStatus): JSONResponse {
		$outcome = (string)($result['outcome'] ?? GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE);
		if ($outcome === GitHubAppSyncServiceInterface::OUTCOME_OK) {
			return new JSONResponse(data: $result, statusCode: $okStatus);
		}

		$status = match ($outcome) {
			GitHubAppSyncServiceInterface::OUTCOME_NOT_LINKED, 'version_not_found' => Http::STATUS_BAD_REQUEST,
			GitHubAppSyncServiceInterface::OUTCOME_PUSH_CONFLICT => Http::STATUS_CONFLICT,
			GitHubAppSyncServiceInterface::OUTCOME_BROKER_UNAVAILABLE, GitHubAppSyncServiceInterface::OUTCOME_BROKER_DENIED => Http::STATUS_FORBIDDEN,
			// GitHub refused on permissions grounds — a 403 answer, not a 502
			// transport failure. Reporting it as a gateway error is what sends
			// the reader at the network instead of at the token's scopes.
			GitHubAppSyncServiceInterface::OUTCOME_FORBIDDEN => Http::STATUS_FORBIDDEN,
			default => Http::STATUS_BAD_GATEWAY,
		};

		return new JSONResponse(data: ['error' => $outcome], statusCode: $status);
	}//end outcomeResponse()

	/**
	 * This request's GitHub sync parameters.
	 *
	 * @return SyncRequestParamsInterface
	 */
	private function params(): SyncRequestParamsInterface {
		return (new HelperFactory())->syncRequestParams(request: $this->request);
	}//end params()

	/**
	 * The acting session UID, or null.
	 *
	 * @return string|null
	 */
	private function uid(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return $user->getUID();
	}//end uid()

	/**
	 * The sha the app's last push or pull left it at, as GitHubAppSyncService stamped it.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string              $field       `lastPushedSha` or `lastPulledSha`.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/github-app-sync/spec.md#scenario-status-reports-the-linked-repo-and-provenance
	 */
	private function syncSha(array $application, string $field): ?string {
		$sha = ($application[$field] ?? null);
		if (is_string($sha) === false || $sha === '') {
			return null;
		}

		return $sha;
	}//end syncSha()

	/**
	 * Build a uniform error JSONResponse.
	 *
	 * @param string $code The error code.
	 * @param int $status The HTTP status code.
	 *
	 * @return JSONResponse
	 */
	private function error(string $code, int $status): JSONResponse {
		return new JSONResponse(data: ['error' => $code], statusCode: $status);
	}//end error()
}//end class
