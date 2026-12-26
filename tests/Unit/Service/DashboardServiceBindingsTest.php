<?php

/**
 * Tests for the container bindings of the top bar and the dashboard widget services.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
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

namespace OCA\Buildiq\Tests\Unit\Service;

use Closure;
use OCA\Buildiq\Service\AppNavigationBinding;
use OCA\Buildiq\Service\AppNavigationService;
use OCA\Buildiq\Service\Dashboard\AggregationGateway;
use OCA\Buildiq\Service\Dashboard\OpenRegisterAggregationGateway;
use OCA\Buildiq\Service\Dashboard\WidgetItemProjector;
use OCA\Buildiq\Service\DashboardServiceBindings;
use OCA\Buildiq\Service\DashboardWidgetRegistrar;
use OCA\Buildiq\Service\PublishedApplicationProvider;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Covers the registrations of DashboardServiceBindings and AppNavigationBinding.
 */
#[CoversClass(DashboardServiceBindings::class)]
#[CoversClass(AppNavigationBinding::class)]
#[UsesClass(PublishedApplicationProvider::class)]
#[UsesClass(OpenRegisterAggregationGateway::class)]
final class DashboardServiceBindingsTest extends TestCase {

	/**
	 * Run a binding against a context and collect the factories it registers by service name.
	 *
	 * @param callable $register Receives the context and registers on it.
	 *
	 * @return array<string, Closure>
	 */
	private function registered(callable $register): array {
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = Closure::fromCallable($factory);
			}
		);
		$register($context);

		return $factories;
	}//end registered()

	public function testTheDashboardServicesAreBoundByName(): void {
		$factories = $this->registered(static fn (IRegistrationContext $context) => (new DashboardServiceBindings())->register(context: $context));

		$this->assertEqualsCanonicalizing(
			[
				PublishedApplicationProvider::class,
				AppNavigationService::class,
				DashboardWidgetRegistrar::class,
				WidgetItemProjector::class,
				AggregationGateway::class,
			],
			array_keys($factories)
		);
	}//end testTheDashboardServicesAreBoundByName()

	public function testTheTopBarBindingRegistersOnlyTheNavigationService(): void {
		$factories = $this->registered(static fn (IRegistrationContext $context) => (new AppNavigationBinding())->register(context: $context));

		$this->assertSame([AppNavigationService::class], array_keys($factories));
	}//end testTheTopBarBindingRegistersOnlyTheNavigationService()

	public function testThePublishedApplicationProviderIsBuiltFromTheCacheFactory(): void {
		$factories = $this->registered(static fn (IRegistrationContext $context) => (new DashboardServiceBindings())->register(context: $context));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => $this->createMock($id === ICacheFactory::class ? ICacheFactory::class : LoggerInterface::class)
		);

		$this->assertInstanceOf(
			PublishedApplicationProvider::class,
			$factories[PublishedApplicationProvider::class]($container)
		);
	}//end testThePublishedApplicationProviderIsBuiltFromTheCacheFactory()

	public function testTheAggregationGatewayIsTheOpenRegisterOne(): void {
		$factories = $this->registered(static fn (IRegistrationContext $context) => (new DashboardServiceBindings())->register(context: $context));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->createMock(LoggerInterface::class));

		$this->assertInstanceOf(OpenRegisterAggregationGateway::class, $factories[AggregationGateway::class]($container));
	}//end testTheAggregationGatewayIsTheOpenRegisterOne()
}//end class
