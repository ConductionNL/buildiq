<?php

/**
 * Buildiq Leaf Registration Listener
 *
 * Contributes buildiq's leaves to OpenRegister's catalogue when OpenRegister
 * dispatches `RegisterLeafProvidersEvent`. ADR-066: the consuming app places
 * the leaf on its own object, so the id and the descriptor are declared here
 * once and both halves carry the same id, which is what gate-24 pairs.
 *
 * Guarded on the event class, because a buildiq running without OpenRegister
 * must boot rather than fatal on a missing class.
 *
 * @category Listener
 * @package  OCA\Buildiq\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Integration;

use OCA\OpenRegister\Event\RegisterLeafProvidersEvent;
use OCA\OpenRegister\Service\Integration\LeafAvailability;
use OCA\OpenRegister\Service\Integration\LeafDescriptor;
use OCA\OpenRegister\Service\Integration\LeafIdentity;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers buildiq's leaves on OpenRegister's catalogue.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
 */
final class BuildiqLeafRegistrationListener implements IEventListener {
	/**
	 * The id the unbuilt render surface used to announce.
	 *
	 * Kept as a named constant, not deleted, because it is the only record that
	 * the id was ever published. A consumer that stored it, or a manifest that
	 * still names it, should find the answer here rather than an absence.
	 * Nothing registers it: see the note in `handle()`.
	 *
	 * @var string
	 */
	public const RETIRED_FORM_PANEL_ID = 'buildiq-registration-form-panel';

	/**
	 * The id of the registration-form data leaf, as a literal.
	 *
	 * Equal to RegistrationFormLeafProvider::LEAF_ID (a unit test pins the two);
	 * written out here so hydra gate-24 (integration-parity) can read the id
	 * of each announced leaf from this file alone.
	 *
	 * @var string
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
	 */
	public const REGISTRATION_FORM_LEAF_ID = 'buildiq-registration-form';

	/**
	 * The id of the page-layout data leaf, as a literal.
	 *
	 * Equal to PageLayoutLeafProvider::LEAF_ID (a unit test pins the two), for
	 * the same reason as REGISTRATION_FORM_LEAF_ID.
	 *
	 * @var string
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
	 */
	public const PAGE_LAYOUT_LEAF_ID = 'buildiq-page-layout';

	/**
	 * Constructor.
	 *
	 * @param RegistrationFormLeafProvider $forms The registration-form data provider.
	 * @param PageLayoutLeafProvider $layouts The page-layout data provider.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegistrationFormLeafProvider $forms,
		private readonly PageLayoutLeafProvider $layouts,
	) {
	}//end __construct()

	/**
	 * Contribute both halves of the registration-form leaf.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
	 */
	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof RegisterLeafProvidersEvent === false) {
			return;
		}

		$event->registerLeaf(
			$this->dataProviderLeaf(
				identity: ['id' => self::REGISTRATION_FORM_LEAF_ID, 'label' => 'Registration forms', 'icon' => 'FormSelect', 'group' => 'Forms']
			),
			$this->forms,
		);

		// NOT REGISTERED: the render-surface half of the registration-form leaf.
		//
		// This advertised `widget` and `tab` surfaces to OpenRegister's leaf
		// catalogue while buildiq shipped no JS half for it — no
		// `registerIntegration({ id: self::RETIRED_FORM_PANEL_ID })` exists anywhere in
		// src/, and nothing in the fleet references the id. So the catalogue
		// offered an owning app two places to render something that could
		// never mount: a phantom render surface, ADR-066 decision 4.
		//
		// Withdrawing the advertisement changes nothing a user could see, and
		// it lets gate-24 (integration-parity) run green while the surface is
		// genuinely absent instead of merely broken. To restore it, ship the
		// JS half FIRST: a `registerIntegration` carrying a complete render
		// pair for its renderMode (tab + widget for the default 'component'),
		// reachable on the owning app's page — which for a cross-app leaf
		// means a `leaves` webpack entry, since buildiq's own bundles do not
		// load there — and then re-register the descriptor below it.
		//
		// The DATA PROVIDER half above is untouched and still serves the
		// forms; it is the render surface, and only the render surface, that
		// was never built.

		// The owning app asks what its detail page should show for this object,
		// and renders its own manifest unchanged when nothing answers
		// (case-page-layout-per-case-type REQ-OBPL-003). No render surface:
		// buildiq serves the layout, the owning app draws it.
		$event->registerLeaf(
			$this->dataProviderLeaf(
				identity: [
					'id' => self::PAGE_LAYOUT_LEAF_ID,
					'label' => 'Page layout',
					'icon' => 'ViewDashboardOutline',
					'group' => 'Design',
				]
			),
			$this->layouts,
		);
	}//end handle()

	/**
	 * A data-provider-only leaf descriptor, available while buildiq is.
	 *
	 * @param array{id: string, label: string, icon: string, group: string} $identity The leaf identity.
	 *
	 * @return LeafDescriptor
	 */
	private function dataProviderLeaf(array $identity): LeafDescriptor {
		return new LeafDescriptor(
			identity: new LeafIdentity(
				id: $identity['id'],
				label: $identity['label'],
				icon: $identity['icon'],
				group: $identity['group'],
			),
			kinds: [LeafDescriptor::KIND_DATA_PROVIDER],
			availability: new LeafAvailability(requiredApp: 'buildiq'),
		);
	}//end dataProviderLeaf()
}//end class
