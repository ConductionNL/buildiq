<?php

/**
 * Edge paths of FlowBindingsController: a session lost mid-request, odd permissions, and unreadable versions.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/buildiq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\FlowBindingsController;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\FlowBindingWrapperService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge paths of {@see FlowBindingsController}.
 */
#[CoversClass(FlowBindingsController::class)]
#[UsesClass(CallerContext::class)]
#[UsesClass(AppOrganisationGuard::class)]
#[UsesClass(ObjectRecord::class)]
final class FlowBindingsControllerEdgesCoverageTest extends TestCase {

	/**
	 * @var FlowBindingWrapperService&MockObject
	 */
	private FlowBindingWrapperService&MockObject $wrappers;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver&MockObject $permissions;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $session;

	/**
	 * Set up doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->wrappers    = $this->createMock(FlowBindingWrapperService::class);
		$this->objects     = $this->createMock(ObjectServiceInterface::class);
		$this->permissions = $this->createMock(PermissionResolver::class);
		$this->permissions->method('resolveUserGroups')->willReturn(['staff']);
		$this->session = $this->createMock(IUserSession::class);
	}//end setUp()

	/**
	 * A session that ends between the sign-in check and the owner check is refused.
	 *
	 * @return void
	 */
	public function testASessionLostBeforeTheOwnerCheckIsForbidden(): void {
		$this->session->method('getUser')->willReturnOnConsecutiveCalls($this->user(), null);
		$this->objects->method('find')->willReturn($this->entity(['permissions' => ['owners' => ['user:sanne']]]));
		$this->permissions->expects($this->never())->method('matchesCaller');
		$this->wrappers->expects($this->never())->method('sync');

		$response = $this->controller()->sync(appUuid: 'app');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['error' => 'forbidden'], $response->getData());
	}//end testASessionLostBeforeTheOwnerCheckIsForbidden()

	/**
	 * Permissions that are not a map are matched as none, with the administrator bypass and the caller's groups.
	 *
	 * @return void
	 */
	public function testNonArrayPermissionsMatchAsNoneWithAdminBypass(): void {
		$user = $this->user();
		$this->session->method('getUser')->willReturn($user);
		$this->objects->method('find')->willReturn($this->entity(['permissions' => 'everyone']));
		$this->permissions->expects($this->once())->method('matchesCaller')
			->with([], $user, ['staff'], true, ['owners'])
			->willReturn(true);
		$this->wrappers->expects($this->once())->method('sync')
			->with('app', ['permissions' => 'everyone'], '')
			->willReturn(['flows' => []]);

		$response = $this->controller()->sync(appUuid: 'app');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testNonArrayPermissionsMatchAsNoneWithAdminBypass()

	/**
	 * A production version whose read throws syncs with an empty register.
	 *
	 * @return void
	 */
	public function testAnUnreadableProductionVersionGivesNoRegister(): void {
		$this->session->method('getUser')->willReturn($this->user());
		$app = ['productionVersion' => 'v-1', 'permissions' => []];
		$this->objects->method('find')->willReturnCallback(
			function (int|string $id) use ($app): ?ObjectEntityInterface {
				if ($id === 'v-1') {
					throw new RuntimeException('gone');
				}

				return $this->entity($app);
			}
		);
		$this->permissions->method('matchesCaller')->willReturn(true);
		$this->wrappers->expects($this->once())->method('sync')->with('app', $app, '')->willReturn(['created' => 0]);

		$response = $this->controller()->sync(appUuid: 'app');

		$this->assertSame(['created' => 0], $response->getData());
	}//end testAnUnreadableProductionVersionGivesNoRegister()

	/**
	 * An empty app uuid is not found without reading anything.
	 *
	 * @return void
	 */
	public function testAnEmptyUuidIsNotFound(): void {
		$this->session->method('getUser')->willReturn($this->user());
		$this->objects->expects($this->never())->method('find');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->sync(appUuid: '')->getStatus());
	}//end testAnEmptyUuidIsNotFound()

	/**
	 * The controller.
	 *
	 * @return FlowBindingsController
	 */
	private function controller(): FlowBindingsController {
		return new FlowBindingsController(
			request: $this->createMock(IRequest::class),
			wrappers: $this->wrappers,
			objectService: $this->objects,
			caller: new CallerContext(
				userSession: $this->session,
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->permissions
			),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end controller()

	/**
	 * A signed-in user.
	 *
	 * @return IUser
	 */
	private function user(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('sanne');
		return $user;
	}//end user()

	/**
	 * An object entity.
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn($data);
		return $entity;
	}//end entity()
}//end class
