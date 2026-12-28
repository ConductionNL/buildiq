<?php

/**
 * Unit tests for ApprovalListenerRegistrar::registerApprovalListeners().
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Listener\ApprovalOutcomeListener;
use OCA\Buildiq\Listener\AutomationApprovalTriggerListener;
use OCA\Buildiq\Listener\ApprovalListenerRegistrar;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectTransitionedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\TaskSequenceCompletedEvent;
use OCA\OpenRegister\Event\TaskTerminalEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The approval automation listeners the app subscribes at boot.
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
#[CoversClass(ApprovalListenerRegistrar::class)]
final class ApprovalListenerRegistrarTest extends TestCase {

	/**
	 * Every trigger-shape event starts an approval chain, and both outcome events dispatch its follow-up.
	 *
	 * @return void
	 */
	public function testEveryTriggerEventAndBothOutcomeEventsAreSubscribed(): void {
		$subscribed = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$subscribed): void {
				$subscribed[] = [$event, $listener];
			}
		);

		(new ApprovalListenerRegistrar())->registerApprovalListeners(context: $context);

		foreach ([ObjectCreatedEvent::class, ObjectUpdatedEvent::class, ObjectDeletedEvent::class, ObjectTransitionedEvent::class] as $event) {
			self::assertContains([$event, AutomationApprovalTriggerListener::class], $subscribed);
		}

		self::assertContains([TaskSequenceCompletedEvent::class, ApprovalOutcomeListener::class], $subscribed);
		self::assertContains([TaskTerminalEvent::class, ApprovalOutcomeListener::class], $subscribed);
	}//end testEveryTriggerEventAndBothOutcomeEventsAreSubscribed()
}//end class
