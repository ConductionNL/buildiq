<?php

/**
 * Automation Access Guard
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Loads an automation and its parent Application and matches the caller
 * against the Application's permissions block (REQ-AUTD-008) before any
 * action runs. Never auto-grants Nextcloud admins.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Kernel\Contracts\AutomationWriteServiceInterface;
use OCA\Buildiq\Service\CallerContext;
use OCA\OpenRegister\Service\Flow\FlowLifecycleRefusedInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Load, authorise, then act: the shared pipeline of the automation routes.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationAccessGuard {
	/**
	 * Constructor.
	 *
	 * @param CallerContext                   $caller       The caller's session and the permission matcher.
	 * @param AutomationWriteServiceInterface $writeService Loads the automation and its Application.
	 * @param LoggerInterface                 $logger       PSR logger.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		private readonly CallerContext $caller,
		private readonly AutomationWriteServiceInterface $writeService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether a user is signed in.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function isSignedIn(): bool {
		return $this->caller->userSession->getUser() !== null;
	}//end isSignedIn()

	/**
	 * The signed-in user's id, empty when nobody is.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function actorId(): string {
		return (string)($this->caller->userSession->getUser()?->getUID() ?? '');
	}//end actorId()

	/**
	 * Whether the signed-in user holds one of the roles on the Application. Admins get no bypass.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<int,string>   $roles       The roles that may act.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function allows(array $application, array $roles): bool {
		$user = $this->caller->userSession->getUser();
		if ($user === null) {
			return false;
		}

		$resolver    = $this->caller->permissionResolver;
		$permissions = [];
		if (is_array($application['permissions'] ?? null) === true) {
			$permissions = $application['permissions'];
		}


		return $resolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $resolver->resolveUserGroups(user: $user),
			allowAdminBypass: false,
			roles: $roles
		);
	}//end allows()

	/**
	 * Resolve the automation and its Application, check the roles, then run the action.
	 *
	 * @param string                 $uuid            The Automation object uuid.
	 * @param array<int,string>      $roles           Roles required on a non-production version.
	 * @param array<int,string>|null $productionRoles Roles required instead on the production version, null for the same roles.
	 * @param callable               $action          `fn(array $automation): JSONResponse`.
	 *
	 * @return JSONResponse The action's answer, or an error envelope.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function guarded(string $uuid, array $roles, ?array $productionRoles, callable $action): JSONResponse {
		if ($this->isSignedIn() === false) {
			return $this->error(code: 'unauthenticated', detail: null, status: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$automation = $this->writeService->loadAutomation(uuid: $uuid);
			if ($automation === null) {
				return $this->error(code: 'not_found', detail: 'Automation ' . $uuid . ' not found', status: Http::STATUS_NOT_FOUND);
			}

			$applicationSlug = (string)($automation['applicationSlug'] ?? '');
			$application     = $this->writeService->loadApplication(slug: $applicationSlug);
			if ($application === null) {
				return $this->error(code: 'not_found', detail: 'Application ' . $applicationSlug . ' not found', status: Http::STATUS_NOT_FOUND);
			}

			$onProduction = $this->isProductionVersion(application: $application, versionUuid: (string)($automation['versionUuid'] ?? ''));
			$effective    = $roles;
			if ($productionRoles !== null && $onProduction === true) {
				$effective = $productionRoles;
			}

			if ($this->allows(application: $application, roles: $effective) === false) {
				return $this->error(code: 'insufficient_permission', detail: null, status: Http::STATUS_FORBIDDEN);
			}

			return $action($automation);
		} catch (FlowLifecycleRefusedInterface $e) {
			// OpenRegister refused a change to the automation's flow, for example
			// a delete while one of its runs has not finished: a conflict the
			// caller can resolve by waiting, not a server failure.
			return $this->error(code: 'flow_busy', detail: $e->getMessage(), status: Http::STATUS_CONFLICT);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: AutomationsController failed for ' . $uuid . ': ' . $e->getMessage(), ['exception' => $e]);
			return $this->error(code: 'internal_error', detail: $e->getMessage(), status: Http::STATUS_INTERNAL_SERVER_ERROR);
		}//end try
	}//end guarded()

	/**
	 * Whether a version uuid is the Application's current production version.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string              $versionUuid The version uuid to test.
	 *
	 * @return bool
	 */
	private function isProductionVersion(array $application, string $versionUuid): bool {
		if ($versionUuid === '') {
			return false;
		}

		$production = ($application['productionVersion'] ?? null);
		if (is_array($production) === true) {
			$production = ($production['id'] ?? $production['uuid'] ?? '');
		}

		return (string)($production ?? '') === $versionUuid;
	}//end isProductionVersion()

	/**
	 * A uniform error envelope.
	 *
	 * @param string      $code   Error code.
	 * @param string|null $detail Optional detail.
	 * @param int         $status HTTP status.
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
