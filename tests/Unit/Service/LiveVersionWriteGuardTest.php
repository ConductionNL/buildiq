<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests who may change the version an app's users see.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A system call may change the live version; a user only as an owner, without the admin bypass.
 */
#[CoversClass(\OCA\Buildiq\Service\LiveVersionWriteGuard::class)]
class LiveVersionWriteGuardTest extends TestCase {
	/**
	 * Without a user (a background job or occ) the live version may change.
	 *
	 * @return void
	 */
	public function testWithoutAUserTheLiveVersionMayChange(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$permissions = $this->createMock(PermissionResolverInterface::class);
		$permissions->expects($this->never())->method('matchesCaller');

		$this->assertTrue((new LiveVersionWriteGuard(permissions: $permissions, userSession: $session))->mayChangeLive(application: []));
	}//end testWithoutAUserTheLiveVersionMayChange()

	/**
	 * A user is asked against the owners role only, with unreadable permissions read as none.
	 *
	 * @return void
	 */
	public function testAUserMustBeAnOwner(): void {
		$user    = $this->createMock(IUser::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$permissions = $this->createMock(PermissionResolverInterface::class);
		$permissions->method('resolveUserGroups')->with($user)->willReturn(['staff']);
		$permissions->expects($this->once())->method('matchesCaller')->with(
			[],
			$user,
			['staff'],
			false,
			['owners']
		)->willReturn(false);

		$guard = new LiveVersionWriteGuard(permissions: $permissions, userSession: $session);

		$this->assertFalse($guard->mayChangeLive(application: ['permissions' => 'owners-only']));
	}//end testAUserMustBeAnOwner()
}//end class
