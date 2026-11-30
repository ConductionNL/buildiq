<?php

/**
 * Unit test pinning RuleActionDispatcherInterface to the callable shape its
 * consumers invoke it with.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Kernel
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Kernel;

use OCA\Buildiq\Kernel\Contracts\RuleActionDispatcherInterface;
use OCA\Buildiq\Service\RuleActionDispatcher;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The dispatcher contract declares the __invoke its consumers call.
 *
 * ApprovalOutcomeListener and RuleEngineService hold the interface and call it
 * as `($this->actionDispatcher)($type, $params, $payload)`. An interface with
 * no __invoke left that call unchecked (psalm InvalidFunctionCall).
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
final class RuleActionDispatcherInterfaceTest extends TestCase {

	/**
	 * The interface declares __invoke(string, array, array): mixed.
	 *
	 * @return void
	 */
	public function testTheInterfaceDeclaresInvoke(): void {
		$method = new ReflectionMethod(RuleActionDispatcherInterface::class, '__invoke');
		$params = $method->getParameters();

		self::assertCount(3, $params);
		self::assertSame(['type', 'params', 'payload'], array_map(static fn ($param) => $param->getName(), $params));
		self::assertSame(['string', 'array', 'array'], array_map(static fn ($param) => (string)$param->getType(), $params));
		self::assertSame('mixed', (string)$method->getReturnType());
	}//end testTheInterfaceDeclaresInvoke()

	/**
	 * A mock of the interface is callable, so a consumer can hold the interface.
	 *
	 * @return void
	 */
	public function testAMockOfTheInterfaceIsCallable(): void {
		$dispatcher = $this->createMock(RuleActionDispatcherInterface::class);
		$dispatcher->expects(self::once())
			->method('__invoke')
			->with('webhook', ['url' => 'https://example.test'], [])
			->willReturn(null);

		self::assertNull($dispatcher('webhook', ['url' => 'https://example.test'], []));
	}//end testAMockOfTheInterfaceIsCallable()

	/**
	 * The concrete dispatcher still implements the interface.
	 *
	 * @return void
	 */
	public function testTheDispatcherImplementsTheInterface(): void {
		self::assertTrue(is_subclass_of(RuleActionDispatcher::class, RuleActionDispatcherInterface::class));
	}//end testTheDispatcherImplementsTheInterface()
}//end class
