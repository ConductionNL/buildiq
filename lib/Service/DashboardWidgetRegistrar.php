<?php

/**
 * Buildiq Dashboard Widget Registrar
 *
 * Walks every published Application's production manifest, collects each
 * `widgets[]` placement carrying an `ncDashboard` object, registers one
 * container service per placement under a SYNTHETIC service name, and hands
 * that name to `IManager::lazyRegisterWidget()`.
 *
 * No class is generated and no class is faked.
 * `OCA\Buildiq\Dashboard\Virtual\<id>` is a SERVICE name, not a class name;
 * nothing ever autoloads it. Nextcloud resolves it through the server
 * container, which routes any `OCA\…` name to that app's
 * `DIContainer::queryNoFallback()`, which checks `offsetExists($name)` FIRST
 * and returns the registered service before it tries to instantiate anything.
 * That behaviour is documented by implementation rather than by contract,
 * which is why tests/Unit/Dashboard/SyntheticServiceResolutionPinTest.php
 * pins it against the live container. If that pin ever fails, the fallback is
 * design.md R1: generate one real PHP class per promoted widget.
 *
 * Per ADR-031 §Exceptions this is imperative because widget registration
 * requires a closure factory evaluated per request, container service
 * registration under a name computed at runtime and
 * `IManager::lazyRegisterWidget()`. None of those are OpenRegister
 * calculation vocabulary. It is the same carve-out AppNavigationService
 * documents for `INavigationManager::add()`. WHICH widgets are promoted stays
 * declarative and lives in the app manifest.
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
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Dashboard\VirtualAppWidget;
use OCA\Buildiq\Dashboard\VirtualAppWidgetContext;
use OCA\Buildiq\Kernel\Values\WidgetDescriptor;
use OCP\Dashboard\IManager;
use OCP\IContainer;
use Psr\Log\LoggerInterface;

/**
 * Registers one Nextcloud Dashboard widget per promoted manifest placement.
 */
class DashboardWidgetRegistrar {
	/**
	 * Prefix of every synthetic container service name. A SERVICE name, not a
	 * class name: nothing autoloads it.
	 */
	public const SERVICE_PREFIX = 'OCA\\Buildiq\\Dashboard\\Virtual\\';

	/**
	 * The app id widgets are registered under.
	 */
	public const APP_ID = 'buildiq';

	/**
	 * The manifest key that promotes a placement.
	 */
	public const PROMOTION_KEY = 'ncDashboard';

	/**
	 * Keys an `ncDashboard` object may carry.
	 *
	 * @var array<int,string>
	 */
	public const PANEL_KEYS = ['title', 'icon', 'order', 'link'];

	/**
	 * Reads the widget descriptors off the published Applications' manifests.
	 *
	 * @var WidgetDescriptorCollector
	 */
	private readonly WidgetDescriptorCollector $collector;

	/**
	 * Constructor.
	 *
	 * @param PublishedApplicationProvider $applications Shared per-request published-app read.
	 * @param AppVisibilityResolver $visibility Shared visibility check order.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly PublishedApplicationProvider $applications,
		AppVisibilityResolver $visibility,
		private readonly LoggerInterface $logger,
	) {
		$this->collector = new WidgetDescriptorCollector(visibility: $visibility, logger: $logger);
	}//end __construct()

	/**
	 * Register one dashboard widget per promoted placement.
	 *
	 * Never throws. An instance without OpenRegister, or one whose query
	 * fails, logs a warning, registers nothing, and leaves every other
	 * dashboard widget on the instance working.
	 *
	 * @param IContainer $container The app container the synthetic services are registered on.
	 * @param IManager $dashboardManager The Nextcloud dashboard manager.
	 * @param VirtualAppWidgetContext $context Shared collaborators for the widgets.
	 *
	 * @return int The number of widgets registered.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
	 */
	public function registerWidgets(
		IContainer $container,
		IManager $dashboardManager,
		VirtualAppWidgetContext $context,
	): int {
		try {
			$applications = $this->applications->getPublishedApplications();
		} catch (\Throwable $e) {
			$this->logger->warning(
				'DashboardWidgetRegistrar: failed to query published applications: ' . $e->getMessage()
			);
			return 0;
		}

		$scopes = $this->scopesByApplication(applications: $applications);
		$registered = 0;
		foreach ($this->collectDescriptors(applications: $applications) as $descriptor) {
			$context->addDescriptor(descriptor: $descriptor, scope: ($scopes[$descriptor->applicationUuid] ?? []));

			$serviceName = self::serviceNameFor(widgetId: $descriptor->id);
			$container->registerService(
				$serviceName,
				static function () use ($descriptor, $context): VirtualAppWidget {
					return new VirtualAppWidget(descriptor: $descriptor, context: $context);
				}
			);
			$dashboardManager->lazyRegisterWidget($serviceName, self::APP_ID);
			$registered++;
		}

		return $registered;
	}//end registerWidgets()

	/**
	 * The synthetic container service name for one widget id.
	 *
	 * @param string $widgetId The derived widget id.
	 *
	 * @return string A service name that is never autoloaded.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
	 */
	public static function serviceNameFor(string $widgetId): string {
		return self::SERVICE_PREFIX . $widgetId;
	}//end serviceNameFor()

	/**
	 * Collect one descriptor per promoted placement across every application.
	 *
	 * Only published Applications reach this method: the provider's query
	 * filters on `status == published`, so draft and archived are never
	 * walked.
	 *
	 * @param array<int,array<string,mixed>> $applications Published Applications.
	 *
	 * @return array<int,WidgetDescriptor> One descriptor per promoted placement.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-manifest-declares-which-widgets-reach-the-nextcloud-dashboard
	 */
	public function collectDescriptors(array $applications): array {
		return $this->collector->collect(applications: $applications);
	}//end collectDescriptors()

	/**
	 * The organisation scope of each Application, by uuid (REQ-BQOS-002).
	 *
	 * @param array<int,array<string,mixed>> $applications The published Applications.
	 *
	 * @return array<string,array<string,mixed>>
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	public function scopesByApplication(array $applications): array {
		$scopes = [];
		foreach ($applications as $application) {
			$uuid = $this->applicationUuid(application: (array)$application);
			if ($uuid !== '') {
				$scopes[$uuid] = self::scopeOf(application: (array)$application);
			}
		}

		return $scopes;
	}//end scopesByApplication()

	/**
	 * The keys of an Application the organisation guard reads: its scope and
	 * the holder OpenRegister stamped on it (REQ-BQOS-002). Absent keys are left out.
	 *
	 * @param array<string,mixed> $application One published Application record.
	 *
	 * @return array<string,mixed>
	 *
	 */
	private static function scopeOf(array $application): array {
		return array_intersect_key($application, array_flip(['organisationScope', 'organisation', '@self']));
	}//end scopeOf()

	/**
	 * The Application's uuid, or its id when the record carries no uuid.
	 *
	 * @param array<string,mixed> $application One published Application record.
	 *
	 * @return string '' when it carries neither.
	 */
	private function applicationUuid(array $application): string {
		return (string)($application['uuid'] ?? $application['id'] ?? '');
	}//end applicationUuid()
}//end class
