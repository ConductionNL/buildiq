<?php

/**
 * Buildiq Application
 *
 * Main application class for the Buildiq Nextcloud app.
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
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Main application class for the Buildiq Nextcloud app.
 *
 * The registrations themselves live in CoreRegistration, AppHostPlumbing and
 * ListenerRegistration; this class fixes their order. The boot work lives in
 * BootSteps.
 *
 * @spec openspec/specs/openbuild-rbac/spec.md
 */
class Application extends App implements IBootstrap {
	public const APP_ID = AppIdentity::APP_ID;

	/**
	 * Constructor for the Application class.
	 *
	 * @return void
	 */
	public function __construct() {
		parent::__construct(appName: self::APP_ID);
	}//end __construct()

	/**
	 * Register event listeners and services.
	 *
	 * The order matters: the domain registrations after the AppHost plumbing
	 * override the aliases it sets.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	#[\Override]
	public function register(IRegistrationContext $context): void {
		$core = new CoreRegistration();
		$listeners = new ListenerRegistration();

		$core->beforeAppHost(context: $context);
		(new AppHostPlumbing())->register(context: $context);
		$core->afterAppHost(context: $context);
		$listeners->listeners(context: $context);
		$core->tools(context: $context);
		$listeners->ownerGuard(context: $context);
		$core->capability(context: $context);
		// Repair steps (InitializeSettings + MigrateToVersionedModel + …) are declared in info.xml.
	}//end register()

	/**
	 * Boot the application.
	 *
	 * Subscribes the narrowed object-lifecycle listeners (see
	 * BootSteps::registerFilteredObjectListener() for why that cannot happen in
	 * register()), then registers the per-published-app top-bar navigation
	 * entries (REQ-OBNAV-001 / buildiq-nextcloud-nav) and the promoted
	 * dashboard widgets. The last two read the same published-Application
	 * query and each has its own guard, so a failure in one never skips the
	 * other silently.
	 *
	 * @param IBootContext $context The boot context
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-05-17-openbuild-nextcloud-nav/tasks.md
	 */
	#[\Override]
	public function boot(IBootContext $context): void {
		$steps = new BootSteps();
		$steps->registerFilteredObjectListeners(
			dispatcher: $context->getServerContainer()->get(IEventDispatcher::class)
		);
		$steps->registerNavEntries(context: $context);
		$steps->registerDashboardWidgets(context: $context);
	}//end boot()
}//end class
