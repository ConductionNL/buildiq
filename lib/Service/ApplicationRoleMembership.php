<?php

/**
 * Whether a user holds a role on an Application, through its permissions block.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCP\IGroupManager;

/**
 * Reads the owners, editors and viewers buckets of an Application for a user,
 * who is named as `user:<uid>`, `group:<gid>` or a bare group id.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
 */
class ApplicationRoleMembership {

	/**
	 * Constructor.
	 *
	 * @param IGroupManager $groupManager Group membership resolver.
	 */
	public function __construct(
		private IGroupManager $groupManager,
	) {
	}//end __construct()

	/**
	 * Whether the user is named in the owners, editors or viewers bucket, directly or through a group.
	 *
	 * @param array<string, mixed> $app The Application.
	 * @param string               $uid The user id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	public function holdsAnyRole(array $app, string $uid): bool {
		$permissions = ($app['permissions'] ?? []);
		if (is_array($permissions) === false) {
			$permissions = [];
		}

		// Check all three role buckets: owners, editors, viewers.
		foreach (['owners', 'editors', 'viewers'] as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === true && $this->bucketNamesUid(bucket: $bucket, uid: $uid) === true) {
				return true;
			}
		}

		return false;
	}//end holdsAnyRole()

	/**
	 * Whether a role bucket names the user, as `user:<uid>`, `group:<gid>` or a bare group id.
	 *
	 * @param array<mixed> $bucket The role bucket.
	 * @param string       $uid    The user id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function bucketNamesUid(array $bucket, string $uid): bool {
		foreach ($bucket as $principal) {
			if (is_string($principal) === true && $principal !== '' && $this->principalNamesUid(principal: $principal, uid: $uid) === true) {
				return true;
			}
		}

		return false;
	}//end bucketNamesUid()

	/**
	 * Whether one non-empty principal names the user.
	 *
	 * @param string $principal The principal entry.
	 * @param string $uid       The user id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function principalNamesUid(string $principal, string $uid): bool {
		if (str_starts_with($principal, 'user:') === true) {
			return substr($principal, 5) === $uid;
		}

		// Back-compat / group: prefix.
		$gid = $principal;
		if (str_starts_with($principal, 'group:') === true) {
			$gid = substr($principal, 6);
		}

		return $gid !== '' && $this->groupManager->isInGroup($uid, $gid) === true;
	}//end principalNamesUid()
}//end class
