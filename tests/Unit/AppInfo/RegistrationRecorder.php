<?php

/**
 * Records the calls a registration class makes on a mocked registration context.
 *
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

use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A test case whose context() records every registration call by method name.
 */
abstract class RegistrationRecorder extends TestCase {
	/**
	 * The recorded calls: method name and its positional arguments.
	 *
	 * @var list<array{method: string, args: list<mixed>}>
	 */
	protected array $calls = [];

	/**
	 * A registration context that records each call.
	 *
	 * @return IRegistrationContext
	 */
	protected function context(): IRegistrationContext {
		$this->calls = [];
		$context = $this->createMock(originalClassName: IRegistrationContext::class);
		foreach ((new ReflectionClass(IRegistrationContext::class))->getMethods() as $method) {
			$name = $method->getName();
			$context->method($name)->willReturnCallback(
				function (...$args) use ($name): void {
					$this->calls[] = ['method' => $name, 'args' => $args];
				}
			);
		}

		return $context;
	}//end context()

	/**
	 * The recorded calls of one method.
	 *
	 * @param string $method The context method name.
	 *
	 * @return list<list<mixed>>
	 */
	protected function argsOf(string $method): array {
		return array_values(
			array_map(
				static fn (array $call): array => $call['args'],
				array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method)
			)
		);
	}//end argsOf()
}//end class
