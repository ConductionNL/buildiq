<?php

/**
 * LazyObjectService unit test.
 *
 * The listeners reach OpenRegister's object service through this wrapper, which
 * asks the container only when the service is needed.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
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

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Listener\LazyObjectService;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[CoversClass(LazyObjectService::class)]
final class LazyObjectServiceTest extends TestCase {

	/**
	 * The object service is fetched from the container only when asked, by OpenRegister's service id.
	 *
	 * @return void
	 */
	public function testTheServiceIsFetchedOnlyWhenAsked(): void {
		$service = $this->createMock(ObjectServiceInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())
			->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($service);

		$lazy = new LazyObjectService(container: $container);

		$this->assertSame($service, $lazy->get());
	}//end testTheServiceIsFetchedOnlyWhenAsked()

	/**
	 * Building the wrapper does not touch the container.
	 *
	 * @return void
	 */
	public function testConstructionDoesNotReachTheContainer(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');

		new LazyObjectService(container: $container);
	}//end testConstructionDoesNotReachTheContainer()
}//end class
