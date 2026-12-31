<?php

/**
 * Coverage tests for RuleEngineService bundle loading, cache, timeout and PII-depth branches.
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

use OCA\Buildiq\Service\ConditionActionExecutor;
use OCA\Buildiq\Service\DecisionTableEvaluator;
use OCA\Buildiq\Service\RuleActionDispatcher;
use OCA\Buildiq\Service\RuleEngineService;
use OCA\Buildiq\Service\RuleExecutionLogWriter;
use OCA\Buildiq\Service\RuleEvaluators;
use OCA\Buildiq\Service\RuleBundles;
use OCA\Buildiq\Service\RuleObjectReader;
use OCA\Buildiq\Service\RuleSetCacheManager;
use OCA\Buildiq\Service\StoredDecisionTables;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IUserSession;
use OCA\Buildiq\Kernel\Values\EvaluationMode;
use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;
use OCA\Buildiq\Service\EvaluationTimeBudget;
use OCA\Buildiq\Service\RuleSetEvaluation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers RuleEngineService's private bundle helpers through evaluate() / evaluateForApp().
 */
#[CoversClass(RuleEngineService::class)]
#[UsesClass(RuleEvaluators::class)]
#[UsesClass(RuleEvaluationOptions::class)]
#[UsesClass(RuleSetEvaluation::class)]
#[UsesClass(EvaluationTimeBudget::class)]
#[UsesClass(\OCA\Buildiq\Service\RuleExecutionLogWriter::class)]
#[UsesClass(\OCA\Buildiq\Service\RuleBundles::class)]
final class RuleEngineServiceBundleCoverageTest extends TestCase {

	/** @var ObjectServiceInterface&MockObject */
	private ObjectServiceInterface&MockObject $objectService;

	/** @var RuleObjectReader&MockObject */
	private RuleObjectReader&MockObject $reader;

	/** @var StoredDecisionTables&MockObject */
	private StoredDecisionTables&MockObject $tables;

	/** @var RuleSetCacheManager&MockObject */
	private RuleSetCacheManager&MockObject $cache;

	/** @var ConditionActionExecutor&MockObject */
	private ConditionActionExecutor&MockObject $executor;

	/** @var RuleActionDispatcher&MockObject */
	private RuleActionDispatcher&MockObject $dispatcher;

	private RuleEngineService $service;

	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->reader        = $this->createMock(RuleObjectReader::class);
		$this->tables        = $this->createMock(StoredDecisionTables::class);
		$this->cache         = $this->createMock(RuleSetCacheManager::class);
		$this->executor      = $this->createMock(ConditionActionExecutor::class);
		$this->dispatcher    = $this->createMock(RuleActionDispatcher::class);
		$userSession         = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$this->service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: $this->createMock(DecisionTableEvaluator::class),
				conditionExecutor: $this->executor,
				actionDispatcher: $this->dispatcher,
				cacheManager: $this->cache
			),
			userSession: $userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cache, logger: $this->createMock(LoggerInterface::class)),
		);
	}//end setUp()

	public function testEvaluateForAppKeepsOnlyRulesOfTheRuleSetsOrganisationWhenSelfIsNotAnArray(): void {
		$kept    = ['name' => 'kept', '@self' => 'broken'];
		$dropped = ['name' => 'dropped', '@self' => ['organisation' => 'org-b']];
		$this->reader->method('findAsSystem')->willReturn([$kept, $dropped]);
		$this->tables->method('forRuleSet')->willReturn([]);
		$this->executor->expects($this->once())
			->method('preview')
			->with([$kept], ['a' => 1])
			->willReturn(['triggeredRules' => [['name' => 'kept']], 'result' => ['ok' => true], 'errors' => []]);

		$outcome = $this->service->evaluateForApp(
			'otherapp',
			['slug' => 'rs', 'version' => '3', 'ruleType' => 'condition-action', '@self' => 'not-an-array'],
			['a' => 1]
		);

		$this->assertSame(['ok' => true], $outcome['result']);
		$this->assertSame(['kept'], $outcome['triggeredRules']);
		$this->assertSame('3', $outcome['version']);
	}//end testEvaluateForAppKeepsOnlyRulesOfTheRuleSetsOrganisationWhenSelfIsNotAnArray()

	public function testDecisionTableRuleSetWithoutTablesAnswersEmpty(): void {
		$this->reader->method('findScoped')->willReturnCallback(
			static fn (string $schema): array => $schema === 'rule-set' ? [['slug' => 'rs', 'ruleType' => 'decision-table']] : []
		);
		$this->tables->method('forRuleSet')->willReturn([]);
		$this->executor->expects($this->never())->method('preview');

		$outcome = $this->service->evaluate('rs', [], new RuleEvaluationOptions(mode: EvaluationMode::Preview));

		$this->assertSame([], $outcome['result']);
		$this->assertSame([], $outcome['triggeredRules']);
		$this->assertSame([], $outcome['errors']);
	}//end testDecisionTableRuleSetWithoutTablesAnswersEmpty()

	public function testPinnedVersionThatIsNotActiveIsNotFound(): void {
		$this->reader->method('findScoped')->willReturn([['slug' => 'rs', 'version' => '1.0.0']]);
		$this->cache->expects($this->never())->method('get');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(404);
		$this->expectExceptionMessage('RuleSet "rs" not found.');

		$this->service->evaluate('rs', [], new RuleEvaluationOptions(version: '2.0.0', mode: EvaluationMode::Preview));
	}//end testPinnedVersionThatIsNotActiveIsNotFound()

	public function testCachedBundleIsServedWithTheFreshRuleSetAndIdentityFromSelf(): void {
		$ruleSet = [
			'slug'     => 'rs',
			'version'  => '1.2.0',
			'ruleType' => 'condition-action',
			'@self'    => ['uuid' => 'uuid-9', 'organisation' => 'org-a'],
		];
		$this->reader->method('findScoped')->willReturn([$ruleSet]);
		$this->cache->expects($this->once())
			->method('get')
			->with('rs#uuid-9|org-a|1.2.0', null)
			->willReturn(['ruleSet' => ['ruleType' => 'decision-table'], 'decisionTables' => [], 'conditionRules' => [['name' => 'c']]]);
		$this->cache->expects($this->never())->method('set');
		$this->tables->expects($this->never())->method('forRuleSet');
		$this->executor->expects($this->once())
			->method('preview')
			->with([['name' => 'c']])
			->willReturn(['triggeredRules' => [], 'result' => ['from' => 'cache'], 'errors' => []]);

		$outcome = $this->service->evaluate('rs', [], new RuleEvaluationOptions(mode: EvaluationMode::Preview));

		$this->assertSame(['from' => 'cache'], $outcome['result']);
	}//end testCachedBundleIsServedWithTheFreshRuleSetAndIdentityFromSelf()

	public function testSlowEvaluationIsFlaggedOverTheSoftTimeout(): void {
		$this->reader->method('findScoped')->willReturnCallback(
			static fn (string $schema): array => $schema === 'rule-set' ? [['slug' => 'rs', 'ruleType' => 'condition-action']] : []
		);
		$this->tables->method('forRuleSet')->willReturn([]);
		$this->executor->method('preview')->willReturnCallback(
			static function (): array {
				usleep(520000);
				return ['triggeredRules' => [], 'result' => [], 'errors' => ['first']];
			}
		);

		$outcome = $this->service->evaluate('rs', [], new RuleEvaluationOptions(mode: EvaluationMode::Preview));

		$this->assertCount(2, $outcome['errors']);
		$this->assertSame('first', $outcome['errors'][0]);
		$this->assertStringStartsWith('Rule evaluation timed out after ', $outcome['errors'][1]);
		$this->assertStringEndsWith('ms (budget 500ms).', $outcome['errors'][1]);
		$this->assertGreaterThan(500, $outcome['executionTime']);
	}//end testSlowEvaluationIsFlaggedOverTheSoftTimeout()

	/**
	 * Evaluation timeout error: once the evaluation has used its 500 ms budget,
	 * a side-effecting action is not dispatched and the run answers "Rule evaluation timed out".
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-006-runtime-evaluation-api-with-synchronous-execution
	 */
	public function testActionPastTheTimeBudgetIsNotDispatched(): void {
		$this->reader->method('findScoped')->willReturnCallback(
			static fn (string $schema): array => $schema === 'rule-set' ? [['slug' => 'rs', 'ruleType' => 'condition-action']] : []
		);
		$this->tables->method('forRuleSet')->willReturn([]);
		$this->dispatcher->expects($this->never())->method('__invoke');

		$refusal = null;
		$this->executor->method('execute')->willReturnCallback(
			static function (array $rules, array $payload, callable $dispatch) use (&$refusal): array {
				usleep(520000);
				try {
					$dispatch('send-notification', ['to' => 'x'], $payload);
				} catch (\RuntimeException $e) {
					$refusal = $e;
				}

				return ['triggeredRules' => [], 'result' => [], 'errors' => []];
			}
		);

		$outcome = $this->service->evaluate('rs', [], new RuleEvaluationOptions(mode: EvaluationMode::Live));

		$this->assertInstanceOf(\RuntimeException::class, $refusal);
		$this->assertSame(408, $refusal->getCode());
		$this->assertSame('Rule evaluation timed out: the send-notification action was not run.', $refusal->getMessage());
		$this->assertStringStartsWith('Rule evaluation timed out', $outcome['errors'][0]);
	}//end testActionPastTheTimeBudgetIsNotDispatched()

	public function testActionWithinTheTimeBudgetIsDispatched(): void {
		$this->reader->method('findScoped')->willReturnCallback(
			static fn (string $schema): array => $schema === 'rule-set' ? [['slug' => 'rs', 'ruleType' => 'condition-action']] : []
		);
		$this->tables->method('forRuleSet')->willReturn([]);
		$this->dispatcher->expects($this->once())
			->method('__invoke')
			->with('send-notification', ['to' => 'x'], ['a' => 1])
			->willReturn('sent');

		$answer = null;
		$this->executor->method('execute')->willReturnCallback(
			static function (array $rules, array $payload, callable $dispatch) use (&$answer): array {
				$answer = $dispatch('send-notification', ['to' => 'x'], $payload);
				return ['triggeredRules' => [], 'result' => [], 'errors' => []];
			}
		);

		$outcome = $this->service->evaluate('rs', ['a' => 1], new RuleEvaluationOptions(mode: EvaluationMode::Live));

		$this->assertSame('sent', $answer);
		$this->assertSame([], $outcome['errors']);
	}//end testActionWithinTheTimeBudgetIsDispatched()

	public function testDeeplyNestedPayloadIsRedactedWholesaleInTheLog(): void {
		$this->reader->method('findScoped')->willReturnCallback(
			static fn (string $schema): array => $schema === 'rule-set' ? [['slug' => 'rs', 'ruleType' => 'decision-table']] : []
		);
		$this->tables->method('forRuleSet')->willReturn([]);

		$payload = ['leaf' => 'v'];
		for ($i = 0; $i < 70; $i++) {
			$payload = ['n' => $payload];
		}

		$payload['email'] = 'a@b.c';

		$logged = null;
		$this->objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				static function (...$args) use (&$logged) {
					$logged = $args['object'] ?? $args[0];
					return [];
				}
			);

		$this->service->evaluate('rs', $payload, new RuleEvaluationOptions(mode: EvaluationMode::DryRun));

		$this->assertIsArray($logged);
		$input = $logged['inputPayload'];
		$this->assertSame('***', $input['email']);
		for ($i = 0; $i < 64; $i++) {
			$input = $input['n'];
		}

		$this->assertSame(['***' => '***'], $input);
	}//end testDeeplyNestedPayloadIsRedactedWholesaleInTheLog()
}//end class
