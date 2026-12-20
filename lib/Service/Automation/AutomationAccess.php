<?php

/**
 * Buildiq Automation Access
 *
 * Decides whether a caller holds a role on the Application an automation belongs to,
 * and which roles an automation route needs on a production version.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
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

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Service\CallerContext;
use OCP\IUser;

/**
 * Role checks for the automation routes, against the parent Application's `permissions` block.
 *
 * Never grants the Nextcloud admin a bypass (`allowAdminBypass: false`).
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationAccess {
	/**
	 * Constructor.
	 *
	 * @param CallerContext $caller The caller's session, group memberships and the shared permission matcher.
	 *
	 * @return void
	 */
	public function __construct(private readonly CallerContext $caller) {
	}//end __construct()

	/**
	 * Whether the user holds one of the roles on the Application.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param IUser $user The calling user.
	 * @param array<int,string> $roles Roles that satisfy the check.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function holds(array $application, IUser $user, array $roles): bool {
		$permissions = $application['permissions'] ?? null;
		if (is_array($permissions) === false) {
			$permissions = [];
		}

		$resolver = $this->caller->permissionResolver;

		return $resolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $resolver->resolveUserGroups(user: $user),
			allowAdminBypass: false,
			roles: $roles
		);
	}//end holds()

	/**
	 * The roles a route needs: the production roles when the version is the production one.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string $versionUuid The automation's ApplicationVersion uuid.
	 * @param array<int,string> $roles Roles required on a non-production version.
	 * @param array<int,string>|null $productionRoles Roles required instead on the production version (null = same roles).
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function rolesFor(array $application, string $versionUuid, array $roles, ?array $productionRoles): array {
		if ($productionRoles !== null && $this->isProductionVersion(application: $application, versionUuid: $versionUuid) === true) {
			return $productionRoles;
		}

		return $roles;
	}//end rolesFor()

	/**
	 * Whether an ApplicationVersion uuid is the Application's current production version.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string $versionUuid The ApplicationVersion uuid to test.
	 *
	 * @return bool
	 */
	private function isProductionVersion(array $application, string $versionUuid): bool {
		if ($versionUuid === '') {
			return false;
		}

		$productionVersion = ($application['productionVersion'] ?? null);
		if (is_array($productionVersion) === true) {
			$productionVersion = ($productionVersion['id'] ?? $productionVersion['uuid'] ?? '');
		}

		$productionUuid = (string)($productionVersion ?? '');

		// $versionUuid is non-empty here, so an equal $productionUuid is too.
		return $productionUuid === $versionUuid;
	}//end isProductionVersion()
}//end class
