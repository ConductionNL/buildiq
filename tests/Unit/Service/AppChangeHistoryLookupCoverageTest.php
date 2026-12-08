<?php

/**
 * Coverage tests for AppChangeHistory's lookups when nothing can be read.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppChangeHistory;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Lookups of {@see AppChangeHistory} when the register or the app cannot be found.
 */
#[CoversClass(AppChangeHistory::class)]
#[UsesClass(ObjectRecord::class)]
final class AppChangeHistoryLookupCoverageTest extends TestCase {

	/**
	 * An unresolvable register reads as unknown: no app, and versions that cannot be read.
	 *
	 * @return void
	 */
	public function testAnUnresolvableRegisterReadsAsUnknown(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects($this->never())->method('searchObjects');
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willThrowException(new RuntimeException('no register'));

		$history = new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $this->createMock(SchemaMapper::class));

		$this->assertNull($history->application(slug: 'permits'));
		$this->assertNull($history->versions(application: ['id' => 'app-uuid']));
		$this->assertFalse($history->available());
	}//end testAnUnresolvableRegisterReadsAsUnknown()

	/**
	 * A slug no app carries is not found; the search is scoped to the register, schema and slug.
	 *
	 * @return void
	 */
	public function testAnUnknownSlugIsNotFound(): void {
		$register = new Register();
		$register->setId(1);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schema = new Schema();
		$schema->setId(2);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects($this->once())->method('searchObjects')
			->with(['@self' => ['register' => 1, 'schema' => 2], 'slug' => 'nobody'])
			->willReturn([]);

		$history = new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas);

		$this->assertNull($history->application(slug: 'nobody'));
	}//end testAnUnknownSlugIsNotFound()

	/**
	 * A search that answers a count instead of rows reads as no rows: no app, and no versions (not unreadable).
	 *
	 * @return void
	 */
	public function testACountAnswerReadsAsNoRows(): void {
		$register = new Register();
		$register->setId(1);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schema = new Schema();
		$schema->setId(2);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturn(3);

		$history = new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas);

		$this->assertNull($history->application(slug: 'permits'));
		$this->assertSame([], $history->versions(application: ['id' => 'app-uuid']));
	}//end testACountAnswerReadsAsNoRows()
}//end class
