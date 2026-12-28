<?php

/**
 * Tests the concrete DashboardController factory of ControllerRegistrar.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ControllerRegistrar;
use OCA\Buildiq\Controller\DashboardController;
use OCA\Buildiq\Service\Dashboard\DashboardInitialStatePublisher;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;

/**
 * The factory must hand the controller every collaborator it reads in
 * production; a missing named argument silently falls back to null.
 */
#[CoversClass(\OCA\Buildiq\Controller\ControllerRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Controller\DashboardController::class)]
#[UsesClass(\OCA\Buildiq\Service\Icon\SvgRasteriser::class)]
#[UsesClass(\OCA\Buildiq\Service\Dashboard\PageFramingPolicy::class)]
class ControllerRegistrarDashboardTest extends TestCase {
	/**
	 * The registered DashboardController factory passes the initial state
	 * publisher, which reads the offline and script-step settings.
	 *
	 * @return void
	 */
	public function testDashboardFactoryPassesTheInitialStatePublisher(): void {
		$factories = [];
		$context = $this->createMock(originalClassName: IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new ControllerRegistrar())->registerConcreteControllers($context);
		$this->assertArrayHasKey(key: DashboardController::class, array: $factories);

		$services = [];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use (&$services): object {
				$services[$id] ??= $this->createMock(originalClassName: $id);

				return $services[$id];
			}
		);

		$controller = ($factories[DashboardController::class])($container);
		$this->assertInstanceOf(expected: DashboardController::class, actual: $controller);

		// The publisher carries the settings service and the organisation guard
		// (REQ-BQOS-001); the container builds it with both.
		$publisherId = DashboardInitialStatePublisher::class;
		$publisher = new ReflectionProperty(DashboardController::class, 'publisher');
		$this->assertArrayHasKey(key: $publisherId, array: $services);
		$this->assertSame(expected: $services[$publisherId], actual: $publisher->getValue(object: $controller));
	}//end testDashboardFactoryPassesTheInitialStatePublisher()
}//end class
