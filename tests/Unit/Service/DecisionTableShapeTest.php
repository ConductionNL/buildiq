<?php

/**
 * Unit tests for DecisionTableShape.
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

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Service\DecisionTableEvaluator;
use OCA\Buildiq\Service\DecisionTableShape;
use OCA\Buildiq\Service\ExpressionEvaluator;
use OCA\OpenRegister\Service\Dmn\DecisionTableEvaluator as SharedEvaluator;
use PHPUnit\Framework\TestCase;

/**
 * A decision table keeps its meaning between the authoring and the stored shape.
 *
 * @spec openspec/changes/decision-tables-live-in-openregister/specs/business-rules-engine/spec.md
 */
class DecisionTableShapeTest extends TestCase {

	/**
	 * The shape under test, over a real buildiq evaluator that only converts cells.
	 *
	 * @var DecisionTableShape
	 */
	private DecisionTableShape $shape;

	/**
	 * Build the shape before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->shape = new DecisionTableShape(
			new DecisionTableEvaluator(new ExpressionEvaluator(), $this->createMock(SharedEvaluator::class))
		);

	}//end setUp()

	/**
	 * A value name no output column declares becomes a string output column, once, after the declared ones.
	 *
	 * @return void
	 */
	public function testAnUndeclaredValueNameBecomesAnOutputColumn(): void {
		$stored = $this->shape->toStored(
			key: 'k',
			name: 'N',
			table: [
				'outputColumns' => [['name' => 'decision', 'type' => 'string', 'defaultValue' => 'no']],
				'rules'         => [
					['values' => ['decision' => 'yes', 'reason' => 'ok']],
					['values' => ['reason' => 'again', 'note' => 'x', '' => 'ignored']],
				],
			]
		);

		$this->assertSame(
			[
				['name' => 'decision', 'type' => 'string', 'defaultValue' => 'no'],
				['name' => 'reason', 'type' => 'string'],
				['name' => 'note', 'type' => 'string'],
			],
			$stored['outputs']
		);
		$this->assertSame(['yes', 'ok', null], $stored['rules'][0]['outputEntries']);
		$this->assertSame([null, 'again', 'x'], $stored['rules'][1]['outputEntries']);

	}//end testAnUndeclaredValueNameBecomesAnOutputColumn()

	/**
	 * Rules get ids by position, a priority as an integer, and a label only when it says something.
	 *
	 * @return void
	 */
	public function testRulesKeepPositionPriorityAndANonBlankLabel(): void {
		$stored = $this->shape->toStored(
			key: 'k',
			name: 'N',
			table: [
				'rules' => [
					['label' => '  Big spender  ', 'priority' => '7'],
					['label' => '   '],
					'not a rule',
					['priority' => 2],
				],
			]
		);

		$this->assertSame('rule-0', $stored['rules'][0]['id']);
		$this->assertSame(7, $stored['rules'][0]['priority']);
		$this->assertSame('Big spender', $stored['rules'][0]['label']);
		$this->assertArrayNotHasKey('label', $stored['rules'][1]);
		$this->assertSame(0, $stored['rules'][1]['priority']);
		$this->assertCount(3, $stored['rules'], 'an entry that is not a rule is dropped');
		$this->assertSame('rule-2', $stored['rules'][2]['id']);

	}//end testRulesKeepPositionPriorityAndANonBlankLabel()

	/**
	 * Input columns keep their expression path (their name when they have none) and cells go into the stored dialect.
	 *
	 * @return void
	 */
	public function testInputColumnsKeepTheirPathAndCellsAreConverted(): void {
		$stored = $this->shape->toStored(
			key: 'loan.k',
			name: 'Loan',
			table: [
				'hitPolicy'    => 'COLLECT',
				'inputColumns' => [
					['name' => ' age ', 'type' => 'number', 'expressionPath' => 'person.age'],
					['name' => 'country'],
					['name' => 'age'],
					['name' => ''],
				],
				'rules'        => [['conditions' => ['age' => '18..65', 'country' => '== NL']]],
			]
		);

		$this->assertSame(
			[
				['name' => 'age', 'type' => 'number', 'expressionPath' => 'person.age'],
				['name' => 'country', 'type' => 'string', 'expressionPath' => 'country'],
			],
			$stored['inputs']
		);
		$this->assertSame(['[18..65]', '= NL'], $stored['rules'][0]['inputEntries']);
		$this->assertSame('COLLECT', $stored['hitPolicy']);
		$this->assertSame('buildiq', $stored['owner']);
		$this->assertSame('loan.k', $stored['key']);

	}//end testInputColumnsKeepTheirPathAndCellsAreConverted()

	/**
	 * A condition a rule does not set is the stored wildcard, and an unknown hit policy falls back to first.
	 *
	 * @return void
	 */
	public function testAMissingConditionIsAWildcardAndAnUnknownPolicyIsFirst(): void {
		$stored = $this->shape->toStored(
			key: 'k',
			name: 'N',
			table: [
				'hitPolicy'    => 'sometimes',
				'inputColumns' => [['name' => 'a'], ['name' => 'b']],
				'rules'        => [['conditions' => ['a' => 'x']]],
			]
		);

		$this->assertSame(['x', '-'], $stored['rules'][0]['inputEntries']);
		$this->assertSame('FIRST', $stored['hitPolicy']);

	}//end testAMissingConditionIsAWildcardAndAnUnknownPolicyIsFirst()

	/**
	 * Reading back leaves a wildcard out of the conditions, writes equality as `==`, and leaves a null output out.
	 *
	 * @return void
	 */
	public function testFromStoredLeavesWildcardsOutAndSpellsEqualityTheEditorWay(): void {
		$authoring = $this->shape->fromStored(
			row: [
				'hitPolicy' => 'COLLECT',
				'inputs'    => [['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd']],
				'outputs'   => [['name' => 'out1', 'defaultValue' => 'z'], ['name' => 'out2']],
				'rules'     => [
					[
						'inputEntries'  => ['= NL', '-', '', '==5'],
						'outputEntries' => ['yes', null],
						'priority'      => '3',
						'label'         => 'First',
					],
					'not a rule',
					['inputEntries' => [], 'outputEntries' => []],
				],
			],
			ruleSetSlug: 'loan'
		);

		$this->assertSame('loan', $authoring['ruleSetId']);
		$this->assertSame('collect', $authoring['hitPolicy']);
		$this->assertSame('out1', $authoring['outputColumns'][0]['name']);
		$this->assertSame('z', $authoring['outputColumns'][0]['defaultValue']);
		$this->assertCount(2, $authoring['rules']);
		$this->assertSame(['a' => '== NL', 'd' => '==5'], $authoring['rules'][0]['conditions']);
		$this->assertSame(['out1' => 'yes'], $authoring['rules'][0]['values']);
		$this->assertSame(3, $authoring['rules'][0]['priority']);
		$this->assertSame('First', $authoring['rules'][0]['label']);
		$this->assertSame([], $authoring['rules'][1]['conditions']);
		$this->assertArrayNotHasKey('label', $authoring['rules'][1]);

	}//end testFromStoredLeavesWildcardsOutAndSpellsEqualityTheEditorWay()

	/**
	 * A table survives writing and reading back with the same conditions, values and priorities.
	 *
	 * @return void
	 */
	public function testAWrittenTableReadsBackAsItWasAuthored(): void {
		$table = [
			'hitPolicy'     => 'first',
			'inputColumns'  => [['name' => 'score', 'type' => 'number', 'expressionPath' => 'applicant.score']],
			'outputColumns' => [['name' => 'decision', 'type' => 'string']],
			'rules'         => [
				['conditions' => ['score' => '>= 700'], 'values' => ['decision' => 'approve'], 'priority' => 2, 'label' => 'Good'],
				['conditions' => ['score' => '== 0'], 'values' => ['decision' => 'refuse'], 'priority' => 1],
			],
		];

		$back = $this->shape->fromStored($this->shape->toStored('k', 'N', $table), 'rs');

		$this->assertSame($table['inputColumns'], $back['inputColumns']);
		$this->assertSame($table['outputColumns'], $back['outputColumns']);
		$this->assertSame($table['rules'], $back['rules']);

	}//end testAWrittenTableReadsBackAsItWasAuthored()
}//end class
