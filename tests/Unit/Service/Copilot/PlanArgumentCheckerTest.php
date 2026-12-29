<?php

/**
 * Tests for PlanArgumentChecker.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/ai-copilot/spec.md
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Service\Copilot\PlanArgument;
use OCA\Buildiq\Service\Copilot\PlanArgumentChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One plan argument against its property schema.
 *
 * @covers \OCA\Buildiq\Service\Copilot\PlanArgumentChecker
 */
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\Copilot\PlanArgument::class)]
final class PlanArgumentCheckerTest extends TestCase {

	/**
	 * Values, schemas and the problem each has, or null.
	 *
	 * @return array<string, array{0: mixed, 1: array<string, mixed>, 2: string|null}>
	 */
	public static function arguments(): array {
		return [
			'matching type'      => ['hello', ['type' => 'string'], null],
			'wrong type'         => [5, ['type' => 'string'], "argument 'name' must be of type string."],
			'in the enum'        => ['b', ['enum' => ['a', 'b']], null],
			'outside the enum'   => ['c', ['enum' => ['a', 'b']], "argument 'name' must be one of: a, b."],
			'pattern kept'       => ['abc', ['type' => 'string', 'pattern' => '^[a-z]+$'], null],
			'pattern broken'     => ['ab1', ['type' => 'string', 'pattern' => '^[a-z]+$'], "argument 'name' does not match the required pattern."],
			'long enough'        => ['abc', ['type' => 'string', 'minLength' => 3], null],
			'too short'          => ['ab', ['type' => 'string', 'minLength' => 3], 'must be at least 3 characters.'],
			'too long'           => ['abcd', ['type' => 'string', 'maxLength' => 3], 'must be at most 3 characters.'],
			'at the minimum'     => [3, ['type' => 'integer', 'minimum' => 3], null],
			'below the minimum'  => [2, ['type' => 'integer', 'minimum' => 3], "argument 'name' must be >= 3."],
			'above the maximum'  => [9, ['type' => 'number', 'maximum' => 5], 'must be <= 5.'],
			'no schema'          => ['anything', [], null],
		];
	}//end arguments()

	/**
	 * Each constraint kind passes a fitting value and names the problem of one that does not fit.
	 *
	 * @param mixed                $value    The argument value.
	 * @param array<string, mixed> $schema   Its property schema.
	 * @param string|null          $expected The exact problem, a word it contains, or null.
	 *
	 * @return void
	 */
	#[DataProvider('arguments')]
	public function testEachConstraintKind(mixed $value, array $schema, ?string $expected): void {
		$problem = (new PlanArgumentChecker())->problem(argument: new PlanArgument(key: 'name', value: $value, schema: $schema));

		if ($expected === null) {
			$this->assertNull($problem);
			return;
		}

		$this->assertNotNull($problem);
		$this->assertStringContainsString($expected, $problem);
		$this->assertStringContainsString("argument 'name'", $problem);
	}//end testEachConstraintKind()
}//end class
