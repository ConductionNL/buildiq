<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for ExpressionEvaluator's `and` / `or` with a falsy left side.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ExpressionEvaluator;
use OCA\Buildiq\Service\FeelLexer;
use OCA\Buildiq\Service\FeelParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A falsy left side ends an `and`, and hands an `or` to its right side.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(ExpressionEvaluator::class)]
#[UsesClass(FeelLexer::class)]
#[UsesClass(\OCA\Buildiq\Service\FeelTokenStream::class)]
#[UsesClass(FeelParser::class)]
final class ExpressionEvaluatorLogicalCoverageTest extends TestCase {

	/**
	 * Expression, context, expected result.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: bool}>
	 */
	public static function cases(): array {
		return [
			'false and true' => ['a and b', ['a' => false, 'b' => true], false],
			'zero and true' => ['a and b', ['a' => 0, 'b' => true], false],
			'false or true' => ['a or b', ['a' => false, 'b' => true], true],
			'false or one' => ['a or b', ['a' => false, 'b' => 1], true],
			'false or empty' => ['a or b', ['a' => false, 'b' => ''], false],
			'zero or false' => ['a or b', ['a' => 0, 'b' => false], false],
		];

	}//end cases()

	/**
	 * Evaluate one logical expression.
	 *
	 * @param string               $expression The FEEL expression.
	 * @param array<string, mixed> $context    The data.
	 * @param bool                 $expected   The result.
	 *
	 * @return void
	 */
	#[DataProvider('cases')]
	public function testFalsyLeftSide(string $expression, array $context, bool $expected): void {
		$this->assertSame($expected, (new ExpressionEvaluator())->evaluateExpression($expression, $context));

	}//end testFalsyLeftSide()

}//end class
