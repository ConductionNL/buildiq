<?php

/**
 * Buildiq CallerGroups unit tests
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\CallerGroups;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The caller's user and groups are read from the session and the group manager.
 */
#[CoversClass(CallerGroups::class)]
final class CallerGroupsTest extends TestCase {

	/**
	 * A caller groups reader over a session and a group manager.
	 *
	 * @param IUserSession  $session The session.
	 * @param IGroupManager $groups  The group manager.
	 *
	 * @return CallerGroups
	 */
	private function callerGroups(IUserSession $session, IGroupManager $groups): CallerGroups {
		return new CallerGroups(userSession: $session, groupManager: $groups);
	}//end callerGroups()

	/**
	 * A group with the given id.
	 *
	 * @param string $gid The group id.
	 *
	 * @return IGroup
	 */
	private function group(string $gid): IGroup {
		$group = $this->createStub(type: IGroup::class);
		$group->method('getGID')->willReturn($gid);

		return $group;
	}//end group()

	/**
	 * The signed-in user is the session's user.
	 *
	 * @return void
	 */
	public function testUserIsTheSessionsUser(): void {
		$user    = $this->createStub(type: IUser::class);
		$session = $this->createStub(type: IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$callerGroups = $this->callerGroups(session: $session, groups: $this->createStub(type: IGroupManager::class));

		$this->assertSame(expected: $user, actual: $callerGroups->user());
	}//end testUserIsTheSessionsUser()

	/**
	 * Without a session user there is no caller.
	 *
	 * @return void
	 */
	public function testUserIsNullWithoutASessionUser(): void {
		$session = $this->createStub(type: IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$callerGroups = $this->callerGroups(session: $session, groups: $this->createStub(type: IGroupManager::class));

		$this->assertNull(actual: $callerGroups->user());
	}//end testUserIsNullWithoutASessionUser()

	/**
	 * Group membership is asked of the group manager by the user's uid.
	 *
	 * @return void
	 */
	public function testIsInGroupAsksTheGroupManagerByUid(): void {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn('jan');
		$groups = $this->createMock(type: IGroupManager::class);
		$groups->expects($this->exactly(count: 2))->method('isInGroup')->willReturnMap([['jan', 'editors', true], ['jan', 'admin', false]]);

		$callerGroups = $this->callerGroups(session: $this->createStub(type: IUserSession::class), groups: $groups);

		$this->assertTrue(condition: $callerGroups->isInGroup(user: $user, gid: 'editors'));
		$this->assertFalse(condition: $callerGroups->isInGroup(user: $user, gid: 'admin'));
	}//end testIsInGroupAsksTheGroupManagerByUid()

	/**
	 * The group ids are the ids of the groups the user belongs to, in order.
	 *
	 * @return void
	 */
	public function testGroupIdsListsTheIdsOfTheUsersGroups(): void {
		$user   = $this->createStub(type: IUser::class);
		$groups = $this->createStub(type: IGroupManager::class);
		$groups->method('getUserGroups')->willReturn([$this->group(gid: 'staff'), $this->group(gid: 'admin')]);

		$callerGroups = $this->callerGroups(session: $this->createStub(type: IUserSession::class), groups: $groups);

		$this->assertSame(expected: ['staff', 'admin'], actual: $callerGroups->groupIds(user: $user));
	}//end testGroupIdsListsTheIdsOfTheUsersGroups()

	/**
	 * A user in no group has no group ids.
	 *
	 * @return void
	 */
	public function testGroupIdsIsEmptyForAUserInNoGroup(): void {
		$groups = $this->createStub(type: IGroupManager::class);
		$groups->method('getUserGroups')->willReturn([]);

		$callerGroups = $this->callerGroups(session: $this->createStub(type: IUserSession::class), groups: $groups);

		$this->assertSame(expected: [], actual: $callerGroups->groupIds(user: $this->createStub(type: IUser::class)));
	}//end testGroupIdsIsEmptyForAUserInNoGroup()
}//end class
