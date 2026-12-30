<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the Application and version reads of the versions controller.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppVersionRows;
use OCA\Buildiq\Service\RegisterSchemaIds;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Only the application's own versions count, and an unresolvable schema means no rows at all.
 */
#[CoversClass(AppVersionRows::class)]
#[UsesClass(ObjectRecord::class)]
class AppVersionRowsTest extends TestCase {
	/**
	 * Rows over the given object service and id resolver.
	 *
	 * @param ObjectServiceInterface $objects The object service.
	 * @param RegisterSchemaIds      $ids     The id resolver.
	 *
	 * @return AppVersionRows
	 */
	private static function rows(ObjectServiceInterface $objects, RegisterSchemaIds $ids): AppVersionRows {
		return new AppVersionRows(objectService: $objects, ids: $ids, logger: new NullLogger());
	}//end rows()

	/**
	 * A version is found by slug among the application's own rows; another app's row with that slug is not.
	 *
	 * @return void
	 */
	public function testFindsTheApplicationsOwnVersionBySlug(): void {
		$objects = $this->createStub(type: ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturn([
			['id' => 'v-other', 'slug' => 'production', 'application' => 'other-app'],
			['id' => 'v-mine', 'slug' => 'production', 'application' => 'app-uuid'],
		]);
		$rows = self::rows(objects: $objects, ids: $this->createStub(type: RegisterSchemaIds::class));

		$this->assertSame(expected: 'v-mine', actual: $rows->findVersionRowBySlug(application: ['id' => 'app-uuid'], versionSlug: 'production')['id']);
		$this->assertNull(actual: $rows->findVersionRowBySlug(application: ['id' => 'app-uuid'], versionSlug: 'staging'));
		$this->assertCount(expectedCount: 1, haystack: $rows->versionRowsOf(application: ['uuid' => 'app-uuid']));
	}//end testFindsTheApplicationsOwnVersionBySlug()

	/**
	 * When the register or schema cannot be resolved there are no rows and nothing is searched.
	 *
	 * @return void
	 */
	public function testAnUnresolvableSchemaMeansNoRows(): void {
		$ids = $this->createStub(type: RegisterSchemaIds::class);
		$ids->method('registerId')->willThrowException(new RuntimeException('no register'));
		$objects = $this->createMock(type: ObjectServiceInterface::class);
		$objects->expects($this->never())->method('searchObjects');

		$rows = self::rows(objects: $objects, ids: $ids);

		$this->assertNull(actual: $rows->versionRowsOf(application: ['id' => 'app-uuid']));
		$this->assertNull(actual: $rows->findVersionRowBySlug(application: ['id' => 'app-uuid'], versionSlug: 'production'));
	}//end testAnUnresolvableSchemaMeansNoRows()
}//end class
