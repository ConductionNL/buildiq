<?php

/**
 * Buildiq FlowBindingsController
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Wires an application's flow bindings: after the settings dialog saves
 * `Application.flows`, the client asks here for the wrapper flows of its
 * `runOn` entries (REQ-BQSF-002). Only an owner of the app may, the same
 * role the settings dialog already requires to change the bindings.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
 *
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-binding-runs-the-flow-on-the-apps-records-req-bqsf-002
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\FlowBindingWrapperService;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Saves the wrapper flows of an application's flow bindings.
 *
 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-binding-runs-the-flow-on-the-apps-records-req-bqsf-002
 */
class FlowBindingsController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest                    $request            The request.
	 * @param FlowBindingWrapperService   $wrappers           Keeps the wrapper flows in step.
	 * @param ObjectServiceInterface      $objectService      Loads the Application and its production version.
	 * @param CallerContext               $caller             The caller's session, the owner matcher and the organisation guard.
	 * @param LoggerInterface             $logger             Records a failed sync.
	 */
	public function __construct(
		IRequest $request,
		private readonly FlowBindingWrapperService $wrappers,
		private readonly ObjectServiceInterface $objectService,
		private readonly CallerContext $caller,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Save, publish and bind the wrapper flows of the app's `runOn` entries, and remove stale ones.
	 *
	 * RBAC inside: the caller must be in the app's `owners` (with the
	 * administrator bypass the other owner-only application actions have).
	 *
	 * @param string $appUuid The Application's uuid.
	 *
	 * @return JSONResponse `{flows, created, removed, failed}`; 401, 403, 404 or 500 otherwise.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-binding-runs-the-flow-on-the-apps-records-req-bqsf-002
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function sync(string $appUuid): JSONResponse {
		if ($this->caller->userSession->getUser() === null) {
			return new JSONResponse(data: ['error' => 'unauthenticated'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$application = $this->ownedApplication(appUuid: $appUuid);
		if ($application instanceof JSONResponse) {
			return $application;
		}

		try {
			$result = $this->wrappers->sync(
				applicationUuid: $appUuid,
				application: $application,
				register: $this->productionRegister(application: $application)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wrapper flows for application {uuid} could not be saved: {message}',
				['uuid' => $appUuid, 'message' => $e->getMessage()]
			);
			return new JSONResponse(data: ['error' => 'internal_error'], statusCode: Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse(data: $result);
	}//end sync()

	/**
	 * The application when the caller sees it and owns it, else the refusal:
	 * 404 for an unknown app or one of another organisation (organisation scope
	 * before any role, REQ-BQOS-002), 403 for a caller who is not an owner.
	 *
	 * @param string $appUuid The application UUID.
	 *
	 * @return array<string, mixed>|JSONResponse
	 */
	private function ownedApplication(string $appUuid): array|JSONResponse {
		$application = $this->load(uuid: $appUuid, schema: VersionPromotionServiceInterface::APPLICATION_SCHEMA);
		if ($application === null || $this->caller->seesApplication(application: $application) === false) {
			return new JSONResponse(data: ['error' => 'not_found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		if ($this->callerOwns(application: $application) === false) {
			return new JSONResponse(data: ['error' => 'forbidden'], statusCode: Http::STATUS_FORBIDDEN);
		}

		return $application;
	}//end ownedApplication()

	/**
	 * Whether the caller is in the app's `owners`, with the administrator bypass.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return bool True for an owner or an administrator.
	 */
	private function callerOwns(array $application): bool {
		$user = $this->caller->userSession->getUser();
		if ($user === null) {
			return false;
		}

		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			$permissions = [];
		}

		$resolver = $this->caller->permissionResolver;
		return $resolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $resolver->resolveUserGroups($user),
			allowAdminBypass: true,
			roles: ['owners']
		);
	}//end callerOwns()

	/**
	 * The production version's register, or '' when the app has none yet.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return string The register.
	 */
	private function productionRegister(array $application): string {
		$production = ($application['productionVersion'] ?? null);
		if (is_array($production) === true) {
			return (string)($production['register'] ?? '');
		}

		$version = $this->load(uuid: (string)$production, schema: VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA);
		return (string)($version['register'] ?? '');
	}//end productionRegister()


	/**
	 * One object of the buildiq register, or null.
	 *
	 * @param string $uuid   The object's uuid.
	 * @param string $schema The schema.
	 *
	 * @return array<string,mixed>|null The object.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function load(string $uuid, string $schema): ?array {
		if ($uuid === '') {
			return null;
		}

		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: VersionPromotionServiceInterface::REGISTER_SLUG, schema: $schema)
			);
		} catch (Throwable $e) {
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end load()
}//end class
