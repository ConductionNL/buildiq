<?php

/**
 * Unit tests for FeelTokenStream.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Buildiq\Service\FeelLexer;
use OCA\Buildiq\Service\FeelTokenStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The stream hands out the expression's tokens in order and enforces the size and nesting limits.
 */
#[CoversClass(FeelTokenStream::class)]
#[UsesClass(FeelLexer::class)]
final class FeelTokenStreamTest extends TestCase {

	/**
	 * peek() shows the current token without moving; next() returns it and moves on, ending on eof.
	 *
	 * @return void
	 */
	public function testPeekAndNextWalkTheTokensInOrder(): void {
		$stream = new FeelTokenStream(expression: 'a > 1');

		self::assertSame('ident', $stream->peek()['kind']);
		self::assertSame($stream->peek(), $stream->next());
		self::assertSame(['op', '>'], [$stream->peek()['kind'], $stream->peek()['value']]);
		$stream->next();
		self::assertSame('number', $stream->next()['kind']);
		self::assertSame('eof', $stream->peek()['kind']);
		$stream->assertFullyConsumed();
	}//end testPeekAndNextWalkTheTokensInOrder()

	/**
	 * A token left before eof is reported with its position.
	 *
	 * @return void
	 */
	public function testATrailingTokenIsRefusedWithItsPosition(): void {
		$stream = new FeelTokenStream(expression: 'a b');
		$stream->next();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Syntax error at position 2: unexpected token "b".');
		$stream->assertFullyConsumed();
	}//end testATrailingTokenIsRefusedWithItsPosition()

	/**
	 * expectPunct() consumes the expected punctuation and refuses anything else.
	 *
	 * @return void
	 */
	public function testExpectPunctConsumesOnlyTheExpectedCharacter(): void {
		$stream = new FeelTokenStream(expression: '(a');
		$stream->expectPunct(value: '(');
		self::assertSame('ident', $stream->peek()['kind']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Syntax error at position 1: expected ")".');
		$stream->expectPunct(value: ')');
	}//end testExpectPunctConsumesOnlyTheExpectedCharacter()

	/**
	 * The nesting depth may reach the maximum; one more step is refused, and leave() gives a level back.
	 *
	 * @return void
	 */
	public function testTheDepthCapIsEnforcedAndLeaveGivesALevelBack(): void {
		$stream = new FeelTokenStream(expression: 'a');
		for ($i = 0; $i < FeelTokenStream::MAX_DEPTH; ++$i) {
			$stream->enter();
		}

		$stream->leave();
		$stream->enter();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('maximum depth of ' . FeelTokenStream::MAX_DEPTH);
		$stream->enter();
	}//end testTheDepthCapIsEnforcedAndLeaveGivesALevelBack()

	/**
	 * A source longer than the maximum length is refused before it is tokenised.
	 *
	 * @return void
	 */
	public function testAnOverLongSourceIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('maximum length of ' . FeelTokenStream::MAX_SOURCE_LENGTH);
		new FeelTokenStream(expression: str_repeat('a', (FeelTokenStream::MAX_SOURCE_LENGTH + 1)));
	}//end testAnOverLongSourceIsRefused()

	/**
	 * Exactly the maximum token count is accepted; one more is refused.
	 *
	 * @return void
	 */
	public function testTheTokenCountCapIsEnforced(): void {
		$atLimit = implode(' or ', array_fill(0, (int)((FeelTokenStream::MAX_TOKENS + 1) / 2), 'a'));
		self::assertSame('ident', (new FeelTokenStream(expression: $atLimit))->peek()['kind']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('too many tokens (max ' . FeelTokenStream::MAX_TOKENS . ')');
		new FeelTokenStream(expression: $atLimit . ' or a');
	}//end testTheTokenCountCapIsEnforced()
}//end class
