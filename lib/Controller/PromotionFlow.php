<?php

/**
 * Buildiq PromotionFlow
 *
 * The steps of a promotion request: load the app and version, check the caller's role, promote, or answer why not.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One promotion request, from the caller to the answer.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class PromotionFlow {

	/**
	 * The loader of the app and version the request names.
	 *
	 * @var PromotionSourceLoader
	 */
	private readonly PromotionSourceLoader $sources;

	/**
	 * The check of who may promote and who may release.
	 *
	 * @var PromotionAccessGuard
	 */
	private readonly PromotionAccessGuard $access;

	/**
	 * The mapper from a thrown error to its response.
	 *
	 * @var PromotionErrorResponder
	 */
	private readonly PromotionErrorResponder $responder;

	/**
	 * Constructor.
	 *
	 * @param IRequest                         $request            The current HTTP request
	 * @param LoggerInterface                  $logger             PSR logger
	 * @param ObjectServiceInterface           $objectService      OR object surface (load source + parent)
	 * @param VersionPromotionServiceInterface $promotionService   Imperative promotion flow owner
	 * @param PermissionResolverInterface      $permissionResolver Shared permission-grammar resolver
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
		LoggerInterface $logger,
		ObjectServiceInterface $objectService,
		private readonly VersionPromotionServiceInterface $promotionService,
		PermissionResolverInterface $permissionResolver,
	) {
		$this->sources   = new PromotionSourceLoader(objectService: $objectService, logger: $logger);
		$this->access    = new PromotionAccessGuard(permissionResolver: $permissionResolver);
		$this->responder = new PromotionErrorResponder(logger: $logger);

	}//end __construct()

	/**
	 * Promote a source ApplicationVersion to its `promotesTo` neighbour.
	 *
	 * @param IUser|null $user        The signed-in user, null when nobody is signed in.
	 * @param string     $appUuid     Parent Application UUID (path param)
	 * @param string     $versionUuid Source ApplicationVersion UUID (path param)
	 *
	 * @return JSONResponse 200 + updated target on success, error envelope otherwise
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function promote(?IUser $user, string $appUuid, string $versionUuid): JSONResponse {
		if ($user === null) {
			return $this->responder->unauthenticated();
		}

		try {
			$application = $this->sources->loadApplication(uuid: $appUuid);
			if ($application === null) {
				return $this->responder->notFound(detail: 'Application ' . $appUuid . ' not found');
			}

			$source = $this->sources->loadVersion(uuid: $versionUuid);
			if ($source === null) {
				return $this->responder->notFound(detail: 'ApplicationVersion ' . $versionUuid . ' not found');
			}

			// IDOR-safe: verify the source's parent matches the URL appUuid.
			if ((string)($source['application'] ?? '') !== $appUuid) {
				return $this->responder->notFound(detail: 'ApplicationVersion ' . $versionUuid . ' does not belong to Application ' . $appUuid);
			}

			return $this->release(application: $application, source: $source, user: $user);
		} catch (Throwable $e) {
			return $this->responder->mapExceptionToResponse(error: $e);
		}//end try

	}//end promote()

	/**
	 * Promote the source version once the caller's role allows it.
	 *
	 * @param array<string,mixed> $application The parent Application.
	 * @param array<string,mixed> $source      The version to promote.
	 * @param IUser               $user        The signed-in user.
	 *
	 * @return JSONResponse The promoted version, or the owner-required refusal.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is pure.
	 */
	private function release(array $application, array $source, IUser $user): JSONResponse {
		// RBAC check (spec REQ-OBVP-007): owners + editors only, NC admins NOT auto-granted.
		$this->access->assertEditorOrOwner(application: $application, user: $user);
		// Only an owner changes what is live: promoting onto production is a release (REQ-BQCV-027).
		$byOwner = $this->access->isOwner(application: $application, user: $user);
		if ($this->access->ownerRequired(application: $application, source: $source, byOwner: $byOwner) === true) {
			return $this->responder->ownerRequired();
		}

		$override = ReleaseOverride::fromRequest(param: $this->request->getParam('override'), userId: $user->getUID(), byOwner: $byOwner);

		$updated = $this->promotionService->promote(source: $source, strategy: (string)$this->request->getParam('strategy', ''), override: $override);
		return $this->responder->promoted(version: $updated);

	}//end release()
}//end class
