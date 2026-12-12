<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\SandboxController;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * SandboxController::code for an app whose permissions block is not a list.
 */
#[CoversClass(SandboxController::class)]
final class SandboxControllerPermissionsCoverageTest extends TestCase {

	/**
	 * Malformed permissions are matched as no permissions; a refused caller gets a 404.
	 *
	 * @return void
	 */
	public function testMalformedPermissionsAreMatchedAsEmpty(): void {
		$user = $this->createMock(IUser::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$resolver = $this->createMock(ManifestResolverServiceInterface::class);
		$resolver->method('findApplication')->with('permits')->willReturn(['permissions' => 'everyone']);
		$resolver->expects($this->never())->method('resolve');

		$permissions = $this->createMock(PermissionResolverInterface::class);
		$permissions->method('resolveUserGroups')->willReturn(['staff']);
		$permissions->expects($this->once())->method('matchesCaller')
			->with([], $user, ['staff'], true, $this->anything())
			->willReturn(false);

		$response = (new SandboxController(
			request: $this->createMock(IRequest::class),
			manifestResolver: $resolver,
			permissionResolver: $permissions,
			userSession: $session,
			appConfig: $this->createMock(IAppConfig::class)
		))->code('permits', 'v1', 'widget');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}
}
