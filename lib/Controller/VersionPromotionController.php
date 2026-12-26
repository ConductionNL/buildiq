<?php

/**
 * Buildiq VersionPromotionController
 *
 * REST surface for the manual promotion flow described in
 * `openbuild-version-promotion` / ADR-002. Exposes a single endpoint:
 *
 *   POST /index.php/apps/buildiq/api/applications/{appUuid}/versions/{versionUuid}/promote
 *
 * Body: `{ "strategy": "start-with-source-data" | "migrate-existing-data" |
 *          "empty-start", "confirmAppSlug": "<slug>" }`.
 *
 * The endpoint carries `#[NoAdminRequired]` per spec REQ-OBVP-001 — the
 * authorisation check is per-Application RBAC (owners + editors only),
 * NOT Nextcloud admin (deliberate constraint per spec REQ-OBVP-007).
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-67
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Exception\InvalidStrategyException;
use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Exception\VersionPromotionException;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\ProductionVersion;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller exposing the promotion endpoint.
 */
class VersionPromotionController extends Controller {
	/**
	 * Roles allowed to invoke promotion (spec REQ-OBVP-007).
	 *
	 * @var array<int,string>
	 */
	private const WRITE_ROLES = ['owners', 'editors'];

	/**
	 * The role allowed to promote onto production past failing tests (REQ-BQRT-004).
	 *
	 * @var array<int,string>
	 */
	private const OWNER_ROLES = ['owners'];

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request
	 * @param LoggerInterface $logger PSR logger
	 * @param ObjectServiceInterface $objectService OR object surface (load source + parent)
	 * @param IUserSession $userSession Current NC user session
	 * @param VersionPromotionServiceInterface $promotionService Imperative promotion flow owner
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver (H1 fix)
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly IUserSession $userSession,
		private readonly VersionPromotionServiceInterface $promotionService,
		private readonly PermissionResolverInterface $permissionResolver,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Promote a source ApplicationVersion to its `promotesTo` neighbour.
	 *
	 * Wired in `appinfo/routes.php` under name `VersionPromotion#promote`.
	 * Annotated `#[NoAdminRequired]` per spec REQ-OBVP-001 — auth is
	 * per-Application RBAC, not Nextcloud admin (spec REQ-OBVP-007).
	 *
	 * @param string $appUuid Parent Application UUID (path param)
	 * @param string $versionUuid Source ApplicationVersion UUID (path param)
	 *
	 * @return JSONResponse 200 + updated target on success, error envelope otherwise
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 5, period: 60)]
	public function promote(string $appUuid, string $versionUuid): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->errorResponse(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$pair = $this->loadPair(appUuid: $appUuid, versionUuid: $versionUuid);
			if ($pair instanceof JSONResponse) {
				return $pair;
			}

			return $this->release(pair: $pair, user: $user);
		} catch (Throwable $e) {
			return $this->mapExceptionToResponse(error: $e);
		}//end try
	}//end promote()

	/**
	 * Load the app and the version to promote, or answer why not.
	 *
	 * @param string $appUuid     The Application uuid from the URL.
	 * @param string $versionUuid The ApplicationVersion uuid from the URL.
	 *
	 * @return array{application: array<string,mixed>, source: array<string,mixed>}|JSONResponse The pair, or a 404.
	 */
	private function loadPair(string $appUuid, string $versionUuid): array|JSONResponse {
		$application = $this->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return $this->notFound(detail: 'Application ' . $appUuid . ' not found');
		}

		$source = $this->loadVersion(uuid: $versionUuid);
		if ($source === null) {
			return $this->notFound(detail: 'ApplicationVersion ' . $versionUuid . ' not found');
		}

		// IDOR-safe — verify the source's parent matches the URL appUuid.
		if ((string)($source['application'] ?? '') !== $appUuid) {
			return $this->notFound(detail: 'ApplicationVersion ' . $versionUuid . ' does not belong to Application ' . $appUuid);
		}

		return ['application' => $application, 'source' => $source];
	}//end loadPair()

	/**
	 * The 404 envelope of a promotion whose app or version cannot be found.
	 *
	 * @param string $detail What was not found.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	private function notFound(string $detail): JSONResponse {
		return $this->errorResponse(code: 'not_found', detail: $detail, status: Http::STATUS_NOT_FOUND);
	}//end notFound()

	/**
	 * Promote the source version once the caller's role allows it.
	 *
	 * @param array{application: array<string,mixed>, source: array<string,mixed>} $pair The app and version.
	 * @param IUser                                                               $user The signed-in user.
	 *
	 * @return JSONResponse The promoted version, or the owner-required refusal.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is pure.
	 */
	private function release(array $pair, IUser $user): JSONResponse {
		$application = $pair['application'];
		$source = $pair['source'];

		// RBAC check (spec REQ-OBVP-007) — owners + editors only;
		// NC admins NOT auto-granted.
		$this->assertEditorOrOwner(application: $application, user: $user);
		// Only an owner changes what is live: promoting onto production is a release (REQ-BQCV-027).
		$byOwner = $this->isOwner(application: $application, user: $user);
		$refusal = $this->ownerRequired(pair: $pair, byOwner: $byOwner);
		if ($refusal !== null) {
			return $refusal;
		}

		$override = ReleaseOverride::fromRequest(param: $this->request->getParam('override'), userId: $user->getUID(), byOwner: $byOwner);

		$updated = $this->promotionService->promote(source: $source, strategy: (string)$this->request->getParam('strategy', ''), override: $override);
		return new JSONResponse(data: $updated, statusCode: Http::STATUS_OK);
	}//end release()

	/**
	 * The 403 for a non-owner promoting onto production, or null when the release may go on.
	 *
	 * @param array{application: array<string, mixed>, source: array<string, mixed>} $pair    The application and the source version.
	 * @param bool                                                                    $byOwner Whether the caller owns the app.
	 *
	 * @return JSONResponse|null The refusal, or null.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The flag is the caller's ownership, already resolved.
	 * @SuppressWarnings(PHPMD.StaticAccess) ProductionVersion is a pure check with no collaborators.
	 */
	private function ownerRequired(array $pair, bool $byOwner): ?JSONResponse {
		$toProduction = ProductionVersion::isProduction(application: $pair['application'], version: ($pair['source']['promotesTo'] ?? null));
		if ($byOwner === true || $toProduction === false) {
			return null;
		}

		return $this->errorResponse(
			code: 'buildiq.rbac.owner_required',
			detail: 'Only an owner of the app releases a version to production.',
			status: Http::STATUS_FORBIDDEN
		);
	}//end ownerRequired()

	/**
	 * Map a thrown exception to its HTTP response.
	 *
	 * Split out from {@see promote()} to keep the controller method below
	 * PHPMD's cyclomatic-complexity threshold and to keep the response
	 * mapping in one auditable surface (spec REQ-OBVP-001..-009).
	 *
	 * @param Throwable $error The thrown exception
	 *
	 * @return JSONResponse Error envelope with the spec-defined code + status
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-67
	 */
	private function mapExceptionToResponse(Throwable $error): JSONResponse {
		$rejection = $this->rejectionResponse(error: $error);
		if ($rejection !== null) {
			return $rejection;
		}

		if ($error instanceof VersionLockedException) {
			return $this->buildLockedResponse(error: $error);
		}

		if ($error instanceof PromotionFailedException) {
			return $this->promotionFailedResponse(error: $error);
		}

		return $this->unexpectedFailureResponse(error: $error);
	}//end mapExceptionToResponse()

	/**
	 * The 500 answer for a promotion the strategy itself could not finish.
	 *
	 * @param PromotionFailedException $error The failure.
	 *
	 * @return JSONResponse
	 */
	private function promotionFailedResponse(PromotionFailedException $error): JSONResponse {
		$this->logger->error('Buildiq: promotion failed (500): ' . $error->getMessage(), ['exception' => $error]);
		return new JSONResponse(
			data: [
				'error' => $error->getErrorCode(),
				'strategy' => $error->getStrategy(),
				'message' => $error->getMessage(),
			],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end promotionFailedResponse()

	/**
	 * The 500 answer for a failure nothing above recognises.
	 *
	 * @param Throwable $error The failure.
	 *
	 * @return JSONResponse
	 */
	private function unexpectedFailureResponse(Throwable $error): JSONResponse {
		$this->logger->error(
			'Buildiq: VersionPromotionController::promote unexpected failure: ' . $error->getMessage(),
			['exception' => $error]
		);
		return $this->errorResponse(
			code: 'internal_error',
			detail: $error->getMessage(),
			status: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end unexpectedFailureResponse()

	/**
	 * The response to a rejected promotion (no target, invalid strategy,
	 * missing role), or null for any other error.
	 *
	 * @param Throwable $error The caught error.
	 *
	 * @return JSONResponse|null
	 */
	private function rejectionResponse(Throwable $error): JSONResponse|null {
		if ($error instanceof VersionPromotionException) {
			return $this->promotionRejection(error: $error);
		}

		if ($error instanceof ReleaseTestsFailedException) {
			$this->logger->info('Buildiq: promote rejected (tests failed): ' . $error->getMessage());
			return new JSONResponse(
				data: ['error' => $error->getErrorCode(), 'detail' => $error->getMessage(), 'testRun' => $error->getRun()],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		if ($error instanceof ReleaseOverrideRefusedException) {
			$this->logger->info('Buildiq: promote rejected (override refused): ' . $error->getMessage());
			return $this->errorResponse(
				code: $error->getErrorCode(),
				detail: $error->getMessage(),
				status: $error->getStatus()
			);
		}

		return null;
	}//end rejectionResponse()

	/**
	 * Map a promotion rejection (no target, invalid strategy, missing role) to its
	 * response, or null for a promotion error this endpoint does not reject on.
	 *
	 * @param VersionPromotionException $error The caught promotion error.
	 *
	 * @return JSONResponse|null
	 */
	private function promotionRejection(VersionPromotionException $error): JSONResponse|null {
		$rejection = match (true) {
			$error instanceof NoPromoteTargetException => ['no target', Http::STATUS_UNPROCESSABLE_ENTITY],
			$error instanceof InvalidStrategyException => ['invalid strategy', Http::STATUS_BAD_REQUEST],
			$error instanceof InsufficientPermissionException => ['rbac', Http::STATUS_FORBIDDEN],
			default => null,
		};
		if ($rejection === null) {
			return null;
		}

		$this->logger->info('Buildiq: promote rejected (' . $rejection[0] . '): ' . $error->getMessage());
		return $this->errorResponse(code: $error->getErrorCode(), detail: $error->getMessage(), status: $rejection[1]);
	}//end promotionRejection()

	/**
	 * Build the 409 response for a VersionLockedException with optional lock context.
	 *
	 * @param VersionLockedException $error The contention exception
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 */
	private function buildLockedResponse(VersionLockedException $error): JSONResponse {
		$this->logger->info('Buildiq: promote rejected (locked): ' . $error->getMessage());
		$body = [
			'error' => $error->getErrorCode(),
			'detail' => $error->getMessage(),
		];

		if ($error->getLockedBy() !== null) {
			$body['lockedBy'] = $error->getLockedBy();
		}

		if ($error->getExpiresAt() !== null) {
			$body['expiresAt'] = $error->getExpiresAt();
		}

		return new JSONResponse(data: $body, statusCode: Http::STATUS_CONFLICT);
	}//end buildLockedResponse()

	/**
	 * Load the parent Application by UUID via OR's object service.
	 *
	 * `ObjectService::find()` throws when the object is not found rather than
	 * returning null, so without this catch the caller's `null` branch — the
	 * 404 — was unreachable and a missing Application became a 500.
	 *
	 * @param string $uuid Application UUID
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadApplication(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: Application {uuid} could not be loaded: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadApplication()

	/**
	 * Load an ApplicationVersion by UUID via OR's object service.
	 *
	 * Same shape as {@see loadApplication()}: `ObjectService::find()` throws
	 * on a miss rather than returning null, so the caller's 404 branch only
	 * becomes reachable once that is caught here.
	 *
	 * @param string $uuid ApplicationVersion UUID
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadVersion(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: ApplicationVersion {uuid} could not be loaded: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadVersion()

	/**
	 * Verify the calling user holds `owners` or `editors` role on the Application.
	 *
	 * Spec REQ-OBVP-007 — NC admins are NOT auto-granted. The check is
	 * performed in-controller (NOT via `#[AuthorizedAdminSetting]`) so it
	 * does not collide with the `#[NoAdminRequired]` annotation.
	 *
	 * @param array<string,mixed> $application Application data
	 * @param IUser $user Current Nextcloud user
	 *
	 * @return void
	 *
	 * @throws InsufficientPermissionException When the user lacks owner/editor role
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
	 */
	private function assertEditorOrOwner(array $application, IUser $user): void {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			throw new InsufficientPermissionException(
				message: 'Application has no permissions block; no caller may promote.'
			);
		}

		// Use PermissionResolver for consistent grammar (H1 fix).
		// NC admin bypass is NOT applied here (spec REQ-OBVP-007 — allowAdminBypass:false).
		$userGroups = $this->permissionResolver->resolveUserGroups($user);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $userGroups,
			allowAdminBypass: false,
			roles: self::WRITE_ROLES
		);

		if ($allowed === true) {
			return;
		}

		throw new InsufficientPermissionException(
			message: 'User ' . $user->getUID() . ' is not an owner or editor on Application '
				. (string)($application['slug'] ?? ($application['id'] ?? '?'))
		);
	}//end assertEditorOrOwner()

	/**
	 * Whether the calling user owns the Application: only an owner may release
	 * past failing tests (lifecycle-release-test-gate REQ-BQRT-004). NC admins
	 * are not auto-granted, as for the promotion itself.
	 *
	 * @param array<string,mixed> $application Application data
	 * @param IUser $user Current Nextcloud user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	private function isOwner(array $application, IUser $user): bool {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return false;
		}

		return $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: self::OWNER_ROLES
		);
	}//end isOwner()

	/**
	 * Build a uniform error envelope.
	 *
	 * @param string $code Error code
	 * @param string|null $detail Optional detail message
	 * @param int $status HTTP status code
	 *
	 * @return JSONResponse
	 */
	private function errorResponse(string $code, ?string $detail = null, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end errorResponse()
}//end class
