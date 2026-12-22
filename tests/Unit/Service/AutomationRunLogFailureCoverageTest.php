<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;
use OCA\Buildiq\Service\AutomationRunLog;
use OCA\Buildiq\Service\RuleSetRunSteps;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * AutomationRunLog: a recorder failure is logged, never thrown; a decision
 * without an object starts a fresh run; a non-array `@self` is ignored.
 */
#[CoversClass(AutomationRunLog::class)]
#[UsesClass(RuleSetRunSteps::class)]
#[UsesClass(ObjectRecord::class)]
final class AutomationRunLogFailureCoverageTest extends TestCase {

	/**
	 * A failing recorder on an approval request is logged against the automation.
	 *
	 * @return void
	 */
	public function testApprovalRequestedFailureIsLogged(): void {
		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->method('start')->willThrowException(new RuntimeException('db gone'));
		$recorder->expects($this->never())->method('finish');

		$this->log($recorder, $this->expectLoggedError('aut-one', 'db gone'))
			->approvalRequested(['slug' => 'aut-one'], 'lifecycle-transition', ['schema' => 'case', 'uuid' => 'obj-1'], 'alice');
	}

	/**
	 * A failing recorder on an approval decision is logged.
	 *
	 * @return void
	 */
	public function testApprovalDecidedFailureIsLogged(): void {
		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->method('runsOf')->willThrowException(new RuntimeException('read failed'));
		$recorder->expects($this->never())->method('complete');

		$this->log($recorder, $this->expectLoggedError('aut-two', 'read failed'))
			->approvalDecided(['slug' => 'aut-two', 'id' => 'auto-uuid'], 'obj-1', true, []);
	}

	/**
	 * A decision on no object never looks for a waiting run: a fresh run is started and finished.
	 *
	 * @return void
	 */
	public function testApprovalDecidedWithoutObjectStartsFreshRun(): void {
		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->expects($this->never())->method('runsOf');
		$recorder->expects($this->once())->method('start')
			->with($this->anything(), 'lifecycle-transition', ['schema' => '', 'uuid' => ''], '')
			->willReturn(['id' => 'run-1']);
		$recorder->method('step')->willReturnArgument(0);
		$recorder->expects($this->once())->method('finish')->with(['id' => 'run-1'], 'failed', 'Rejected');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('error');

		$this->log($recorder, $logger)->approvalDecided(['id' => 'auto-uuid'], '', false, [
			['action' => 'notify', 'outcome' => 'failed', 'message' => 'Rejected'],
		]);
	}

	/**
	 * Non-array rows in the waiting-run page are skipped; the matching waiting run is completed.
	 *
	 * @return void
	 */
	public function testApprovalDecidedSkipsNonArrayRowsAndCompletesWaitingRun(): void {
		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->method('runsOf')->with('auto-uuid', ['outcome' => 'waiting'], 100)->willReturn([
			'results' => [
				'garbage',
				['id' => 'run-other', 'outcome' => 'waiting', 'subject' => ['uuid' => 'obj-2']],
				['id' => 'run-mine', 'outcome' => 'waiting', 'subject' => ['uuid' => 'obj-1']],
			],
		]);
		$recorder->expects($this->once())->method('complete')
			->with('run-mine', 'succeeded', [['action' => 'approval', 'outcome' => 'succeeded', 'message' => 'Approved']], null)
			->willReturn(true);
		$recorder->expects($this->never())->method('start');

		$this->log($recorder, $this->createMock(LoggerInterface::class))
			->approvalDecided(['id' => 'auto-uuid'], 'obj-1', true, []);
	}

	/**
	 * A failing recorder on a generated document is logged.
	 *
	 * @return void
	 */
	public function testDocumentGeneratedFailureIsLogged(): void {
		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->method('start')->willThrowException(new RuntimeException('no space'));

		$this->log($recorder, $this->expectLoggedError('aut-doc', 'no space'))
			->documentGenerated(['slug' => 'aut-doc'], 'manual', ['schema' => 'case', 'uuid' => 'obj-9'], null);
	}

	/**
	 * A manual run whose `@self` is not an array takes the uuid from the payload.
	 *
	 * @return void
	 */
	public function testRuleSetRanIgnoresNonArraySelf(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willReturn([
			'results' => [
				['id' => 'auto-uuid', 'provenance' => ['ruleSetSlug' => 'aut-x'], 'trigger' => ['schema' => 'case']],
			],
		]);

		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->expects($this->once())->method('start')
			->with($this->anything(), 'manual', ['schema' => 'case', 'uuid' => 'obj-7'], 'bob')
			->willReturn(['id' => 'run-2']);
		$recorder->expects($this->once())->method('finish')->with(['id' => 'run-2'], 'skipped', $this->anything());

		$log = new AutomationRunLog($recorder, $objects, $this->createMock(LoggerInterface::class));
		$log->ruleSetRan('aut-x', ['@self' => 'not-an-array', 'uuid' => 'obj-7'], ['triggeredRules' => [], 'errors' => []], ['rules' => [], 'actor' => 'bob']);
	}

	/**
	 * Build the log.
	 *
	 * @param AutomationRunRecorderInterface $recorder The recorder.
	 * @param LoggerInterface                $logger   The logger.
	 *
	 * @return AutomationRunLog
	 */
	private function log(AutomationRunRecorderInterface $recorder, LoggerInterface $logger): AutomationRunLog {
		return new AutomationRunLog($recorder, $this->createMock(ObjectServiceInterface::class), $logger);
	}

	/**
	 * A logger that expects one error naming the automation and the cause.
	 *
	 * @param string $automation The automation slug.
	 * @param string $cause      The exception message.
	 *
	 * @return LoggerInterface
	 */
	private function expectLoggedError(string $automation, string $cause): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'Buildiq: the run of automation ' . $automation . ' could not be recorded: ' . $cause,
			$this->callback(static fn (array $ctx): bool => $ctx['exception'] instanceof RuntimeException)
		);
		return $logger;
	}
}
