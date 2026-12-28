<?php

/**
 * Buildiq FeelTokenStream
 *
 * The token cursor FeelParser reads from: it tokenises one FEEL expression,
 * enforces the size and nesting limits, and hands tokens out one at a time.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-011-feel-subset-expression-parsing-and-validation
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-feel-expression-evaluation-must-be-bounded-against-resource-exhaustion
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;

/**
 * The tokens of one FEEL expression, with a cursor and the parse limits.
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-011-feel-subset-expression-parsing-and-validation
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-feel-expression-evaluation-must-be-bounded-against-resource-exhaustion
 */
class FeelTokenStream {

	/**
	 * Maximum source length in characters (DoS hardening, harden-xss-dos-csrf).
	 *
	 * A FEEL expression is authored rule metadata, so 4 KiB is generous for any
	 * legitimate condition while rejecting a multi-megabyte string that would
	 * build an unbounded token array.
	 */
	public const MAX_SOURCE_LENGTH = 4096;

	/**
	 * Maximum token count. Also bounds the AST node count (nodes <= tokens), so
	 * a flat but enormous chain (`a or a or a …`) cannot build a deep tree that
	 * would overflow the evaluator's recursion.
	 */
	public const MAX_TOKENS = 512;

	/**
	 * Maximum recursion depth across the re-entrant parse methods. Bounds the
	 * PHP call stack against pathological nesting (`((((…))))`, `not not …`,
	 * `- - …`) which would otherwise recurse without limit.
	 */
	public const MAX_DEPTH = 128;

	/**
	 * The tokens produced by the lexer.
	 *
	 * @var array<int,array{kind:string,value:mixed,pos:int}>
	 */
	private readonly array $tokens;

	/**
	 * Cursor into $tokens.
	 *
	 * @var integer
	 */
	private int $cursor = 0;

	/**
	 * Current recursion depth across the re-entrant parse methods.
	 *
	 * @var integer
	 */
	private int $depth = 0;

	/**
	 * Tokenise an expression, refusing one that is too long or has too many tokens.
	 *
	 * @param string $expression The FEEL expression source.
	 *
	 * @throws InvalidArgumentException When the source is too long, empty or has too many tokens,
	 *                                  or holds an unknown character or operator.
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-feel-expression-evaluation-must-be-bounded-against-resource-exhaustion
	 */
	public function __construct(string $expression) {
		if (strlen($expression) > self::MAX_SOURCE_LENGTH) {
			throw new InvalidArgumentException(
				'Syntax error: expression exceeds the maximum length of ' . self::MAX_SOURCE_LENGTH . ' characters.'
			);
		}

		$this->tokens = (new FeelLexer(src: $expression))->tokenize();
		$this->assertTokenCount();
	}//end __construct()

	/**
	 * Peek at the current token without consuming it.
	 *
	 * @return array{kind:string,value:mixed,pos:int}
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-011-feel-subset-expression-parsing-and-validation
	 */
	public function peek(): array {
		return $this->tokens[$this->cursor];
	}//end peek()

	/**
	 * Consume and return the current token.
	 *
	 * @return array{kind:string,value:mixed,pos:int}
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-011-feel-subset-expression-parsing-and-validation
	 */
	public function next(): array {
		$tok = $this->tokens[$this->cursor];
		++$this->cursor;
		return $tok;
	}//end next()

	/**
	 * Consume an expected punctuation token or fail.
	 *
	 * @param string $value The expected punctuation char.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the next token does not match.
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-011-feel-subset-expression-parsing-and-validation
	 */
	public function expectPunct(string $value): void {
		$tok = $this->next();
		if ($tok['kind'] !== 'punct' || $tok['value'] !== $value) {
			throw new InvalidArgumentException(
				'Syntax error at position ' . $tok['pos'] . ': expected "' . $value . '".'
			);
		}

	}//end expectPunct()

	/**
	 * Enter a recursive parse step, enforcing the maximum nesting depth.
	 *
	 * Call once at the top of each re-entrant parse method and pair with
	 * leave() in a `finally`, so the counter tracks the live stack depth.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the nesting depth cap is exceeded.
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-feel-expression-evaluation-must-be-bounded-against-resource-exhaustion
	 */
	public function enter(): void {
		++$this->depth;
		if ($this->depth > self::MAX_DEPTH) {
			throw new InvalidArgumentException(
				'Syntax error: expression nesting exceeds the maximum depth of ' . self::MAX_DEPTH . '.'
			);
		}

	}//end enter()

	/**
	 * Leave a recursive parse step entered with enter().
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-feel-expression-evaluation-must-be-bounded-against-resource-exhaustion
	 */
	public function leave(): void {
		--$this->depth;
	}//end leave()

	/**
	 * Reject trailing tokens after a complete expression.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a token other than `eof` remains.
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-011-feel-subset-expression-parsing-and-validation
	 */
	public function assertFullyConsumed(): void {
		$tok = $this->peek();
		if ($tok['kind'] !== 'eof') {
			throw new InvalidArgumentException(
				'Syntax error at position ' . $tok['pos'] . ': unexpected token "' . (string)$tok['value'] . '".'
			);
		}

	}//end assertFullyConsumed()

	/**
	 * Reject an empty token stream and, as a DoS guard, one with too many
	 * tokens (the `eof` token is always present, so allow MAX_TOKENS + 1).
	 * This transitively bounds the AST node count.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On an empty or over-long token stream.
	 */
	private function assertTokenCount(): void {
		if ($this->tokens === []) {
			throw new InvalidArgumentException('Syntax error: empty expression.');
		}

		if (count($this->tokens) > (self::MAX_TOKENS + 1)) {
			throw new InvalidArgumentException(
				'Syntax error: expression has too many tokens (max ' . self::MAX_TOKENS . ').'
			);
		}

	}//end assertTokenCount()
}//end class
