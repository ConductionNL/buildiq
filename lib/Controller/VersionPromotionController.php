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

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Service\PromotionAccess;
use OCA\Buildiq\Service\PromotionFailureResponder;
use OCA\Buildiq\Support\ReleaseOverride;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Throwable;

/**
 * Controller exposing the promotion endpoint.
 */
class VersionPromotionController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request
	 * @param IUserSession $userSession Current NC user session
	 * @param VersionPromotionServiceInterface $promotionService Imperative promotion flow owner
	 * @param PromotionAccess $access Loads the app and version and checks the caller's role on the app
	 * @param PromotionFailureResponder $failures Maps a failed promotion to its HTTP answer
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly VersionPromotionServiceInterface $promotionService,
		private readonly PromotionAccess $access,
		private readonly PromotionFailureResponder $failures,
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
			return $this->failures->respond(error: $e);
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
		$application = $this->access->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return $this->notFound(detail: 'Application ' . $appUuid . ' not found');
		}

		$source = $this->access->loadVersion(uuid: $versionUuid);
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
		$this->access->assertEditorOrOwner(application: $application, user: $user);
		// Only an owner changes what is live: promoting onto production is a release (REQ-BQCV-027).
		$byOwner = $this->access->isOwner(application: $application, user: $user);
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
	 */
	private function ownerRequired(array $pair, bool $byOwner): ?JSONResponse {
		if ($this->access->releaseNeedsOwner(application: $pair['application'], source: $pair['source'], byOwner: $byOwner) === false) {
			return null;
		}

		return $this->errorResponse(
			code: 'buildiq.rbac.owner_required',
			detail: 'Only an owner of the app releases a version to production.',
			status: Http::STATUS_FORBIDDEN
		);
	}//end ownerRequired()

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
