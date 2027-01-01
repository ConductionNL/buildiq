<?php

/**
 * Buildiq core registrations
 *
 * The service, controller, settings and tool registrations Buildiq makes during register().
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

use OCA\Buildiq\Capabilities;
use OCA\Buildiq\Controller\ControllerRegistrar;
use OCA\Buildiq\Integration\IntegrationRegistrar;
use OCA\Buildiq\Mcp\McpRegistrar;
use OCA\Buildiq\Middleware\MiddlewareRegistrar;
use OCA\Buildiq\Repair\RepairRegistrar;
use OCA\Buildiq\Service\ServiceRegistrar;
use OCA\Buildiq\Settings\SettingsRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * The service, controller, settings and tool registrations, in the order register() needs them.
 *
 * The AppHost plumbing runs between beforeAppHost() and afterAppHost(): the
 * domain registrations after it override the aliases it sets.
 *
 * @spec openspec/specs/openbuild-rbac/spec.md
 */
class CoreRegistration {
	/**
	 * Register the middleware, the OpenRegister contracts and the contract bindings.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function beforeAppHost(IRegistrationContext $context): void {
		(new MiddlewareRegistrar())->registerApiContractMiddleware(context: $context);
		(new ServiceRegistrar())->registerOpenRegisterContracts(context: $context);
		(new ServiceRegistrar())->registerContractBindings(context: $context);
		(new IntegrationRegistrar())->registerContractBindings(context: $context);
	}//end beforeAppHost()

	/**
	 * Register the dashboard services, the controllers and the settings surface.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function afterAppHost(IRegistrationContext $context): void {
		(new ServiceRegistrar())->registerDashboardServices(context: $context);
		(new ControllerRegistrar())->registerConcreteControllers(context: $context);
		(new ControllerRegistrar())->registerContractBindings(context: $context);
		(new ServiceRegistrar())->registerSettingsService(context: $context);
		(new RepairRegistrar())->registerSettingsRepairStep(context: $context);
		(new ControllerRegistrar())->registerSettingsController(context: $context);
		(new SettingsRegistrar())->registerAdminSettings(context: $context);
		(new ControllerRegistrar())->registerObservabilityControllers(context: $context);
	}//end afterAppHost()

	/**
	 * Register the MCP tool provider.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function tools(IRegistrationContext $context): void {
		(new McpRegistrar())->registerToolProvider(context: $context);
	}//end tools()

	/**
	 * Register the edit-availability capability.
	 *
	 * Advertises `{ buildiq: { enabled, canEdit } }` (buildiq-inline-edit-persistence,
	 * spec buildiq-capability) so a fleet app's in-place edit button has a per-user
	 * signal (IAppManager::isEnabledForUser respects the app group restriction)
	 * instead of inferring availability from OC.appswebroots. `canEdit` is a UI
	 * hint only: the write and delete endpoints re-check access server-side.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function capability(IRegistrationContext $context): void {
		$context->registerCapability(Capabilities::class);
	}//end capability()
}//end class
