<?php

/**
 * Buildiq approval listener registrar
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

use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectTransitionedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\TaskSequenceCompletedEvent;
use OCA\OpenRegister\Event\TaskTerminalEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Registers the approval automation listeners.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class ApprovalListenerRegistrar {

	/**
	 * Register the approval automation listeners.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function registerApprovalListeners(IRegistrationContext $context): void {
		$this->registerApprovalTriggers(context: $context);
		$this->registerApprovalOutcomes(context: $context);
	}//end registerApprovalListeners()

	/**
	 * Start a compiled approval chain when an object event or lifecycle transition fires.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function registerApprovalTriggers(IRegistrationContext $context): void {
		// Automation-approval-steps: trigger-fire half of the `approval`
		// action kind (spec REQ-AUTD-004 approval scenarios). No declarative
		// primitive already dispatches "start a compiled ApprovalChain
		// instance when this object-event/lifecycle-transition fires" — OR's
		// own AnnotationNotificationListener plays that role for the
		// notifications dialect, but nothing analogous exists for approval
		// chains started from a plain object event or a non-blocking
		// transition side effect (ApprovalChainGateListener is a BLOCKING
		// gate, a different use case). Registered for all four trigger-shape
		// events the v1 matrix supports (design.md Decision 1 of
		// automation-approval-steps).
		//
		// Deliberately NOT narrowed with ObjectEventSubscription: this
		// listener has no static schema interest at all. It reacts to whatever
		// schema an author names in an `automation` row's trigger config, in
		// whichever per-app register that automation targets — both created at
		// runtime. Declaring anything here would silently stop the listener
		// firing for every automation authored after this line was written.
		foreach ([ObjectCreatedEvent::class, ObjectUpdatedEvent::class, ObjectDeletedEvent::class, ObjectTransitionedEvent::class] as $event) {
			$context->registerEventListener(event: $event, listener: AutomationApprovalTriggerListener::class);
		}
	}//end registerApprovalTriggers()

	/**
	 * Dispatch the on-approve/on-reject follow-ups when a sequence concludes.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function registerApprovalOutcomes(IRegistrationContext $context): void {
		// Automation-approval-steps: on-approve/on-reject follow-up dispatch
		// (design.md Decision 3). OpenRegister dispatches these typed events for
		// every decision regardless of who started the sequence; this listener
		// resolves the originating automation by its `aut-<slug>` chain key and
		// fires the configured follow-up actions through the shared
		// RuleActionDispatcher.
		//
		// ⚠️ The two halves subscribe to events at DIFFERENT levels, and that is
		// the published mapping rather than an oversight (openregister #3302):
		// approval concludes when the SEQUENCE completes, while a rejection is a
		// TASK completing with a rejecting outcome — a rejecting task closes its
		// whole sequence, so the reject half still fires exactly once.
		$context->registerEventListener(
			event: TaskSequenceCompletedEvent::class,
			listener: ApprovalOutcomeListener::class
		);
		$context->registerEventListener(
			event: TaskTerminalEvent::class,
			listener: ApprovalOutcomeListener::class
		);
	}//end registerApprovalOutcomes()
}//end class
