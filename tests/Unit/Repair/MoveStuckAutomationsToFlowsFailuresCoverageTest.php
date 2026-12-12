<?php

/**
 * Coverage tests for MoveStuckAutomationsToFlows' failure paths.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Repair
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

namespace OCA\Buildiq\Tests\Unit\Repair;

use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Repair\MoveStuckAutomationsToFlows;
use OCA\Buildiq\Service\Automation\AutomationRecords;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure paths of {@see MoveStuckAutomationsToFlows}.
 */
#[CoversClass(MoveStuckAutomationsToFlows::class)]
#[UsesClass(AutomationRecords::class)]
#[UsesClass(ObjectRecord::class)]
final class MoveStuckAutomationsToFlowsFailuresCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var AutomationCompilerServiceInterface&MockObject
	 */
	private AutomationCompilerServiceInterface&MockObject $compiler;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Set up doubles with one stuck manual automation.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects  = $this->createMock(ObjectServiceInterface::class);
		$this->compiler = $this->createMock(AutomationCompilerServiceInterface::class);
		$this->logger   = $this->createMock(LoggerInterface::class);
		$this->objects->method('findAll')->willReturn(
			[
				[
					'uuid'       => 'auto-1',
					'enabled'    => true,
					'trigger'    => ['type' => 'manual'],
					'actions'    => [],
					'provenance' => ['ruleSetSlug' => 'aut-1'],
				],
			]
		);
	}//end setUp()

	/**
	 * The step.
	 *
	 * @return MoveStuckAutomationsToFlows
	 */
	private function step(): MoveStuckAutomationsToFlows {
		return new MoveStuckAutomationsToFlows(objectService: $this->objects, compiler: $this->compiler, logger: $this->logger);
	}//end step()

	/**
	 * The step names what it does.
	 *
	 * @return void
	 */
	public function testName(): void {
		$this->assertSame('Move buildiq automations that never ran onto OpenRegister flows', $this->step()->getName());
	}//end testName()

	/**
	 * An unexpected compile failure disables the automation with a generic reason and empty provenance.
	 *
	 * @return void
	 */
	public function testAnUnexpectedCompileFailureDisables(): void {
		$this->compiler->method('compile')->willThrowException(new RuntimeException('compiler crashed'));
		$this->compiler->expects($this->never())->method('apply');
		$this->logger->expects($this->once())->method('warning')
			->with('MoveStuckAutomationsToFlows: could not recompile "auto-1": compiler crashed');
		$saved = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved): ObjectEntityInterface {
				$saved = $args[0];
				$this->assertSame('auto-1', $args[1]->uuid);
				return $this->createMock(ObjectEntityInterface::class);
			}
		);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')
			->with('MoveStuckAutomationsToFlows: moved 0 automation(s) to flows, disabled 1 with a reason.');

		$this->step()->run($output);

		$this->assertFalse($saved['enabled']);
		$this->assertSame('This automation could not be moved to a flow; open it and save it again.', $saved['disabledReason']);
		$this->assertSame(
			['notificationKeys' => [], 'lifecycleActions' => [], 'scheduleIds' => [], 'openconnectorObjects' => []],
			$saved['provenance']
		);
	}//end testAnUnexpectedCompileFailureDisables()

	/**
	 * A save that fails counts as neither moved nor disabled, and is logged.
	 *
	 * @return void
	 */
	public function testAFailedSaveCountsAsFailed(): void {
		$this->compiler->method('compile')->willReturn(['hash' => 'h']);
		$this->compiler->method('apply')->willReturn(['flowUuid' => 'f']);
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('write refused'));
		$this->logger->expects($this->once())->method('error')
			->with('MoveStuckAutomationsToFlows: could not save "auto-1": write refused');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')
			->with('MoveStuckAutomationsToFlows: moved 0 automation(s) to flows, disabled 0 with a reason.');

		$this->step()->run($output);
	}//end testAFailedSaveCountsAsFailed()
}//end class
