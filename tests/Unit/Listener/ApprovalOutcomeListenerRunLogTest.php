<?php

/**
 * Unit tests for how ApprovalOutcomeListener resolves its run log from the
 * container when none is injected: once, cached, and never fatally.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;
use OCA\Buildiq\Listener\ApprovalOutcomeListener;
use OCA\Buildiq\Service\AutomationCompilerService;
use OCA\Buildiq\Service\AutomationRunLog;
use OCA\Buildiq\Service\RuleActionDispatcher;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Task;
use OCA\OpenRegister\Db\TaskSequence;
use OCA\OpenRegister\Event\TaskSequenceCompletedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Run log resolution of ApprovalOutcomeListener.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(\OCA\Buildiq\Listener\ApprovalOutcomeListener::class)]
#[UsesClass(\OCA\Buildiq\Listener\LazyObjectService::class)]
#[UsesClass(\OCA\Buildiq\Service\AutomationRunLog::class)]
#[UsesClass(\OCA\Buildiq\Service\RuleSetRunSteps::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
final class ApprovalOutcomeListenerRunLogTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Build the object service answering one automation.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(originalClassName: ObjectServiceInterface::class);
		$this->objectService->method('findAll')->willReturn(
			[['id' => 'a1b2c3d4-0000-4000-8000-000000000001', 'slug' => 'route', 'actions' => []]]
		);
	}//end setUp()

	/**
	 * A run log resolved from the container completes the waiting run, and is
	 * resolved only once across decisions.
	 *
	 * @return void
	 */
	public function testARunLogFromTheContainerIsResolvedOnceAndCompletesTheRun(): void {
		$logger   = $this->createMock(originalClassName: LoggerInterface::class);
		$recorder = $this->createMock(originalClassName: AutomationRunRecorderInterface::class);
		$recorder->method('runsOf')->willReturn(
			['results' => [['id' => 'run-1', 'outcome' => 'waiting', 'subject' => ['uuid' => 'object-1']]], 'total' => 1, 'summary' => []]
		);
		$recorder->expects($this->exactly(2))->method('complete')
			->with('run-1', 'succeeded', $this->isType('array'), null)
			->willReturn(true);
		$runLog = new AutomationRunLog(recorder: $recorder, objectService: $this->objectService, logger: $logger);

		$resolved  = 0;
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($runLog, &$resolved): object {
				if ($id === AutomationRunLog::class) {
					$resolved++;
					return $runLog;
				}

				return $this->objectService;
			}
		);

		$listener = $this->listener(container: $container, logger: $logger);
		$listener->handle($this->approved());
		$listener->handle($this->approved());

		$this->assertSame(expected: 1, actual: $resolved);
	}//end testARunLogFromTheContainerIsResolvedOnceAndCompletesTheRun()

	/**
	 * A run log the container cannot build is logged, and the decision still
	 * goes through without recording.
	 *
	 * @return void
	 */
	public function testAnUnresolvableRunLogIsLoggedAndSkipped(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($id === AutomationRunLog::class) {
					throw new RuntimeException('not registered');
				}

				return $this->objectService;
			}
		);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('Buildiq: automation runs cannot be recorded: not registered');

		$this->listener(container: $container, logger: $logger)->handle($this->approved());
	}//end testAnUnresolvableRunLogIsLoggedAndSkipped()

	/**
	 * The listener without an injected run log.
	 *
	 * @param ContainerInterface $container The container.
	 * @param LoggerInterface    $logger    The logger.
	 *
	 * @return ApprovalOutcomeListener
	 */
	private function listener(ContainerInterface $container, LoggerInterface $logger): ApprovalOutcomeListener {
		return new ApprovalOutcomeListener(
			$container,
			$this->createMock(originalClassName: AutomationCompilerService::class),
			$this->createMock(originalClassName: RuleActionDispatcher::class),
			$logger
		);
	}//end listener()

	/**
	 * The completion event for an approved `aut-route` sequence on object `object-1`.
	 *
	 * @return TaskSequenceCompletedEvent The event.
	 */
	private function approved(): TaskSequenceCompletedEvent {
		$sequence = new TaskSequence();
		$sequence->setChainKey('aut-route');
		$sequence->setAnchorObjectUuid('object-1');
		$finalTask = new Task();
		$finalTask->setOutcome('approved');

		return new TaskSequenceCompletedEvent(sequence: $sequence, finalTask: $finalTask, decider: 'reviewer', statusOnApprove: 'approved');
	}//end approved()
}//end class
