<?php

/**
 * Coverage tests for FeelToJsonLogic and FeelParser edge branches.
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

use InvalidArgumentException;
use OCA\Buildiq\Service\FeelLexer;
use OCA\Buildiq\Service\FeelParser;
use OCA\Buildiq\Service\FeelToJsonLogic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers literal-left equality, refused operators, empty lists and paths, and parser primary rejections.
 */
#[CoversClass(FeelToJsonLogic::class)]
#[CoversClass(FeelParser::class)]
#[UsesClass(FeelLexer::class)]
#[UsesClass(\OCA\Buildiq\Service\FeelTokenStream::class)]
final class FeelToJsonLogicEdgeCoverageTest extends TestCase {

	private FeelToJsonLogic $translator;

	protected function setUp(): void {
		$this->translator = new FeelToJsonLogic(parser: new FeelParser());
	}//end setUp()

	public function testLiteralOnTheLeftGuardsTheRightAgainstNull(): void {
		$this->assertSame(
			['and' => [['!==' => [['var' => 'json.status'], null]], ['==' => ['open', ['var' => 'json.status']]]]],
			$this->translator->translate("'open' == status")
		);
	}//end testLiteralOnTheLeftGuardsTheRightAgainstNull()

	public function testNotAsAComparisonOperandIsParsed(): void {
		$this->assertSame(
			['type' => 'binary', 'op' => '==', 'left' => ['type' => 'path', 'segments' => ['a']], 'right' => ['type' => 'not', 'operand' => ['type' => 'path', 'segments' => ['b']]]],
			(new FeelParser())->parse('a == not b')
		);
	}//end testNotAsAComparisonOperandIsParsed()

	public function testEmptyMembershipListIsFalse(): void {
		$this->assertFalse(
			$this->translator->translateNode(['type' => 'in', 'operand' => ['type' => 'path', 'segments' => ['x']], 'list' => []])
		);
	}//end testEmptyMembershipListIsFalse()

	/**
	 * @return array<string, array{0: array<string,mixed>, 1: string}>
	 */
	public static function refusedNodes(): array {
		return [
			'unknown logical operator' => [
				['type' => 'logical', 'op' => 'xor', 'left' => ['type' => 'literal', 'value' => true], 'right' => ['type' => 'literal', 'value' => false]],
				'Cannot translate the operator "xor".',
			],
			'empty path part'          => [['type' => 'path', 'segments' => ['a', '']], 'Cannot translate a field path with an empty part.'],
			'empty path'               => [['type' => 'path', 'segments' => []], 'Cannot translate an empty field path.'],
			'range of paths'           => [
				['type' => 'range', 'low' => ['type' => 'path', 'segments' => ['min', 'age']], 'high' => ['type' => 'literal', 'value' => 9]],
				'Cannot translate the range min.age..9 on its own: use it in a list, as in "x in (min.age..9)".',
			],
		];
	}//end refusedNodes()

	/**
	 * @param array<string,mixed> $node
	 */
	#[DataProvider('refusedNodes')]
	public function testRefusedNodeThrows(array $node, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		$this->translator->translateNode($node);
	}//end testRefusedNodeThrows()

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function badPrimaries(): array {
		return [
			'keyword that starts nothing' => ['a == and', 'Syntax error at position 5: unexpected token "and".'],
			'operator other than minus'   => ['* a', 'Syntax error at position 0: unexpected token "*".'],
		];
	}//end badPrimaries()

	#[DataProvider('badPrimaries')]
	public function testParserRejectsTokensThatCannotStartAPrimary(string $expression, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		(new FeelParser())->parse($expression);
	}//end testParserRejectsTokensThatCannotStartAPrimary()
}//end class
