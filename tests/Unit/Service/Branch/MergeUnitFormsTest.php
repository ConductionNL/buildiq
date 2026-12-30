<?php

/**
 * Unit tests for the shapes a three-way version merge compares.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Branch
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Branch;

use OCA\Buildiq\Service\Branch\MergeUnitForms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Canonical forms ignore key order but keep list order, items are keyed by id,
 * keys come target first, and a schema splits into its properties and the rest.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
 */
#[CoversClass(MergeUnitForms::class)]
final class MergeUnitFormsTest extends TestCase {

	/**
	 * The helper under test.
	 *
	 * @var MergeUnitForms
	 */
	private MergeUnitForms $forms;

	/**
	 * Set up the helper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->forms = new MergeUnitForms();
	}//end setUp()

	/**
	 * Object key order is not a difference; list order is.
	 *
	 * @return void
	 */
	public function testCanonicalSortsObjectKeysAndKeepsListOrder(): void {
		$one = $this->forms->canonical(present: true, value: ['b' => 1, 'a' => ['y' => 2, 'x' => 3]]);
		$two = $this->forms->canonical(present: true, value: ['a' => ['x' => 3, 'y' => 2], 'b' => 1]);
		self::assertSame($one, $two);
		self::assertSame('{"a":{"x":3,"y":2},"b":1}', $one);

		self::assertNotSame(
			$this->forms->canonical(present: true, value: [1, 2]),
			$this->forms->canonical(present: true, value: [2, 1])
		);
	}//end testCanonicalSortsObjectKeysAndKeepsListOrder()

	/**
	 * An absent unit has its own marker, distinct from null.
	 *
	 * @return void
	 */
	public function testCanonicalMarksAbsence(): void {
		self::assertSame('absent', $this->forms->canonical(present: false, value: 'ignored'));
		self::assertSame('null', $this->forms->canonical(present: true, value: null));
	}//end testCanonicalMarksAbsence()

	/**
	 * Forms per side tell absent from present.
	 *
	 * @return void
	 */
	public function testFormsOfGivesEachSide(): void {
		$forms = $this->forms->formsOf(
			key: 'title',
			sides: ['base' => ['title' => 'A'], 'source' => [], 'target' => ['title' => 'B']]
		);

		self::assertSame(['base' => '"A"', 'source' => 'absent', 'target' => '"B"'], $forms);
	}//end testFormsOfGivesEachSide()

	/**
	 * Items are keyed by id; an item without a scalar id keeps its position.
	 *
	 * @return void
	 */
	public function testByIdKeysItems(): void {
		$keyed = $this->forms->byId(list: [['id' => 'home'], ['label' => 'x'], ['id' => 7], 'plain']);

		self::assertSame(['home', '#1', 7, '#3'], array_keys($keyed));
		self::assertSame(['label' => 'x'], $keyed['#1']);
		self::assertSame([], $this->forms->byId(list: 'not a list'));
	}//end testByIdKeysItems()

	/**
	 * Keys come from the target, then the source, then the base, each once.
	 *
	 * @return void
	 */
	public function testOrderedKeysTargetFirst(): void {
		$keys = $this->forms->orderedKeys(
			sides: ['base' => ['a' => 1, 'd' => 1], 'source' => ['c' => 1, 'a' => 1], 'target' => ['b' => 1, 'a' => 1]]
		);

		self::assertSame(['b', 'a', 'c', 'd'], $keys);
	}//end testOrderedKeysTargetFirst()

	/**
	 * A schema splits into its properties and the rest; a missing one is null.
	 *
	 * @return void
	 */
	public function testSplitSchema(): void {
		$split = $this->forms->splitSchema(
			schemas: ['permit' => ['title' => 'Permit', 'properties' => ['name' => ['type' => 'string']]], 'bad' => 'x'],
			slug: 'permit'
		);

		self::assertSame(['meta' => ['title' => 'Permit'], 'properties' => ['name' => ['type' => 'string']]], $split);
		self::assertNull($this->forms->splitSchema(schemas: ['bad' => 'x'], slug: 'bad'));
		self::assertNull($this->forms->splitSchema(schemas: [], slug: 'permit'));
		self::assertSame(
			['meta' => ['title' => 'T'], 'properties' => []],
			$this->forms->splitSchema(schemas: ['t' => ['title' => 'T']], slug: 't')
		);
	}//end testSplitSchema()

	/**
	 * Schema sides put the rest under the slug and each property under `<slug>.<name>`.
	 *
	 * @return void
	 */
	public function testSchemaSidesQualifiesProperties(): void {
		$side = ['meta' => ['title' => 'P'], 'properties' => ['name' => ['type' => 'string']]];
		$sides = $this->forms->schemaSides(
			slug: 'permit',
			split: ['base' => $side, 'source' => $side, 'target' => ['meta' => ['title' => 'Q'], 'properties' => []]]
		);

		self::assertSame(['permit' => ['title' => 'Q']], $sides['meta']['target']);
		self::assertSame(['permit.name' => ['type' => 'string']], $sides['qualified']['source']);
		self::assertSame([], $sides['qualified']['target']);
	}//end testSchemaSidesQualifiesProperties()
}//end class
