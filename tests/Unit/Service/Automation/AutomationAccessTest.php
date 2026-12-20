<?php

/**
 * Buildiq AutomationAccess unit tests
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Service\Automation\AutomationAccess;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Role checks for the automation routes.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
class AutomationAccessTest extends TestCase {
	/**
	 * The shared permission matcher.
	 *
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver $resolver;

	/**
	 * The unit under test.
	 *
	 * @var AutomationAccess
	 */
	private AutomationAccess $access;

	/**
	 * Build the unit with a mocked matcher.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->resolver = $this->createMock(PermissionResolver::class);
		$this->access   = new AutomationAccess(
			caller: new CallerContext(
				userSession: $this->createMock(IUserSession::class),
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->resolver
			)
		);
	}//end setUp()

	/**
	 * The check never grants the admin a bypass and passes the Application's permissions block.
	 *
	 * @return void
	 */
	public function testHoldsAsksTheMatcherWithoutAdminBypass(): void {
		$user = $this->createMock(IUser::class);
		$this->resolver->method('resolveUserGroups')->willReturn(['staff']);
		$this->resolver->expects($this->once())->method('matchesCaller')
			->with(['owners' => ['alice']], $user, ['staff'], false, ['owners'])
			->willReturn(true);

		$this->assertTrue($this->access->holds(application: ['permissions' => ['owners' => ['alice']]], user: $user, roles: ['owners']));
	}//end testHoldsAsksTheMatcherWithoutAdminBypass()

	/**
	 * A malformed permissions block counts as no permissions.
	 *
	 * @return void
	 */
	public function testHoldsTreatsAMalformedPermissionsBlockAsEmpty(): void {
		$user = $this->createMock(IUser::class);
		$this->resolver->method('resolveUserGroups')->willReturn([]);
		$this->resolver->expects($this->once())->method('matchesCaller')
			->with([], $user, [], false, ['editors'])
			->willReturn(false);

		$this->assertFalse($this->access->holds(application: ['permissions' => 'oops'], user: $user, roles: ['editors']));
	}//end testHoldsTreatsAMalformedPermissionsBlockAsEmpty()

	/**
	 * Only the production version switches to the production roles.
	 *
	 * @return void
	 */
	public function testRolesForSwitchesOnlyOnTheProductionVersion(): void {
		$app = ['productionVersion' => ['uuid' => 'v-prod']];

		$this->assertSame(['owners'], $this->access->rolesFor(application: $app, versionUuid: 'v-prod', roles: ['owners', 'editors'], productionRoles: ['owners']));
		$this->assertSame(['owners', 'editors'], $this->access->rolesFor(application: $app, versionUuid: 'v-other', roles: ['owners', 'editors'], productionRoles: ['owners']));
		$this->assertSame(['owners', 'editors'], $this->access->rolesFor(application: $app, versionUuid: 'v-prod', roles: ['owners', 'editors'], productionRoles: null));
	}//end testRolesForSwitchesOnlyOnTheProductionVersion()

	/**
	 * A plain-string or object production version is read, and an empty version uuid is never production.
	 *
	 * @return void
	 */
	public function testRolesForReadsTheProductionVersionShapes(): void {
		$this->assertSame(['o'], $this->access->rolesFor(application: ['productionVersion' => 'v1'], versionUuid: 'v1', roles: ['e'], productionRoles: ['o']));
		$this->assertSame(['o'], $this->access->rolesFor(application: ['productionVersion' => ['id' => 'v1']], versionUuid: 'v1', roles: ['e'], productionRoles: ['o']));
		$this->assertSame(['e'], $this->access->rolesFor(application: ['productionVersion' => ''], versionUuid: '', roles: ['e'], productionRoles: ['o']));
		$this->assertSame(['e'], $this->access->rolesFor(application: [], versionUuid: 'v1', roles: ['e'], productionRoles: ['o']));
	}//end testRolesForReadsTheProductionVersionShapes()
}//end class
