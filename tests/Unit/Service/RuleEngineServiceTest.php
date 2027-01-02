<?php

/**
 * Unit tests for RuleEngineService.
 *
 * Covers REQ-BRE-006 / REQ-BRE-007 / REQ-BRE-009: decision-table evaluation,
 * not-found handling, RuleExecutionLog persistence and PII masking. The
 * OpenRegister boundary is mocked; the evaluation algorithms are the real
 * DecisionTableEvaluator / ConditionActionExecutor.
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
use OCA\Buildiq\Service\DecisionTableShape;
use OCA\Buildiq\Service\ExpressionEvaluator;
use OCA\Buildiq\Service\RuleActionDispatcher;
use OCA\Buildiq\Service\RuleEngineService;
use OCA\Buildiq\Service\RuleExecutionLogWriter;
use OCA\Buildiq\Kernel\Values\EvaluationMode;
use OCA\Buildiq\Kernel\Values\PiiMasking;
use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;
use OCA\Buildiq\Service\RuleEvaluators;
use OCA\Buildiq\Service\RuleBundles;
use OCA\Buildiq\Service\RuleObjectReader;
use OCA\Buildiq\Service\RuleSetCacheManager;
use OCA\Buildiq\Service\StoredDecisionTables;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Dmn\DecisionTableEvaluator as SharedEvaluator;
use OCA\OpenRegister\Service\Dmn\DecisionTableStore;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;
use OCA\Buildiq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for {@see RuleEngineService}.
 */
final class RuleEngineServiceTest extends TestCase {

	/**
	 * Numeric ids of the rule-engine schemas in the `buildiq` register.
	 *
	 * @var array<string,int>
	 */
	private const SCHEMA_IDS = [
		'rule-set' => 101,
		'decision-table' => 102,
		'condition-action-rule' => 103,
		'rule-execution-log' => 104,
		'rule-test-case' => 105,
	];

	/**
	 * Mock OpenRegister object service.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Mock cache manager (always a miss so OR is queried).
	 *
	 * @var RuleSetCacheManager&MockObject
	 */
	private RuleSetCacheManager&MockObject $cacheManager;

	/**
	 * Mock user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * The service under test.
	 *
	 * @var RuleEngineService
	 */
	private RuleEngineService $service;

	/**
	 * The real organisation-scoped reader, over the mocked object service.
	 *
	 * @var RuleObjectReader
	 */
	private RuleObjectReader $reader;

	/**
	 * The rule sets' decision tables, read from a double of OpenRegister's store.
	 *
	 * @var StoredDecisionTables
	 */
	private StoredDecisionTables $tables;

	/**
	 * Mock wired action dispatcher (spec REQ-AUTD-010).
	 *
	 * @var RuleActionDispatcher&MockObject
	 */
	private RuleActionDispatcher&MockObject $actionDispatcher;

	/**
	 * Wire the service with real evaluators and mocked boundaries.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->cacheManager = $this->createMock(RuleSetCacheManager::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$this->cacheManager->method('get')->willReturn(null);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$this->reader = new RuleObjectReader(
			$this->objectService,
			$this->registerMapper(),
			$this->schemaMapper(),
			$this->createMock(LoggerInterface::class),
		);

		$evaluator = new ExpressionEvaluator();
		$this->actionDispatcher = $this->createMock(RuleActionDispatcher::class);
		$this->tables = $this->storedTables(evaluator: new DecisionTableEvaluator($evaluator, $this->sharedEvaluator()));
		$this->service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: new DecisionTableEvaluator($evaluator, $this->sharedEvaluator()),
				conditionExecutor: new ConditionActionExecutor($evaluator),
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cacheManager, logger: $this->createMock(LoggerInterface::class)),
		);

	}//end setUp()

	/**
	 * OpenRegister's shared evaluator, standing in for the real matcher.
	 *
	 * This suite is about RuleEngineService: resolution, scoping, caching, PII
	 * masking, recursion limits and dispatch. It reaches a decision table on
	 * the way, so it needs an evaluator that decides something, but WHICH rule
	 * matches is OpenRegister's contract and is proven there. The double picks
	 * the first rule, which is what the real evaluator does for the eligible
	 * payload these tests use.
	 *
	 * @return SharedEvaluator The double.
	 */
	private function sharedEvaluator(): SharedEvaluator {
		$shared = $this->createMock(SharedEvaluator::class);
		$shared->method('evaluate')->willReturnCallback(
			static function (array $decisionTable, array $inputs): array {
				return [
					'outputs' => [],
					'matchedRuleIds' => ['0'],
					'hitPolicy' => $decisionTable['hitPolicy'],
				];
			}
		);

		return $shared;
	}//end sharedEvaluator()

	/**
	 * The tables as OpenRegister holds them since decision 196.
	 *
	 * The stored row is produced from the authoring fixture by the real
	 * mapping, and the store double answers it under the rule set's key, so
	 * every evaluation in this suite reads its table through the round trip
	 * authoring shape -> stored shape -> authoring shape.
	 *
	 * @param DecisionTableEvaluator $evaluator The evaluator whose cell conversion the mapping uses.
	 *
	 * @return StoredDecisionTables The reader under test's dependency.
	 */
	private function storedTables(DecisionTableEvaluator $evaluator): StoredDecisionTables {
		$store = $this->createMock(DecisionTableStore::class);
		$shape = new DecisionTableShape($evaluator);
		$tables = new StoredDecisionTables(
			$store,
			$this->objectService,
			$shape,
			$this->createMock(LoggerInterface::class),
		);

		$stored = $shape->toStored(
			key: 'buildiq.loan-eligibility',
			name: 'Loan eligibility',
			table: $this->loanFindAllResults('decision-table')[0]
		);
		$store->method('find')->willReturnCallback(
			static function (string $reference) use ($stored): array {
				if ($reference === $stored['key']) {
					return $stored;
				}

				throw new UnexpectedValueException('No decision table has the key or id "' . $reference . '".');
			}
		);

		return $tables;
	}//end storedTables()

	/**
	 * Build the loan RuleSet + DecisionTable rows returned by findAll.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function loanFindAllResults(string $schema): array {
		if ($schema === 'rule-set') {
			return [['slug' => 'loan-eligibility', 'version' => '1.0.0', 'ruleType' => 'decision-table']];
		}

		if ($schema === 'decision-table') {
			return [
				[
					'ruleSetId' => 'loan-eligibility',
					'hitPolicy' => 'first',
					'inputColumns' => [
						['name' => 'applicantAge', 'expressionPath' => 'applicant.age'],
						['name' => 'monthlyIncome', 'expressionPath' => 'applicant.monthlyIncome'],
						['name' => 'creditScore', 'expressionPath' => 'applicant.creditScore'],
					],
					'outputColumns' => [['name' => 'decision', 'defaultValue' => 'deny']],
					'rules' => [
						[
							'conditions' => ['applicantAge' => '>=18', 'monthlyIncome' => '>=2000', 'creditScore' => '>=600'],
							'values' => ['decision' => 'approve'],
							'label' => 'approve',
						],
						['conditions' => [], 'values' => ['decision' => 'deny'], 'label' => 'deny'],
					],
				],
			];
		}

		return [];
	}//end loanFindAllResults()

	/**
	 * A valid loan payload yields an approve decision and logs the execution.
	 *
	 * @return void
	 */
	public function testEvaluateLoanApprove(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->loanFindAllResults($schema);
			}
		);

		// The audit log write happens once.
		$this->objectService->expects($this->once())->method('saveObject');

		$outcome = $this->service->evaluate(
			'loan-eligibility',
			['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]]
		);

		$this->assertSame('approve', $outcome['result']['decision']);
		$this->assertContains('approve', $outcome['triggeredRules']);
		$this->assertSame([], $outcome['errors']);

	}//end testEvaluateLoanApprove()

	/**
	 * REQ-BRE-012 'Hit-policy preview shows overlaps': an unsaved three-rule
	 * table previewed under hit policy first answers rule 1's output and names
	 * the overlap of rules 1 and 2, without reading or logging anything.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
	 */
	public function testPreviewTableAnswersTheFirstRuleAndItsOverlaps(): void {
		$this->objectService->expects($this->never())->method('saveObject');
		$table = [
			'hitPolicy' => 'first',
			'inputColumns' => [
				['name' => 'age', 'expressionPath' => 'age'],
				['name' => 'income', 'expressionPath' => 'income'],
			],
			'outputColumns' => [['name' => 'decision', 'defaultValue' => 'review']],
			'rules' => [
				['conditions' => ['age' => '>=18', 'income' => '>=2000'], 'values' => ['decision' => 'approve'], 'label' => 'Rule 1'],
				['conditions' => ['age' => '>=21', 'income' => '>=1500'], 'values' => ['decision' => 'fast-track'], 'label' => 'Rule 2'],
				['conditions' => [], 'values' => ['decision' => 'review'], 'label' => 'Rule 3'],
			],
		];

		$preview = $this->service->previewTable(table: $table, payload: ['age' => 25, 'income' => 3000]);

		$this->assertSame('approve', $preview['outcome']['outputColumns']['decision']);
		$this->assertSame('Rule 1', $preview['outcome']['triggeredRuleId']);
		$this->assertContains('Rules 0 and 1 overlap.', $preview['issues']['overlaps']);
		$this->assertSame([], $preview['issues']['unreachable']);

	}//end testPreviewTableAnswersTheFirstRuleAndItsOverlaps()

	/**
	 * REQ-BQLV-004: a preview evaluation answers the same result and writes no
	 * rule execution log entry.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-live-evaluation-leaves-no-log-trail-req-bqlv-004
	 */
	public function testPreviewWritesNoExecutionLog(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->loanFindAllResults($schema);
			}
		);

		$this->objectService->expects($this->never())->method('saveObject');

		$outcome = $this->service->evaluate(
			ruleSetSlug: 'loan-eligibility',
			payload: ['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]],
			options: new RuleEvaluationOptions(mode: EvaluationMode::Preview)
		);

		$this->assertSame('approve', $outcome['result']['decision']);

	}//end testPreviewWritesNoExecutionLog()

	/**
	 * REQ-BQLV-004: a preview runs on every keystroke, so it never fires a
	 * rule's side-effecting action either.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-live-evaluation-leaves-no-log-trail-req-bqlv-004
	 */
	public function testPreviewDoesNotInvokeDispatcher(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->conditionActionFindAllResults($schema);
			}
		);

		$this->actionDispatcher->expects($this->never())->method('__invoke');
		$this->objectService->expects($this->never())->method('saveObject');

		$outcome = $this->service->evaluate(ruleSetSlug: 'escalate', payload: [], options: new RuleEvaluationOptions(mode: EvaluationMode::Preview));

		$this->assertContains('always-notify', $outcome['triggeredRules'], 'sanity: rule fired');

	}//end testPreviewDoesNotInvokeDispatcher()

	/**
	 * An unknown RuleSet slug raises a 404-coded exception.
	 *
	 * @return void
	 */
	public function testEvaluateNotFound(): void {
		$this->stubScopedRows(static fn (): array => []);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(404);
		$this->service->evaluate('does-not-exist', []);

	}//end testEvaluateNotFound()

	/**
	 * PII fields are masked in the persisted RuleExecutionLog input.
	 *
	 * @return void
	 */
	public function testPiiMasking(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->loanFindAllResults($schema);
			}
		);

		$capturedLog = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$capturedLog): \OCA\OpenRegister\Db\ObjectEntity {
				$capturedLog = $object;
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);

		$this->service->evaluate(
			'loan-eligibility', ['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700], 'bsn' => '123456789']
		);

		$this->assertNotNull($capturedLog);
		$this->assertSame('***', $capturedLog['inputPayload']['bsn']);

	}//end testPiiMasking()

	/**
	 * An evaluation persists one execution log carrying every audited field.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-009-audit-trail-for-every-rule-execution
	 */
	public function testAnEvaluationPersistsAnExecutionLogWithEveryAuditedField(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->loanFindAllResults($schema);
			}
		);

		$logs = [];
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$logs): \OCA\OpenRegister\Db\ObjectEntity {
				$logs[] = $object;
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);

		$payload = ['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]];
		$outcome = $this->service->evaluate('loan-eligibility', $payload);

		$this->assertCount(1, $logs);
		$log = $logs[0];
		foreach (['ruleSetId', 'ruleSetVersion', 'timestamp', 'triggerContext', 'inputPayload', 'outputResult', 'triggeredRules', 'executionDurationMs', 'errors', 'userId'] as $field) {
			$this->assertArrayHasKey($field, $log, 'the log carries ' . $field);
		}

		$this->assertSame('loan-eligibility', $log['ruleSetId']);
		$this->assertSame($payload, $log['inputPayload']);
		$this->assertSame($outcome['result'], $log['outputResult']);
		$this->assertSame(array_map('strval', $outcome['triggeredRules']), $log['triggeredRules']);
		$this->assertSame($outcome['executionTime'], $log['executionDurationMs']);
		$this->assertSame([], $log['errors']);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $log['timestamp']);
		$this->assertSame('alice', $log['userId']);
		$this->assertFalse($log['archived']);

	}//end testAnEvaluationPersistsAnExecutionLogWithEveryAuditedField()

	/**
	 * Golden: the execution log written for every pairing of payload, PII
	 * masking, rule type and save outcome, signed in and signed out.
	 *
	 * The timestamp and the duration are replaced by placeholders; everything
	 * else of each saved log, and the evaluation answer, is compared with the
	 * recorded fixture. Set GOLDEN_RECORD=1 to write a missing fixture.
	 *
	 * @return void
	 */
	public function testExecutionLogGolden(): void {
		$fixture = __DIR__ . '/fixtures/rule-execution-log.golden.json';
		$payloads = [
			['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]],
			['applicant' => ['age' => 30], 'bsn' => '123456789', 'email' => 'a@example.org'],
			[],
		];
		$cases = [];
		foreach (['loan-eligibility', 'escalate', 'broken'] as $slug) {
			foreach ($payloads as $payload) {
				foreach ([false, true] as $maskPii) {
					foreach (['ok', 'throws'] as $save) {
						foreach (['alice', null] as $uid) {
							$cases[] = $this->executionLogCase(
								case: ['slug' => $slug, 'payload' => $payload, 'maskPii' => $maskPii, 'save' => $save, 'uid' => $uid]
							);
						}
					}
				}
			}
		}

		$actual = json_encode($cases, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n";
		if (file_exists($fixture) === false && getenv('GOLDEN_RECORD') === '1') {
			file_put_contents($fixture, $actual);
		}

		$this->assertFileExists($fixture);
		$this->assertSame(file_get_contents($fixture), $actual);

	}//end testExecutionLogGolden()

	/**
	 * A condition-action RuleSet whose only rule has a condition that cannot be
	 * evaluated, so the evaluation answers with errors.
	 *
	 * @param string $schema The schema slug queried.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function brokenRuleRows(string $schema): array {
		if ($schema === 'rule-set') {
			return [['slug' => 'broken', 'version' => '2.0.0', 'ruleType' => 'condition-action']];
		}

		if ($schema === 'condition-action-rule') {
			return [
				[
					'ruleSetId' => 'broken',
					'name' => 7,
					'condition' => '(((',
					'actions' => [],
					'active' => true,
				],
				[
					'ruleSetId' => 'broken',
					'name' => 8,
					'condition' => '',
					'actions' => [],
					'active' => true,
				],
			];
		}

		return [];
	}//end brokenRuleRows()

	/**
	 * Run one evaluation of the execution-log golden and describe what it saved.
	 *
	 * @param array<string,mixed> $case The rule set slug, payload, maskPii flag, save outcome and uid.
	 *
	 * @return array<string,mixed> The case, the saved logs and the answer.
	 */
	private function executionLogCase(array $case): array {
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$saved, $case): \OCA\OpenRegister\Db\ObjectEntity {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$object['timestamp'] = '<timestamp>';
				$object['(register buildiq)'] = in_array('buildiq', $rest, true);
				$object['(schema rule-execution-log)'] = in_array('rule-execution-log', $rest, true);
				$object['executionDurationMs'] = '<duration>';
				$saved[] = $object;
				if ($case['save'] === 'throws') {
					throw new RuntimeException('save failed');
				}

				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);
		$this->objectService = $objectService;
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []) use ($case): array {
				if ($case['slug'] === 'escalate') {
					return $this->conditionActionFindAllResults($schema);
				}

				if ($case['slug'] === 'broken') {
					return $this->brokenRuleRows($schema);
				}

				return $this->loanFindAllResults($schema);
			}
		);

		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($case['uid'] !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($case['uid']);
		}

		$session->method('getUser')->willReturn($user);
		$logger = $this->createMock(LoggerInterface::class);
		$logged = [];
		$logger->method('error')->willReturnCallback(
			function (string $message, array $context = []) use (&$logged): void {
				$logged[] = [$message, $context];
			}
		);
		$evaluator = new ExpressionEvaluator();
		$service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($objectService, $session, $logger),
			evaluators: new RuleEvaluators(
				decisionEvaluator: new DecisionTableEvaluator($evaluator, $this->sharedEvaluator()),
				conditionExecutor: new ConditionActionExecutor($evaluator),
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $session,
			bundles: new RuleBundles(reader: new RuleObjectReader($objectService, $this->registerMapper(), $this->schemaMapper(), $this->createMock(LoggerInterface::class)), tables: $this->storedTables(evaluator: new DecisionTableEvaluator($evaluator, $this->sharedEvaluator())), cacheManager: $this->cacheManager, logger: $logger),
		);

		$answer = $service->evaluate($case['slug'], $case['payload'], new RuleEvaluationOptions(mode: EvaluationMode::DryRun, pii: ($case['maskPii'] ? PiiMasking::Masked : PiiMasking::Raw)));
		$answer['executionTime'] = '<duration>';

		return ['case' => $case, 'saved' => $saved, 'logged' => $logged, 'answer' => $answer];
	}//end executionLogCase()

	/**
	 * Build a condition-action RuleSet + one unconditional rule carrying a
	 * send-notification action.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function conditionActionFindAllResults(string $schema): array {
		if ($schema === 'rule-set') {
			return [['slug' => 'escalate', 'version' => '1.0.0', 'ruleType' => 'condition-action']];
		}

		if ($schema === 'condition-action-rule') {
			return [
				[
					'ruleSetId' => 'escalate',
					'name' => 'always-notify',
					'condition' => '',
					'actions' => [
						['type' => 'send-notification', 'parameters' => ['subject' => 'hello', 'recipientUid' => 'alice']],
					],
					'active' => true,
				],
			];
		}

		return [];
	}//end conditionActionFindAllResults()

	/**
	 * REQ-AUTD-010: a wet (non-dry-run) evaluation invokes the wired dispatcher
	 * for a triggered rule's side-effecting action.
	 *
	 * @return void
	 */
	public function testWetEvaluationInvokesDispatcher(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->conditionActionFindAllResults($schema);
			}
		);

		$this->actionDispatcher->expects($this->once())
			->method('__invoke')
			->with('send-notification', $this->anything(), $this->anything());

		$outcome = $this->service->evaluate('escalate', []);

		$this->assertContains('always-notify', $outcome['triggeredRules'] ?? [], 'sanity: rule fired');

	}//end testWetEvaluationInvokesDispatcher()

	/**
	 * REQ-AUTD-010: a dry-run evaluation never invokes the dispatcher.
	 *
	 * @return void
	 */
	public function testDryRunDoesNotInvokeDispatcher(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->conditionActionFindAllResults($schema);
			}
		);

		$this->actionDispatcher->expects($this->never())->method('__invoke');

		$this->service->evaluate('escalate', [], new RuleEvaluationOptions(mode: EvaluationMode::DryRun));

	}//end testDryRunDoesNotInvokeDispatcher()

	/**
	 * A dry run computes the outcome, sends nothing, and its log entry says dryRun: true;
	 * a wet run's log entry says false.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-dry-run-mode-suppresses-actions
	 */
	public function testADryRunIsLoggedAsADryRunAndSendsNothing(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->conditionActionFindAllResults($schema);
			}
		);

		$logs = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$logs): \OCA\OpenRegister\Db\ObjectEntity {
				$logs[] = $object;
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);
		$this->actionDispatcher->expects($this->once())->method('__invoke');

		$dry = $this->service->evaluate('escalate', [], new RuleEvaluationOptions(mode: EvaluationMode::DryRun));
		$this->service->evaluate('escalate', [], new RuleEvaluationOptions(mode: EvaluationMode::Live));

		$this->assertSame([], $dry['errors']);
		$this->assertNotSame([], $dry['triggeredRules'], 'the dry run still evaluates the rule');
		$this->assertCount(2, $logs);
		$this->assertTrue($logs[0]['dryRun']);
		$this->assertFalse($logs[1]['dryRun']);

	}//end testADryRunIsLoggedAsADryRunAndSendsNothing()

	/**
	 * DoS guard: a rule set whose evaluation re-enters itself (a self-referential
	 * call-rule-set) is refused as a cycle rather than recursing forever.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-self-referential-rule-set-is-refused
	 */
	public function testCallRuleSetSelfReferenceIsRefused(): void {
		$conditionExecutor = $this->createMock(ConditionActionExecutor::class);
		$service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: $this->createMock(DecisionTableEvaluator::class),
				conditionExecutor: $conditionExecutor,
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cacheManager, logger: $this->createMock(LoggerInterface::class)),
		);

		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				if ($schema === RuleEngineService::RULE_SET_SCHEMA) {
					return [['slug' => 'loop', 'version' => '1.0', 'ruleType' => 'condition-action']];
				}

				if ($schema === RuleEngineService::CONDITION_RULE_SCHEMA) {
					return [['name' => 'r1']];
				}

				return [];
			}
		);

		// The executor re-enters the engine with the SAME slug (a call-rule-set
		// action pointing at its own rule set) — the nested call is refused and
		// surfaced as an evaluation error.
		$conditionExecutor->method('execute')->willReturnCallback(
			function () use ($service): array {
				$service->evaluate(ruleSetSlug: 'loop', payload: []);
				return ['result' => [], 'errors' => [], 'triggeredRules' => []];
			}
		);

		$outcome = $service->evaluate(ruleSetSlug: 'loop', payload: []);
		$this->assertStringContainsStringIgnoringCase('cycle', implode(' ', $outcome['errors']));

	}//end testCallRuleSetSelfReferenceIsRefused()

	/**
	 * An evaluator that throws leaves an empty answer carrying only its message,
	 * and the evaluation still answers instead of failing.
	 *
	 * @return void
	 */
	public function testThrowingEvaluatorAnswersWithItsMessage(): void {
		$conditionExecutor = $this->createMock(ConditionActionExecutor::class);
		$service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: $this->createMock(DecisionTableEvaluator::class),
				conditionExecutor: $conditionExecutor,
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cacheManager, logger: $this->createMock(LoggerInterface::class)),
		);
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				return $this->conditionActionFindAllResults($schema);
			}
		);
		$conditionExecutor->expects($this->once())
			->method('preview')
			->with($this->anything(), [])
			->willThrowException(new RuntimeException('executor failed'));

		$outcome = $service->evaluate(ruleSetSlug: 'escalate', payload: [], options: new RuleEvaluationOptions(mode: EvaluationMode::Preview));

		$this->assertSame([], $outcome['result']);
		$this->assertSame([], $outcome['triggeredRules']);
		$this->assertSame(['executor failed'], $outcome['errors']);
		$this->assertSame(['result', 'triggeredRules', 'executionTime', 'errors'], array_keys($outcome));

	}//end testThrowingEvaluatorAnswersWithItsMessage()

	/**
	 * DoS guard: a chain of distinct rule sets calling one another is bounded by
	 * the maximum call depth — the executor fires at most MAX_CALL_DEPTH times.
	 *
	 * @return void
	 */
	public function testCallRuleSetDepthIsBounded(): void {
		$conditionExecutor = $this->createMock(ConditionActionExecutor::class);
		$service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: $this->createMock(DecisionTableEvaluator::class),
				conditionExecutor: $conditionExecutor,
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cacheManager, logger: $this->createMock(LoggerInterface::class)),
		);

		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				if ($schema === RuleEngineService::RULE_SET_SCHEMA) {
					return [['slug' => 'chain', 'version' => '1.0', 'ruleType' => 'condition-action']];
				}

				if ($schema === RuleEngineService::CONDITION_RULE_SCHEMA) {
					return [['name' => 'r1']];
				}

				return [];
			}
		);

		$calls = 0;
		$conditionExecutor->method('execute')->willReturnCallback(
			function () use ($service, &$calls): array {
				++$calls;
				// Distinct slug each level (not a cycle) — the depth guard stops it.
				$service->evaluate(ruleSetSlug: 'chain-' . $calls, payload: []);
				return ['result' => [], 'errors' => [], 'triggeredRules' => []];
			}
		);

		$service->evaluate(ruleSetSlug: 'chain-0', payload: []);
		$this->assertGreaterThan(1, $calls);
		$this->assertLessThanOrEqual(10, $calls);

	}//end testCallRuleSetDepthIsBounded()

	/**
	 * Build a service whose condition-action executor is the given mock, with
	 * every rule set resolving as a condition-action set with one rule.
	 *
	 * @param ConditionActionExecutor&\PHPUnit\Framework\MockObject\MockObject $conditionExecutor The executor mock.
	 *
	 * @return RuleEngineService The service under test.
	 */
	private function chainingService(ConditionActionExecutor $conditionExecutor): RuleEngineService {
		$service = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: $this->createMock(DecisionTableEvaluator::class),
				conditionExecutor: $conditionExecutor,
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cacheManager, logger: $this->createMock(LoggerInterface::class)),
		);
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				if ($schema === RuleEngineService::RULE_SET_SCHEMA) {
					return [['slug' => 'any', 'version' => '1.0', 'ruleType' => 'condition-action']];
				}

				if ($schema === RuleEngineService::CONDITION_RULE_SCHEMA) {
					return [['name' => 'r1']];
				}

				return [];
			}
		);
		return $service;

	}//end chainingService()

	/**
	 * Rule set A calls B and B calls A again: the re-entry of A is refused as a
	 * cycle, B answers with that error, and no third level fires.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-mutually-referential-rule-sets-are-refused-past-the-cap
	 */
	public function testMutuallyReferentialRuleSetsAreRefused(): void {
		$conditionExecutor = $this->createMock(ConditionActionExecutor::class);
		$service           = $this->chainingService(conditionExecutor: $conditionExecutor);

		$calls = 0;
		$inner = null;
		$conditionExecutor->method('execute')->willReturnCallback(
			function () use ($service, &$calls, &$inner): array {
				++$calls;
				if ($calls === 1) {
					// A's action calls B.
					$inner = $service->evaluate(ruleSetSlug: 'rule-set-b', payload: []);
				} else if ($calls === 2) {
					// B's action calls A, which is still being evaluated.
					$service->evaluate(ruleSetSlug: 'rule-set-a', payload: []);
				}

				return ['result' => [], 'errors' => [], 'triggeredRules' => []];
			}
		);

		$service->evaluate(ruleSetSlug: 'rule-set-a', payload: []);

		$this->assertSame(2, $calls, 'the refused re-entry of A fires no actions of its own');
		$this->assertIsArray($inner);
		$this->assertStringContainsString('cycle', implode(' ', $inner['errors']));
		$this->assertStringContainsString('rule-set-a', implode(' ', $inner['errors']));

	}//end testMutuallyReferentialRuleSetsAreRefused()

	/**
	 * Rule set A calls a distinct rule set B within the depth cap: both
	 * evaluations complete without an error.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-legitimate-distinct-slug-nesting-within-the-cap-succeeds
	 */
	public function testDistinctSlugNestingWithinTheCapSucceeds(): void {
		$conditionExecutor = $this->createMock(ConditionActionExecutor::class);
		$service           = $this->chainingService(conditionExecutor: $conditionExecutor);

		$calls = 0;
		$inner = null;
		$conditionExecutor->method('execute')->willReturnCallback(
			function () use ($service, &$calls, &$inner): array {
				$level = ++$calls;
				if ($level === 1) {
					$inner = $service->evaluate(ruleSetSlug: 'rule-set-b', payload: []);
				}

				return ['result' => ['level' => $level], 'errors' => [], 'triggeredRules' => []];
			}
		);

		$outer = $service->evaluate(ruleSetSlug: 'rule-set-a', payload: []);

		$this->assertSame(2, $calls);
		$this->assertIsArray($inner);
		$this->assertSame([], $inner['errors']);
		$this->assertSame(['level' => 2], $inner['result']);
		$this->assertSame([], $outer['errors']);
		$this->assertSame(['level' => 1], $outer['result']);

	}//end testDistinctSlugNestingWithinTheCapSucceeds()

	/**
	 * M1 and REQ-BRE-007: every rule-engine read is a numeric-id search with
	 * schema RBAC AND the organisation filter on. It never uses the unscoped
	 * `findAll`, nor the slug search whose filtered register lookup throws.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-an-authorized-caller-resolves-their-own-rule-set-normally
	 */
	public function testResolutionUsesAuthorizationScopedSearch(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$this->objectService->expects($this->never())->method('searchObjectsBySlug');

		$flags = [];
		$this->objectService->method('searchObjects')->willReturnCallback(
			function (array $query = [], bool $_rbac = true, bool $_multitenancy = true) use (&$flags): array {
				$flags[] = [$_rbac, $_multitenancy, ($query['@self']['register'] ?? null)];
				return $this->loanFindAllResults($this->schemaSlugOf(query: $query));
			}
		);

		$outcome = $this->service->evaluate(
			'loan-eligibility',
			['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]]
		);
		$this->assertSame('approve', $outcome['result']['decision']);
		$this->assertNotSame([], $flags);
		$this->assertSame([[true, true, 7]], array_values(array_unique($flags, SORT_REGULAR)));

	}//end testResolutionUsesAuthorizationScopedSearch()

	/**
	 * M1: a rule-set outside the caller's authorization scope (searchObjects
	 * returns nothing) resolves to a 404 — it is not evaluated by slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-a-caller-cannot-evaluate-a-rule-set-outside-their-authorization-scope
	 */
	public function testOutOfScopeRuleSetResolvesNotFound(): void {
		$this->stubScopedRows(static fn (): array => []);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(404);
		$this->service->evaluate('foreign-rule-set', []);

	}//end testOutOfScopeRuleSetResolvesNotFound()

	/**
	 * Answer rule sets to a search, recording each search's RBAC and organisation flags.
	 *
	 * @param array<int,array<string,mixed>> $ruleSets The rule sets stored.
	 *
	 * @return \ArrayObject<int,array{0:bool,1:bool}> The flags of every search, in order.
	 */
	private function storedRuleSets(array $ruleSets): \ArrayObject {
		$flags = new \ArrayObject();
		$this->objectService->method('searchObjects')->willReturnCallback(
			function (array $query = [], bool $_rbac = true, bool $_multitenancy = true) use ($ruleSets, $flags): array {
				$flags->append([$_rbac, $_multitenancy]);
				if ($this->schemaSlugOf(query: $query) !== 'rule-set') {
					return [];
				}

				return array_values(array_filter($ruleSets, static fn (array $row): bool => $row['slug'] === ($query['slug'] ?? null)));
			}
		);

		return $flags;
	}//end storedRuleSets()

	/**
	 * rules-evaluation-for-other-apps D1: an app listed in callableBy gets the active rule set, read as the system.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function testAListedAppGetsTheActiveRuleSet(): void {
		$parking = ['slug' => 'parkeren-soort-vergunning', 'status' => 'active', 'version' => '2', 'callableBy' => ['portaliq', 'pipelinq']];
		$flags = $this->storedRuleSets(ruleSets: [$parking, ['slug' => 'parkeren-soort-vergunning', 'status' => 'draft', 'callableBy' => ['portaliq']]]);

		$this->assertSame(['status' => 'ok', 'ruleSet' => $parking], $this->service->resolveForApp(app: 'portaliq', slug: 'parkeren-soort-vergunning'));
		$this->assertSame([[false, false]], $flags->getArrayCopy(), 'the one read outside a person\'s scope, and a read only');
		$this->objectService->expects($this->never())->method('saveObject');
	}//end testAListedAppGetsTheActiveRuleSet()

	/**
	 * An app that is not listed, an empty app id, or a rule set without callableBy is not allowed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-a-rule-set-names-the-apps-that-may-call-it-req-bqrx-001
	 */
	public function testAnAppThatIsNotListedIsNotAllowed(): void {
		$this->storedRuleSets(ruleSets: [
			['slug' => 'listed', 'status' => 'active', 'callableBy' => ['portaliq']],
			['slug' => 'private', 'status' => 'active'],
			['slug' => 'odd', 'status' => 'active', 'callableBy' => 'portaliq'],
		]);

		foreach ([['decidiq', 'listed'], ['', 'listed'], ['portaliq', 'private'], ['portaliq', 'odd']] as [$app, $slug]) {
			$this->assertSame(['status' => 'not-allowed', 'ruleSet' => null], $this->service->resolveForApp(app: $app, slug: $slug), $app . ' on ' . $slug);
		}
	}//end testAnAppThatIsNotListedIsNotAllowed()

	/**
	 * A blank app id is not allowed, even when the rule set lists a blank entry.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-a-rule-set-names-the-apps-that-may-call-it-req-bqrx-001
	 */
	public function testABlankAppIsNotAllowedEvenWhenTheListNamesOne(): void {
		$this->storedRuleSets(ruleSets: [['slug' => 'blank', 'status' => 'active', 'callableBy' => ['']]]);

		$this->assertSame(['status' => 'not-allowed', 'ruleSet' => null], $this->service->resolveForApp(app: ' ', slug: 'blank'));
	}//end testABlankAppIsNotAllowedEvenWhenTheListNamesOne()

	/**
	 * No active rule set, two of them, or no slug: unknown, whoever asks.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function testAnInactiveOrAmbiguousRuleSetIsUnknown(): void {
		$this->storedRuleSets(ruleSets: [
			['slug' => 'concept', 'status' => 'draft', 'callableBy' => ['portaliq']],
			['slug' => 'archived', 'status' => 'archived', 'callableBy' => ['portaliq']],
			['slug' => 'twice', 'status' => 'active', 'callableBy' => ['portaliq']],
			['slug' => 'twice', 'status' => 'active', 'callableBy' => ['portaliq']],
		]);

		foreach (['concept', 'archived', 'twice', 'missing', ' '] as $slug) {
			$this->assertSame(['status' => 'unknown-rule-set', 'ruleSet' => null], $this->service->resolveForApp(app: 'portaliq', slug: $slug), $slug);
		}
	}//end testAnInactiveOrAmbiguousRuleSetIsUnknown()

	/**
	 * REQ-BQRX-002: a rule set with a notification action, evaluated for another
	 * app, answers its outcome, sends nothing, and writes one log line naming the app.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function testEvaluateForAppSuppressesActionsAndLogsTheCaller(): void {
		$scopes = new \ArrayObject();
		$this->objectService->method('searchObjects')->willReturnCallback(
			function (array $query = [], bool $_rbac = true, bool $_multitenancy = true) use ($scopes): array {
				$scopes->append([$_rbac, $_multitenancy]);
				return $this->conditionActionFindAllResults($this->schemaSlugOf(query: $query));
			}
		);
		$logs = [];
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$logs): \OCA\OpenRegister\Db\ObjectEntity {
				$logs[] = ['object' => $object, 'schema' => ($rest['schema'] ?? $rest[2] ?? null)];
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);
		$this->actionDispatcher->expects($this->never())->method('__invoke');

		$ruleSet = ['slug' => 'escalate', 'version' => '1.0.0', 'ruleType' => 'condition-action', 'status' => 'active'];
		$outcome = $this->service->evaluateForApp(app: 'portaliq', ruleSet: $ruleSet, payload: []);

		$this->assertSame(['always-notify'], $outcome['triggeredRules']);
		$this->assertSame('1.0.0', $outcome['version']);
		$this->assertSame([], $outcome['errors']);
		$this->assertSame([[false, false]], $scopes->getArrayCopy(), 'one read of the rules, as the system, and no read of the rule set');
		$this->assertCount(1, $logs);
		$this->assertSame('portaliq', $logs[0]['object']['callerApp']);
		$this->assertSame('app', $logs[0]['object']['triggerContext']);
		$this->assertSame('1.0.0', $logs[0]['object']['ruleSetVersion']);
		$this->assertSame('escalate', $logs[0]['object']['ruleSetId']);
	}//end testEvaluateForAppSuppressesActionsAndLogsTheCaller()

	/**
	 * REQ-BQRX-002: only the rule set's own organisation's rules join the evaluation.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function testEvaluateForAppKeepsOnlyItsOwnOrganisationsRules(): void {
		$this->stubScopedRows(
			static function (string $registerSlug, string $schema, array $filters = []): array {
				if ($schema !== 'condition-action-rule') {
					return [];
				}

				$rule = static fn (string $name, string $organisation): array => [
					'ruleSetId' => 'escalate',
					'name' => $name,
					'condition' => '',
					'actions' => [],
					'active' => true,
					'@self' => ['organisation' => $organisation],
				];
				return [$rule('ours', 'org-a'), $rule('theirs', 'org-b')];
			}
		);

		$ruleSet = ['slug' => 'escalate', 'version' => '3', 'ruleType' => 'condition-action', '@self' => ['organisation' => 'org-a']];
		$outcome = $this->service->evaluateForApp(app: 'portaliq', ruleSet: $ruleSet, payload: []);

		$this->assertSame(['ours'], $outcome['triggeredRules']);
	}//end testEvaluateForAppKeepsOnlyItsOwnOrganisationsRules()

	/**
	 * REQ-BQRX-002: a decision table answers through the command path from the
	 * rule set it was given, without reading the rule set in a person's scope.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function testEvaluateForAppDecidesFromTheGivenRuleSet(): void {
		$reads = new \ArrayObject();
		$this->objectService->method('searchObjects')->willReturnCallback(
			function (array $query = [], bool $_rbac = true, bool $_multitenancy = true) use ($reads): array {
				$reads->append([$this->schemaSlugOf(query: $query), $_rbac, $_multitenancy]);
				return [];
			}
		);
		$this->objectService->expects($this->once())->method('saveObject');

		$ruleSet = ['slug' => 'loan-eligibility', 'version' => '1.0.0', 'ruleType' => 'decision-table'];
		$outcome = $this->service->evaluateForApp(
			app: 'portaliq',
			ruleSet: $ruleSet,
			payload: ['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]]
		);

		$this->assertSame('approve', $outcome['result']['decision']);
		$this->assertSame('1.0.0', $outcome['version']);
		$this->assertSame([['condition-action-rule', false, false]], $reads->getArrayCopy(), 'the rule set is not read again, nothing in a person\'s scope');
	}//end testEvaluateForAppDecidesFromTheGivenRuleSet()

	/**
	 * REQ-BRE-007: a rule set held by another organisation is not found.
	 *
	 * The caller sits in organisation B; `loan-eligibility` and the `buildiq`
	 * register are held by organisation A. OpenRegister's organisation filter is
	 * modelled as it behaves: a read with `_multitenancy: true` sees none of
	 * organisation A's objects, and the filtered register lookup behind
	 * `searchObjectsBySlug` throws. Only a read with the filter OFF sees the rule
	 * set, which is exactly what must not happen (buildiq#988).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	public function testRuleSetHeldByAnotherOrganisationResolvesNotFound(): void {
		$this->modelOrganisationB();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(404);
		$this->service->evaluate(
			'loan-eligibility',
			['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]]
		);

	}//end testRuleSetHeldByAnotherOrganisationResolvesNotFound()

	/**
	 * REQ-BRE-007: the shared bundle cache does not hand organisation A's rule
	 * set to a caller in organisation B.
	 *
	 * The cache is distributed and was keyed by slug alone, so the first
	 * caller's bundle answered every caller for 30 seconds.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	public function testCachedBundleOfAnotherOrganisationIsNotServed(): void {
		$this->modelOrganisationB();

		$cache = $this->createMock(RuleSetCacheManager::class);
		$cache->method('get')->willReturn(
			[
				'ruleSet' => $this->loanFindAllResults('rule-set')[0],
				'ruleType' => 'decision-table',
				'decisionTables' => $this->loanFindAllResults('decision-table'),
				'conditionRules' => [],
			]
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(404);
		$this->serviceWith(cacheManager: $cache)->evaluate(
			'loan-eligibility',
			['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]]
		);

	}//end testCachedBundleOfAnotherOrganisationIsNotServed()

	/**
	 * Activating a new version is served on the next request: the cached
	 * bundle of the old version is keyed by that version, so it is not reused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-new-version-active-after-cache-refresh
	 */
	public function testANewlyActivatedVersionIsServedDespiteTheCachedOldOne(): void {
		$store = [];
		$sets = [];
		$cache = $this->createMock(RuleSetCacheManager::class);
		$cache->method('get')->willReturnCallback(
			static function (string $key) use (&$store): ?array {
				return ($store[$key] ?? null);
			}
		);
		$cache->method('set')->willReturnCallback(
			static function (string $key, array $bundle) use (&$store, &$sets): void {
				$store[$key] = $bundle;
				$sets[] = (string)$bundle['ruleSet']['version'];
			}
		);

		$active = '1.0.0';
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []) use (&$active): array {
				$rows = $this->loanFindAllResults($schema);
				if ($schema === 'rule-set') {
					$rows[0]['version'] = $active;
				}
				return $rows;
			}
		);
		$service = $this->serviceWith(cacheManager: $cache);
		$payload = ['applicant' => ['age' => 30, 'monthlyIncome' => 3000, 'creditScore' => 700]];

		$service->evaluate('loan-eligibility', $payload);
		$service->evaluate('loan-eligibility', $payload);
		$active = '1.0.1';
		$service->evaluate('loan-eligibility', $payload);
		$answer = $service->evaluate('loan-eligibility', $payload);

		// The old version's bundle is cached once and reused; the new version
		// is loaded on its first request instead of being served the old bundle.
		$this->assertSame(['1.0.0', '1.0.1'], $sets);
		$this->assertCount(2, $store, 'one cached bundle per version');
		$this->assertSame('approve', $answer['result']['decision']);

	}//end testANewlyActivatedVersionIsServedDespiteTheCachedOldOne()

	/**
	 * OpenRegister's register lookup: the `buildiq` register is held by one
	 * organisation, so only the unfiltered lookup finds it for every caller.
	 *
	 * @return RegisterMapper&MockObject
	 */
	private function registerMapper(): RegisterMapper&MockObject {
		$register = new Register();
		$register->setId(7);
		$register->setSchemas(array_values(self::SCHEMA_IDS));

		$mapper = $this->createMock(RegisterMapper::class);
		$mapper->method('find')->willReturnCallback(
			static function (string|int $id, bool $_rbac = true, bool $_multitenancy = true) use ($register): Register {
				if ($_multitenancy === true) {
					throw new DoesNotExistException('Register not found in the caller organisation: ' . $id);
				}

				return $register;
			}
		);

		return $mapper;
	}//end registerMapper()

	/**
	 * OpenRegister's slug-to-id lookup, with `rule-test-case` also held by
	 * another app, so resolution has to pick the one in the register.
	 *
	 * @return SchemaMapper&MockObject
	 */
	private function schemaMapper(): SchemaMapper&MockObject {
		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->method('findIdsBySlugs')->willReturnCallback(
			static function (array $slugs): array {
				$map = [];
				foreach ($slugs as $slug) {
					$ids = [];
					if (isset(self::SCHEMA_IDS[$slug]) === true) {
						$ids[] = (string)self::SCHEMA_IDS[$slug];
					}

					if ($slug === 'rule-test-case') {
						$ids[] = '9001';
					}

					$map[strtolower($slug)] = $ids;
				}

				return $map;
			}
		);

		return $mapper;
	}//end schemaMapper()

	/**
	 * Answer the organisation-scoped search with rows per schema slug.
	 *
	 * @param callable $rows Called as ($registerSlug, $schemaSlug, $filters).
	 *
	 * @return void
	 */
	private function stubScopedRows(callable $rows): void {
		$this->objectService->method('searchObjects')->willReturnCallback(
			function (array $query = [], bool $_rbac = true, bool $_multitenancy = true) use ($rows): array {
				$filters = $query;
				unset($filters['@self']);
				return $rows(RuleEngineService::REGISTER_SLUG, $this->schemaSlugOf(query: $query), $filters);
			}
		);

	}//end stubScopedRows()

	/**
	 * OpenRegister as a caller in organisation B meets it, with every rule-engine
	 * object held by organisation A.
	 *
	 * @return void
	 */
	private function modelOrganisationB(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturnCallback(
			function (string $registerSlug, string $schema, array $filters = [], bool $_rbac = true, bool $_multitenancy = true): array {
				if ($_multitenancy === true) {
					throw new DoesNotExistException('searchObjectsBySlug: register slug not found in caller organisation: ' . $registerSlug);
				}

				return $this->loanFindAllResults($schema);
			}
		);
		$this->objectService->method('searchObjects')->willReturnCallback(
			function (array $query = [], bool $_rbac = true, bool $_multitenancy = true): array {
				if ($_multitenancy === true) {
					return [];
				}

				return $this->loanFindAllResults($this->schemaSlugOf(query: $query));
			}
		);

	}//end modelOrganisationB()

	/**
	 * The schema slug a numeric-id search names, per {@see self::SCHEMA_IDS}.
	 *
	 * @param array<string,mixed> $query The searchObjects query.
	 *
	 * @return string
	 */
	private function schemaSlugOf(array $query): string {
		$slug = array_search((int)($query['@self']['schema'] ?? 0), self::SCHEMA_IDS, true);
		if ($slug === false) {
			return '';
		}

		return $slug;
	}//end schemaSlugOf()

	/**
	 * A service wired like setUp()'s, with another cache manager.
	 *
	 * @param RuleSetCacheManager $cacheManager The cache to use.
	 *
	 * @return RuleEngineService
	 */
	private function serviceWith(RuleSetCacheManager $cacheManager): RuleEngineService {
		$evaluator = new ExpressionEvaluator();
		return new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: new DecisionTableEvaluator($evaluator, $this->sharedEvaluator()),
				conditionExecutor: new ConditionActionExecutor($evaluator),
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $cacheManager, logger: $this->createMock(LoggerInterface::class)),
		);

	}//end serviceWith()

	/**
	 * A wet run of an automation's `aut-` rule set is recorded as that automation's run; a dry run is not.
	 *
	 * @return void
	 */
	public function testAWetAutomationRunIsRecordedAndADryRunIsNot(): void {
		$this->stubScopedRows(
			function (string $registerSlug, string $schema, array $filters = []): array {
				$rows = $this->conditionActionFindAllResults($schema);
				foreach ($rows as $i => $row) {
					$rows[$i]['slug']      = 'aut-a1b2c3d4';
					$rows[$i]['ruleSetId'] = 'aut-a1b2c3d4';
				}

				return $rows;
			}
		);

		$finished = [];
		$recorder = $this->createMock(\OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface::class);
		$recorder->method('start')->willReturnCallback(
			static fn (array $automation, string $trigger): array => ['automation' => (string)$automation['id'], 'trigger' => $trigger]
		);
		$recorder->method('step')->willReturnCallback(
			static function (array $run, string $action, string $outcome, string $message = ''): array {
				$run['steps'][] = [$action, $outcome];
				return $run;
			}
		);
		$recorder->method('finish')->willReturnCallback(
			static function (array $run, string $outcome) use (&$finished): string {
				$finished[] = $run + ['outcome' => $outcome];
				return 'run-1';
			}
		);
		$automations = $this->createMock(ObjectServiceInterface::class);
		$automations->method('findAll')->willReturn(
			[['id' => 'a1b2c3d4-0000-4000-8000-000000000001', 'provenance' => ['ruleSetSlug' => 'aut-a1b2c3d4']]]
		);

		$evaluator = new ExpressionEvaluator();
		$service   = new RuleEngineService(
			logWriter: new RuleExecutionLogWriter($this->objectService, $this->userSession, $this->createMock(LoggerInterface::class)),
			evaluators: new RuleEvaluators(
				decisionEvaluator: new DecisionTableEvaluator($evaluator, $this->sharedEvaluator()),
				conditionExecutor: new ConditionActionExecutor($evaluator),
				actionDispatcher: $this->actionDispatcher,
				cacheManager: $this->cacheManager
			),
			userSession: $this->userSession,
			bundles: new RuleBundles(reader: $this->reader, tables: $this->tables, cacheManager: $this->cacheManager, logger: $this->createMock(LoggerInterface::class)),
			runLog: new \OCA\Buildiq\Service\AutomationRunLog(recorder: $recorder, objectService: $automations, logger: $this->createMock(LoggerInterface::class))
		);

		$service->evaluate('aut-a1b2c3d4', [], new RuleEvaluationOptions(mode: EvaluationMode::DryRun));
		$this->assertSame([], $finished);

		$service->evaluate('aut-a1b2c3d4', []);
		$this->assertSame(
			[
				[
					'automation' => 'a1b2c3d4-0000-4000-8000-000000000001',
					'trigger' => 'manual',
					'steps' => [['send-notification', 'succeeded']],
					'outcome' => 'succeeded',
				],
			],
			$finished
		);

	}//end testAWetAutomationRunIsRecordedAndADryRunIsNot()
}//end class
