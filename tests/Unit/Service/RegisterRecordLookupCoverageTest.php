<?php

/**
 * Coverage tests for RegisterRecordLookup.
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

use OCA\Buildiq\Service\RegisterRecordLookup;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\SlugSearch;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for {@see RegisterRecordLookup}.
 */
#[CoversClass(RegisterRecordLookup::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(SlugSearch::class)]
final class RegisterRecordLookupCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var RegisterRecordLookup
	 */
	private RegisterRecordLookup $lookup;

	/**
	 * Set up doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
		$this->lookup  = new RegisterRecordLookup(objectService: $this->objects, logger: $this->logger);
	}//end setUp()

	/**
	 * The first row is read in the buildiq register, as the system, and serialised.
	 *
	 * @return void
	 */
	public function testFirstReadsTheFirstRowAsTheSystem(): void {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn(['slug' => 'a']);
		$this->objects->expects($this->once())->method('searchObjectsBySlug')
			->with('buildiq', 'built-app', ['slug' => 'a'], false, false)
			->willReturn([5 => $entity, 6 => ['slug' => 'b']]);

		$this->assertSame(['slug' => 'a'], $this->lookup->first(schema: 'built-app', filters: ['slug' => 'a']));
	}//end testFirstReadsTheFirstRowAsTheSystem()

	/**
	 * No rows, a count, or a failing search: nothing, and the failure is logged at debug.
	 *
	 * @return void
	 */
	public function testFirstFindsNothing(): void {
		$this->objects->method('searchObjectsBySlug')->willReturnOnConsecutiveCalls(
			[],
			7,
			$this->throwException(new RuntimeException('db gone'))
		);
		$this->logger->expects($this->once())->method('debug')
			->with('RegisterRecordLookup: lookup in {schema} failed: {message}', ['schema' => 's', 'message' => 'db gone']);

		$this->assertNull($this->lookup->first(schema: 's', filters: []));
		$this->assertNull($this->lookup->first(schema: 's', filters: []));
		$this->assertNull($this->lookup->first(schema: 's', filters: []));
	}//end testFirstFindsNothing()

	/**
	 * A uuid lookup filters on `@self.uuid`; an empty uuid reads nothing.
	 *
	 * @return void
	 */
	public function testByUuid(): void {
		$this->objects->expects($this->once())->method('searchObjectsBySlug')
			->with('buildiq', 's', ['@self' => ['uuid' => 'u-1']], false, false)
			->willReturn([['id' => 'u-1']]);

		$this->assertNull($this->lookup->byUuid(schema: 's', uuid: ''));
		$this->assertSame(['id' => 'u-1'], $this->lookup->byUuid(schema: 's', uuid: 'u-1'));
	}//end testByUuid()

	/**
	 * A slug match wins; without one the reference is tried as a uuid.
	 *
	 * @return void
	 */
	public function testBySlugOrUuid(): void {
		$asked = [];
		$this->objects->method('searchObjectsBySlug')->willReturnCallback(
			static function (string $register, string $schema, array $filters) use (&$asked): array {
				$asked[] = $filters;
				if (($filters['slug'] ?? null) === 'by-slug') {
					return [['slug' => 'by-slug']];
				}

				if (($filters['@self']['uuid'] ?? null) === 'u-9') {
					return [['id' => 'u-9']];
				}

				return [];
			}
		);

		$this->assertSame(['slug' => 'by-slug'], $this->lookup->bySlugOrUuid(schema: 's', ref: 'by-slug'));
		$this->assertSame(['id' => 'u-9'], $this->lookup->bySlugOrUuid(schema: 's', ref: 'u-9'));
		$this->assertSame([['slug' => 'by-slug'], ['slug' => 'u-9'], ['@self' => ['uuid' => 'u-9']]], $asked);
	}//end testBySlugOrUuid()
}//end class
