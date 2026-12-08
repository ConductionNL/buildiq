<?php

/**
 * Buildiq PlaceholderResolver edge-case coverage tests.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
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

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\PlaceholderResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Empty inputs and the fallback names.
 */
#[CoversClass(PlaceholderResolver::class)]
final class PlaceholderResolverEdgeCoverageTest extends TestCase {

	/**
	 * Empty content or an empty map is returned untouched.
	 *
	 * @return void
	 */
	public function testResolveLeavesContentAloneWithoutContentOrMap(): void {
		$resolver = new PlaceholderResolver();

		self::assertSame('', $resolver->resolve('', ['{{appId}}' => 'x']));
		self::assertSame('{{appId}} stays', $resolver->resolve('{{appId}} stays', []));
		self::assertSame('x stays', $resolver->resolve('{{appId}} stays', ['{{appId}}' => 'x']));
	}//end testResolveLeavesContentAloneWithoutContentOrMap()

	/**
	 * A value with no letters or digits falls back to `my-app` / `MyApp`.
	 *
	 * @return void
	 */
	public function testNamesWithoutLettersFallBack(): void {
		$resolver = new PlaceholderResolver();

		self::assertSame('my-app', $resolver->slug('  --!!  '));
		self::assertSame('MyApp', $resolver->pascalCase('--__ !'));
	}//end testNamesWithoutLettersFallBack()

	/**
	 * Empty parts between separators are skipped, not capitalised into the name.
	 *
	 * @return void
	 */
	public function testPascalCaseSkipsEmptyParts(): void {
		self::assertSame('PermitTracker', (new PlaceholderResolver())->pascalCase('__permit--tracker__'));
	}//end testPascalCaseSkipsEmptyParts()
}//end class
