<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for DemoRecordValues on times, minimums and malformed nested shapes.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\DemoRecordValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Time formats, a minimum above the record number, and non-array items/properties.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(DemoRecordValues::class)]
final class DemoRecordValuesShapesCoverageTest extends TestCase {

	/**
	 * A time property gets a fixed time; a number below its minimum is raised to it.
	 *
	 * @return void
	 */
	public function testTimeAndMinimum(): void {
		$record = (new DemoRecordValues(2))->record(
			[
				'opens' => ['type' => 'string', 'format' => 'time'],
				'age' => ['type' => 'integer', 'minimum' => 18],
				'score' => ['type' => 'number', 'minimum' => 1],
			],
			[]
		);

		$this->assertSame(['opens' => '09:00:00', 'age' => 18, 'score' => 2.0], $record);

	}//end testTimeAndMinimum()

	/**
	 * A required list whose items are not a schema gets items made from an empty (string) schema.
	 *
	 * @return void
	 */
	public function testListWithNonArrayItemsUsesTextItems(): void {
		$record = (new DemoRecordValues(1))->record(['tags' => ['type' => 'array', 'minItems' => 2, 'items' => 'string']], ['tags']);

		$this->assertSame(['tags' => ['Demo tags 1', 'Demo tags 1']], $record);

	}//end testListWithNonArrayItemsUsesTextItems()

	/**
	 * A required object whose properties are not a map becomes an empty object.
	 *
	 * @return void
	 */
	public function testObjectWithNonArrayPropertiesIsEmptyObject(): void {
		$record = (new DemoRecordValues(1))->record(['meta' => ['type' => 'object', 'properties' => 'none']], ['meta']);

		$this->assertInstanceOf(stdClass::class, $record['meta']);
		$this->assertSame([], get_object_vars($record['meta']));

	}//end testObjectWithNonArrayPropertiesIsEmptyObject()

	/**
	 * A required object whose own required property cannot be filled makes the record unfillable.
	 *
	 * @return void
	 */
	public function testObjectWithUnfillableRequiredPropertyFailsTheRecord(): void {
		$record = (new DemoRecordValues(1))->record(
			[
				'adres' => [
					'type' => 'object',
					'properties' => ['postcode' => ['type' => 'string', 'pattern' => '^[0-9]{4}[A-Z]{2}$']],
					'required' => ['postcode'],
				],
			],
			['adres']
		);

		$this->assertNull($record);

	}//end testObjectWithUnfillableRequiredPropertyFailsTheRecord()

	/**
	 * A property that is not an object is skipped, required or not.
	 *
	 * @return void
	 */
	public function testAPropertyThatIsNotAnObjectIsSkipped(): void {
		$record = (new DemoRecordValues(1))->record(['a' => 'junk', 'b' => 5], ['a', 'b']);

		$this->assertSame([], $record);
	}//end testAPropertyThatIsNotAnObjectIsSkipped()

	/**
	 * A maximum length of zero empties the text; a number equal to its exclusive minimum steps above it.
	 *
	 * @return void
	 */
	public function testAZeroMaxLengthAndAnExclusiveMinimumAtTheNumber(): void {
		$record = (new DemoRecordValues(3))->record(
			[
				'code' => ['type' => 'string', 'maxLength' => 0],
				'floor' => ['type' => 'integer', 'exclusiveMinimum' => 3],
			],
			[]
		);

		$this->assertSame(['code' => '', 'floor' => 4], $record);
	}//end testAZeroMaxLengthAndAnExclusiveMinimumAtTheNumber()

}//end class
