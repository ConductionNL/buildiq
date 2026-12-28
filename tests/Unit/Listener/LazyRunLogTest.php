<?php

/**
 * LazyRunLogTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Listener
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

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Listener\LazyObjectService;
use OCA\Buildiq\Listener\LazyRunLog;
use OCA\Buildiq\Service\AutomationRunLog;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see LazyRunLog}.
 */
final class LazyRunLogTest extends TestCase {
	/**
	 * A run log it was given is returned as it is, without touching the container.
	 *
	 * @return void
	 */
	public function testAGivenRunLogIsReturnedAsItIs(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$given = new AutomationRunLog(
			recorder: $this->createMock(\OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface::class),
			objectService: $this->createMock(ObjectServiceInterface::class),
			logger: $this->createMock(LoggerInterface::class)
		);
		$lazy = new LazyRunLog(
			container: $container,
			objects: new LazyObjectService(container: $container),
			logger: $this->createMock(LoggerInterface::class),
			runLog: $given
		);

		$this->assertSame($given, $lazy->get());
	}//end testAGivenRunLogIsReturnedAsItIs()

	/**
	 * A run log that cannot be built logs the failure and answers null.
	 *
	 * @return void
	 */
	public function testAnUnbuildableRunLogIsLoggedAndNull(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('no object service'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains('automation runs cannot be recorded'));
		$lazy = new LazyRunLog(container: $container, objects: new LazyObjectService(container: $container), logger: $logger);

		$this->assertNull($lazy->get());
	}//end testAnUnbuildableRunLogIsLoggedAndNull()
}//end class
