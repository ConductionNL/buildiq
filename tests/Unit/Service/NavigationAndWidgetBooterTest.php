<?php

/**
 * Coverage for NavigationAndWidgetBooter's nav-entry and dashboard-widget registration.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Dashboard\VirtualAppWidgetContext;
use OCA\Buildiq\Service\AppNavigationService;
use OCA\Buildiq\Service\AppVisibilityResolver;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\Dashboard\WidgetItemProjector;
use OCA\Buildiq\Service\DashboardWidgetRegistrar;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\NavigationAndWidgetBooter;
use OCP\AppFramework\Services\IInitialState;
use OCP\Dashboard\IManager as IDashboardManager;
use OCP\IContainer;
use OCP\IGroupManager;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * NavigationAndWidgetBooter::registerNavEntries / registerDashboardWidgets.
 */
#[CoversClass(NavigationAndWidgetBooter::class)]
#[UsesClass(VirtualAppWidgetContext::class)]
#[UsesClass(CallerContext::class)]
#[UsesClass(PermissionResolver::class)]
final class NavigationAndWidgetBooterTest extends TestCase {

	/**
	 * The nav service is handed the container's navigation manager.
	 *
	 * @return void
	 */
	public function testRegisterNavEntriesPassesNavigationManager(): void {
		$nav = $this->createMock(INavigationManager::class);
		$service = $this->createMock(AppNavigationService::class);
		$service->expects($this->once())->method('registerNavEntries')->with($this->identicalTo($nav));

		$container = $this->createMock(IContainer::class);
		$container->method('get')->willReturnMap([
			[AppNavigationService::class, $service],
			[INavigationManager::class, $nav],
		]);

		(new NavigationAndWidgetBooter())->registerNavEntries($container);
	}

	/**
	 * The widget registrar gets the container, the dashboard manager and a
	 * context built from the container's collaborators.
	 *
	 * @return void
	 */
	public function testRegisterDashboardWidgetsBuildsContext(): void {
		$url = $this->createMock(IURLGenerator::class);
		$caller = new CallerContext(
			userSession: $this->createMock(IUserSession::class),
			groupManager: $this->createMock(IGroupManager::class),
			permissionResolver: new PermissionResolver(
				groupManager: $this->createMock(IGroupManager::class),
				logger: $this->createMock(LoggerInterface::class)
			)
		);
		$visibility = $this->createMock(AppVisibilityResolver::class);
		$projector = $this->createMock(WidgetItemProjector::class);
		$initialState = $this->createMock(IInitialState::class);
		$dashboard = $this->createMock(IDashboardManager::class);
		$registrar = $this->createMock(DashboardWidgetRegistrar::class);

		$container = $this->createMock(IContainer::class);
		$container->method('get')->willReturnMap([
			[IURLGenerator::class, $url],
			[CallerContext::class, $caller],
			[AppVisibilityResolver::class, $visibility],
			[WidgetItemProjector::class, $projector],
			[IInitialState::class, $initialState],
			[DashboardWidgetRegistrar::class, $registrar],
			[IDashboardManager::class, $dashboard],
		]);

		$captured = null;
		$registrar->expects($this->once())->method('registerWidgets')
			->willReturnCallback(function ($c, $m, $ctx) use (&$captured, $container, $dashboard): int {
				$this->assertSame($container, $c);
				$this->assertSame($dashboard, $m);
				$captured = $ctx;
				return 0;
			});

		(new NavigationAndWidgetBooter())->registerDashboardWidgets($container);

		$this->assertInstanceOf(VirtualAppWidgetContext::class, $captured);
		$this->assertSame($url, $captured->urlGenerator);
		$this->assertSame($caller, $captured->caller);
		$this->assertSame($visibility, $captured->visibility);
		$this->assertSame($projector, $captured->projector);
		$this->assertSame($initialState, $captured->initialState);
	}
}
