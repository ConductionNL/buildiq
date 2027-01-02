<?php

/**
 * Unit tests for RuleSetVersioningService.
 *
 * Covers REQ-BRE-005: semver bump kinds, the pre-activation test gate, and
 * test-failure blocking promotion.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\Automation\RuleSetActivationRecompiler;
use OCA\Buildiq\Service\RuleEngineService;
use OCA\Buildiq\Service\RuleSetVersioningService;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for {@see RuleSetVersioningService}.
 */
final class RuleSetVersioningServiceTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var RuleEngineService&MockObject
	 */
	private RuleEngineService&MockObject $ruleEngine;

	/**
	 * The service under test.
	 *
	 * @var RuleSetVersioningService
	 */
	private RuleSetVersioningService $service;

	/**
	 * Wire mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->ruleEngine = $this->createMock(RuleEngineService::class);
		$this->service = new RuleSetVersioningService(
			$this->objectService,
			$this->ruleEngine,
			$this->createMock(LoggerInterface::class),
		);

	}//end setUp()

	/**
	 * Patch / minor / major bumps compute correctly.
	 *
	 * @return void
	 */
	public function testBumpVersion(): void {
		$this->assertSame('1.2.4', $this->service->bumpVersion('1.2.3', 'patch'));
		$this->assertSame('1.3.0', $this->service->bumpVersion('1.2.3', 'minor'));
		$this->assertSame('2.0.0', $this->service->bumpVersion('1.2.3', 'major'));

	}//end testBumpVersion()

	/**
	 * Promotion bumps the version and persists when all tests pass.
	 *
	 * @return void
	 */
	public function testPromoteToActivePassing(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'approve'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$this->objectService->expects($this->once())->method('saveObject');

		$ruleSet = ['slug' => 'loan-eligibility', 'version' => '1.0.0', 'status' => 'test'];
		$tests = [['name' => 't1', 'inputPayload' => [], 'expectedResult' => ['decision' => 'approve']]];

		$updated = $this->service->promoteToActive($ruleSet, $tests, 'patch');
		$this->assertSame('1.0.1', $updated['version']);
		$this->assertSame('active', $updated['status']);

	}//end testPromoteToActivePassing()

	/**
	 * Promoting a changed rule bumps the patch version, stamps the activation
	 * time and persists exactly the promoted rule set.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-005-versioning-on-activation-with-semver-auto-increment
	 */
	public function testPromotionOfAChangedRuleBumpsThePatchAndStampsTheActivation(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'approve'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$saved = [];
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$saved): \OCA\OpenRegister\Db\ObjectEntity {
				$saved[] = $object;
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);

		$before = time();
		$updated = $this->service->promoteToActive(
			['slug' => 'loan-eligibility', 'version' => '1.0.0', 'status' => 'test'],
			[['name' => 't1', 'inputPayload' => [], 'expectedResult' => ['decision' => 'approve']]],
			'patch'
		);

		$this->assertSame('1.0.1', $updated['version']);
		$this->assertSame('active', $updated['status']);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $updated['activatedOn']);
		$this->assertGreaterThanOrEqual($before, strtotime($updated['activatedOn']));
		$this->assertCount(1, $saved);
		$this->assertSame('1.0.1', $saved[0]['version']);
		$this->assertSame('active', $saved[0]['status']);
		$this->assertSame($updated['activatedOn'], $saved[0]['activatedOn']);

	}//end testPromotionOfAChangedRuleBumpsThePatchAndStampsTheActivation()

	/**
	 * Promoting after a column was added bumps the minor version and resets the patch.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-minor-version-increment-on-column-addition
	 */
	public function testPromotionAfterAColumnAdditionBumpsTheMinorVersion(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'approve'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$this->objectService->expects($this->once())->method('saveObject');

		$updated = $this->service->promoteToActive(
			['slug' => 'loan-eligibility', 'version' => '1.0.7', 'status' => 'test'],
			[['name' => 't1', 'inputPayload' => [], 'expectedResult' => ['decision' => 'approve']]],
			'minor'
		);

		$this->assertSame('1.1.0', $updated['version']);
		$this->assertSame('active', $updated['status']);

	}//end testPromotionAfterAColumnAdditionBumpsTheMinorVersion()

	/**
	 * A test case whose output equals its expected result passes: the run lists
	 * no failure and the gate lets the promotion through (REQ-BRE-004).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-testcase-passes
	 */
	public function testATestCaseThatMatchesItsExpectedResultPasses(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'approve'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$tests = [
			[
				'name'           => 'adult',
				'inputPayload'   => ['applicant' => ['age' => 25, 'income' => 3000, 'creditScore' => 650]],
				'expectedResult' => ['decision' => 'approve'],
			],
		];

		$this->assertSame(expected: [], actual: $this->service->runTestCases(slug: 'loan-eligibility', testCases: $tests));
		$this->assertSame(expected: [], actual: $this->service->runTestGate(slug: 'loan-eligibility', testCases: $tests));

	}//end testATestCaseThatMatchesItsExpectedResultPasses()

	/**
	 * A failing test blocks promotion with an exception naming the case.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-promotion-to-active-blocked-if-tests-fail
	 */
	public function testPromoteBlockedByFailingTest(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'deny'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$this->objectService->expects($this->never())->method('saveObject');

		$ruleSet = ['slug' => 'loan-eligibility', 'version' => '1.0.0', 'status' => 'test'];
		$tests = [['name' => 'should-approve', 'inputPayload' => [], 'expectedResult' => ['decision' => 'approve']]];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Cannot activate RuleSet — failing test cases: should-approve');
		$this->service->promoteToActive($ruleSet, $tests, 'patch');

	}//end testPromoteBlockedByFailingTest()

	/**
	 * A test run reports each failing case with what it expected and what
	 * came out; a passing case is left out (REQ-BRE-004).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-004-test-case-driven-sandbox-validation
	 */
	public function testRunTestCasesReportsExpectedAndActualOfEachFailure(): void {
		$this->ruleEngine->method('evaluate')->willReturnCallback(
			static fn (string $ruleSetSlug, array $payload): array => [
				'result'         => ['decision' => ['deny', 'approve'][(int)($payload['age'] >= 18)]],
				'triggeredRules' => [],
				'executionTime'  => 1,
				'errors'         => [],
			]
		);
		$tests = [
			['name' => 'adult', 'inputPayload' => ['age' => 25], 'expectedResult' => ['decision' => 'approve']],
			['name' => 'minor', 'inputPayload' => ['age' => 15], 'expectedResult' => ['decision' => 'approve']],
		];

		$failures = $this->service->runTestCases(slug: 'loan-eligibility', testCases: $tests);

		$this->assertSame(
			expected: [['name' => 'minor', 'expected' => ['decision' => 'approve'], 'actual' => ['decision' => 'deny']]],
			actual: $failures
		);
		$this->assertSame(expected: ['minor'], actual: $this->service->runTestGate(slug: 'loan-eligibility', testCases: $tests));

	}//end testRunTestCasesReportsExpectedAndActualOfEachFailure()

	/**
	 * A test run records each stored case's verdict and output on the case;
	 * a case that was never stored is only evaluated, and a failed write
	 * does not change the run's answer.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-a-test-run-records-each-cases-last-result
	 */
	public function testATestRunRecordsEachCasesLastResult(): void {
		$this->ruleEngine->method('evaluate')->willReturnCallback(
			static fn (string $ruleSetSlug, array $payload): array => [
				'result'         => ['decision' => ['deny', 'approve'][(int)(($payload['age'] ?? 0) >= 18)]],
				'triggeredRules' => [],
				'executionTime'  => 1,
				'errors'         => [],
			]
		);
		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): \OCA\OpenRegister\Db\ObjectEntity {
				$saved[] = $object;
				if ($object['name'] === 'broken') {
					throw new RuntimeException('read-only');
				}
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);
		$tests = [
			['id' => 'tc-1', 'name' => 'adult', 'inputPayload' => ['age' => 25], 'expectedResult' => ['decision' => 'approve'], 'lastTestResult' => 'not-run'],
			['id' => 'tc-2', 'name' => 'minor', 'inputPayload' => ['age' => 15], 'expectedResult' => ['decision' => 'approve']],
			['name' => 'unsaved', 'inputPayload' => ['age' => 30], 'expectedResult' => ['decision' => 'approve']],
			['uuid' => 'tc-4', 'name' => 'broken', 'inputPayload' => ['age' => 40], 'expectedResult' => ['decision' => 'approve']],
		];

		$failures = $this->service->runTestCases(slug: 'loan-eligibility', testCases: $tests);

		$this->assertSame(['minor'], array_column($failures, 'name'));
		$this->assertCount(3, $saved, 'the unsaved case is not written');
		$this->assertSame(['tc-1', 'passed', ['decision' => 'approve']], [$saved[0]['id'], $saved[0]['lastTestResult'], $saved[0]['lastTestOutput']]);
		$this->assertSame(['tc-2', 'failed', ['decision' => 'deny']], [$saved[1]['id'], $saved[1]['lastTestResult'], $saved[1]['lastTestOutput']]);
		$this->assertSame('passed', $saved[2]['lastTestResult']);

	}//end testATestRunRecordsEachCasesLastResult()

	/**
	 * Activating a version recompiles the automations that copy the rule set,
	 * with the version just activated (logic-automation-actions-that-run REQ-BQAR-005).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#scenario-a-new-rule-version-reaches-the-flow
	 */
	public function testPromotionRecompilesTheAutomationsThatUseTheRuleSet(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'approve'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$recompiler = $this->createMock(RuleSetActivationRecompiler::class);
		$recompiler->expects($this->once())->method('recompileReferencing')
			->with('leges-categorie', '1.1.0')
			->willReturn(['recompiled' => 1, 'failed' => 0]);
		$service = new RuleSetVersioningService(
			$this->objectService,
			$this->ruleEngine,
			$this->createMock(LoggerInterface::class),
			$recompiler,
		);

		$ruleSet = ['slug' => 'leges-categorie', 'version' => '1.0.3', 'status' => 'test'];
		$tests = [['name' => 't1', 'inputPayload' => [], 'expectedResult' => ['decision' => 'approve']]];

		self::assertSame('1.1.0', $service->promoteToActive($ruleSet, $tests, 'minor')['version']);
	}//end testPromotionRecompilesTheAutomationsThatUseTheRuleSet()

	/**
	 * A blocked or unsaved promotion recompiles nothing.
	 *
	 * @return void
	 */
	public function testAFailedPromotionRecompilesNothing(): void {
		$this->ruleEngine->method('evaluate')->willReturn(
			['result' => ['decision' => 'approve'], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
		$this->objectService->method('saveObject')->willThrowException(new RuntimeException('down'));
		$recompiler = $this->createMock(RuleSetActivationRecompiler::class);
		$recompiler->expects($this->never())->method('recompileReferencing');
		$service = new RuleSetVersioningService(
			$this->objectService,
			$this->ruleEngine,
			$this->createMock(LoggerInterface::class),
			$recompiler,
		);

		$ruleSet = ['slug' => 'leges-categorie', 'version' => '1.0.3', 'status' => 'test'];
		$tests = [['name' => 't1', 'inputPayload' => [], 'expectedResult' => ['decision' => 'approve']]];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Failed to persist promoted RuleSet');
		$service->promoteToActive($ruleSet, $tests, 'patch');
	}//end testAFailedPromotionRecompilesNothing()
}//end class
