<?php

/**
 * Unit tests for ObjectRecord: the coercion of an OpenRegister result entry to an array.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <dev@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ObjectRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An entry is an array, serialises to one, or exposes one through getObject().
 */
#[CoversClass(ObjectRecord::class)]
final class ObjectRecordCoercionTest extends TestCase {

	/**
	 * An entry that serialises to an array.
	 *
	 * @param array<string,mixed> $data The serialised data.
	 *
	 * @return object
	 */
	private static function serialisable(array $data): object {
		return new class($data) implements \JsonSerializable {
			public function __construct(private array $data) {
			}

			public function jsonSerialize(): array {
				return $this->data;
			}
		};
	}//end serialisable()

	/**
	 * An array stays as it is, a serialisable entry yields its array, anything else is null.
	 *
	 * @return void
	 */
	public function testArrayOrNullTakesAnArrayOrASerialisedEntry(): void {
		self::assertSame(['a' => 1], ObjectRecord::arrayOrNull(object: ['a' => 1]));
		self::assertSame(['b' => 2], ObjectRecord::arrayOrNull(object: self::serialisable(data: ['b' => 2])));
		self::assertNull(ObjectRecord::arrayOrNull(object: 'text'));
		self::assertNull(ObjectRecord::arrayOrNull(object: new \stdClass()));
	}//end testArrayOrNullTakesAnArrayOrASerialisedEntry()

	/**
	 * `serialised` falls back to an empty array.
	 *
	 * @return void
	 */
	public function testSerialisedFallsBackToAnEmptyArray(): void {
		self::assertSame(['b' => 2], ObjectRecord::serialised(object: self::serialisable(data: ['b' => 2])));
		self::assertSame([], ObjectRecord::serialised(object: null));
	}//end testSerialisedFallsBackToAnEmptyArray()

	/**
	 * `toArray` reads `getObject()` when the entry neither is nor serialises to an array.
	 *
	 * @return void
	 */
	public function testToArrayFallsBackToGetObject(): void {
		$entity = new class {
			public function getObject(): array {
				return ['c' => 3];
			}
		};
		$broken = new class {
			public function getObject(): string {
				return 'not an array';
			}
		};

		self::assertSame(['c' => 3], ObjectRecord::toArray(object: $entity));
		self::assertSame(['a' => 1], ObjectRecord::toArray(object: ['a' => 1]));
		self::assertSame([], ObjectRecord::toArray(object: $broken));
		self::assertSame([], ObjectRecord::toArray(object: 'text'));
	}//end testToArrayFallsBackToGetObject()

	/**
	 * `castArray` casts what is neither an array nor serialisable.
	 *
	 * @return void
	 */
	public function testCastArrayCastsTheRest(): void {
		self::assertSame(['a' => 1], ObjectRecord::castArray(object: ['a' => 1]));
		self::assertSame(['b' => 2], ObjectRecord::castArray(object: self::serialisable(data: ['b' => 2])));
		self::assertSame(['text'], ObjectRecord::castArray(object: 'text'));
		self::assertSame([], ObjectRecord::castArray(object: null));
	}//end testCastArrayCastsTheRest()

	/**
	 * `entityData` prefers getObject(), else the serialised array without its @self block.
	 *
	 * @return void
	 */
	public function testEntityDataPrefersTheObjectAndDropsTheMetadataBlock(): void {
		$withObject = new class {
			public function getObject(): array {
				return ['name' => 'intake'];
			}
		};

		self::assertSame(['name' => 'intake'], ObjectRecord::entityData(entity: $withObject));
		self::assertSame(
			['name' => 'plain'],
			ObjectRecord::entityData(entity: self::serialisable(data: ['name' => 'plain', '@self' => ['id' => 1]]))
		);
		self::assertSame([], ObjectRecord::entityData(entity: new \stdClass()));
	}//end testEntityDataPrefersTheObjectAndDropsTheMetadataBlock()
}//end class
