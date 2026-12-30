<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the version lookups of the manifest resolver.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ManifestVersionLookup;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The production version reference may be a UUID or an object; a failed read is no version.
 */
#[CoversClass(ManifestVersionLookup::class)]
class ManifestVersionLookupTest extends TestCase {
	/**
	 * A lookup over the given object service.
	 *
	 * @param ObjectServiceInterface $objects The object service.
	 *
	 * @return ManifestVersionLookup
	 */
	private function lookup(ObjectServiceInterface $objects): ManifestVersionLookup {
		return new ManifestVersionLookup(
			objectService: $objects,
			registerMapper: $this->createStub(type: RegisterMapper::class),
			schemaMapper: $this->createStub(type: SchemaMapper::class),
			logger: new NullLogger()
		);
	}//end lookup()

	/**
	 * A string is the UUID, an object gives its uuid or else its id, anything else is empty.
	 *
	 * @return void
	 */
	public function testProductionVersionUuidShapes(): void {
		$lookup = $this->lookup(objects: $this->createStub(type: ObjectServiceInterface::class));

		$this->assertSame(expected: 'v-1', actual: $lookup->extractProductionVersionUuid(application: ['productionVersion' => 'v-1']));
		$this->assertSame(expected: 'v-2', actual: $lookup->extractProductionVersionUuid(application: ['productionVersion' => ['uuid' => 'v-2', 'id' => 'x']]));
		$this->assertSame(expected: 'v-3', actual: $lookup->extractProductionVersionUuid(application: ['productionVersion' => ['id' => 'v-3']]));
		$this->assertSame(expected: '', actual: $lookup->extractProductionVersionUuid(application: ['productionVersion' => 7]));
		$this->assertSame(expected: '', actual: $lookup->extractProductionVersionUuid(application: []));
	}//end testProductionVersionUuidShapes()

	/**
	 * A version that is absent, or whose read throws, is no version.
	 *
	 * @return void
	 */
	public function testAMissingOrFailingVersionIsNull(): void {
		$absent = $this->createStub(type: ObjectServiceInterface::class);
		$absent->method('find')->willReturn(null);
		$failing = $this->createStub(type: ObjectServiceInterface::class);
		$failing->method('find')->willThrowException(new RuntimeException('down'));

		$this->assertNull(actual: $this->lookup(objects: $absent)->findVersionByUuid(uuid: 'v-1'));
		$this->assertNull(actual: $this->lookup(objects: $failing)->findVersionByUuid(uuid: 'v-1'));
	}//end testAMissingOrFailingVersionIsNull()
}//end class
