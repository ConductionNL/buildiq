<?php

/**
 * SchemaRowReader unit test.
 *
 * The repair step reads one schema's rows in one register and hands them back
 * as plain arrays, whatever shape the object service returns.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Repair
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

namespace OCA\Buildiq\Tests\Unit\Repair;

use JsonSerializable;
use OCA\Buildiq\Repair\SchemaRowReader;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaRowReader::class)]
#[UsesClass(ObjectRecord::class)]
final class SchemaRowReaderTest extends TestCase {

	/**
	 * The rows are asked by register and schema and each comes back as a plain array.
	 *
	 * @return void
	 */
	public function testRowsAreFilteredAndNormalised(): void {
		$entity = new class implements JsonSerializable {
			/**
			 * The serialised object.
			 *
			 * @return array<string,mixed>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'b'];
			}//end jsonSerialize()
		};
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects($this->once())
			->method('findAll')
			->with(['filters' => ['register' => 3, 'schema' => 9]])
			->willReturn([['id' => 'a'], $entity]);

		$rows = (new SchemaRowReader(objectService: $objects))->rows(registerId: 3, schemaId: 9);

		$this->assertSame(['id' => 'a'], $rows[0]);
		$this->assertCount(2, $rows);
		$this->assertSame(['id' => 'b'], $rows[1]);
	}//end testRowsAreFilteredAndNormalised()

	/**
	 * No rows gives an empty list.
	 *
	 * @return void
	 */
	public function testNoRowsGivesAnEmptyList(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willReturn([]);

		$this->assertSame([], (new SchemaRowReader(objectService: $objects))->rows(registerId: 1, schemaId: 1));
	}//end testNoRowsGivesAnEmptyList()
}//end class
