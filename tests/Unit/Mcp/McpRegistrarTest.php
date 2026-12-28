<?php

/**
 * Unit tests for McpRegistrar: the MCP tool provider is registered under the
 * per-app alias openregister enumerates and under the Buildiq contract, both
 * resolving to BuildiqToolProvider, and nothing else is registered.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Mcp;

use OCA\Buildiq\Kernel\Contracts\BuildiqToolProviderInterface;
use OCA\Buildiq\Mcp\BuildiqToolProvider;
use OCA\Buildiq\Mcp\McpProviderListener;
use OCA\Buildiq\Mcp\McpRegistrar;
use OCA\OpenRegister\Mcp\RegisterMcpToolProvidersEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Registration of the MCP tool provider.
 */
#[CoversClass(\OCA\Buildiq\Mcp\McpRegistrar::class)]
#[CoversClass(\OCA\Buildiq\Mcp\McpProviderListener::class)]
final class McpRegistrarTest extends TestCase {

	/**
	 * Record every alias registration made against a mocked context.
	 *
	 * @return array{0: IRegistrationContext, 1: \ArrayObject<int, array{0: string, 1: string}>}
	 */
	private function recordingContext(): array {
		$calls   = new \ArrayObject();
		$context = $this->createMock(originalClassName: IRegistrationContext::class);
		$context->method('registerServiceAlias')
			->willReturnCallback(
				static function (string $alias, string $target) use ($calls): void {
					$calls[] = [$alias, $target];
				}
			);

		return [$context, $calls];
	}//end recordingContext()

	/**
	 * The provider is announced on OpenRegister's event, and only the contract is aliased.
	 *
	 * @return void
	 */
	public function testAnnouncesOnTheEventThenAliasesTheContract(): void {
		[$context, $calls] = $this->recordingContext();
		$listeners = [];
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$listeners): void {
				$listeners[] = [$event, $listener];
			}
		);

		(new McpRegistrar())->registerToolProvider($context);

		$this->assertSame(expected: [[RegisterMcpToolProvidersEvent::class, McpProviderListener::class]], actual: $listeners);
		$this->assertSame(
			expected: [[BuildiqToolProviderInterface::class, BuildiqToolProvider::class]],
			actual: $calls->getArrayCopy()
		);
	}//end testAnnouncesOnTheEventThenAliasesTheContract()

	/**
	 * Registration touches only the listener and the contract alias: no services or middleware.
	 *
	 * @return void
	 */
	public function testRegistersNothingButTheListenerAndTheContract(): void {
		$context = $this->createMock(originalClassName: IRegistrationContext::class);
		$context->expects($this->once())->method('registerServiceAlias');
		$context->expects($this->once())->method('registerEventListener');
		$context->expects($this->never())->method('registerService');
		$context->expects($this->never())->method('registerMiddleware');

		(new McpRegistrar())->registerToolProvider($context);
	}//end testRegistersNothingButTheListenerAndTheContract()

	/**
	 * The listener puts the provider on OpenRegister's collector.
	 *
	 * @return void
	 */
	public function testTheListenerRegistersTheProvider(): void {
		$provider = $this->createMock(originalClassName: BuildiqToolProvider::class);
		$event    = new RegisterMcpToolProvidersEvent();

		(new McpProviderListener(provider: $provider))->handle($event);
		(new McpProviderListener(provider: $provider))->handle(new \OCP\EventDispatcher\Event());

		$this->assertSame(expected: [$provider], actual: $event->getProviders());
	}//end testTheListenerRegistersTheProvider()

	/**
	 * The registered target fulfils the contract it is aliased under.
	 *
	 * @return void
	 */
	public function testTheTargetImplementsTheContract(): void {
		[$context, $calls] = $this->recordingContext();

		(new McpRegistrar())->registerToolProvider($context);

		$this->assertTrue(condition: is_subclass_of(object_or_class: $calls[0][1], class: $calls[0][0]));
	}//end testTheTargetImplementsTheContract()
}//end class
