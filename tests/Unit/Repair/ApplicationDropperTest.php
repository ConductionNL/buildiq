<?php

/**
 * ApplicationDropperTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Repair
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Repair;

use OCA\Buildiq\Repair\ApplicationDropper;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Service\RegisterService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see ApplicationDropper}. The whole migration is covered through MigrateToVersionedModelTest.
 */
class ApplicationDropperTest extends TestCase {
	/**
	 * The object service.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * The register service.
	 *
	 * @var RegisterService&MockObject
	 */
	private RegisterService&MockObject $registerService;

	/**
	 * The register mapper.
	 *
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * The output.
	 *
	 * @var IOutput&MockObject
	 */
	private IOutput&MockObject $output;

	/**
	 * Build the mocks; elevated work runs straight away.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService   = $this->createMock(ObjectServiceInterface::class);
		$this->registerService = $this->createMock(RegisterService::class);
		$this->registerMapper  = $this->createMock(RegisterMapper::class);
		$this->output          = $this->createMock(IOutput::class);
		$this->objectService->method('runAsSystem')->willReturnCallback(static fn (callable $work): mixed => $work());
	}//end setUp()

	/**
	 * The dropper under test.
	 *
	 * @return ApplicationDropper
	 */
	private function dropper(): ApplicationDropper {
		return new ApplicationDropper(
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objectService,
			registerService: $this->registerService,
			registerMapper: $this->registerMapper
		);
	}//end dropper()

	/**
	 * A row without a slug fails and touches nothing.
	 *
	 * @return void
	 */
	public function testARowWithoutASlugFails(): void {
		$this->registerMapper->expects($this->never())->method('find');
		$this->objectService->expects($this->never())->method('deleteObject');

		$this->assertSame(ApplicationDropper::ROW_FAILED, $this->dropper()->drop(application: ['id' => 'u-1'], output: $this->output));
	}//end testARowWithoutASlugFails()

	/**
	 * With no per-app register, the row is deleted by its uuid.
	 *
	 * @return void
	 */
	public function testARowWithoutARegisterIsDeleted(): void {
		$this->registerMapper->method('find')->willThrowException(new \RuntimeException('not found'));
		$this->registerService->expects($this->never())->method('delete');
		$this->objectService->expects($this->once())->method('deleteObject');
		$this->output->expects($this->once())->method('info')->with($this->stringContains("dropped Application 'demo'"));

		$this->assertSame(ApplicationDropper::ROW_OK, $this->dropper()->drop(application: ['slug' => 'demo', 'id' => 'u-1'], output: $this->output));
	}//end testARowWithoutARegisterIsDeleted()

	/**
	 * A register that cannot be dropped keeps the row and fails.
	 *
	 * @return void
	 */
	public function testARegisterThatCannotBeDroppedKeepsTheRow(): void {
		$this->registerMapper->method('find')->willReturn($this->createMock(Register::class));
		$this->registerService->method('delete')->willThrowException(new \RuntimeException('locked'));
		$this->objectService->expects($this->never())->method('deleteObject');
		$this->output->expects($this->once())->method('warning')->with($this->stringContains('Application row NOT deleted'));

		$this->assertSame(ApplicationDropper::ROW_FAILED, $this->dropper()->drop(application: ['slug' => 'demo', 'id' => 'u-1'], output: $this->output));
	}//end testARegisterThatCannotBeDroppedKeepsTheRow()

	/**
	 * A row without a uuid cannot be deleted and fails.
	 *
	 * @return void
	 */
	public function testARowWithoutAUuidFails(): void {
		$this->registerMapper->method('find')->willThrowException(new \RuntimeException('not found'));
		$this->objectService->expects($this->never())->method('deleteObject');

		$this->assertSame(ApplicationDropper::ROW_FAILED, $this->dropper()->drop(application: ['slug' => 'demo'], output: $this->output));
	}//end testARowWithoutAUuidFails()
}//end class
