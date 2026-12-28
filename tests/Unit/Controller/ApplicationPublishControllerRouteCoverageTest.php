<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Service\ApplicationStatusWriter;
use OCA\Buildiq\Service\Credential\VirtualAppCredentialRegistrar;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * ApplicationStatusWriter's built-app-route upsert when no route exists yet.
 */
#[CoversClass(ApplicationStatusWriter::class)]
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

		$writer = new ApplicationStatusWriter(
			logger: $logger,
			objectService: $objects,
			credentialRegistrar: $this->createMock(VirtualAppCredentialRegistrar::class)
		);

		(new ReflectionMethod(ApplicationStatusWriter::class, 'ensureBuiltAppRoute'))
			->invoke($writer, 'permits', 'app-uuid');
	}
}
