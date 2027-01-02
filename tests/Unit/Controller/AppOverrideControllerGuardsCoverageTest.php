<?php

/**
 * Buildiq AppOverrideController guard-branch coverage tests.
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

use OCA\Buildiq\Controller\AppOverrideController;
use OCA\Buildiq\Service\AppOverrideDeltaValidator;
use OCA\Buildiq\Service\AppOverrideService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\OpenRegister\Exception\NotAuthorizedException;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Raw-admin reads, malformed stored deltas, OpenRegister refusals and the maintainer guard.
 */
#[CoversClass(AppOverrideController::class)]
final class AppOverrideControllerGuardsCoverageTest extends TestCase {

	/**
	 * Request double.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * Service double.
	 *
	 * @var AppOverrideService&MockObject
	 */
	private AppOverrideService&MockObject $service;

	/**
	 * Delta shape and app-blanking validator mock.
	 *
	 * @var AppOverrideDeltaValidator&MockObject
	 */
	private AppOverrideDeltaValidator&MockObject $validator;

	/**
	 * Session double.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $session;

	/**
	 * App manager double.
	 *
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	/**
	 * Permission resolver double.
	 *
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver&MockObject $permissions;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->service = $this->createMock(AppOverrideService::class);
		$this->validator = $this->createMock(AppOverrideDeltaValidator::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->permissions = $this->createMock(PermissionResolver::class);
	}//end setUp()

	/**
	 * The controller under test.
	 *
	 * @return AppOverrideController
	 */
	private function controller(): AppOverrideController {
		return new AppOverrideController(
			request: $this->request,
			logger: $this->createMock(LoggerInterface::class),
			appOverrideService: $this->service,
			userSession: $this->session,
			appManager: $this->appManager,
			permissionResolver: $this->permissions,
			deltaValidator: $this->validator,
		);
	}//end controller()

	/**
	 * Sign a user in with Buildiq enabled.
	 *
	 * @return IUser
	 */
	private function signIn(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session->method('getUser')->willReturn($user);
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		return $user;
	}//end signIn()

	/**
	 * Status and body of a response.
	 *
	 * @param JSONResponse $response The response.
	 *
	 * @return array{0:int,1:mixed}
	 */
	private function outcome(JSONResponse $response): array {
		return [$response->getStatus(), json_decode((string)json_encode($response->getData()), true)];
	}//end outcome()

	/**
	 * `?scope=admin` reads the raw admin delta, never the layered one.
	 *
	 * @return void
	 */
	public function testAdminScopeReadsTheRawAdminDelta(): void {
		$this->request->method('getParam')->with('scope', '')->willReturn('admin');
		$this->service->expects(self::once())->method('findByAppId')->with('pipelinq')
			->willReturn(['manifestDelta' => ['pages' => ['x' => 1]]]);
		$this->service->expects(self::never())->method('resolveLayeredDelta');

		self::assertSame([200, ['pages' => ['x' => 1]]], $this->outcome($this->controller()->get('pipelinq')));
	}//end testAdminScopeReadsTheRawAdminDelta()

	/**
	 * A stored delta that is not an object is served as an empty delta.
	 *
	 * @return void
	 */
	public function testANonArrayStoredDeltaIsServedEmpty(): void {
		$this->request->method('getParam')->willReturn('');
		$this->session->method('getUser')->willReturn(null);
		$this->service->expects(self::once())->method('resolveLayeredDelta')->with('pipelinq', null)
			->willReturn(['manifestDelta' => 'corrupt']);

		$response = $this->controller()->get('pipelinq');

		self::assertSame(200, $response->getStatus());
		self::assertSame('{}', json_encode($response->getData()));
	}//end testANonArrayStoredDeltaIsServedEmpty()

	/**
	 * getUser and listUserOverrides refuse a malformed app id before anything else.
	 *
	 * @return void
	 */
	public function testReadEndpointsRefuseAMalformedAppId(): void {
		$this->session->expects(self::never())->method('getUser');
		$this->service->expects(self::never())->method('getUserDelta');
		$this->service->expects(self::never())->method('listUserDeltas');

		self::assertSame([400, ['error' => 'invalid_app_id']], $this->outcome($this->controller()->getUser('Bad_Id')));
		self::assertSame([400, ['error' => 'invalid_app_id']], $this->outcome($this->controller()->listUserOverrides('-bad')));
	}//end testReadEndpointsRefuseAMalformedAppId()

	/**
	 * Listing all user overrides needs a signed-in caller.
	 *
	 * @return void
	 */
	public function testListUserOverridesRefusesAnAnonymousCaller(): void {
		$this->session->method('getUser')->willReturn(null);
		$this->service->expects(self::never())->method('findHybridApplication');
		$this->service->expects(self::never())->method('listUserDeltas');

		self::assertSame([401, ['error' => 'unauthenticated']], $this->outcome($this->controller()->listUserOverrides('pipelinq')));
	}//end testListUserOverridesRefusesAnAnonymousCaller()

	/**
	 * An app without a permissions block admits an administrator, and only them.
	 *
	 * @return void
	 */
	public function testAnAppWithoutPermissionsAdmitsAnAdministrator(): void {
		$user = $this->signIn();
		$this->service->method('findHybridApplication')->willReturn(['slug' => 'pipelinq']);
		$this->permissions->expects(self::never())->method('matchesCaller');
		$this->permissions->expects(self::once())->method('isAdmin')->with($user)->willReturn(true);
		$this->service->method('listUserDeltas')->with('pipelinq')->willReturn([['uid' => 'bob'], ['uid' => 'carol']]);

		self::assertSame(
			[200, ['appId' => 'pipelinq', 'total' => 2, 'overrides' => [['uid' => 'bob'], ['uid' => 'carol']]]],
			$this->outcome($this->controller()->listUserOverrides('pipelinq'))
		);
	}//end testAnAppWithoutPermissionsAdmitsAnAdministrator()

	/**
	 * An OpenRegister refusal of a user-delta delete is a 403 carrying its reason.
	 *
	 * @return void
	 */
	public function testClearUserRefusedByOpenRegisterIsForbidden(): void {
		$this->signIn();
		$this->service->expects(self::once())->method('deleteUserDelta')->with('pipelinq', 'alice')
			->willThrowException(new NotAuthorizedException('role may not delete'));

		self::assertSame(
			[403, ['error' => 'forbidden', 'detail' => 'role may not delete']],
			$this->outcome($this->controller()->clearUser('pipelinq'))
		);
	}//end testClearUserRefusedByOpenRegisterIsForbidden()

	/**
	 * An OpenRegister refusal of an admin-delta write is a 403, not a 500.
	 *
	 * @return void
	 */
	public function testSaveRefusedByOpenRegisterIsForbidden(): void {
		$this->signIn();
		$this->request->method('getParams')->willReturn(['appId' => 'pipelinq', 'pages' => ['a' => []]]);
		$this->request->method('getParam')->willReturn(null);
		$this->validator->method('validateDeltaShape')->willReturn([]);
		$this->validator->method('wouldBlankApp')->willReturn(false);
		$this->service->expects(self::once())->method('upsert')
			->willThrowException(new NotAuthorizedException('read-only role'));

		self::assertSame(
			[403, ['error' => 'forbidden', 'detail' => 'read-only role']],
			$this->outcome($this->controller()->save('pipelinq'))
		);
	}//end testSaveRefusedByOpenRegisterIsForbidden()
}//end class
