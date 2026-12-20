<?php

/**
 * Buildiq CallerContext::holds unit tests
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

use OCA\Buildiq\Service\AdminBypass;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RoleNeed;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Role checks against an Application's permissions block.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
class CallerContextHoldsTest extends TestCase {
	/**
	 * The shared permission matcher.
	 *
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver $resolver;

	/**
	 * The unit under test.
	 *
	 * @var CallerContext
	 */
	private CallerContext $context;

	/**
	 * The calling user.
	 *
	 * @var IUser&MockObject
	 */
	private IUser $user;

	/**
	 * Build the unit with a mocked matcher.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->resolver = $this->createMock(PermissionResolver::class);
		$this->user     = $this->createMock(IUser::class);
		$this->context  = new CallerContext(
			userSession: $this->createMock(IUserSession::class),
			groupManager: $this->createMock(IGroupManager::class),
			permissionResolver: $this->resolver
		);
		$this->resolver->method('resolveUserGroups')->willReturn(['staff']);
	}//end setUp()

	/**
	 * The Application's permissions block and the need's bypass flag reach the matcher.
	 *
	 * @return void
	 */
	public function testHoldsAsksTheMatcherWithTheNeedsBypassFlag(): void {
		$this->resolver->expects($this->exactly(2))->method('matchesCaller')
			->willReturnCallback(
				function (array $permissions, IUser $caller, array $userGroups, ?bool $allowAdminBypass, array $roles): bool {
					return $permissions === ['owners' => ['alice']] && $userGroups === ['staff'] && $roles === ['owners'] && $allowAdminBypass === true;
				}
			);
		$app = ['permissions' => ['owners' => ['alice']]];

		$this->assertTrue($this->context->holds(application: $app, need: new RoleNeed(user: $this->user, roles: ['owners'], adminBypass: AdminBypass::Allowed)));
		$this->assertFalse($this->context->holds(application: $app, need: new RoleNeed(user: $this->user, roles: ['owners'])));
	}//end testHoldsAsksTheMatcherWithTheNeedsBypassFlag()

	/**
	 * A malformed permissions block counts as no permissions.
	 *
	 * @return void
	 */
	public function testAMalformedPermissionsBlockIsEmpty(): void {
		$this->resolver->expects($this->once())->method('matchesCaller')
			->with([], $this->user, ['staff'], false, ['editors'])
			->willReturn(false);

		$this->assertFalse($this->context->holds(application: ['permissions' => 'oops'], need: new RoleNeed(user: $this->user, roles: ['editors'])));
	}//end testAMalformedPermissionsBlockIsEmpty()

	/**
	 * Only the production version switches to the production roles.
	 *
	 * @return void
	 */
	public function testTheProductionVersionNeedsTheProductionRoles(): void {
		$seen = [];
		$this->resolver->method('matchesCaller')->willReturnCallback(
			function (array $permissions, IUser $caller, array $userGroups, ?bool $allowAdminBypass, array $roles) use (&$seen): bool {
				$seen[] = $roles;
				return true;
			}
		);
		$app  = ['productionVersion' => ['uuid' => 'v-prod']];
		$need = static fn(IUser $user, string $version, ?array $production): RoleNeed => new RoleNeed(
			user: $user,
			roles: ['owners', 'editors'],
			productionRoles: $production,
			versionUuid: $version
		);

		$this->context->holds(application: $app, need: $need($this->user, 'v-prod', ['owners']));
		$this->context->holds(application: $app, need: $need($this->user, 'v-other', ['owners']));
		$this->context->holds(application: $app, need: $need($this->user, 'v-prod', null));

		$this->assertSame([['owners'], ['owners', 'editors'], ['owners', 'editors']], $seen);
	}//end testTheProductionVersionNeedsTheProductionRoles()

	/**
	 * A plain-string or id-keyed production version is read, and an empty version uuid is never production.
	 *
	 * @return void
	 */
	public function testTheProductionVersionShapesAreRead(): void {
		$seen = [];
		$this->resolver->method('matchesCaller')->willReturnCallback(
			function (array $permissions, IUser $caller, array $userGroups, ?bool $allowAdminBypass, array $roles) use (&$seen): bool {
				$seen[] = $roles[0];
				return true;
			}
		);
		$need = fn(string $version): RoleNeed => new RoleNeed(user: $this->user, roles: ['e'], productionRoles: ['o'], versionUuid: $version);

		$this->context->holds(application: ['productionVersion' => 'v1'], need: $need('v1'));
		$this->context->holds(application: ['productionVersion' => ['id' => 'v1']], need: $need('v1'));
		$this->context->holds(application: ['productionVersion' => ''], need: $need(''));
		$this->context->holds(application: [], need: $need('v1'));

		$this->assertSame(['o', 'o', 'e', 'e'], $seen);
	}//end testTheProductionVersionShapesAreRead()
}//end class
