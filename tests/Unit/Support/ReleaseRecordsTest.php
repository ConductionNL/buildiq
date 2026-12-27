<?php

/**
 * Release Records Test
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ReleaseRecords;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The record reads and writes of a release.
 *
 * @spec openspec/specs/application-versions/spec.md
 */
#[CoversClass(ReleaseRecords::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class ReleaseRecordsTest extends TestCase {

	/**
	 * A missing application is named in the error.
	 *
	 * @return void
	 */
	public function testAMissingApplicationThrows(): void {
		$service = $this->createMock(ObjectServiceInterface::class);
		$service->method('find')->willReturn(null);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Application app-1 does not exist.');
		(new ReleaseRecords(objectService: $service))->application(applicationUuid: 'app-1');
	}//end testAMissingApplicationThrows()

	/**
	 * A missing version is named in the error.
	 *
	 * @return void
	 */
	public function testAMissingVersionThrows(): void {
		$service = $this->createMock(ObjectServiceInterface::class);
		$service->method('find')->willReturn(null);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('ApplicationVersion v-1 does not exist.');
		(new ReleaseRecords(objectService: $service))->version(versionUuid: 'v-1');
	}//end testAMissingVersionThrows()

	/**
	 * Nothing is looked up or written when there was no previous production,
	 * or when the previous production is the version being released.
	 *
	 * @return void
	 */
	public function testNoPreviousProductionArchivesNothing(): void {
		$service = $this->createMock(ObjectServiceInterface::class);
		$service->expects($this->never())->method('find');
		$service->expects($this->never())->method('saveObject');

		$records = new ReleaseRecords(objectService: $service);
		$this->assertNull($records->archivePrevious(previousProduction: '', versionUuid: 'v-2'));
		$this->assertNull($records->archivePrevious(previousProduction: 'v-2', versionUuid: 'v-2'));
	}//end testNoPreviousProductionArchivesNothing()

	/**
	 * A previous production that is a draft stays a draft, and one that is
	 * gone is skipped.
	 *
	 * @return void
	 */
	public function testADraftOrMissingPreviousProductionIsNotArchived(): void {
		$service = $this->createMock(ObjectServiceInterface::class);
		$service->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(data: ['status' => 'draft']),
			null
		);
		$service->expects($this->never())->method('saveObject');

		$records = new ReleaseRecords(objectService: $service);
		$this->assertNull($records->archivePrevious(previousProduction: 'v-1', versionUuid: 'v-2'));
		$this->assertNull($records->archivePrevious(previousProduction: 'v-1', versionUuid: 'v-2'));
	}//end testADraftOrMissingPreviousProductionIsNotArchived()

	/**
	 * A published previous production is saved as archived and reported.
	 *
	 * @return void
	 */
	public function testAPublishedPreviousProductionIsArchived(): void {
		$service = $this->createMock(ObjectServiceInterface::class);
		$service->method('find')->willReturn($this->entity(data: ['status' => 'published', '@self' => ['id' => 'x']]));
		$saved = [];
		$service->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved) {
				$saved = $object;
				return $this->entity(data: $object);
			}
		);

		$records = new ReleaseRecords(objectService: $service);
		$this->assertSame('v-1', $records->archivePrevious(previousProduction: 'v-1', versionUuid: 'v-2'));
		$this->assertSame(['status' => 'archived'], $saved);
	}//end testAPublishedPreviousProductionIsArchived()

	/**
	 * An object entity double holding the given data.
	 *
	 * @param array<string,mixed> $data The entity data.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn($data);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()
}//end class
