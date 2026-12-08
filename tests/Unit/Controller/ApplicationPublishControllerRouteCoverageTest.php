<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationPublishController;
use OCA\Buildiq\Service\ApplicationDeletionService;
use OCA\Buildiq\Service\Credential\VirtualAppCredentialRegistrar;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * ApplicationPublishController's built-app-route upsert when no route exists yet.
 */
#[CoversClass(ApplicationPublishController::class)]
#[UsesClass(PermissionResolver::class)]
final class ApplicationPublishControllerRouteCoverageTest extends TestCase {

	/**
	 * A failed lookup of the slug's route falls through to creating it.
	 *
	 * @return void
	 */
	public function testMissingRouteIsCreated(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('find')->willThrowException(new RuntimeException('Object not found'));
		$objects->expects($this->once())->method('saveObject')
			->with(
				['slug' => 'permits', 'applicationUuid' => 'app-uuid'],
				$this->isInstanceOf(ObjectSaveOptions::class)
			);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('error');

		$controller = new ApplicationPublishController(
			request: $this->createMock(IRequest::class),
			logger: $logger,
			objectService: $objects,
			userSession: $this->createMock(IUserSession::class),
			permissionResolver: new PermissionResolver($this->createMock(IGroupManager::class), $this->createMock(LoggerInterface::class)),
			deletionService: $this->createMock(ApplicationDeletionService::class),
			credentialRegistrar: $this->createMock(VirtualAppCredentialRegistrar::class)
		);

		(new ReflectionMethod(ApplicationPublishController::class, 'ensureBuiltAppRoute'))
			->invoke($controller, 'permits', 'app-uuid');
	}
}
