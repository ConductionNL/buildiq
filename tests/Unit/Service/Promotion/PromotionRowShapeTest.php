<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Promotion;

use JsonSerializable;
use OCA\Buildiq\Service\Promotion\PromotionRowShape;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Reading uuids, schemas and arrays out of promoted rows.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class PromotionRowShapeTest extends TestCase {

	/**
	 * A uuid comes from an array's id or uuid, or from an entity.
	 *
	 * @return void
	 */
	public function testExtractUuid(): void {
		$rows = new PromotionRowShape(logger: new NullLogger());
		$entity = new class implements JsonSerializable {
			/**
			 * The serialised row.
			 *
			 * @return array<string,string>
			 */
			public function jsonSerialize(): array {
				return ['uuid' => 'from-json'];
			}
		};

		self::assertSame('a', $rows->extractUuid(row: ['id' => 'a', 'uuid' => 'b']));
		self::assertSame('b', $rows->extractUuid(row: ['uuid' => 'b']));
		self::assertSame('from-json', $rows->extractUuid(row: $entity));
		self::assertSame('', $rows->extractUuid(row: 42));
		self::assertSame(['uuid' => 'from-json'], $rows->normaliseObjectArray(object: $entity));
		self::assertSame([], $rows->normaliseObjectArray(object: 'x'));
	}//end testExtractUuid()

	/**
	 * The schema comes from the payload's @self first, else from the entity's getSchema().
	 *
	 * @return void
	 */
	public function testExtractSchemaSlug(): void {
		$rows = new PromotionRowShape(logger: new NullLogger());
		$entity = new class {
			/**
			 * The entity's schema.
			 *
			 * @return string
			 */
			public function getSchema(): string {
				return 'from-entity';
			}
		};

		self::assertSame('from-self', $rows->extractSchemaSlug(row: $entity, payload: ['@self' => ['schema' => 'from-self']]));
		self::assertSame('from-entity', $rows->extractSchemaSlug(row: $entity, payload: []));
		self::assertNull($rows->extractSchemaSlug(row: [], payload: ['@self' => ['schema' => '']]));
		self::assertNull($rows->stringOrNull(value: ''));
		self::assertSame('x', $rows->stringOrNull(value: 'x'));
	}//end testExtractSchemaSlug()
}//end class
