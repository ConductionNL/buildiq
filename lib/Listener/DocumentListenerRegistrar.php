<?php

/**
 * Buildiq document and rule listener registrar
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

use OCA\Buildiq\Event\RuleEvaluationRequestedEvent;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectTransitionedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Registers the document generation and rule command listeners.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class DocumentListenerRegistrar {

	/**
	 * Register the document generation automation listeners.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function registerDocumentListeners(IRegistrationContext $context): void {
		// Automation-document-action: trigger-fire half of the
		// `generateDocument` action kind (spec REQ-AUTD-004 generateDocument
		// scenarios). Mirrors AutomationApprovalTriggerListener exactly —
		// AutomationCompilerService compiles no artifact for this action
		// kind (Docudesk's generate route is stateless), so the actual
		// owner-impersonated call happens here, at trigger-fire time.
		// Registered for the same four trigger-shape events the v1 matrix
		// supports (design.md Decision 2 of automation-document-action).
		//
		// Deliberately NOT narrowed with ObjectEventSubscription, for exactly
		// the reason given on AutomationApprovalTriggerListener above: the
		// schema it reacts to comes from runtime automation config, not from
		// anything statically knowable here.
		$context->registerEventListener(
			event: ObjectCreatedEvent::class,
			listener: DocumentGenerationListener::class
		);
		$context->registerEventListener(
			event: ObjectUpdatedEvent::class,
			listener: DocumentGenerationListener::class
		);
		$context->registerEventListener(
			event: ObjectDeletedEvent::class,
			listener: DocumentGenerationListener::class
		);
		$context->registerEventListener(
			event: ObjectTransitionedEvent::class,
			listener: DocumentGenerationListener::class
		);
	}//end registerDocumentListeners()

	/**
	 * Register the listener that answers another app's request to evaluate a rule set.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function registerRuleCommandListeners(IRegistrationContext $context): void {
		$context->registerEventListener(
			event: RuleEvaluationRequestedEvent::class,
			listener: RuleEvaluationListener::class
		);
	}//end registerRuleCommandListeners()
}//end class
