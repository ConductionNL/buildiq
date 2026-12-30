<?php

/**
 * PublishedAppsTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Service
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\PublishedApplicationProvider;
use OCA\Buildiq\Service\PublishedApps;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see PublishedApps::applicationsOrNull()}.
 */
class PublishedAppsTest extends TestCase {
	/**
	 * The shared provider's applications are returned as they are.
	 *
	 * @return void
	 */
	public function testTheSharedProvidersApplicationsAreReturned(): void {
		$provider = $this->createMock(PublishedApplicationProvider::class);
		$provider->method('getPublishedApplications')->willReturn([['slug' => 'pet-store']]);
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->expects($this->never())->method('findAll');

		$result = (new PublishedApps(applicationProvider: $provider))->applicationsOrNull(
			objectService: $objectService,
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame([['slug' => 'pet-store']], $result);
	}//end testTheSharedProvidersApplicationsAreReturned()

	/**
	 * A failing query is logged as a warning and answers null.
	 *
	 * @return void
	 */
	public function testAFailingQueryIsLoggedAndNull(): void {
		$provider = $this->createMock(PublishedApplicationProvider::class);
		$provider->method('getPublishedApplications')->willThrowException(new \RuntimeException('register gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('register gone'));

		$result = (new PublishedApps(applicationProvider: $provider))->applicationsOrNull(
			objectService: $this->createMock(ObjectServiceInterface::class),
			logger: $logger
		);

		$this->assertNull($result);
	}//end testAFailingQueryIsLoggedAndNull()

	/**
	 * Without a shared provider the query runs through one built from the object service.
	 *
	 * @return void
	 */
	public function testWithoutAProviderTheObjectServiceIsRead(): void {
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->expects($this->atLeastOnce())->method('findAll')->willReturn([]);

		$result = (new PublishedApps())->applicationsOrNull(
			objectService: $objectService,
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame([], $result);
	}//end testWithoutAProviderTheObjectServiceIsRead()
}//end class
