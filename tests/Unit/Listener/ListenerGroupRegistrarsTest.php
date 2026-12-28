<?php

/**
 * Unit tests for the guard, document and view listener registrars.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Event\RuleEvaluationRequestedEvent;
use OCA\Buildiq\Listener\BuiltAppDeepLinkListener;
use OCA\Buildiq\Listener\DeviceFeaturesListener;
use OCA\Buildiq\Listener\DocumentGenerationListener;
use OCA\Buildiq\Listener\DocumentListenerRegistrar;
use OCA\Buildiq\Listener\FormLiveValuesListener;
use OCA\Buildiq\Listener\HybridMetadataLockListener;
use OCA\Buildiq\Listener\LiveVersionWriteListener;
use OCA\Buildiq\Listener\ObjectGuardListenerRegistrar;
use OCA\Buildiq\Listener\PageBootReadsListener;
use OCA\Buildiq\Listener\ProductionVersionGuardListener;
use OCA\Buildiq\Listener\RuleEvaluationListener;
use OCA\Buildiq\Listener\VersionSaveListener;
use OCA\Buildiq\Listener\ViewListenerRegistrar;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectTransitionedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The event subscriptions each listener registrar makes at boot.
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
#[CoversClass(ObjectGuardListenerRegistrar::class)]
#[CoversClass(DocumentListenerRegistrar::class)]
#[CoversClass(ViewListenerRegistrar::class)]
final class ListenerGroupRegistrarsTest extends TestCase {

	/**
	 * A registration context that records every event subscription.
	 *
	 * @param array $subscribed The recorded [event, listener] pairs, by reference
	 *
	 * @return IRegistrationContext
	 */
	private function recordingContext(array &$subscribed): IRegistrationContext {
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$subscribed): void {
				$subscribed[] = [$event, $listener];
			}
		);
		return $context;
	}//end recordingContext()

	/**
	 * The object guards subscribe to the pre-save and post-save events they check.
	 *
	 * @return void
	 */
	public function testObjectGuardsSubscribeToTheirEvents(): void {
		$subscribed = [];
		(new ObjectGuardListenerRegistrar())->registerObjectGuardListeners(context: $this->recordingContext($subscribed));

		$expected = [
			[ObjectUpdatingEvent::class, ProductionVersionGuardListener::class],
			[ObjectUpdatingEvent::class, HybridMetadataLockListener::class],
			[ObjectUpdatingEvent::class, LiveVersionWriteListener::class],
			[ObjectCreatingEvent::class, FormLiveValuesListener::class],
			[ObjectUpdatingEvent::class, FormLiveValuesListener::class],
			[ObjectCreatingEvent::class, DeviceFeaturesListener::class],
			[ObjectUpdatingEvent::class, DeviceFeaturesListener::class],
			[ObjectCreatedEvent::class, VersionSaveListener::class],
			[ObjectUpdatedEvent::class, VersionSaveListener::class],
		];
		foreach ($expected as $pair) {
			self::assertContains($pair, $subscribed);
		}
	}//end testObjectGuardsSubscribeToTheirEvents()

	/**
	 * Document generation follows every object event, and rule commands have their own listener.
	 *
	 * @return void
	 */
	public function testDocumentAndRuleListenersSubscribe(): void {
		$subscribed = [];
		$context = $this->recordingContext($subscribed);
		$registrar = new DocumentListenerRegistrar();
		$registrar->registerDocumentListeners(context: $context);
		$registrar->registerRuleCommandListeners(context: $context);

		foreach ([ObjectCreatedEvent::class, ObjectUpdatedEvent::class, ObjectDeletedEvent::class, ObjectTransitionedEvent::class] as $event) {
			self::assertContains([$event, DocumentGenerationListener::class], $subscribed);
		}

		self::assertContains([RuleEvaluationRequestedEvent::class, RuleEvaluationListener::class], $subscribed);
	}//end testDocumentAndRuleListenersSubscribe()

	/**
	 * The page boot reads listener follows template rendering, and the deep link listener is a service.
	 *
	 * @return void
	 */
	public function testPageBootAndDeepLinkListenersAreRegistered(): void {
		$subscribed = [];
		$context = $this->recordingContext($subscribed);
		$context->expects($this->once())->method('registerService')
			->with(BuiltAppDeepLinkListener::class, $this->isInstanceOf(\Closure::class));

		$registrar = new ViewListenerRegistrar();
		$registrar->registerPageBootReadsListener(context: $context);
		$registrar->registerDeepLinkListener(context: $context);

		self::assertContains([BeforeTemplateRenderedEvent::class, PageBootReadsListener::class], $subscribed);
		self::assertContains(['OCA\\OpenRegister\\Event\\DeepLinkRegistrationEvent', BuiltAppDeepLinkListener::class], $subscribed);
	}//end testPageBootAndDeepLinkListenersAreRegistered()
}//end class
