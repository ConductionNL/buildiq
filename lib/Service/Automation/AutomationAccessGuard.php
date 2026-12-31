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
use OCA\Buildiq\Service\AgentPlanStore;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Support\ErrorEnvelope;
use OCA\OpenRegister\Service\Flow\FlowLifecycleRefusedInterface;
use OCA\OpenRegister\Service\Flow\FlowNodeRightRefused;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Load, authorise, then act: the shared pipeline of the automation routes.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) AgentPlanStore::asArray() is a pure coercion with no state to inject.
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
			permissions: AgentPlanStore::asArray($application['permissions'] ?? null),
			caller: $user,
			userGroups: $resolver->resolveUserGroups(user: $user),
			allowAdminBypass: false,
			roles: $roles
		);
	}//end allows()

	/**
	 * Guard the automation an access shape names: {@see self::guarded()} for its roles.
	 *
	 * @param array{uuid: string, roles: array<int,string>, productionRoles: array<int,string>|null} $access The Automation
	 *        object uuid, the roles required on a non-production version, and the roles required instead on the
	 *        production version (null for the same).
	 * @param callable                                                                                $action `fn(array $automation): JSONResponse`.
	 *
	 * @return JSONResponse The action's answer, or an error envelope.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function guardedFor(array $access, callable $action): JSONResponse {
		return $this->guarded(
			access: new AutomationAccess(uuid: $access['uuid'], roles: $access['roles'], productionRoles: $access['productionRoles']),
			action: $action
		);
	}//end guardedFor()

	/**
	 * Resolve the automation and its Application, check the roles, then run the action.
	 *
	 * @param AutomationAccess $access The automation uuid and the roles it needs.
	 * @param callable         $action `fn(array $automation): JSONResponse`.
	 *
	 * @return JSONResponse The action's answer, or an error envelope.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function guarded(AutomationAccess $access, callable $action): JSONResponse {
		if ($this->isSignedIn() === false) {
			return (new ErrorEnvelope(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED))->toResponse();
		}

		try {
			return $this->authorised(access: $access, action: $action);
		} catch (FlowLifecycleRefusedInterface $e) {
			// OpenRegister refused a change to the automation's flow, for example
			// a delete while one of its runs has not finished: a conflict the
			// caller can resolve by waiting, not a server failure.
			return (new ErrorEnvelope(code: 'flow_busy', status: Http::STATUS_CONFLICT, detail: $e->getMessage()))->toResponse();
		} catch (FlowNodeRightRefused $e) {
			// OpenRegister refused a step the caller may not put in a flow (a
			// notification without `flow.node.send-notification`, say): a right
			// an administrator grants, so a 403 naming it, not a server failure.
			return (new ErrorEnvelope(code: 'node_right_missing', status: Http::STATUS_FORBIDDEN, detail: $e->getMessage()))->toResponse();
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: AutomationsController failed for ' . $access->uuid . ': ' . $e->getMessage(), ['exception' => $e]);
			return (new ErrorEnvelope(code: 'internal_error', status: Http::STATUS_INTERNAL_SERVER_ERROR, detail: $e->getMessage()))->toResponse();
		}//end try
	}//end guarded()

	/**
	 * Load the automation and its Application, check the roles, then run the action.
	 *
	 * @param AutomationAccess $access The automation uuid and the roles it needs.
	 * @param callable         $action `fn(array $automation): JSONResponse`.
	 *
	 * @return JSONResponse The action's answer, or a 404 or 403 envelope.
	 */
	private function authorised(AutomationAccess $access, callable $action): JSONResponse {
		$automation = $this->writeService->loadAutomation(uuid: $access->uuid);
		if ($automation === null) {
			return self::notFound(what: 'Automation ' . $access->uuid);
		}

		$application = $this->writeService->loadApplication(slug: self::field(source: $automation, key: 'applicationSlug'));
		if ($application === null) {
			return self::notFound(what: 'Application ' . self::field(source: $automation, key: 'applicationSlug'));
		}

		$onProduction = $this->isProductionVersion(application: $application, versionUuid: self::field(source: $automation, key: 'versionUuid'));
		if ($this->allows(application: $application, roles: $access->rolesFor(onProduction: $onProduction)) === false) {
			return (new ErrorEnvelope(code: 'insufficient_permission', status: Http::STATUS_FORBIDDEN))->toResponse();
		}

		return $action($automation);
	}//end authorised()

	/**
	 * A 404 envelope.
	 *
	 * @param string $what The thing that was not found.
	 *
	 * @return JSONResponse
	 */
	private static function notFound(string $what): JSONResponse {
		return (new ErrorEnvelope(code: 'not_found', status: Http::STATUS_NOT_FOUND, detail: $what . ' not found'))->toResponse();
	}//end notFound()

	/**
	 * A field of an object as a string, empty when absent.
	 *
	 * @param array<string,mixed> $source The object.
	 * @param string              $key    The field.
	 *
	 * @return string
	 */
	private static function field(array $source, string $key): string {
		return (string)($source[$key] ?? '');
	}//end field()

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
}//end class
