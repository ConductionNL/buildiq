<?php

/**
 * Tests for VersionRegisterTeardown: the register and schema removal of an application deletion.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ApplicationDeletionRun;
use OCA\Buildiq\Service\SchemaReferenceResolver;
use OCA\Buildiq\Service\VersionRegisterTeardown;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A missing register is skipped, a register that cannot be deleted says so, and schemas held elsewhere stay.
 */
#[CoversClass(VersionRegisterTeardown::class)]
final class VersionRegisterTeardownTest extends TestCase {
	/**
	 * The register mapper double.
	 *
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper $registers;

	/**
	 * The register service double.
	 *
	 * @var RegisterService&MockObject
	 */
	private RegisterService $registerService;

	/**
	 * The schema reference resolver double.
	 *
	 * @var SchemaReferenceResolver&MockObject
	 */
	private SchemaReferenceResolver $references;

	/**
	 * The schema mapper double.
	 *
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper $schemas;

	/**
	 * The teardown under test.
	 *
	 * @var VersionRegisterTeardown
	 */
	private VersionRegisterTeardown $teardown;

	/**
	 * Build the teardown over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->registers = $this->createMock(RegisterMapper::class);
		$this->schemas = $this->createMock(SchemaMapper::class);
		$this->registerService = $this->createMock(RegisterService::class);
		$this->references = $this->createMock(SchemaReferenceResolver::class);
		$this->teardown = new VersionRegisterTeardown(
			registerMapper: $this->registers,
			schemaMapper: $this->schemas,
			registerService: $this->registerService,
			schemaReferences: $this->references,
			logger: $this->createMock(LoggerInterface::class),
		);
	}//end setUp()

	/**
	 * A register that is not there is null, not an error.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function testFindVersionRegisterAnswersNullWhenTheRegisterIsGone(): void {
		$this->registers->method('find')->willThrowException(new RuntimeException('gone'));

		self::assertNull($this->teardown->findVersionRegister(slug: 'v1'));
	}//end testFindVersionRegisterAnswersNullWhenTheRegisterIsGone()

	/**
	 * A register is deleted through the register service, and a failure is reported as false.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function testRemoveRegisterReportsWhetherItWasDeleted(): void {
		$register = $this->createMock(Register::class);
		$calls = 0;
		$this->registerService->expects(self::exactly(2))->method('delete')->willReturnCallback(
			function () use (&$calls) {
				$calls++;
				if ($calls === 2) {
					throw new RuntimeException('refused');
				}

				return $this->createMock(Register::class);
			}
		);

		self::assertTrue($this->teardown->removeRegister(register: $register, slug: 'v1'));
		self::assertFalse($this->teardown->removeRegister(register: $register, slug: 'v1'));
	}//end testRemoveRegisterReportsWhetherItWasDeleted()

	/**
	 * Only schemas no other register holds are deleted; an unreadable scan orphans them all.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function testDeleteUnreferencedSchemasKeepsWhatOtherRegistersHold(): void {
		$this->references->method('heldByOtherRegisters')->willReturn(['held']);
		$this->references->method('isReferenced')->willReturnCallback(
			static fn (mixed $schemaId, array $referenced): bool => $schemaId === 2
		);
		$deleted = [];
		$this->schemas->method('find')->willReturnCallback(
			function (mixed $id) use (&$deleted) {
				$deleted[] = $id;
				return $this->createMock(\OCA\OpenRegister\Db\Schema::class);
			}
		);
		$run = new ApplicationDeletionRun(appSlug: 'hello', deleteData: true);

		$this->teardown->deleteUnreferencedSchemas(schemaIds: [1, 2, 3], run: $run);

		self::assertSame([1, 3], $deleted);
		self::assertSame([], $run->orphaned);
	}//end testDeleteUnreferencedSchemasKeepsWhatOtherRegistersHold()

	/**
	 * When the scan of the other registers fails, every schema is reported as orphaned and none is deleted.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function testAFailedReferenceScanOrphansEverySchema(): void {
		$this->references->method('heldByOtherRegisters')->willThrowException(new RuntimeException('scan failed'));
		$this->schemas->expects(self::never())->method('delete');
		$run = new ApplicationDeletionRun(appSlug: 'hello', deleteData: true);

		$this->teardown->deleteUnreferencedSchemas(schemaIds: [1, 2], run: $run);

		self::assertSame(['schema:1', 'schema:2'], $run->orphaned);
	}//end testAFailedReferenceScanOrphansEverySchema()
}//end class
