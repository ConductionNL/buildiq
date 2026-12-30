<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests reading an Application's role buckets and a user's role membership.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppRolePrincipals;
use OCA\Buildiq\Service\CallerGroups;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * `user:` entries are users, `group:` and bare entries are groups, and only the named roles count.
 */
#[CoversClass(AppRolePrincipals::class)]
class AppRolePrincipalsTest extends TestCase {
	/**
	 * Principals over a caller whose groups are the given ones.
	 *
	 * @param array<int,string> $groups The user's group ids.
	 *
	 * @return AppRolePrincipals
	 */
	private function principals(array $groups): AppRolePrincipals {
		$caller = $this->createStub(type: CallerGroups::class);
		$caller->method('groupIds')->willReturn($groups);

		return new AppRolePrincipals(caller: $caller);
	}//end principals()

	/**
	 * The named roles are flattened into unique users and groups; other roles and junk entries are skipped.
	 *
	 * @return void
	 */
	public function testCollectsTheNamedRoles(): void {
		$application = ['permissions' => [
			'owners' => ['user:alice', 'group:admins', 'editors-team', 'user:', 42],
			'editors' => ['user:alice', 'group:'],
			'viewers' => ['user:bob'],
		]];

		$this->assertSame(
			expected: ['users' => ['alice'], 'groups' => ['admins', 'editors-team']],
			actual: $this->principals(groups: [])->collectAuthorisedPrincipals(application: $application, roles: ['owners', 'editors'])
		);
		$this->assertSame(
			expected: ['users' => [], 'groups' => []],
			actual: $this->principals(groups: [])->collectAuthorisedPrincipals(application: ['permissions' => 'none'], roles: ['owners'])
		);
	}//end testCollectsTheNamedRoles()

	/**
	 * A user holds a role by name or through one of their groups.
	 *
	 * @return void
	 */
	public function testHoldsAnyRole(): void {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn('carol');
		$authorised = ['users' => ['alice'], 'groups' => ['admins']];

		$this->assertTrue(condition: $this->principals(groups: ['staff', 'admins'])->holdsAnyRole(authorised: $authorised, user: $user));
		$this->assertFalse(condition: $this->principals(groups: ['staff'])->holdsAnyRole(authorised: $authorised, user: $user));
		$this->assertTrue(condition: $this->principals(groups: [])->holdsAnyRole(authorised: ['users' => ['carol'], 'groups' => []], user: $user));
	}//end testHoldsAnyRole()

	/**
	 * Only owners are owners; an editor is not, and no user is nobody's owner.
	 *
	 * @return void
	 */
	public function testIsOwner(): void {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn('dana');
		$application = ['permissions' => ['owners' => ['group:leads'], 'editors' => ['user:dana']]];

		$this->assertTrue(condition: $this->principals(groups: ['leads'])->isOwner(application: $application, user: $user));
		$this->assertFalse(condition: $this->principals(groups: [])->isOwner(application: $application, user: $user));
		$this->assertFalse(condition: $this->principals(groups: ['leads'])->isOwner(application: $application, user: null));
	}//end testIsOwner()
}//end class
