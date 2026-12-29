<?php

/**
 * Buildiq navigation and dashboard widget booter
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Dashboard\VirtualAppWidgetContext;
use OCA\Buildiq\Service\Dashboard\WidgetItemProjector;
use OCP\AppFramework\Services\IInitialState;
use OCP\Dashboard\IManager as IDashboardManager;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;

/**
 * Boots the services that hook into Nextcloud's navigation and dashboard.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-nav-entries/spec.md
 */
final class NavigationAndWidgetBooter {

	/**
	 * Register the per-published-app top-bar navigation entries.
	 *
	 * @param ContainerInterface $container The app container
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-nav-entries/spec.md
	 */
	public function registerNavEntries(ContainerInterface $container): void {
		$container->get(AppNavigationService::class)
			->registerNavEntries($container->get(INavigationManager::class));
	}//end registerNavEntries()

	/**
	 * Register the promoted virtual-app dashboard widgets.
	 *
	 * Never throws. An instance without OpenRegister, a failing object
	 * service, or a Nextcloud without the Dashboard app all land here as a
	 * warning and zero registered widgets, and the dashboard renders its other
	 * widgets normally.
	 *
	 * @param ContainerInterface $container The app container.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
	 */
	public function registerDashboardWidgets(ContainerInterface $container): void {
		$widgetContext = new VirtualAppWidgetContext(
			urlGenerator: $container->get(IURLGenerator::class),
			caller: $container->get(CallerContext::class),
			visibility: $container->get(AppVisibilityResolver::class),
			projector: $container->get(WidgetItemProjector::class),
			initialState: $container->get(IInitialState::class)
		);

		$container->get(DashboardWidgetRegistrar::class)->registerWidgets(
			container: $container,
			dashboardManager: $container->get(IDashboardManager::class),
			context: $widgetContext
		);
	}//end registerDashboardWidgets()
}//end class
