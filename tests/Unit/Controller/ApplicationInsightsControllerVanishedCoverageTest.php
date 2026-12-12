<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationInsightsController;
use OCA\Buildiq\Kernel\Contracts\ApplicationInsightsServiceInterface;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * ApplicationInsightsController::getInsights when the caller passes the
 * guard but the insights cannot be computed.
 */
#[CoversClass(ApplicationInsightsController::class)]
final class ApplicationInsightsControllerVanishedCoverageTest extends TestCase {

	/**
	 * An authorised caller whose insights come back null gets a 404, not a 200.
	 *
	 * @return void
	 */
	public function testNullInsightsAfterGuardIsNotFound(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('window', '')->willReturn('30d');
		$user = $this->createMock(IUser::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$service = $this->createMock(ApplicationInsightsServiceInterface::class);
		$service->method('requireAuthorisedCaller')->willReturn(['application' => [], 'version' => []]);
		$service->expects($this->once())->method('computeInsights')
			->with('app-1', 'ver-1', '30d', $user)
			->willReturn(null);

		$response = (new ApplicationInsightsController($request, $session, $service))->getInsights('app-1', 'ver-1');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame(['status' => Http::STATUS_NOT_FOUND, 'message' => 'Not Found'], $response->getData());
	}
}
