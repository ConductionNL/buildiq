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
use OCA\Buildiq\Service\ApplicationPublication;
use OCA\Buildiq\Service\ApplicationStatusWriter;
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
	 * @param IUserSession $userSession Current NC user session
	 * @param ApplicationDeletionServiceInterface $deletionService Full-teardown service for delete
	 * @param ApplicationPublication $publication Loads, checks and writes the Application, and reads its form findings
	 * @param ApplicationStatusWriter $statusWriter Saves the new status and onboards a published app
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly IUserSession $userSession,
		private readonly ApplicationDeletionServiceInterface $deletionService,
		private readonly ApplicationPublication $publication,
		private readonly ApplicationStatusWriter $statusWriter,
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
		$application = $this->publication->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return new JSONResponse(data: ['error' => 'not_found', 'detail' => 'Application ' . $appUuid . ' not found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		$this->publication->assertOwner(application: $application, user: $user);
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
		$application = $this->publication->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return new JSONResponse(
				data: ['error' => 'not_found', 'detail' => 'Application ' . $appUuid . ' not found'],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		$this->publication->assertOwner(application: $application, user: $user);

		// Decision 179/189: the pages saved as a draft may carry destination
		// findings; publishing makes them live, so it needs zero.
		$blocked = $this->publishBlocked(application: $application, user: $user, status: $status);
		if ($blocked !== null) {
			return $blocked;
		}

		// Strip the OR-managed metadata envelope before writing back: the
		// save path expects the bare object data + the uuid (mirrors how
		// ApplicationCreationService updates the Application).
		unset($application['@self']);
		$saved = $this->statusWriter->write(application: $application, change: ['appUuid' => $appUuid, 'status' => $status, 'user' => $user]);

		return new JSONResponse(
			data: [
				'status' => $status,
				'application' => $saved,
			],
			statusCode: Http::STATUS_OK
		);
	}//end changeStatus()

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

		$findings = $this->publication->formFindings(application: $application, user: $user);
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
}//end class
