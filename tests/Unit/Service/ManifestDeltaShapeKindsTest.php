<?php

/**
 * ManifestDeltaShape kind tests.
 *
 * A JSON object is an array with string keys (or an empty array), a JSON array
 * is a list, only scalars can identify an entry, the lookup key keeps `1` and
 * `"1"` apart, and a child path joins its parent with a slash.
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

use OCA\Buildiq\Service\ManifestDeltaShape;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers the kind checks and key helpers of ManifestDeltaShape.
 */
#[CoversClass(ManifestDeltaShape::class)]
final class ManifestDeltaShapeKindsTest extends TestCase {

	/**
	 * An object is a keyed array or an empty array; a list and a scalar are not.
	 *
	 * @return void
	 */
	public function testIsObjectAcceptsKeyedAndEmptyArraysOnly(): void {
		$shape = new ManifestDeltaShape();

		$this->assertTrue($shape->isObject(value: ['id' => 'home']));
		$this->assertTrue($shape->isObject(value: []));
		$this->assertFalse($shape->isObject(value: ['a', 'b']));
		$this->assertFalse($shape->isObject(value: 'home'));
		$this->assertFalse($shape->isObject(value: null));
	}//end testIsObjectAcceptsKeyedAndEmptyArraysOnly()

	/**
	 * A list is a sequential array, the empty array included; a keyed array is not.
	 *
	 * @return void
	 */
	public function testIsListAcceptsSequentialArraysOnly(): void {
		$shape = new ManifestDeltaShape();

		$this->assertTrue($shape->isList(value: ['a', 'b']));
		$this->assertTrue($shape->isList(value: []));
		$this->assertFalse($shape->isList(value: ['id' => 'home']));
		$this->assertFalse($shape->isList(value: [1 => 'a']));
		$this->assertFalse($shape->isList(value: 'a'));
	}//end testIsListAcceptsSequentialArraysOnly()

	/**
	 * Strings, numbers and booleans can identify an entry; null and arrays cannot.
	 *
	 * @return void
	 */
	public function testKeyableAcceptsScalarsOnly(): void {
		$shape = new ManifestDeltaShape();

		foreach (['home', 7, 1.5, true, false] as $value) {
			$this->assertTrue($shape->keyable(value: $value));
		}

		$this->assertFalse($shape->keyable(value: null));
		$this->assertFalse($shape->keyable(value: ['a']));
	}//end testKeyableAcceptsScalarsOnly()

	/**
	 * The lookup key carries the type, so 1 and "1" stay apart.
	 *
	 * @return void
	 */
	public function testKeyOfKeepsTheTypeApart(): void {
		$shape = new ManifestDeltaShape();

		$this->assertSame('int:1', $shape->keyOf(value: 1));
		$this->assertSame('string:"1"', $shape->keyOf(value: '1'));
		$this->assertNotSame($shape->keyOf(value: 1), $shape->keyOf(value: '1'));
	}//end testKeyOfKeepsTheTypeApart()

	/**
	 * A child path joins its parent with a slash, and a root child is the bare key.
	 *
	 * @return void
	 */
	public function testChildPathJoinsWithASlash(): void {
		$shape = new ManifestDeltaShape();

		$this->assertSame('pages/home', $shape->childPath(path: 'pages', key: 'home'));
		$this->assertSame('pages', $shape->childPath(path: '', key: 'pages'));
	}//end testChildPathJoinsWithASlash()
}//end class
