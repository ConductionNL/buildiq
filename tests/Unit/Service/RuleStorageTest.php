<?php

/**
 * Unit tests for RuleStorage.
 *
 * Covers the rule set export (REQ-BQCV-017): the export names its format, carries
 * the decision tables, condition-action rules and test cases of the rule set, and
 * drops the `@self` block from every object but never reads execution logs.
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
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/business-rules-engine/spec.md#requirement-a-rule-set-can-be-exported-as-a-file-req-bqcv-017
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RuleObjectReader;
use OCA\Buildiq\Service\RuleSetVersioningService;
use OCA\Buildiq\Service\RuleStorage;
use OCA\Buildiq\Service\StoredDecisionTables;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the rule set export and the decision column lookup of RuleStorage.
 */
class RuleStorageTest extends TestCase {

	private RuleObjectReader&MockObject $reader;

	private StoredDecisionTables&MockObject $tables;

	private RuleStorage $storage;

	/**
	 * Build the storage over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->reader  = $this->createMock(RuleObjectReader::class);
		$this->tables  = $this->createMock(StoredDecisionTables::class);
		$this->storage = new RuleStorage(
			reader: $this->reader,
			tables: $this->tables,
			versioningService: $this->createMock(RuleSetVersioningService::class),
		);
	}//end setUp()

	/**
	 * The export names its format and strips `@self` from the rule set and every child object.
	 *
	 * @return void
	 */
	public function testExportBundleStripsSelfFromEveryObject(): void {
		$ruleSet = ['slug' => 'discount', 'name' => 'Discount', '@self' => ['id' => 7, 'owner' => 'admin']];
		$table   = ['name' => 'Table', '@self' => ['id' => 9]];

		$this->tables->method('forRuleSet')->with($ruleSet)->willReturn([$table]);
		$this->reader->method('findScoped')->willReturnCallback(
			static function (string $schema, array $filters, ?int $limit = null): array {
				if ($schema === 'condition-action-rule') {
					return [['name' => 'Rule', '@self' => ['id' => 1]]];
				}

				return [['name' => 'Case', '@self' => ['id' => 2]]];
			}
		);

		$bundle = $this->storage->exportBundle($ruleSet);

		$this->assertSame('buildiq.rule-set-export.v1', $bundle['format']);
		$this->assertSame(RuleStorage::EXPORT_FORMAT, $bundle['format']);
		$this->assertSame(['slug' => 'discount', 'name' => 'Discount'], $bundle['ruleSet']);
		$this->assertSame([['name' => 'Rule']], $bundle['conditionActionRules']);
		$this->assertSame([['name' => 'Case']], $bundle['testCases']);
		// The decision tables are passed through as stored.
		$this->assertSame([$table], $bundle['decisionTables']);
	}//end testExportBundleStripsSelfFromEveryObject()

	/**
	 * Children are looked up by the rule set slug, and only rules and test cases are read (no logs).
	 *
	 * @return void
	 */
	public function testExportBundleReadsOnlyRulesAndTestCasesOfTheSlug(): void {
		$this->tables->method('forRuleSet')->willReturn([]);

		$seen = [];
		$this->reader->method('findScoped')->willReturnCallback(
			static function (string $schema, array $filters, ?int $limit = null) use (&$seen): array {
				$seen[] = [$schema, $filters];
				return [];
			}
		);

		$bundle = $this->storage->exportBundle(['slug' => 'tax']);

		$this->assertSame(
			[
				['condition-action-rule', ['ruleSetId' => 'tax']],
				['rule-test-case', ['ruleSetId' => 'tax']],
			],
			$seen
		);
		$this->assertSame([], $bundle['conditionActionRules']);
		$this->assertSame([], $bundle['testCases']);
	}//end testExportBundleReadsOnlyRulesAndTestCasesOfTheSlug()

	/**
	 * A rule set without a slug filters children by the empty slug instead of failing.
	 *
	 * @return void
	 */
	public function testExportBundleToleratesAMissingSlug(): void {
		$this->tables->method('forRuleSet')->willReturn([]);
		$this->reader->expects($this->exactly(2))->method('findScoped')
			->with($this->anything(), ['ruleSetId' => ''])
			->willReturn([]);

		$bundle = $this->storage->exportBundle([]);

		$this->assertSame([], $bundle['ruleSet']);
	}//end testExportBundleToleratesAMissingSlug()

	/**
	 * The decision columns come from the first stored table's input and output columns.
	 *
	 * @return void
	 */
	public function testDecisionColumnsUseTheFirstTable(): void {
		$ruleSet = ['slug' => 'discount'];
		$this->tables->method('forRuleSet')->with($ruleSet)->willReturn([
			[
				'inputColumns'  => [['name' => 'amount', 'type' => 'number', 'expressionPath' => 'order.amount']],
				'outputColumns' => [['name' => 'discount', 'type' => 'number']],
			],
			['inputColumns' => [['name' => 'ignored']]],
		]);

		$columns = $this->storage->decisionColumns($ruleSet);

		$this->assertSame([['name' => 'amount', 'path' => 'order.amount', 'type' => 'number']], $columns['inputs']);
		$this->assertSame('discount', $columns['outputs'][0]['name']);
		$this->assertCount(1, $columns['inputs']);
	}//end testDecisionColumnsUseTheFirstTable()

	/**
	 * A condition-action rule set has no table and answers two empty lists.
	 *
	 * @return void
	 */
	public function testDecisionColumnsAreEmptyWithoutATable(): void {
		$this->tables->method('forRuleSet')->willReturn([]);

		$this->assertSame(['inputs' => [], 'outputs' => []], $this->storage->decisionColumns(['slug' => 'x']));
	}//end testDecisionColumnsAreEmptyWithoutATable()
}//end class
