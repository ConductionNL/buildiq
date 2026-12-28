<?php

/**
 * Promotion Access Guard Test
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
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

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\PromotionAccessGuard;
use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * Who may promote an Application's versions and who may release past failing tests.
 */
class PromotionAccessGuardTest extends TestCase {

	/**
	 * A guard whose resolver grants the given roles only.
	 *
	 * @param array<int,string> $granted The roles the caller holds.
	 *
	 * @return PromotionAccessGuard
	 */
	private function guardGranting(array $granted): PromotionAccessGuard {
		$resolver = $this->createMock(PermissionResolverInterface::class);
		$resolver->method('resolveUserGroups')->willReturn([]);
		$resolver->method('matchesCaller')->willReturnCallback(
			static fn (array $permissions, IUser $caller, array $userGroups, bool $allowAdminBypass, array $roles): bool => array_intersect($roles, $granted) !== []
		);

		return new PromotionAccessGuard(permissionResolver: $resolver);

	}//end guardGranting()

	/**
	 * A user with a fixed uid.
	 *
	 * @return IUser
	 */
	private function user(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		return $user;

	}//end user()

	/**
	 * An editor passes, a caller with no role is refused naming the app.
	 *
	 * @return void
	 */
	public function testOnlyAnOwnerOrEditorMayPromote(): void {
		$application = ['slug' => 'shop', 'permissions' => ['editors' => ['alice']]];

		$this->guardGranting(['editors'])->assertEditorOrOwner(application: $application, user: $this->user());
		$this->addToAssertionCount(1);

		$this->expectException(InsufficientPermissionException::class);
		$this->expectExceptionMessage('User alice is not an owner or editor on Application shop');
		$this->guardGranting([])->assertEditorOrOwner(application: $application, user: $this->user());

	}//end testOnlyAnOwnerOrEditorMayPromote()

	/**
	 * An application without a permissions block lets nobody promote.
	 *
	 * @return void
	 */
	public function testAnApplicationWithoutPermissionsRefusesEveryone(): void {
		$this->expectException(InsufficientPermissionException::class);
		$this->guardGranting(['owners', 'editors'])->assertEditorOrOwner(application: ['permissions' => 'none'], user: $this->user());

	}//end testAnApplicationWithoutPermissionsRefusesEveryone()

	/**
	 * Ownership needs the owners role and a permissions block.
	 *
	 * @return void
	 */
	public function testOwnershipNeedsTheOwnersRole(): void {
		$application = ['permissions' => ['owners' => ['alice']]];

		$this->assertTrue($this->guardGranting(['owners'])->isOwner(application: $application, user: $this->user()));
		$this->assertFalse($this->guardGranting(['editors'])->isOwner(application: $application, user: $this->user()));
		$this->assertFalse($this->guardGranting(['owners'])->isOwner(application: ['permissions' => 'none'], user: $this->user()));

	}//end testOwnershipNeedsTheOwnersRole()

	/**
	 * Only a non-owner releasing onto production is refused.
	 *
	 * @return void
	 */
	public function testOnlyANonOwnerReleasingToProductionIsRefused(): void {
		$guard       = $this->guardGranting([]);
		$application = ['productionVersion' => 'v-live'];

		$this->assertTrue($guard->ownerRequired(application: $application, source: ['promotesTo' => 'v-live'], byOwner: false));
		$this->assertFalse($guard->ownerRequired(application: $application, source: ['promotesTo' => 'v-live'], byOwner: true));
		$this->assertFalse($guard->ownerRequired(application: $application, source: ['promotesTo' => 'v-test'], byOwner: false));
		$this->assertFalse($guard->ownerRequired(application: $application, source: [], byOwner: false));

	}//end testOnlyANonOwnerReleasingToProductionIsRefused()
}//end class
