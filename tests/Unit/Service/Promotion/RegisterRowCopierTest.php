<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Promotion;

use OCA\Buildiq\Service\Promotion\PromotionRowShape;
use OCA\Buildiq\Service\Promotion\RegisterRowCopier;
use OCA\Buildiq\Service\RegisterRowReader;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Emptying and filling a target version's register.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class RegisterRowCopierTest extends TestCase {

	/**
	 * An object entity carrying the payload.
	 *
	 * @param array<string,mixed> $payload The object payload.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($payload);
		return $entity;
	}//end entity()

	/**
	 * A copied row loses its identity and lands in the target version's own schema.
	 *
	 * @return void
	 */
	public function testCopyStripsIdentityAndMapsTheSchema(): void {
		$reader = $this->createMock(RegisterRowReader::class);
		$reader->method('rowsInRegister')->willReturn([['id' => 'r-1', 'uuid' => 'r-1', 'title' => 'T', '@self' => ['schema' => 'old-schema']]]);
		$saved   = [];
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$saved): ObjectEntity {
				$saved[] = [$object, $options->target->register, $options->target->schema];
				return self::entity(payload: $object);
			}
		);

		$copier = new RegisterRowCopier(objectService: $objects, registerMapper: $this->createMock(RegisterMapper::class), rowReader: $reader, rows: new PromotionRowShape(logger: new NullLogger()));
		$copier->copyRowsFromSource(source: ['register' => 'src'], target: ['register' => 'dst'], schemaIds: ['old-schema' => 'new-schema']);

		self::assertSame([[['title' => 'T'], 'dst', 'new-schema']], $saved);
	}//end testCopyStripsIdentityAndMapsTheSchema()

	/**
	 * Wiping deletes every row with a uuid, and a target without a register touches nothing.
	 *
	 * @return void
	 */
	public function testWipeDeletesEveryRowWithAUuid(): void {
		$reader = $this->createMock(RegisterRowReader::class);
		$reader->method('rowsInRegister')->willReturn([['id' => 'r-1'], ['title' => 'no id'], ['uuid' => 'r-2']]);
		$deleted = [];
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('deleteObject')->willReturnCallback(
			function ($deletion) use (&$deleted): bool {
				$deleted[] = $deletion->uuid;
				return true;
			}
		);
		$mapper = $this->createMock(RegisterMapper::class);
		$mapper->expects(self::once())->method('find');

		$copier = new RegisterRowCopier(objectService: $objects, registerMapper: $mapper, rowReader: $reader, rows: new PromotionRowShape(logger: new NullLogger()));
		$copier->wipeTargetRegister(target: ['register' => '']);
		$copier->wipeTargetRegister(target: ['register' => 'dst']);

		self::assertSame(['r-1', 'r-2'], $deleted);
	}//end testWipeDeletesEveryRowWithAUuid()
}//end class
