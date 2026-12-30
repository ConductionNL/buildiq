<?php

/**
 * Buildiq CallerGroups
 *
 * Who is calling, and which Nextcloud groups they belong to.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * The signed-in user and their group memberships, behind one dependency.
 */
class CallerGroups {

	/**
	 * Constructor.
	 *
	 * @param IUserSession  $userSession  Current Nextcloud user session
	 * @param IGroupManager $groupManager Group membership resolver
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
	) {
	}//end __construct()

	/**
	 * The signed-in user, or null for an anonymous request.
	 *
	 * @return IUser|null The user
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	public function user(): ?IUser {
		return $this->userSession->getUser();
	}//end user()

	/**
	 * Whether the user is a member of the named group.
	 *
	 * @param IUser  $user The user
	 * @param string $gid  The group id
	 *
	 * @return bool True when the user is in the group
	 */
	public function isInGroup(IUser $user, string $gid): bool {
		return $this->groupManager->isInGroup($user->getUID(), $gid) === true;
	}//end isInGroup()

	/**
	 * The group ids of the user.
	 *
	 * @param IUser $user The user
	 *
	 * @return array<int,string> The group ids
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	public function groupIds(IUser $user): array {
		$ids = [];
		foreach ($this->groupManager->getUserGroups($user) as $group) {
			$ids[] = $group->getGID();
		}

		return $ids;
	}//end groupIds()
}//end class
