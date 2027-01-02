<?php

/**
 * ObjectRecord::uuid() answers what IconService's own extractUuid() answered before.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ObjectRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The fixture holds the recorded inputs and the old extractUuid() answers.
 */
#[CoversClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class ObjectRecordUuidTest extends TestCase {

	/**
	 * Every recorded record answers the recorded uuid.
	 *
	 * @return void
	 */
	public function testUuidAnswersAsTheFormerCopy(): void {
		$golden = json_decode((string)file_get_contents(__DIR__ . '/../../Fixtures/object-record-uuid-golden.json'), true);
		$this->assertNotEmpty(actual: $golden['inputs']);
		foreach ($golden['inputs'] as $name => $record) {
			$this->assertSame(expected: $golden['IconService::extractUuid'][$name], actual: ObjectRecord::uuid(record: $record), message: $name);
		}
	}//end testUuidAnswersAsTheFormerCopy()
	/**
	 * The uuid comes from @self.id, else @self.uuid, else the top-level uuid;
	 * an empty candidate is skipped and a record without one answers null.
	 *
	 * @param array<string,mixed> $record   The record.
	 * @param string|null         $expected The uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-uuid-lifted-from-selfid
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-uuid-lifted-from-selfuuid-when-selfid-is-missing
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-uuid-lifted-from-top-level-uuid-when-self-is-absent
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-empty-string-candidates-are-skipped
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-no-usable-uuid-returns-null
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('records')]
	public function testTheUuidFallsBackInOrder(array $record, ?string $expected): void {
		$this->assertSame(expected: $expected, actual: ObjectRecord::uuid(record: $record));
	}//end testTheUuidFallsBackInOrder()

	/**
	 * The records of the spec's scenarios.
	 *
	 * @return array<string, array{0: array<string,mixed>, 1: string|null}>
	 */
	public static function records(): array {
		return [
			'@self.id' => [['@self' => ['id' => 'abc-123'], 'name' => 'x'], 'abc-123'],
			'@self.uuid without @self.id' => [['@self' => ['uuid' => 'def-456']], 'def-456'],
			'top-level uuid without @self' => [['uuid' => 'ghi-789'], 'ghi-789'],
			'empty @self.id skipped' => [['@self' => ['id' => ''], 'uuid' => 'fallback-uuid'], 'fallback-uuid'],
			'no uuid anywhere' => [['name' => 'x'], null],
		];
	}//end records()

	/**
	 * The id comes from a non-empty @self.id, else the top-level id, else the top-level uuid, else ''.
	 *
	 * @return void
	 */
	public function testTheIdFallsBackFromSelfToIdToUuid(): void {
		$this->assertSame(expected: 's1', actual: ObjectRecord::idOf(record: ['@self' => ['id' => 's1'], 'id' => 'i1']));
		$this->assertSame(expected: 'i1', actual: ObjectRecord::idOf(record: ['@self' => ['id' => ''], 'id' => 'i1']));
		$this->assertSame(expected: 'i1', actual: ObjectRecord::idOf(record: ['@self' => 'not-a-block', 'id' => 'i1']));
		$this->assertSame(expected: 'u1', actual: ObjectRecord::idOf(record: ['uuid' => 'u1']));
		$this->assertSame(expected: '', actual: ObjectRecord::idOf(record: []));
	}//end testTheIdFallsBackFromSelfToIdToUuid()
}//end class
