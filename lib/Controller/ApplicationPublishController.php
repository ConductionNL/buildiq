<?php

/**
 * Buildiq Application Publish Controller
 *
 * Exposes the explicit publish / unpublish action that flips an Application's
 * `status` between `draft` and `published`. Only a `published` Application is
 * surfaced in the Nextcloud top-bar app menu (AppNavigationService gates on
 * `status == published`), so publishing is the deliberate "go live" step for a
 * virtual app.
 *
 * Authorisation is per-Application RBAC — OWNERS only (editors may save drafts
 * but not publish, per the Application schema), with the Nextcloud admin bypass.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ApplicationDeletionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ManifestFormDestinationsInterface;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\VirtualAppCredentialRegistrarInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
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
 * Controller exposing the Application publish / unpublish endpoints.
 */
class ApplicationPublishController extends Controller {
	/**
	 * Roles allowed to publish/unpublish — owners only (editors cannot publish).
	 *
	 * @var array<int,string>
	 */
	private const PUBLISH_ROLES = ['owners'];

	/**
	 * Application status indicating the app is live (listed in the app menu).
	 */
	private const STATUS_PUBLISHED = 'published';

	/**
	 * Application status indicating the app is hidden from the app menu.
	 */
	private const STATUS_DRAFT = 'draft';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request
	 * @param LoggerInterface $logger PSR logger
	 * @param ObjectServiceInterface $objectService OR object surface (load + save)
	 * @param IUserSession $userSession Current NC user session
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver
	 * @param ApplicationDeletionServiceInterface $deletionService Full-teardown service for delete
	 * @param VirtualAppCredentialRegistrarInterface $credentialRegistrar Onboards a published credentials[]-declaring app to the broker
	 * @param ManifestResolverServiceInterface|null $manifests Resolves the manifest a publish makes live
	 * @param ManifestFormDestinationsInterface|null $formDestinations Checks its form pages against their destinations
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly IUserSession $userSession,
		private readonly PermissionResolverInterface $permissionResolver,
		private readonly ApplicationDeletionServiceInterface $deletionService,
		private readonly VirtualAppCredentialRegistrarInterface $credentialRegistrar,
		private readonly ?ManifestResolverServiceInterface $manifests = null,
		private readonly ?ManifestFormDestinationsInterface $formDestinations = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Publish an Application (status → published), making it appear in the menu.
	 *
	 * Wired in `appinfo/routes.php` under name `applicationPublish#publish`.
	 * `#[NoAdminRequired]` — auth is per-Application owner RBAC, not NC admin.
	 *
	 * @param string $appUuid Parent Application UUID (path param)
	 *
	 * @return JSONResponse 200 + updated application, or an error envelope
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function publish(string $appUuid): JSONResponse {
		return $this->setStatus(appUuid: $appUuid, status: self::STATUS_PUBLISHED);
	}//end publish()

	/**
	 * Unpublish an Application (status → draft), removing it from the menu.
	 *
	 * Wired in `appinfo/routes.php` under name `applicationPublish#unpublish`.
	 *
	 * @param string $appUuid Parent Application UUID (path param)
	 *
	 * @return JSONResponse 200 + updated application, or an error envelope
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function unpublish(string $appUuid): JSONResponse {
		return $this->setStatus(appUuid: $appUuid, status: self::STATUS_DRAFT);
	}//end unpublish()

	/**
	 * Delete an Application and the app wrapper it owns (versions, routes). The
	 * optional `deleteData` request param opts into ALSO deleting the
	 * per-version registers and every object stored in them; by default that
	 * data is preserved. Owner-only (admin bypass). Wired as
	 * `applicationPublish#destroy`.
	 *
	 * `deleteData` is read from the request (not a typed bool method arg) and
	 * resolved safe-by-default via {@see wantsDataPurge()}: only an explicit
	 * affirmative purges. This deliberately does NOT rely on PHP/Nextcloud
	 * stringy-bool coercion for an irreversible action.
	 *
	 * `orphanedResources` is a FAILURE list, not an inventory of what the
	 * delete left standing: it names the resources this call tried to remove
	 * and could not. The normal answer is an empty array, including the
	 * ordinary `deleteData: false` case, where the registers and their objects
	 * are kept on purpose and so were never attempted. Read as an inventory it
	 * says the opposite of what it means, which is how it was read during the
	 * demo review of 2026-09-19.
	 *
	 * @param string $appUuid Parent Application UUID (path param)
	 *
	 * @return JSONResponse 200 + `{deleted, orphanedResources}`, or an error envelope
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function destroy(string $appUuid): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['error' => 'unauthenticated'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			return $this->deleteAs(user: $user, appUuid: $appUuid);
		} catch (InsufficientPermissionException $e) {
			return new JSONResponse(data: ['error' => 'forbidden', 'detail' => $e->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: delete failed for {uuid}: {message}',
				['uuid' => $appUuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return new JSONResponse(data: ['error' => 'internal_error', 'detail' => $e->getMessage()], statusCode: Http::STATUS_INTERNAL_SERVER_ERROR);
		}//end try
	}//end destroy()

	/**
	 * Delete the application for its owner and answer what was left behind.
	 *
	 * @param IUser  $user    The caller.
	 * @param string $appUuid Parent Application UUID.
	 *
	 * @return JSONResponse
	 *
	 * @throws InsufficientPermissionException When the caller is not an owner.
	 */
	private function deleteAs(IUser $user, string $appUuid): JSONResponse {
		$application = $this->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return new JSONResponse(data: ['error' => 'not_found', 'detail' => 'Application ' . $appUuid . ' not found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		$this->assertOwner(application: $application, user: $user);
		$orphaned = $this->deleteApplicationRecords(appUuid: $appUuid, appSlug: (string)($application['slug'] ?? ''));


		return new JSONResponse(data: ['deleted' => true, 'orphanedResources' => $orphaned], statusCode: Http::STATUS_OK);
	}//end deleteAs()

	/**
	 * Delete the application, wiping its data only when the request opts in.
	 *
	 * @param string $appUuid The Application UUID.
	 * @param string $appSlug The Application slug.
	 *
	 * @return array<int,string> The resources that could not be removed.
	 */
	private function deleteApplicationRecords(string $appUuid, string $appSlug): array {
		if ($this->wantsDataPurge() === true) {
			return $this->deletionService->deleteApplicationAndData(appUuid: $appUuid, appSlug: $appSlug);
		}

		return $this->deletionService->deleteApplication(appUuid: $appUuid, appSlug: $appSlug);
	}//end deleteApplicationRecords()

	/**
	 * Resolve the destructive data-purge opt-in from the request, safe-by-default.
	 *
	 * The `deleteData` flag is read raw here rather than as a typed `bool`
	 * method argument, so it does NOT inherit PHP/Nextcloud stringy-bool
	 * coercion (where any non-empty, non-'false' string casts to true) for an
	 * IRREVERSIBLE action. Only an explicit affirmative — the string '1'/'true'
	 * or a literal true/1 from a JSON body — opts into the purge; every other,
	 * ambiguous, empty, or absent value preserves the data. So a hand-crafted
	 * `?deleteData=no` / `off` / `preview` can never trigger a wipe. The
	 * frontend's `deleteData: 1|0` contract maps cleanly onto this.
	 *
	 * @return bool True only when the caller explicitly opted into a data purge.
	 */
	private function wantsDataPurge(): bool {
		$raw = $this->request->getParam('deleteData', false);
		if (is_string($raw) === true) {
			$raw = strtolower(trim($raw));
		}

		return ($raw === true || $raw === 1 || $raw === '1' || $raw === 'true');
	}//end wantsDataPurge()

	/**
	 * The destination findings on the form pages of the manifest a publish makes live.
	 *
	 * @param array<string, mixed> $application The Application.
	 * @param IUser $user The publishing user.
	 *
	 * @return array<int, array<string, mixed>> The findings; empty when every form is accepted.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	private function formFindings(array $application, IUser $user): array {
		if ($this->manifests === null || $this->formDestinations === null) {
			return [];
		}

		$slug = (string)($application['slug'] ?? '');
		$manifest = null;
		if ($slug !== '') {
			$manifest = $this->manifests->resolve(appSlug: $slug, versionSlug: null, caller: $user);
		}

		if (is_array($manifest) === false) {
			$manifest = ($application['manifest'] ?? null);
		}

		if (is_array($manifest) === false) {
			return [];
		}

		return $this->formDestinations->findings(manifest: $manifest);
	}//end formFindings()

	/**
	 * Flip an Application's status after an owner-only RBAC check.
	 *
	 * @param string $appUuid The Application UUID.
	 * @param string $status Target status (`published` or `draft`).
	 *
	 * @return JSONResponse
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function setStatus(string $appUuid, string $status): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(
				data: ['error' => 'unauthenticated'],
				statusCode: Http::STATUS_UNAUTHORIZED
			);
		}

		try {
			return $this->changeStatus(appUuid: $appUuid, status: $status, user: $user);
		} catch (InsufficientPermissionException $e) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'detail' => $e->getMessage()],
				statusCode: Http::STATUS_FORBIDDEN
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: publish/unpublish failed for {uuid}: {message}',
				['uuid' => $appUuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return new JSONResponse(
				data: ['error' => 'internal_error', 'detail' => $e->getMessage()],
				statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}//end try
	}//end setStatus()

	/**
	 * Flip the status of an Application the caller owns.
	 *
	 * @param string $appUuid The Application UUID.
	 * @param string $status  Target status (`published` or `draft`).
	 * @param IUser  $user    The caller.
	 *
	 * @return JSONResponse
	 *
	 * @throws InsufficientPermissionException When the caller does not own the Application.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function changeStatus(string $appUuid, string $status, IUser $user): JSONResponse {
		$application = $this->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return new JSONResponse(
				data: ['error' => 'not_found', 'detail' => 'Application ' . $appUuid . ' not found'],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		$this->assertOwner(application: $application, user: $user);

		// Decision 179/189: the pages saved as a draft may carry destination
		// findings; publishing makes them live, so it needs zero.
		$blocked = $this->publishBlocked(application: $application, user: $user, status: $status);
		if ($blocked !== null) {
			return $blocked;
		}

		// Strip the OR-managed metadata envelope before writing back — the
		// save path expects the bare object data + the uuid (mirrors how
		// ApplicationCreationService updates the Application). goLive() below
		// reads this stripped copy too.
		unset($application['@self']);
		$application['status'] = $status;
		$saved = $this->saveApplication(application: $application, appUuid: $appUuid);

		// On go-live, onboard the app to the credential broker when its
		// manifest declares credentials[]. Best-effort + never-throw — a
		// broker/Doriath hiccup must not fail the publish (see registrar).
		if ($status === self::STATUS_PUBLISHED) {
			$this->goLive(application: $application, user: $user, appUuid: $appUuid);
		}

		return new JSONResponse(
			data: [
				'status' => $status,
				'application' => ObjectRecord::toArray(object: $saved),
			],
			statusCode: Http::STATUS_OK
		);
	}//end changeStatus()

	/**
	 * Write an Application back under its uuid.
	 *
	 * @param array<string,mixed> $application The bare Application data, envelope stripped.
	 * @param string              $appUuid     The Application UUID.
	 *
	 * @return mixed The saved object.
	 */
	private function saveApplication(array $application, string $appUuid): mixed {
		return $this->objectService->saveObject(
			object: $application,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
						register: VersionPromotionServiceInterface::REGISTER_SLUG,
						schema: VersionPromotionServiceInterface::APPLICATION_SCHEMA
					),
				uuid: $appUuid
			)
		);
	}//end saveApplication()

	/**
	 * The 422 response refusing to publish forms that carry destination findings,
	 * or null when the status change may go ahead.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param IUser               $user        The caller.
	 * @param string              $status      Target status.
	 *
	 * @return JSONResponse|null
	 */
	private function publishBlocked(array $application, IUser $user, string $status): JSONResponse|null {
		if ($status !== self::STATUS_PUBLISHED) {
			return null;
		}

		$findings = $this->formFindings(application: $application, user: $user);
		if ($findings !== []) {
			return new JSONResponse(
				data: [
					'error' => 'destination_findings',
					'message' => sprintf(
						'This app cannot be published: its forms have %d point(s) their destination refuses. Each one is marked on its field in the page designer.',
						count($findings)
					),
					'findings' => $findings,
				],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		return null;
	}//end publishBlocked()

	/**
	 * Onboard a published app to the credential broker and its route index.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param IUser               $user        The caller.
	 * @param string              $appUuid     The Application UUID.
	 *
	 * @return void
	 */
	private function goLive(array $application, IUser $user, string $appUuid): void {
		$slug = (string)($application['slug'] ?? '');
		if ($slug !== '') {
			$this->credentialRegistrar->onPublish(slug: $slug, caller: $user);
			$this->ensureBuiltAppRoute(slug: $slug, applicationUuid: $appUuid);
		}
	}//end goLive()

	/**
	 * Idempotently ensure a BuiltAppRoute index object exists for this slug.
	 *
	 * `ApplicationsController::getManifest` resolves a virtual-app slug to its
	 * Application UUID through this object — without it a published app is
	 * still unreachable by slug (404 `not_found` from the manifest/builder
	 * endpoints) even though its status says published. Only the app-creation
	 * WIZARD created this object (at creation time, atomically with going
	 * live); any app that starts as a draft and is published later — via the
	 * local-template, remote-registry, or GitHub-shop install paths — never
	 * got one. This closes that gap at the one place every publish path goes
	 * through: the explicit publish action itself.
	 *
	 * Best-effort + never-throw, matching {@see credentialRegistrar->onPublish()}
	 * immediately above this call — a routing hiccup must not fail the publish
	 * itself; the app is simply not reachable by slug until a retry succeeds.
	 *
	 * @param string $slug The application's kebab-case slug.
	 * @param string $applicationUuid The Application UUID the route should point at.
	 *
	 * @return void
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function ensureBuiltAppRoute(string $slug, string $applicationUuid): void {
		if ($this->routePointsAt(slug: $slug, applicationUuid: $applicationUuid) === true) {
			return;
		}

		try {
			$this->objectService->saveObject(
				object: ['slug' => $slug, 'applicationUuid' => $applicationUuid],
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: VersionPromotionServiceInterface::REGISTER_SLUG,
						schema: 'built-app-route'
					))
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: built-app-route upsert failed on publish for slug {slug}: {message}',
				['slug' => $slug, 'message' => $e->getMessage(), 'exception' => $e]
			);
		}
	}//end ensureBuiltAppRoute()

	/**
	 * Whether the slug already has a built-app route to this application.
	 *
	 * @param string $slug            The application's kebab-case slug.
	 * @param string $applicationUuid The Application UUID the route should point at.
	 *
	 * @return bool False when the route is missing, unreadable or points elsewhere.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function routePointsAt(string $slug, string $applicationUuid): bool {
		try {
			$existing = $this->objectService->find(
				id: $slug,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: 'built-app-route'
				)
			);

			return (string)(ObjectRecord::toArray(object: $existing)['applicationUuid'] ?? '') === $applicationUuid;
		} catch (Throwable $e) {
			// No existing route for this slug: the caller creates one.
			return false;
		}
	}//end routePointsAt()

	/**
	 * Load the Application object by UUID.
	 *
	 * OpenRegister's `ObjectService::find()` documents `@throws Exception If
	 * the object is not found` — it does NOT return null on a miss. So the
	 * `$entity === null` branch below could never be the thing that made this
	 * method return null, and every caller's `if ($application === null)`
	 * 404 branch was unreachable: a missing Application escaped as an
	 * exception and surfaced as a 500 `internal_error` from the outer
	 * `catch (Throwable)` instead of the intended 404.
	 *
	 * Catching here is what makes the declared `?array` contract true. The
	 * cause is logged at debug level so a genuine provisioning fault (no
	 * `buildiq` register at all) is still traceable rather than silently
	 * flattened into "not found".
	 *
	 * @param string $uuid Application UUID.
	 *
	 * @return array<string,mixed>|null Normalised application array, or null when absent.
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
	 * Assert the caller holds the `owners` role on the Application (admin bypass allowed).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param IUser $user The calling user.
	 *
	 * @return void
	 *
	 * @throws InsufficientPermissionException When the caller is not an owner/admin.
	 */
	private function assertOwner(array $application, IUser $user): void {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			$permissions = [];
		}

		$userGroups = $this->permissionResolver->resolveUserGroups($user);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $userGroups,
			allowAdminBypass: true,
			roles: self::PUBLISH_ROLES
		);

		if ($allowed === true) {
			return;
		}

		throw new InsufficientPermissionException(
			message: 'User ' . $user->getUID() . ' is not an owner of Application '
				. (string)($application['slug'] ?? ($application['id'] ?? '?'))
		);
	}//end assertOwner()
}//end class
