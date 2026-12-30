<?php

/**
 * Buildiq boot steps
 *
 * The work Buildiq does in boot(): filtered object listeners, nav entries and dashboard widgets.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category AppInfo
 * @package  OCA\Buildiq\AppInfo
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

namespace OCA\Buildiq\AppInfo;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Listener\ListenerRegistrar;
use OCA\Buildiq\Service\NavigationAndWidgetBooter;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * The steps Application::boot() runs, each of which never throws.
 *
 * @spec openspec/changes/archive/2026-05-17-openbuild-nextcloud-nav/tasks.md
 */
class BootSteps {
	/**
	 * Constructor.
	 *
	 * @param LoggerInterface|null $logger The logger; null resolves it from the server container when needed.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?LoggerInterface $logger=null,
	) {
	}//end __construct()

	/**
	 * Subscribe every narrowed object-lifecycle listener on the live dispatcher.
	 *
	 * @param IEventDispatcher $dispatcher The live event dispatcher.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-05-17-openbuild-nextcloud-nav/tasks.md
	 */
	public function registerFilteredObjectListeners(IEventDispatcher $dispatcher): void {
		foreach ((new ListenerRegistrar())->filteredObjectListeners() as $subscription) {
			$this->registerFilteredObjectListener(dispatcher: $dispatcher, subscription: $subscription);
		}
	}//end registerFilteredObjectListeners()

	/**
	 * Register an object-lifecycle listener that declares its interest up front.
	 *
	 * OpenRegister's `ObjectEventSubscription` records the register/schema slugs
	 * a listener reacts to and routes dispatches through a single shared proxy,
	 * so an uninterested listener is neither constructed nor invoked. When
	 * OpenRegister is absent — Buildiq carries no hard dependency on it — this
	 * degrades to the plain global registration it replaced, which is exactly
	 * the behaviour every listener had before.
	 *
	 * MUST be called from Application::boot(), never from register(). Nextcloud enables each
	 * app's own autoloader immediately before calling that app's register(), so
	 * during register() OpenRegister's classes are only autoloadable to apps
	 * that happen to be registered after it — the class_exists() guard below
	 * would then resolve differently purely by app load order and silently fall
	 * back to an unfiltered registration. boot() runs only after every app's
	 * register() has completed, so the guard is order-independent there.
	 *
	 * @param IEventDispatcher $dispatcher The live event dispatcher.
	 * @param array<string, mixed> $subscription Event class, listener class, and the register and schema slugs (null for all).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-05-17-openbuild-nextcloud-nav/tasks.md
	 */
	public function registerFilteredObjectListener(
		IEventDispatcher $dispatcher,
		array $subscription,
	): void {
		$event = $subscription['event'];
		$listener = $subscription['listener'];
		$subscriptionClass = '\\OCA\\OpenRegister\\Event\\ObjectEventSubscription';
		if (class_exists($subscriptionClass) === true) {
			$subscriptionClass::subscribe(
				dispatcher: $dispatcher,
				event: $event,
				listener: $listener,
				registers: $subscription['registers'],
				schemas: $subscription['schemas']
			);
			return;
		}

		// Loud on purpose. This fallback is correct but UNFILTERED, and while it
		// was silent it was indistinguishable from a working narrowing.
		$this->warnUnfiltered(event: $event, listener: $listener);
		$dispatcher->addServiceListener($event, $listener);
	}//end registerFilteredObjectListener()

	/**
	 * Log that a listener fell back to an unfiltered registration.
	 *
	 * @param string $event    The event class.
	 * @param string $listener The listener class.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	private function warnUnfiltered(string $event, string $listener): void {
		$this->logger()->warning(
			'OpenRegister ObjectEventSubscription unavailable: ' . $listener
			. ' fell back to an UNFILTERED registration for ' . $event
			. ' and will be invoked on every object write instance-wide.',
			['app' => AppIdentity::APP_ID]
		);
	}//end warnUnfiltered()

	/**
	 * Register the per-published-app top-bar navigation entries.
	 *
	 * @param IBootContext $context The boot context
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-05-17-openbuild-nextcloud-nav/tasks.md
	 */
	public function registerNavEntries(IBootContext $context): void {
		try {
			(new NavigationAndWidgetBooter())->registerNavEntries(container: $context->getAppContainer());
		} catch (\Throwable $e) {
			// Boot must never throw — log and continue.
			// OpenRegister may not be installed on this instance.
			$this->logger()->warning(
				'Buildiq: nav-entry registration failed during boot: ' . $e->getMessage(),
				['exception' => $e]
			);
		}//end try
	}//end registerNavEntries()

	/**
	 * Register the promoted virtual-app dashboard widgets.
	 *
	 * Never throws. An instance without OpenRegister, a failing object
	 * service, or a Nextcloud without the Dashboard app all land here as a
	 * warning and zero registered widgets, and the dashboard renders its other
	 * widgets normally.
	 *
	 * @param IBootContext $context The boot context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
	 */
	public function registerDashboardWidgets(IBootContext $context): void {
		try {
			(new NavigationAndWidgetBooter())->registerDashboardWidgets(container: $context->getAppContainer());
		} catch (\Throwable $e) {
			$this->logger()->warning(
				'Buildiq: dashboard-widget registration failed during boot: ' . $e->getMessage(),
				['exception' => $e]
			);
		}//end try
	}//end registerDashboardWidgets()

	/**
	 * The logger given to the constructor, else the server's.
	 *
	 * @return LoggerInterface
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Server::get() is the only container reachable during boot without a logger.
	 */
	private function logger(): LoggerInterface {
		return $this->logger ?? \OCP\Server::get(LoggerInterface::class);
	}//end logger()
}//end class
