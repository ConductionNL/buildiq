<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests creating and deleting a version's register.

 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Creation;

use OCA\Buildiq\Service\Creation\VersionRegisterProvisioner;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A rollback deletes the version's register, and reports a delete that failed instead of throwing.
 */
#[CoversClass(VersionRegisterProvisioner::class)]
#[UsesClass(RegisterStore::class)]
class VersionRegisterProvisionerTest extends TestCase {
	/**
	 * A provisioner over the given register mapper and register service.
	 *
	 * @param RegisterMapper  $registers The register mapper.
	 * @param RegisterService $service   The register service.
	 *
	 * @return VersionRegisterProvisioner
	 */
	private function provisioner(RegisterMapper $registers, RegisterService $service): VersionRegisterProvisioner {
		return new VersionRegisterProvisioner(
			store: new RegisterStore(
				objectService: $this->createStub(type: ObjectServiceInterface::class),
				registerMapper: $registers,
				schemaMapper: $this->createStub(type: SchemaMapper::class)
			),
			registerService: $service,
			logger: new NullLogger()
		);
	}//end provisioner()

	/**
	 * The register found by slug is deleted through the register service.
	 *
	 * @return void
	 */
	public function testDeleteRegisterDeletesTheFoundRegister(): void {
		$register = $this->createStub(type: Register::class);
		$registers = $this->createMock(type: RegisterMapper::class);
		$registers->expects($this->once())->method('find')->with('openbuild-app-production')->willReturn($register);
		$service = $this->createMock(type: RegisterService::class);
		$service->expects($this->once())->method('delete')->with($register);

		$this->assertTrue(condition: $this->provisioner(registers: $registers, service: $service)->deleteRegister(registerSlug: 'openbuild-app-production'));
	}//end testDeleteRegisterDeletesTheFoundRegister()

	/**
	 * A register that cannot be found is reported as not deleted.
	 *
	 * @return void
	 */
	public function testAFailedDeleteIsReportedNotThrown(): void {
		$registers = $this->createStub(type: RegisterMapper::class);
		$registers->method('find')->willThrowException(new RuntimeException('gone'));

		$this->assertFalse(condition: $this->provisioner(registers: $registers, service: $this->createStub(type: RegisterService::class))->deleteRegister(registerSlug: 'x'));
	}//end testAFailedDeleteIsReportedNotThrown()
}//end class
