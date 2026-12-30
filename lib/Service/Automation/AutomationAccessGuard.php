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
use OCA\Buildiq\Kernel\Values\AutomationAccessRequest;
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

		$resolver = $this->caller->permissionResolver;
		return $resolver->matchesCaller(
			permissions: self::permissionsOf(application: $application),
			caller: $user,
			userGroups: $resolver->resolveUserGroups(user: $user),
			allowAdminBypass: false,
			roles: $roles
		);
	}//end allows()

	/**
	 * Resolve the automation and its Application, check the roles, then run the action.
	 *
	 * @param AutomationAccessRequest $request The automation uuid and the roles that guard it.
	 * @param callable                $action  `fn(array $automation): JSONResponse`.
	 *
	 * @return JSONResponse The action's answer, or an error envelope.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function guarded(AutomationAccessRequest $request, callable $action): JSONResponse {
		if ($this->isSignedIn() === false) {
			return self::error(body: ['error' => 'unauthenticated'], status: Http::STATUS_UNAUTHORIZED);
		}

		try {
			return $this->authorised(request: $request, action: $action);
		} catch (FlowLifecycleRefusedInterface $e) {
			// OpenRegister refused a change to the automation's flow, for example
			// a delete while one of its runs has not finished: a conflict the
			// caller can resolve by waiting, not a server failure.
			return self::error(body: ['error' => 'flow_busy', 'detail' => $e->getMessage()], status: Http::STATUS_CONFLICT);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: AutomationsController failed for ' . $request->uuid . ': ' . $e->getMessage(), ['exception' => $e]);
			return self::error(body: ['error' => 'internal_error', 'detail' => $e->getMessage()], status: Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}//end guarded()

	/**
	 * Load the automation and its Application, and run the action when the caller holds the roles.
	 *
	 * @param AutomationAccessRequest $request The automation uuid and the roles that guard it.
	 * @param callable                $action  `fn(array $automation): JSONResponse`.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private function authorised(AutomationAccessRequest $request, callable $action): JSONResponse {
		$automation = $this->writeService->loadAutomation(uuid: $request->uuid);
		if ($automation === null) {
			return self::notFound(what: 'Automation ' . $request->uuid);
		}

		$application = $this->writeService->loadApplication(slug: (string)($automation['applicationSlug'] ?? ''));
		if ($application === null) {
			return self::notFound(what: 'Application ' . (string)($automation['applicationSlug'] ?? ''));
		}

		$roles = $request->roles->forVersion(onProduction: self::isProductionVersion(application: $application, automation: $automation));
		if ($this->allows(application: $application, roles: $roles) === false) {
			return self::error(body: ['error' => 'insufficient_permission'], status: Http::STATUS_FORBIDDEN);
		}

		return $action($automation);
	}//end authorised()

	/**
	 * The Application's permissions block, empty when it has none.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array<mixed>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private static function permissionsOf(array $application): array {
		if (is_array($application['permissions'] ?? null) === true) {
			return $application['permissions'];
		}

		return [];
	}//end permissionsOf()

	/**
	 * Whether the automation belongs to the Application's current production version.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<string,mixed> $automation  The automation, whose `versionUuid` is tested.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private static function isProductionVersion(array $application, array $automation): bool {
		$versionUuid = (string)($automation['versionUuid'] ?? '');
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
	 * A 404 envelope naming what was not found.
	 *
	 * @param string $what What was looked for, for example `Automation <uuid>`.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private static function notFound(string $what): JSONResponse {
		return self::error(body: ['error' => 'not_found', 'detail' => $what . ' not found'], status: Http::STATUS_NOT_FOUND);
	}//end notFound()

	/**
	 * An error envelope with its HTTP status.
	 *
	 * @param array<string,string> $body   The envelope: `error`, and `detail` when there is one.
	 * @param int                  $status HTTP status.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private static function error(array $body, int $status): JSONResponse {
		return new JSONResponse(data: $body, statusCode: $status);
	}//end error()
}//end class
