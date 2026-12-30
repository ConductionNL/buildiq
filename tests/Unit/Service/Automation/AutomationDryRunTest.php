<?php

/**
 * Unit tests for AutomationDryRun.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ConditionActionExecutorInterface;
use OCA\Buildiq\Kernel\Values\DryRunSubject;
use OCA\Buildiq\Service\Automation\AutomationDryRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A dry run reports the match, the actions, the errors and the approval state, and refuses a bad payload.
 */
#[CoversClass(AutomationDryRun::class)]
#[CoversClass(DryRunSubject::class)]
final class AutomationDryRunTest extends TestCase {

	/**
	 * Build the dry run over the given executor.
	 *
	 * @param ConditionActionExecutorInterface $executor The executor.
	 *
	 * @return AutomationDryRun
	 */
	private function dryRun(ConditionActionExecutorInterface $executor): AutomationDryRun {
		$compiler = $this->createMock(AutomationCompilerServiceInterface::class);
		$compiler->method('compileDryRunRule')->willReturn(['rule' => 1]);
		$compiler->method('approvalState')->willReturn('pending');

		return new AutomationDryRun(compiler: $compiler, executor: $executor, logger: $this->createMock(LoggerInterface::class));
	}//end dryRun()

	/**
	 * A matching rule reports its executed actions and the approval state.
	 *
	 * @return void
	 */
	public function testMatchedRuleReportsActionsAndApprovalState(): void {
		$executor = $this->createMock(ConditionActionExecutorInterface::class);
		$executor->method('preview')->willReturn(['triggeredRules' => [['actions_executed' => ['notify']]], 'errors' => []]);

		$response = $this->dryRun(executor: $executor)->evaluate(subject: new DryRunSubject(uuid: 'u1', automation: ['provenance' => []]), payload: ['a' => 1]);
		$data     = $response->getData();

		self::assertSame(200, $response->getStatus());
		self::assertTrue($data['conditionMatched']);
		self::assertSame(['notify'], $data['actions']);
		self::assertSame('pending', $data['approvalState']);
		self::assertSame(['conditionMatched', 'actions', 'errors', 'durationMs', 'approvalState'], array_keys($data));
		self::assertIsInt($data['durationMs']);
	}//end testMatchedRuleReportsActionsAndApprovalState()

	/**
	 * A payload that is not an object is a 422 invalid_payload.
	 *
	 * @return void
	 */
	public function testNonObjectPayloadIsRefused(): void {
		$response = $this->dryRun(executor: $this->createMock(ConditionActionExecutorInterface::class))->evaluate(subject: new DryRunSubject(uuid: 'u1', automation: []), payload: 'text');

		self::assertSame(422, $response->getStatus());
		self::assertSame('invalid_payload', $response->getData()['error']);
	}//end testNonObjectPayloadIsRefused()

	/**
	 * An executor failure is a 422 dry_run_failed that does not leak the exception message.
	 *
	 * @return void
	 */
	public function testExecutorFailureIsA422WithoutTheMessage(): void {
		$executor = $this->createMock(ConditionActionExecutorInterface::class);
		$executor->method('preview')->willThrowException(new RuntimeException('secret'));

		$response = $this->dryRun(executor: $executor)->evaluate(subject: new DryRunSubject(uuid: 'u1', automation: []), payload: []);

		self::assertSame(422, $response->getStatus());
		self::assertSame(['error' => 'dry_run_failed', 'detail' => 'Dry-run evaluation failed'], $response->getData());
	}//end testExecutorFailureIsA422WithoutTheMessage()
}//end class
