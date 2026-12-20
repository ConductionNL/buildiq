<?php

/**
 * Container bindings of the services behind the top bar and the dashboard widgets
 *
 * @category  Service
 * @package   OCA\Buildiq\Service
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Service\Dashboard\AggregationGateway;
use OCA\Buildiq\Service\Dashboard\OpenRegisterAggregationGateway;
use OCA\Buildiq\Service\Dashboard\WidgetItemProjector;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\ICacheFactory;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Binds the services behind the top bar and the dashboard widgets.
 *
 * Each is bound explicitly rather than autowired; the reason sits on its method.
 */
final class DashboardServiceBindings {

	/**
	 * Bind the published-application read, the top bar, the widget registrar and projector, and the aggregation gateway.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function register(IRegistrationContext $context): void {
		$this->bindPublishedApplicationProvider(context: $context);
		$this->bindAppNavigation(context: $context);
		$this->bindWidgetRegistrar(context: $context);
		$this->bindWidgetItemProjector(context: $context);
		$this->bindAggregationGateway(context: $context);
	}//end register()

	/**
	 * Bind the shared published-Application read.
	 *
	 * It is SHARED on purpose. Autowiring builds a fresh instance per injection
	 * point, and two instances mean two per-request caches and two OpenRegister
	 * queries, the exact thing this provider exists to prevent. Both boot-time
	 * consumers (AppNavigationService for the top bar, DashboardWidgetRegistrar
	 * for the dashboard widgets) resolve this one name.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function bindPublishedApplicationProvider(IRegistrationContext $context): void {
		$context->registerService(
			PublishedApplicationProvider::class,
			static fn ($c): PublishedApplicationProvider => new PublishedApplicationProvider(
				objectService: static fn (): ObjectServiceInterface => $c->get(ObjectServiceInterface::class),
				cacheFactory: $c->get(ICacheFactory::class)
			)
		);
	}//end bindPublishedApplicationProvider()

	/**
	 * Bind the top bar service.
	 *
	 * AppNavigationService takes the shared provider explicitly, because its own
	 * constructor keeps the object service for the fallback path.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function bindAppNavigation(IRegistrationContext $context): void {
		$context->registerService(
			AppNavigationService::class,
			static fn ($c): AppNavigationService => new AppNavigationService(
				objectService: $c->get(ObjectServiceInterface::class),
				urlGenerator: $c->get('OCP\\IURLGenerator'),
				caller: $c->get(CallerContext::class),
				appConfig: $c->get('OCP\\IAppConfig'),
				logger: $c->get(LoggerInterface::class),
				published: new PublishedApps(
					applicationProvider: $c->get(PublishedApplicationProvider::class),
					visibilityResolver: $c->get(AppVisibilityResolver::class),
					organisationGuard: $c->get(AppOrganisationGuard::class)
				)
			)
		);
	}//end bindAppNavigation()

	/**
	 * Bind the dashboard widget registrar.
	 *
	 * The registrar and the projector are bound explicitly rather than autowired.
	 * Autowiring builds them as PHP 8.4 lazy ghosts, and when a constructor
	 * argument fails to resolve, Nextcloud's ExceptionSerializer runs
	 * get_object_vars() over the half-built ghost while serialising that failure,
	 * which re-enters the initializer and throws a SECOND time, this time out of
	 * the catch block that was handling the first. A closure factory never
	 * becomes a ghost, so the guard in registerDashboardWidgets() actually gets
	 * to do its job.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function bindWidgetRegistrar(IRegistrationContext $context): void {
		$context->registerService(
			DashboardWidgetRegistrar::class,
			static fn ($c): DashboardWidgetRegistrar => new DashboardWidgetRegistrar(
				applications: $c->get(PublishedApplicationProvider::class),
				visibility: $c->get(AppVisibilityResolver::class),
				logger: $c->get(LoggerInterface::class)
			)
		);
	}//end bindWidgetRegistrar()

	/**
	 * Bind the dashboard widget item projector (explicitly, for the reason on bindWidgetRegistrar()).
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function bindWidgetItemProjector(IRegistrationContext $context): void {
		$context->registerService(
			WidgetItemProjector::class,
			static fn ($c): WidgetItemProjector => new WidgetItemProjector(
				objectService: $c->get(ObjectServiceInterface::class),
				aggregations: $c->get(AggregationGateway::class),
				urlGenerator: $c->get(IURLGenerator::class),
				l10n: $c->get('OCP\\IL10N'),
				logger: $c->get(LoggerInterface::class)
			)
		);
	}//end bindWidgetItemProjector()

	/**
	 * Bind the aggregation gateway.
	 *
	 * OpenRegister publishes no aggregation method on its contract, so the
	 * gateway resolves the runner duck-typed and answers null when it is absent.
	 * Bound here so the projector type-hints the interface.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function bindAggregationGateway(IRegistrationContext $context): void {
		$context->registerService(
			AggregationGateway::class,
			static fn ($c): AggregationGateway => new OpenRegisterAggregationGateway(
				container: $c,
				logger: $c->get(LoggerInterface::class)
			)
		);
	}//end bindAggregationGateway()
}//end class
