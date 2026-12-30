<?php

/**
 * Buildiq App Role Principals
 *
 * Reads an Application's role buckets (owners, editors, viewers) as user and
 * group principals, and answers whether a user holds one of the named roles,
 * directly or through a group.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCP\IUser;

/**
 * The principals in an Application's role buckets, and role membership of a user.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class AppRolePrincipals {
	/**
	 * Constructor.
	 *
	 * @param CallerGroups $caller Reads a user's group ids.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly CallerGroups $caller,
	) {
	}//end __construct()

	/**
	 * Flatten the named role buckets into user / group principal lists.
	 *
	 * Mirrors ApplicationsController::collectAuthorisedGroups but accepts
	 * a role filter so read endpoints can include viewers while write
	 * endpoints exclude them.
	 *
	 * @param array<string,mixed> $application The Application data
	 * @param array<int,string> $roles Role names to include
	 *
	 * @return array{users: array<int,string>, groups: array<int,string>}
	 */
	public function collectAuthorisedPrincipals(array $application, array $roles): array {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return ['users' => [], 'groups' => []];
		}

		$userSet = [];
		$groupSet = [];
		foreach ($roles as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === false) {
				continue;
			}

			$this->absorbPrincipalBucket(bucket: $bucket, userSet: $userSet, groupSet: $groupSet);
		}

		return [
			'users' => array_keys($userSet),
			'groups' => array_keys($groupSet),
		];
	}//end collectAuthorisedPrincipals()

	/**
	 * Classify a permission-role bucket into user-UID and group-GID sets.
	 *
	 * @param array<int,mixed> $bucket The raw bucket (owners/editors/viewers entries)
	 * @param array<string,bool> $userSet Accumulating UID set (passed by reference)
	 * @param array<string,bool> $groupSet Accumulating GID set (passed by reference)
	 *
	 * @return void
	 */
	private function absorbPrincipalBucket(array $bucket, array &$userSet, array &$groupSet): void {
		foreach ($bucket as $principal) {
			if (is_string($principal) === false || $principal === '') {
				continue;
			}

			if (str_starts_with($principal, 'user:') === true) {
				$uid = substr($principal, 5);
				if ($uid !== '') {
					$userSet[$uid] = true;
				}

				continue;
			}

			$gid = $principal;
			if (str_starts_with($principal, 'group:') === true) {
				$gid = substr($principal, 6);
			}

			if ($gid !== '') {
				$groupSet[$gid] = true;
			}
		}//end foreach
	}//end absorbPrincipalBucket()

	/**
	 * Read the current user's group GIDs.
	 *
	 * @param IUser $user The Nextcloud user
	 *
	 * @return array<int,string>
	 */
	public function getUserGroupIds(IUser $user): array {
		return $this->caller->groupIds($user);
	}//end getUserGroupIds()

	/**
	 * Whether the user, directly or through a group, holds one of the roles.
	 *
	 * @param array{users: array<int,string>, groups: array<int,string>} $authorised The principals in the accepted roles
	 * @param IUser                                                       $user       The calling user
	 *
	 * @return bool True when the user or one of their groups is in a role bucket
	 */
	public function holdsAnyRole(array $authorised, IUser $user): bool {
		if (in_array($user->getUID(), $authorised['users'], true) === true) {
			return true;
		}

		return (count(array_intersect($this->getUserGroupIds(user: $user), $authorised['groups'])) > 0);
	}//end holdsAnyRole()

	/**
	 * Whether the user is one of the app's owners, by name or through a group.
	 *
	 * Owners only: an instance administrator is not an owner here, unlike the
	 * audited admin bypass of the controller's role check.
	 *
	 * @param array<string,mixed> $application The Application data.
	 * @param IUser|null          $user        The calling user, or null.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
	 */
	public function isOwner(array $application, ?IUser $user): bool {
		if ($user === null) {
			return false;
		}

		return $this->holdsAnyRole(authorised: $this->collectAuthorisedPrincipals(application: $application, roles: ['owners']), user: $user);
	}//end isOwner()
}//end class
