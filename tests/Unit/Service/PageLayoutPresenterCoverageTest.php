<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for PageLayoutPresenter's tab and widget filtering.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\PageLayoutPresenter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Malformed entries are skipped, tab widgets are filtered, each condition operator decides.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(PageLayoutPresenter::class)]
final class PageLayoutPresenterCoverageTest extends TestCase {

	/**
	 * A non-list widget value serves no widgets.
	 *
	 * @return void
	 */
	public function testNonArrayWidgetsServeNothing(): void {
		$this->assertSame([], (new PageLayoutPresenter())->keepWidgetsThatHold(widgets: 'map', object: []));

	}//end testNonArrayWidgetsServeNothing()

	/**
	 * Non-array widgets and non-array conditions are skipped; the rest are kept in order.
	 *
	 * @return void
	 */
	public function testMalformedWidgetsAndConditionsAreSkipped(): void {
		$kept = (new PageLayoutPresenter())->keepWidgetsThatHold(
			widgets: [
				'loose',
				['id' => 'b', 'order' => 2, 'conditions' => ['junk', ['field' => 'status', 'operator' => 'equals', 'value' => 'open']]],
				['id' => 'a', 'order' => 1],
			],
			object: ['status' => 'open']
		);

		$this->assertSame(['a', 'b'], array_column($kept, 'id'));

	}//end testMalformedWidgetsAndConditionsAreSkipped()

	/**
	 * Each operator against a host object whose status is "open" and note is empty.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function operators(): array {
		return [
			'equals holds' => ['status', 'equals', 'open', true],
			'equals fails' => ['status', 'equals', 'closed', false],
			'notEquals holds' => ['status', 'notEquals', 'closed', true],
			'notEquals fails' => ['status', 'notEquals', 'open', false],
			'isEmpty holds' => ['note', 'isEmpty', '', true],
			'isEmpty fails' => ['status', 'isEmpty', '', false],
			'isNotEmpty holds' => ['status', 'isNotEmpty', '', true],
			'isNotEmpty fails' => ['note', 'isNotEmpty', '', false],
			'contains holds' => ['status', 'contains', 'pe', true],
			'contains fails' => ['status', 'contains', 'xy', false],
			'contains empty never holds' => ['status', 'contains', '', false],
			'unknown operator fails' => ['status', 'equal', 'open', false],
		];

	}//end operators()

	/**
	 * One condition decides whether the widget is kept.
	 *
	 * @param string $field The field.
	 * @param string $operator The operator.
	 * @param string $value The expected value.
	 * @param bool $kept Whether the widget is kept.
	 *
	 * @return void
	 */
	#[DataProvider('operators')]
	public function testOperatorDecidesWidget(string $field, string $operator, string $value, bool $kept): void {
		$served = (new PageLayoutPresenter())->keepWidgetsThatHold(
			widgets: [['id' => 'w', 'conditions' => [['field' => $field, 'operator' => $operator, 'value' => $value]]]],
			object: ['status' => 'open', 'note' => '']
		);

		$this->assertCount(($kept === true ? 1 : 0), $served);

	}//end testOperatorDecidesWidget()

	/**
	 * An empty `uploadFields` on the layout falls back to the schema-wide ones; other empty parts stay as declared.
	 *
	 * @return void
	 */
	public function testAnEmptyUploadFieldsFallsBackToTheSchemaWideOnes(): void {
		$served = (new PageLayoutPresenter())->serve(
			layout: ['id' => 'l1', 'uploadFields' => [], 'header' => []],
			schemaWide: ['uploadFields' => [['name' => 'scan']], 'header' => [['title' => 'wide']]],
			object: []
		);

		$this->assertSame([['name' => 'scan']], $served['uploadFields']);
		$this->assertSame([], $served['header']);
	}//end testAnEmptyUploadFieldsFallsBackToTheSchemaWideOnes()

	/**
	 * Tabs: a non-array tab is dropped, tabs are ordered, and a tab's widget list is filtered.
	 *
	 * @return void
	 */
	public function testServeOrdersTabsAndFiltersTheirWidgets(): void {
		$served = (new PageLayoutPresenter())->serve(
			layout: [
				'id' => 'l1',
				'tabs' => [
					'stray',
					['id' => 't2', 'order' => 2, 'widgets' => [
						['id' => 'gone', 'conditions' => [['field' => 'status', 'operator' => 'equals', 'value' => 'closed']]],
						['id' => 'stays'],
					]],
					['id' => 't1', 'order' => 1, 'widgets' => 'not-a-list'],
				],
			],
			schemaWide: null,
			object: ['status' => 'open']
		);

		$this->assertSame(['t1', 't2'], array_column($served['tabs'], 'id'));
		$this->assertSame('not-a-list', $served['tabs'][0]['widgets']);
		$this->assertSame(['stays'], array_column($served['tabs'][1]['widgets'], 'id'));

	}//end testServeOrdersTabsAndFiltersTheirWidgets()

}//end class
