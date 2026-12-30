<?php

/**
 * Buildiq catalogue and view listener registrar
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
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

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PublishedApplicationProviderInterface;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use Psr\Log\LoggerInterface;

/**
 * Registers the catalogue contribution, page boot and deep link listeners.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class ViewListenerRegistrar {

	/**
	 * Contribute buildiq's leaves and published forms to OpenRegister's catalogues.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function registerCatalogueListeners(IRegistrationContext $context): void {
		// Contribute buildiq's leaves to OpenRegister's catalogue
		// (forms-per-case-type REQ-OBRF-006), so a consuming app can ask which
		// form to show for a type without buildiq knowing the app. Guarded on
		// the event class: buildiq boots without OpenRegister.
		if (class_exists('OCA\\OpenRegister\\Event\\RegisterLeafProvidersEvent') === true) {
			$context->registerEventListener(
				event: \OCA\OpenRegister\Event\RegisterLeafProvidersEvent::class,
				listener: \OCA\Buildiq\Integration\BuildiqLeafRegistrationListener::class
			);
		}

		// Announce buildiq's published forms when a schema they submit into is
		// about to change, so a breaking change unpublishes them (decision 179
		// Q7). Guarded on the event class: an OpenRegister without the form
		// destination validator does not dispatch it.
		if (class_exists('OCA\\OpenRegister\\Event\\FormDestinationDependentsEvent') === true) {
			$context->registerEventListener(
				event: \OCA\OpenRegister\Event\FormDestinationDependentsEvent::class,
				listener: \OCA\Buildiq\Listener\FormDestinationDependentsListener::class
			);
		}
	}//end registerCatalogueListeners()

	/**
	 * Register the listener that carries the shell's boot reads (setup status,
	 * walkthrough preferences) as initial state on buildiq's page.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	public function registerPageBootReadsListener(IRegistrationContext $context): void {
		$context->registerEventListener(
			event: BeforeTemplateRenderedEvent::class,
			listener: PageBootReadsListener::class
		);
	}//end registerPageBootReadsListener()

	/**
	 * Register the deep-link listener for buildiq's own schemas and the records of built apps.
	 *
	 * Called only inside the OpenRegister guard. The event and the listener's
	 * parent class are named as strings here and resolved lazily, so an absent
	 * OpenRegister never fatals: the event then simply never fires.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/changes/apps-unified-search-deep-links/tasks.md#task-2.2
	 */
	public function registerDeepLinkListener(IRegistrationContext $context): void {
		$context->registerService(
			BuiltAppDeepLinkListener::class,
			static fn ($c): BuiltAppDeepLinkListener => new BuiltAppDeepLinkListener(
				appId: AppIdentity::APP_ID,
				appManager: $c->get('OCP\\App\\IAppManager'),
				logger: $c->get(LoggerInterface::class),
				applications: $c->get(PublishedApplicationProviderInterface::class),
				manifestResolver: $c->get(ManifestResolverServiceInterface::class)
			)
		);
		$context->registerEventListener(
			'OCA\\OpenRegister\\Event\\DeepLinkRegistrationEvent',
			BuiltAppDeepLinkListener::class
		);
	}//end registerDeepLinkListener()
}//end class
