<?php

/**
 * Coverage tests for ApplicationTestsController's failure paths.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationTestsController;
use OCA\Buildiq\Service\ApplicationTestsService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure paths of {@see ApplicationTestsController}.
 */
#[CoversClass(ApplicationTestsController::class)]
final class ApplicationTestsControllerFailuresCoverageTest extends TestCase {

	/**
	 * @var ApplicationTestsService&MockObject
	 */
	private ApplicationTestsService&MockObject $tests;

	/**
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver&MockObject $permissions;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var ApplicationTestsController
	 */
	private ApplicationTestsController $controller;

	/**
	 * Wire the controller for a signed-in `olivia`.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('olivia');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$this->tests       = $this->createMock(ApplicationTestsService::class);
		$this->permissions = $this->createMock(PermissionResolver::class);
		$this->permissions->method('resolveUserGroups')->willReturn([]);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->controller = new ApplicationTestsController(
			request: $request,
			userSession: $session,
			permissions: $this->permissions,
			tests: $this->tests,
			gate: $this->createMock(ReleaseTestGate::class),
			logger: $this->logger,
		);
	}//end setUp()

	/**
	 * Permissions that are not a map are matched as none.
	 *
	 * @return void
	 */
	public function testNonArrayPermissionsAreMatchedAsNone(): void {
		$this->tests->method('application')->willReturn(['id' => 'a', 'permissions' => 'everyone']);
		$this->permissions->expects($this->once())->method('matchesCaller')
			->with([], $this->isInstanceOf(IUser::class))
			->willReturn(false);
		$this->tests->expects($this->never())->method('saveRecordTest');

		$response = $this->controller->createRecordTest(appSlug: 'vergunningen');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testNonArrayPermissionsAreMatchedAsNone()

	/**
	 * A store that fails unexpectedly answers 500 without the message and logs it.
	 *
	 * @return void
	 */
	public function testAFailingStoreAnswers500(): void {
		$this->tests->method('application')->willReturn(['id' => 'a', 'permissions' => ['owners' => ['user:olivia']]]);
		$this->permissions->method('matchesCaller')->willReturn(true);
		$failure = new RuntimeException('db at 10.0.0.1 down');
		$this->tests->method('saveRecordTest')->willThrowException($failure);
		$this->logger->expects($this->once())->method('error')->with(
			'Buildiq: a record test of {app} could not be stored: {message}',
			['app' => 'vergunningen', 'message' => 'db at 10.0.0.1 down', 'exception' => $failure]
		);

		$response = $this->controller->updateRecordTest(appSlug: 'vergunningen', id: 't-1');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'record_test_not_stored'], $response->getData());
	}//end testAFailingStoreAnswers500()
}//end class
