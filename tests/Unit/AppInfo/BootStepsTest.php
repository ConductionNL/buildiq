<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\AppInfo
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

namespace OCA\Buildiq\Tests\Unit\AppInfo;

use OCA\Buildiq\AppInfo\BootSteps;
use OCA\Buildiq\Listener\ListenerRegistrar;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * BootSteps never throws: a failing step becomes a warning, and an absent subscription API a loud fallback.
 */
#[CoversClass(BootSteps::class)]
#[UsesClass(ListenerRegistrar::class)]
class BootStepsTest extends TestCase {
	public function testListenersFallBackToUnfilteredRegistrationWithAWarningEach(): void {
		if (class_exists('OCA\\OpenRegister\\Event\\ObjectEventSubscription') === true) {
			self::markTestSkipped('OpenRegister subscription API is loadable; the fallback is not reached.');
		}

		$subscriptions = (new ListenerRegistrar())->filteredObjectListeners();
		self::assertNotSame(expected: [], actual: $subscriptions);

		$dispatcher = $this->createMock(originalClassName: IEventDispatcher::class);
		$registered = [];
		$dispatcher->expects(self::exactly(count($subscriptions)))
			->method('addServiceListener')
			->willReturnCallback(
				static function (string $event, string $listener) use (&$registered): void {
					$registered[] = [$event, $listener];
				}
			);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::exactly(count($subscriptions)))
			->method('warning')
			->with(self::stringContains('UNFILTERED'));

		(new BootSteps(logger: $logger))->registerFilteredObjectListeners(dispatcher: $dispatcher);

		self::assertSame(
			expected: array_map(static fn (array $s): array => [$s['event'], $s['listener']], $subscriptions),
			actual: $registered
		);
	}//end testListenersFallBackToUnfilteredRegistrationWithAWarningEach()

	public function testAFailingNavStepIsLoggedNotThrown(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::once())
			->method('warning')
			->with(self::stringContains('nav-entry registration failed during boot: no container'));

		(new BootSteps(logger: $logger))->registerNavEntries(context: $this->brokenContext());
	}//end testAFailingNavStepIsLoggedNotThrown()

	public function testAFailingWidgetStepIsLoggedNotThrown(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects(self::once())
			->method('warning')
			->with(self::stringContains('dashboard-widget registration failed during boot: no container'));

		(new BootSteps(logger: $logger))->registerDashboardWidgets(context: $this->brokenContext());
	}//end testAFailingWidgetStepIsLoggedNotThrown()

	/**
	 * A boot context whose app container cannot be reached.
	 *
	 * @return IBootContext
	 */
	private function brokenContext(): IBootContext {
		$context = $this->createMock(originalClassName: IBootContext::class);
		$context->method('getAppContainer')->willThrowException(new RuntimeException('no container'));

		return $context;
	}//end brokenContext()
}//end class
