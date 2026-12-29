<?php

/**
 * Unit tests for AppPageSettingsAccess: who may read and who may save an app page's settings.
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

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\AppChangeHistory;
use OCA\Buildiq\Service\AppPageSettingsAccess;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for AppPageSettingsAccess.
 *
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-maker-adds-a-settings-page-req-bqcv-011
 */
#[CoversClass(\OCA\Buildiq\Service\AppPageSettingsAccess::class)]
#[UsesClass(\OCA\Buildiq\Service\AppChangeHistory::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
final class AppPageSettingsAccessTest extends TestCase {

	/**
	 * The roles each test user holds on the app.
	 */
	private const ROLES = [
		'olga'   => ['owners'],
		'eddie'  => ['editors'],
		'vera'   => ['viewers'],
		'nobody' => [],
	];

	/**
	 * An access check over one stored application, the given caller and organisation visibility.
	 *
	 * @param string|null              $uid         The signed-in user, null for nobody.
	 * @param array<string,mixed>|null $application The stored application, null when there is none.
	 * @param bool                     $sees        Whether the caller's organisation sees the app.
	 *
	 * @return AppPageSettingsAccess
	 */
	private function access(?string $uid, ?array $application, bool $sees=true): AppPageSettingsAccess {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturn(array_filter([$application]));

		$register = new Register();
		$register->setId(1);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schema = new Schema();
		$schema->setId(2);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);

		$session = $this->createMock(IUserSession::class);
		$user    = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);

		$resolver = $this->createMock(PermissionResolverInterface::class);
		$resolver->method('seesApplication')->willReturn($sees);
		$resolver->method('resolveUserGroups')->willReturn([]);
		$resolver->method('matchesCaller')->willReturnCallback(
			static function (array $permissions, IUser $caller, array $userGroups, ?bool $allowAdminBypass, array $roles): bool {
				if ($allowAdminBypass !== false) {
					return true;
				}

				return array_intersect(self::ROLES[$caller->getUID()] ?? [], $roles) !== [];
			}
		);

		return new AppPageSettingsAccess(
			userSession: $session,
			permissionResolver: $resolver,
			applications: new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas),
		);

	}//end access()

	/**
	 * The grant for a caller on one stored application.
	 *
	 * @param string|null              $uid         The signed-in user, null for nobody.
	 * @param array<string,mixed>|null $application The stored application, null when there is none.
	 * @param list<string>             $roles       The roles the action needs.
	 * @param bool                     $sees        Whether the caller's organisation sees the app.
	 *
	 * @return array<string,mixed>
	 */
	private function grantFor(?string $uid, ?array $application, array $roles=AppPageSettingsAccess::READ_ROLES, bool $sees=true): array {
		return $this->access(uid: $uid, application: $application, sees: $sees)->grant(appSlug: 'permits', roles: $roles);

	}//end grantFor()

	/**
	 * The stored app `permits`.
	 *
	 * @return array<string,mixed>
	 */
	private function permits(): array {
		return ['id' => 'app-uuid-1', 'slug' => 'permits', 'permissions' => ['owners' => ['olga']]];

	}//end permits()

	/**
	 * Nobody signed in is 401.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsUnauthenticated(): void {
		$this->assertSame(
			['error' => 'unauthenticated', 'status' => 401],
			$this->grantFor(uid: null, application: $this->permits())
		);

	}//end testNobodySignedInIsUnauthenticated()

	/**
	 * An app that does not exist, or that the caller's organisation does not see, is 404 alike.
	 *
	 * @return void
	 */
	public function testAMissingOrHiddenAppIsNotFound(): void {
		$notFound = ['error' => 'not_found', 'status' => 404];

		$this->assertSame($notFound, $this->grantFor(uid: 'olga', application: null));
		$this->assertSame($notFound, $this->grantFor(uid: 'olga', application: $this->permits(), sees: false));

	}//end testAMissingOrHiddenAppIsNotFound()

	/**
	 * An app without an id is 404, even for its owner.
	 *
	 * @return void
	 */
	public function testAnAppWithoutAnIdIsNotFound(): void {
		$this->assertSame(
			['error' => 'not_found', 'status' => 404],
			$this->grantFor(uid: 'olga', application: ['slug' => 'permits', 'permissions' => []])
		);

	}//end testAnAppWithoutAnIdIsNotFound()

	/**
	 * A viewer may read but not save; an editor and an owner may do both.
	 *
	 * @return void
	 */
	public function testViewersReadAndOnlyEditorsAndOwnersSave(): void {
		$this->assertSame(['appUuid' => 'app-uuid-1', 'canSave' => false], $this->grantFor(uid: 'vera', application: $this->permits()));
		$this->assertSame(['appUuid' => 'app-uuid-1', 'canSave' => true], $this->grantFor(uid: 'eddie', application: $this->permits()));
		$this->assertSame(
			['appUuid' => 'app-uuid-1', 'canSave' => true],
			$this->grantFor(uid: 'olga', application: $this->permits(), roles: AppPageSettingsAccess::SAVE_ROLES)
		);

	}//end testViewersReadAndOnlyEditorsAndOwnersSave()

	/**
	 * A caller without the asked role is 403, and so is a viewer asking to save.
	 *
	 * @return void
	 */
	public function testACallerWithoutTheRoleIsRefused(): void {
		$refused = ['error' => 'buildiq.rbac.no_role', 'status' => 403];

		$this->assertSame($refused, $this->grantFor(uid: 'nobody', application: $this->permits()));
		$this->assertSame($refused, $this->grantFor(uid: 'vera', application: $this->permits(), roles: AppPageSettingsAccess::SAVE_ROLES));

	}//end testACallerWithoutTheRoleIsRefused()

	/**
	 * An app with no permissions map grants nobody, owner role or not.
	 *
	 * @return void
	 */
	public function testAnAppWithoutPermissionsGrantsNobody(): void {
		$this->assertSame(
			['error' => 'buildiq.rbac.no_role', 'status' => 403],
			$this->grantFor(uid: 'olga', application: ['id' => 'app-uuid-1', 'slug' => 'permits'])
		);

	}//end testAnAppWithoutPermissionsGrantsNobody()
}//end class
