<?php

/**
 * Tests for DecisionTableLinter, and the hit policy spelling of DecisionTableEvaluator.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\DecisionTableEvaluator;
use OCA\Buildiq\Service\DecisionTableLinter;
use OCA\Buildiq\Service\ExpressionEvaluator;
use OCA\OpenRegister\Service\Dmn\DecisionTableEvaluator as SharedEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Overlap and reachability of decision table rules.
 *
 * @covers \OCA\Buildiq\Service\DecisionTableLinter
 */
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\DecisionTableEvaluator::class)]
final class DecisionTableLinterTest extends TestCase {

	/**
	 * A catch-all before a narrower rule overlaps it and, under first-match, makes it unreachable.
	 *
	 * @return void
	 */
	public function testACatchAllShadowsALaterRule(): void {
		$issues = (new DecisionTableLinter())->issues(
			table: [
				'hitPolicy' => 'first',
				'rules'     => [
					['conditions' => ['age' => '-']],
					['conditions' => ['age' => '>=18']],
				],
			]
		);

		$this->assertSame(['Rules 0 and 1 overlap.'], $issues['overlaps']);
		$this->assertSame(['Rule 1 is unreachable — shadowed by rule 0.'], $issues['unreachable']);
	}//end testACatchAllShadowsALaterRule()

	/**
	 * Under collect an overlap is reported, but no rule is unreachable.
	 *
	 * @return void
	 */
	public function testCollectReportsOverlapsOnly(): void {
		$issues = (new DecisionTableLinter())->issues(
			table: [
				'hitPolicy' => 'collect',
				'rules'     => [
					['conditions' => ['age' => 'any']],
					['conditions' => ['age' => '3']],
				],
			]
		);

		$this->assertSame(['Rules 0 and 1 overlap.'], $issues['overlaps']);
		$this->assertSame([], $issues['unreachable']);
	}//end testCollectReportsOverlapsOnly()

	/**
	 * Distinct literals never overlap; a range is not a literal, and a stricter earlier rule does not shadow.
	 *
	 * @return void
	 */
	public function testLiteralsAndRanges(): void {
		$linter = new DecisionTableLinter();

		$distinct = $linter->issues(table: ['rules' => [['conditions' => ['status' => 'open']], ['conditions' => ['status' => 'closed']]]]);
		$this->assertSame(['overlaps' => [], 'unreachable' => []], $distinct);

		$range = $linter->issues(table: ['rules' => [['conditions' => ['age' => '[1..5]']], ['conditions' => ['age' => '3']]]]);
		$this->assertSame(['Rules 0 and 1 overlap.'], $range['overlaps']);
		$this->assertSame([], $range['unreachable']);

		$this->assertSame(['overlaps' => [], 'unreachable' => []], $linter->issues(table: []));
	}//end testLiteralsAndRanges()

	/**
	 * Buildiq's hit policies in the shared evaluator's spelling; anything unknown is FIRST.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function hitPolicies(): array {
		return [
			'unique'          => ['unique', 'UNIQUE'],
			'first'           => ['first', 'FIRST'],
			'collect'         => [' Collect ', 'COLLECT'],
			'priority'        => ['priority', 'PRIORITY'],
			'any'             => ['any', 'ANY'],
			'rule order'      => ['rule-order', 'FIRST'],
			'unknown'         => ['output-order', 'FIRST'],
			'empty'           => ['', 'FIRST'],
		];
	}//end hitPolicies()

	/**
	 * The hit policy spelling is a lookup with FIRST as the fallback.
	 *
	 * @param string $declared The declared policy.
	 * @param string $expected The shared evaluator's spelling.
	 *
	 * @return void
	 */
	#[DataProvider('hitPolicies')]
	public function testTheHitPolicySpelling(string $declared, string $expected): void {
		$evaluator = new DecisionTableEvaluator(
			$this->createMock(ExpressionEvaluator::class),
			$this->createMock(SharedEvaluator::class)
		);

		$this->assertSame($expected, $evaluator->sharedHitPolicy(hitPolicy: $declared));
	}//end testTheHitPolicySpelling()
}//end class
