<?php

/**
 * Buildiq ApplicationVersionOwnerGuard stored-object tests
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Lifecycle
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Lifecycle;

use OCA\Buildiq\Lifecycle\ApplicationVersionOwnerGuard;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Lifecycle\LifecycleGuardContext;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * ApplicationVersionOwnerGuard::checkTransition decides on the stored version.
 *
 * @spec openregister:openspec/changes/lifecycle-guards-see-the-stored-object/tasks.md#2.1
 */
class ApplicationVersionOwnerGuardStoredTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * @var IUserManager&MockObject
	 */
	private IUserManager&MockObject $userManager;

	/**
	 * @var ApplicationVersionOwnerGuard
	 */
	private ApplicationVersionOwnerGuard $guard;

	/**
	 * Two Applications: app-A owned by team-alpha, app-B owned by team-beta.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = $this->createMock(originalClassName: ObjectServiceInterface::class);
		$this->groupManager = $this->createMock(originalClassName: IGroupManager::class);
		$this->userManager = $this->createMock(originalClassName: IUserManager::class);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id): ?ObjectEntity {
				$owners = ['app-A' => 'group:team-alpha', 'app-B' => 'group:team-beta'];
				if (isset($owners[$id]) === false) {
					return null;
				}

				$entity = $this->createMock(originalClassName: ObjectEntity::class);
				$entity->method('jsonSerialize')->willReturn(
					['uuid' => $id, 'slug' => $id, 'permissions' => ['owners' => [$owners[$id]], 'editors' => [], 'viewers' => []]]
				);
				return $entity;
			}
		);

		$this->guard = new ApplicationVersionOwnerGuard(
			objectService: $this->objectService,
			permissionResolver: new PermissionResolver(groupManager: $this->groupManager, logger: $logger),
			userManager: $this->userManager,
			logger: $logger
		);
	}//end setUp()

	/**
	 * A payload that repoints the version at the caller's own Application does not pass.
	 *
	 * @return void
	 */
	public function testPayloadCannotRepointTheParentApplication(): void {
		$this->arrangeCaller(uid: 'mallory', groups: ['team-beta']);

		$result = $this->guard->checkTransition(
			context: $this->context(stored: ['application' => 'app-A'], payload: ['application' => 'app-B'], userId: 'mallory')
		);

		self::assertFalse(condition: $result->isAllowed());
	}//end testPayloadCannotRepointTheParentApplication()

	/**
	 * A payload that turns an app-scoped row into the caller's own user row does not pass.
	 *
	 * @return void
	 */
	public function testPayloadCannotMakeTheRowUserScoped(): void {
		$this->arrangeCaller(uid: 'mallory', groups: []);

		$result = $this->guard->checkTransition(
			context: $this->context(
				stored: ['application' => 'app-A'],
				payload: ['application' => 'app-A', 'scope' => 'user', 'owner' => 'mallory'],
				userId: 'mallory'
			)
		);

		self::assertFalse(condition: $result->isAllowed());
	}//end testPayloadCannotMakeTheRowUserScoped()

	/**
	 * An owner of the stored parent passes, whatever the payload leaves out.
	 *
	 * @return void
	 */
	public function testOwnerOfTheStoredParentPasses(): void {
		$this->arrangeCaller(uid: 'alice', groups: ['team-alpha']);

		$result = $this->guard->checkTransition(
			context: $this->context(stored: ['application' => 'app-A'], payload: ['title' => 'v2'], userId: 'alice')
		);

		self::assertTrue(condition: $result->isAllowed());
	}//end testOwnerOfTheStoredParentPasses()

	/**
	 * Arrange the acting caller.
	 *
	 * @param string             $uid    The caller UID.
	 * @param array<int, string> $groups The caller's group GIDs.
	 *
	 * @return void
	 */
	private function arrangeCaller(string $uid, array $groups): void {
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userManager->method('get')->willReturn($user);

		$groupObjects = [];
		foreach ($groups as $gid) {
			$group = $this->createMock(originalClassName: IGroup::class);
			$group->method('getGID')->willReturn($gid);
			$groupObjects[] = $group;
		}

		$this->groupManager->method('getUserGroups')->willReturn($groupObjects);
		$this->groupManager->method('isAdmin')->willReturn(false);
	}//end arrangeCaller()

	/**
	 * Build a guard context for a publish.
	 *
	 * @param array<string, mixed> $stored  The stored version data.
	 * @param array<string, mixed> $payload The incoming payload.
	 * @param string               $userId  The acting user UID.
	 *
	 * @return LifecycleGuardContext
	 */
	private function context(array $stored, array $payload, string $userId): LifecycleGuardContext {
		$entity = $this->createMock(originalClassName: ObjectEntity::class);
		$entity->method('getObject')->willReturn($stored);

		return new LifecycleGuardContext(object: $payload, stored: $entity, action: 'publish', userId: $userId);
	}//end context()
}//end class
