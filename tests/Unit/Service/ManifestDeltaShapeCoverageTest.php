<?php

/**
 * ManifestDeltaShape coverage test.
 *
 * Keys print into orphan paths the way JS prints them in a template string
 * (`undefined`, `true`, `false`, `[object Object]`), a value that cannot key an
 * entry has no lookup key, a non-object entry has no identifying field, and a
 * base that is not a JSON object is replaced by the delta.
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

use OCA\Buildiq\Service\ManifestDeltaMerger;
use OCA\Buildiq\Service\ManifestDeltaShape;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers ManifestDeltaShape and the merger paths that reach its edge cases.
 */
#[CoversClass(ManifestDeltaShape::class)]
#[CoversClass(ManifestDeltaMerger::class)]
final class ManifestDeltaShapeCoverageTest extends TestCase {

	/**
	 * Path segments follow JS template-string printing.
	 *
	 * @return void
	 */
	public function testPathPartPrintsLikeJs(): void {
		$shape = new ManifestDeltaShape();

		$this->assertSame('undefined', $shape->pathPart(value: null));
		$this->assertSame('true', $shape->pathPart(value: true));
		$this->assertSame('false', $shape->pathPart(value: false));
		$this->assertSame('7', $shape->pathPart(value: 7));
		$this->assertSame('home', $shape->pathPart(value: 'home'));
		$this->assertSame('[object Object]', $shape->pathPart(value: ['a' => 1]));
	}//end testPathPartPrintsLikeJs()

	/**
	 * Only scalars have a lookup key, and 1 and "1" differ.
	 *
	 * @return void
	 */
	public function testLookupOfKeysOnlyScalars(): void {
		$shape = new ManifestDeltaShape();

		$this->assertNull($shape->lookupOf(value: null));
		$this->assertNull($shape->lookupOf(value: ['id' => 1]));
		$this->assertSame('int:1', $shape->lookupOf(value: 1));
		$this->assertSame('string:"1"', $shape->lookupOf(value: '1'));
	}//end testLookupOfKeysOnlyScalars()

	/**
	 * A non-object entry has no identifying field.
	 *
	 * @return void
	 */
	public function testFieldOfANonObjectIsNull(): void {
		$shape = new ManifestDeltaShape();

		$this->assertNull($shape->fieldOf(entry: 'home', keyField: 'id'));
		$this->assertNull($shape->fieldOf(entry: [1, 2], keyField: 'id'));
		$this->assertSame('home', $shape->fieldOf(entry: ['id' => 'home'], keyField: 'id'));
	}//end testFieldOfANonObjectIsNull()

	/**
	 * Removing entries by keys that match nothing reports JS-printed orphan paths.
	 *
	 * @return void
	 */
	public function testOrphanPathsPrintUnmatchedKeysLikeJs(): void {
		$result = (new ManifestDeltaMerger())->merge(
			base: ['pages' => [['id' => 'home']]],
			delta: ['pages' => [
				['id' => null, '$op' => 'remove'],
				['id' => true, '$op' => 'remove'],
				['id' => false, '$op' => 'remove'],
				['id' => ['x' => 1], '$op' => 'remove'],
			]]
		);

		$this->assertSame(['pages' => [['id' => 'home']]], $result['manifest']);
		$this->assertSame(
			['pages/undefined', 'pages/true', 'pages/false', 'pages/[object Object]'],
			$result['orphanedDeltaPaths']
		);
	}//end testOrphanPathsPrintUnmatchedKeysLikeJs()

	/**
	 * An order keeps base entries that carry no key after the ordered ones.
	 *
	 * @return void
	 */
	public function testAnOrderKeepsUnkeyedEntriesAfterTheOrderedOnes(): void {
		$result = (new ManifestDeltaMerger())->merge(
			base: ['pages' => ['loose', ['id' => 'a'], ['id' => 'b']]],
			delta: ['__order' => ['pages' => ['b', 'a']]]
		);

		$this->assertSame(['pages' => [['id' => 'b'], ['id' => 'a'], 'loose']], $result['manifest']);
	}//end testAnOrderKeepsUnkeyedEntriesAfterTheOrderedOnes()

	/**
	 * A base that is a list, not an object, is replaced by the delta.
	 *
	 * @return void
	 */
	public function testAListBaseIsReplacedByTheDelta(): void {
		$result = (new ManifestDeltaMerger())->merge(base: ['a', 'b'], delta: ['title' => 'X']);

		$this->assertSame(['manifest' => ['title' => 'X'], 'orphanedDeltaPaths' => []], $result);
	}//end testAListBaseIsReplacedByTheDelta()
}//end class
