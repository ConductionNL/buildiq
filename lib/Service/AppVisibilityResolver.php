<?php

/**
 * Buildiq App Visibility Resolver
 *
 * The ONE implementation of the per-user visibility check order that gates a
 * published virtual app's surfaces. Two call sites share it:
 *
 *   - AppNavigationService::isVisibleForCurrentUser(), the top-bar entry.
 *   - VirtualAppWidget::isEnabled(), a promoted Nextcloud dashboard widget.
 *
 * It is a class rather than a copied method because two copies of an
 * authorization check drift, and the drift is invisible until someone sees
 * something they should not.
 *
 * Evaluation order (REQ-OBNAV-002, reused verbatim by nc-dashboard-widgets):
 *   1. group:* sentinel in any role array → visible to all signed-in users.
 *   2. user:<uid> match in any role array.
 *   3. group:<gid> or bare group GID match against the user's memberships.
 *   4. Nextcloud admin bypass.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\AppVisibilityResolverInterface;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Shared per-user visibility check for published virtual-app surfaces.
 */
class AppVisibilityResolver implements AppVisibilityResolverInterface {
	/**
	 * Group:* sentinel. When present in any role array, the surface is
	 * visible to all signed-in users (REQ-OBNAV-003).
	 */
	public const WILDCARD = 'group:*';

	/**
	 * Decide whether the signed-in user may see a surface of this Application.
	 *
	 * @param array<string,mixed> $permissions The Application's permissions block.
	 * @param array<mixed> $extraPrincipals Extra principals from the surface itself,
	 *                                      merged with the Application's own.
	 * @param IUserSession $userSession The user session.
	 * @param IGroupManager $groupManager The group manager.
	 *
	 * @return bool True when the surface should be visible.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
	 */
	public function isVisible(
		array $permissions,
		array $extraPrincipals,
		IUserSession $userSession,
		IGroupManager $groupManager,
	): bool {
		return $this->isVisibleToUser(
			permissions: $permissions,
			extraPrincipals: $extraPrincipals,
			user: $userSession->getUser(),
			groupManager: $groupManager
		);
	}//end isVisible()

	/**
	 * Decide whether the given user may see a surface of this Application.
	 *
	 * Same check order as {@see isVisible()}, for callers that hold the user
	 * rather than the session (the manifest filter receives its caller).
	 *
	 * @param array<string,mixed> $permissions The Application's permissions block.
	 * @param array<mixed> $extraPrincipals Extra principals from the surface itself.
	 * @param IUser|null $user The user, or null when nobody is signed in.
	 * @param IGroupManager $groupManager The group manager.
	 *
	 * @return bool True when the surface should be visible.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-page-widgets-must-be-filterable-by-roles
	 */
	public function isVisibleToUser(
		array $permissions,
		array $extraPrincipals,
		?IUser $user,
		IGroupManager $groupManager,
	): bool {
		if ($user === null) {
			return false;
		}

		$uid = $user->getUID();
		$allPrincipals = array_merge(
			$this->flattenPermissions(permissions: $permissions),
			array_values($extraPrincipals)
		);

		// 1-2. Wildcard sentinel (everyone signed in), or a direct UID match.
		if ($this->namesEveryoneOrUser(principals: $allPrincipals, uid: $uid) === true) {
			return true;
		}

		// 3. Group-based match.
		$userGroups = $groupManager->getUserGroupIds(user: $user);
		if ($this->principalsMatchGroups(principals: $allPrincipals, userGroups: $userGroups) === true) {
			return true;
		}

		// 4. Nextcloud admin always sees all surfaces.
		return $groupManager->isAdmin($uid);
	}//end isVisibleToUser()

	/**
	 * Whether the principals hold the wildcard sentinel or name the user directly.
	 *
	 * @param array<mixed> $principals The flattened principals.
	 * @param string       $uid        The user id.
	 *
	 * @return bool
	 */
	private function namesEveryoneOrUser(array $principals, string $uid): bool {
		return in_array(self::WILDCARD, $principals, strict: true) === true || in_array('user:' . $uid, $principals, strict: true) === true;
	}//end namesEveryoneOrUser()

	/**
	 * Decide whether the given user may see one placement of this Application.
	 *
	 * The user must pass the Application's own check AND, when the placement
	 * declares `roles`, match one of them. Roles narrow who sees a placement;
	 * they never add viewers the Application itself does not have.
	 *
	 * @param array<mixed> $appPrincipals The Application's flattened permissions.
	 * @param array<mixed> $roles The placement's normalised `roles`; empty means unrestricted.
	 * @param IUser|null $user The user, or null when nobody is signed in.
	 * @param IGroupManager $groupManager The group manager.
	 *
	 * @return bool True when the placement should be visible.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
	 */
	#[\Override]
	public function isPlacementVisibleToUser(
		array $appPrincipals,
		array $roles,
		?IUser $user,
		IGroupManager $groupManager,
	): bool {
		$mayUseApp = $this->isVisibleToUser(
			permissions: [],
			extraPrincipals: $appPrincipals,
			user: $user,
			groupManager: $groupManager
		);
		if ($mayUseApp === false || $roles === []) {
			return $mayUseApp;
		}

		return $this->isVisibleToUser(permissions: [], extraPrincipals: $roles, user: $user, groupManager: $groupManager);
	}//end isPlacementVisibleToUser()

	/**
	 * Normalise a placement's `roles` value. Absent, null, `''` and `[]` mean
	 * unrestricted (`[]`); a string is one role; a list is kept. Anything else
	 * is malformed and returns null, which callers treat as "hide".
	 *
	 * @param mixed $roles The raw `roles` value.
	 *
	 * @return array<int,mixed>|null The roles, or null when malformed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-page-widgets-must-be-filterable-by-roles
	 */
	public function normaliseRoles(mixed $roles): ?array {
		if ($roles === null || $roles === '') {
			return [];
		}

		if (is_string($roles) === true) {
			return [$roles];
		}

		if (is_array($roles) === false) {
			return null;
		}

		return array_values($roles);
	}//end normaliseRoles()

	/**
	 * Flatten the three permission role arrays into a single principal list.
	 *
	 * @param array<string,mixed> $permissions The Application's permissions block.
	 *
	 * @return array<mixed> All principals from owners + editors + viewers.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
	 */
	public function flattenPermissions(array $permissions): array {
		$flat = [];
		foreach (['owners', 'editors', 'viewers'] as $role) {
			$principals = ($permissions[$role] ?? []);
			if (is_array($principals) === true) {
				$flat = array_merge($flat, $principals);
			}
		}

		return $flat;
	}//end flattenPermissions()

	/**
	 * Check whether any principal in the list matches one of the user's groups.
	 *
	 * @param array<mixed> $principals All principals from the permissions block.
	 * @param array<string> $userGroups The calling user's group IDs.
	 *
	 * @return bool True when a group match is found.
	 */
	private function principalsMatchGroups(array $principals, array $userGroups): bool {
		foreach ($principals as $principal) {
			$gid = self::groupIdOf(principal: $principal);
			if ($gid === null || $gid === '*') {
				// Not a principal, or the wildcard the caller already handled.
				continue;
			}

			if (in_array($gid, $userGroups, strict: true) === true) {
				return true;
			}
		}//end foreach

		return false;
	}//end principalsMatchGroups()

	/**
	 * The group id a principal names, without its "group:" prefix; null for a non-string.
	 *
	 * @param mixed $principal One principal.
	 *
	 * @return string|null
	 */
	private static function groupIdOf(mixed $principal): ?string {
		if (is_string($principal) === false) {
			return null;
		}

		if (str_starts_with($principal, 'group:') === true) {
			return substr($principal, strlen('group:'));
		}

		return $principal;
	}//end groupIdOf()
}//end class
