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
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Controller exposing the promotion endpoint.
 */
class VersionPromotionController extends Controller {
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
		return $this->flow()->promote(user: $this->userSession->getUser(), appUuid: $appUuid, versionUuid: $versionUuid);

	}//end promote()

	/**
	 * The steps of one promotion request.
	 *
	 * @return PromotionFlow
	 */
	private function flow(): PromotionFlow {
		return new PromotionFlow(
			request: $this->request,
			logger: $this->logger,
			objectService: $this->objectService,
			promotionService: $this->promotionService,
			permissionResolver: $this->permissionResolver
		);

	}//end flow()
}//end class
