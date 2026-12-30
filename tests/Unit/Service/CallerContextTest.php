<?php

/**
 * CallerContext unit test.
 *
 * Whether a caller sees an application and holds a role in it: shared apps are
 * seen by everyone, scoped ones only through the organisation guard, and on the
 * production version the production roles replace the ordinary ones.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AdminBypass;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RoleNeed;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(CallerContext::class)]
#[UsesClass(AppOrganisationGuard::class)]
#[UsesClass(RoleNeed::class)]
final class CallerContextTest extends TestCase {

	/**
	 * The caller.
	 *
	 * @var IUser&MockObject
	 */
	private IUser $user;

	/**
	 * The session answering the caller.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $session;

	/**
	 * The resolver whose matchesCaller arguments are inspected.
	 *
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver $resolver;

	/**
	 * Sets up the caller, the session and the resolver.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->user = $this->createMock(IUser::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($this->user);
		$this->resolver = $this->createMock(PermissionResolver::class);
		$this->resolver->method('resolveUserGroups')->willReturn(['staff']);
	}//end setUp()

	/**
	 * A context with the given organisation guard.
	 *
	 * @param AppOrganisationGuard|null $guard The guard, or none.
	 *
	 * @return CallerContext
	 */
	private function context(?AppOrganisationGuard $guard = null): CallerContext {
		return new CallerContext(
			userSession: $this->session,
			groupManager: $this->createMock(IGroupManager::class),
			permissionResolver: $this->resolver,
			organisationGuard: $guard
		);
	}//end context()

	/**
	 * Expect one matchesCaller call with these roles and admin bypass, answering $answer.
	 *
	 * @param array<int,string>   $roles       The roles expected.
	 * @param bool                $bypass      The admin bypass expected.
	 * @param array<string,mixed> $permissions The permissions expected.
	 * @param bool                $answer      What the resolver answers.
	 *
	 * @return void
	 */
	private function expectMatch(array $roles, bool $bypass, array $permissions, bool $answer = true): void {
		$this->resolver->expects($this->once())
			->method('matchesCaller')
			->with($permissions, $this->user, ['staff'], $bypass, $roles)
			->willReturn($answer);
	}//end expectMatch()

	/**
	 * An application shared with all organisations is seen without asking the guard.
	 *
	 * @return void
	 */
	public function testASharedApplicationIsSeenByEveryone(): void {
		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->expects($this->never())->method('canSee');

		$this->assertTrue($this->context(guard: $guard)->seesApplication(application: []));
		$this->assertTrue($this->context()->seesApplication(application: ['organisationScope' => '']));
	}//end testASharedApplicationIsSeenByEveryone()

	/**
	 * A scoped application is seen only when the guard says so, and never without a guard.
	 *
	 * @return void
	 */
	public function testAScopedApplicationAsksTheGuard(): void {
		$app = ['organisationScope' => 'org-1'];
		$yes = $this->createMock(AppOrganisationGuard::class);
		$yes->method('canSee')->with($app, $this->user)->willReturn(true);
		$no = $this->createMock(AppOrganisationGuard::class);
		$no->method('canSee')->willReturn(false);

		$this->assertTrue($this->context(guard: $yes)->seesApplication(application: $app));
		$this->assertFalse($this->context(guard: $no)->seesApplication(application: $app));
		$this->assertFalse($this->context()->seesApplication(application: $app));
	}//end testAScopedApplicationAsksTheGuard()

	/**
	 * The need's roles and the application's permissions go to the resolver, and its answer is returned.
	 *
	 * @return void
	 */
	public function testHoldsPassesTheNeedToTheResolver(): void {
		$this->expectMatch(roles: ['editor'], bypass: false, permissions: ['editor' => ['g1']], answer: false);

		$held = $this->context()->holds(
			application: ['permissions' => ['editor' => ['g1']]],
			need: new RoleNeed(user: $this->user, roles: ['editor'])
		);

		$this->assertFalse($held);
	}//end testHoldsPassesTheNeedToTheResolver()

	/**
	 * Permissions that are not a list become none, and an allowed bypass is passed on.
	 *
	 * @return void
	 */
	public function testHoldsDefaultsBadPermissionsAndPassesTheBypass(): void {
		$this->expectMatch(roles: ['owner'], bypass: true, permissions: []);

		$held = $this->context()->holds(
			application: ['permissions' => 'everyone'],
			need: new RoleNeed(user: $this->user, roles: ['owner'], adminBypass: AdminBypass::Allowed)
		);

		$this->assertTrue($held);
	}//end testHoldsDefaultsBadPermissionsAndPassesTheBypass()

	/**
	 * On the production version the production roles apply, whether it is stored as a uuid or an object.
	 *
	 * @return void
	 */
	public function testTheProductionVersionUsesTheProductionRoles(): void {
		$this->resolver->expects($this->exactly(2))
			->method('matchesCaller')
			->with([], $this->user, ['staff'], false, ['publisher'])
			->willReturn(true);
		$need = new RoleNeed(user: $this->user, roles: ['editor'], productionRoles: ['publisher'], versionUuid: 'v-live');

		$this->assertTrue($this->context()->holds(application: ['productionVersion' => 'v-live'], need: $need));
		$this->assertTrue($this->context()->holds(application: ['productionVersion' => ['uuid' => 'v-live']], need: $need));
	}//end testTheProductionVersionUsesTheProductionRoles()

	/**
	 * Another version, or no version uuid at all, keeps the ordinary roles.
	 *
	 * @return void
	 */
	public function testOtherVersionsKeepTheOrdinaryRoles(): void {
		$this->resolver->expects($this->exactly(3))
			->method('matchesCaller')
			->with([], $this->user, ['staff'], false, ['editor'])
			->willReturn(true);
		$context = $this->context();

		$context->holds(
			application: ['productionVersion' => 'v-live'],
			need: new RoleNeed(user: $this->user, roles: ['editor'], productionRoles: ['publisher'], versionUuid: 'v-draft')
		);
		$context->holds(
			application: ['productionVersion' => ''],
			need: new RoleNeed(user: $this->user, roles: ['editor'], productionRoles: ['publisher'])
		);
		$context->holds(
			application: ['productionVersion' => 'v-live'],
			need: new RoleNeed(user: $this->user, roles: ['editor'], versionUuid: 'v-live')
		);
	}//end testOtherVersionsKeepTheOrdinaryRoles()
}//end class
