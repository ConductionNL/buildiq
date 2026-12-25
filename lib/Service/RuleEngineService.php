<?php

/**
 * Buildiq RuleEngineService
 *
 * The single evaluation surface for the business-rules engine. Loads a RuleSet
 * bundle by slug (from the hot-reload cache or OpenRegister), evaluates its
 * DecisionTable and/or ConditionActionRules against an input payload, persists
 * a RuleExecutionLog audit record (AVG art. 22), and returns the result.
 *
 * Multi-tenant isolation, PII masking, the 500 ms time budget (design.md
 * Decision 10) and dry-run mode all live here. The actual evaluation algorithms
 * are delegated to DecisionTableEvaluator and ConditionActionExecutor — this
 * service is the orchestrator and the OpenRegister boundary (ADR-022: only the
 * real ObjectService API find/findAll/saveObject/searchObject is used).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.2
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.3
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Runtime rule-evaluation orchestrator.
 */
class RuleEngineService implements RuleEngineServiceInterface {

	public const CONDITION_RULE_SCHEMA = 'condition-action-rule';

	/**
	 * Maximum `call-rule-set` chain depth (DoS hardening, harden-xss-dos-csrf).
	 *
	 * A condition-action rule may dispatch a `call-rule-set` action that
	 * re-enters {@see evaluate()} via RuleActionDispatcher. Without a bound a
	 * self- or mutually-referential rule set recurses until the worker crashes,
	 * writing a log row and firing side effects at every level. Legitimate
	 * nesting is shallow, so 10 is generous.
	 */
	private const MAX_CALL_DEPTH = 10;

	/**
	 * Maximum recursion depth of {@see maskPii()} (defence-in-depth against a
	 * deeply-nested payload; primary bound is the controller's payload cap).
	 */
	private const MAX_MASK_DEPTH = 64;

	/**
	 * Fields masked in RuleExecutionLog input when masking is enabled.
	 *
	 * @var array<int,string>
	 */
	private const PII_FIELDS = ['bsn', 'ssn', 'email', 'phone', 'iban'];

	/**
	 * Current `call-rule-set` chain depth (re-entry guard, harden-xss-dos-csrf).
	 *
	 * @var integer
	 */
	private int $callDepth = 0;

	/**
	 * Rule-set slugs currently active in the evaluation chain (cycle guard).
	 *
	 * @var array<int,string>
	 */
	private array $activeSlugs = [];

	/**
	 * DMN table evaluator.
	 *
	 * @var DecisionTableEvaluator
	 */
	private readonly DecisionTableEvaluator $decisionEvaluator;

	/**
	 * Condition-action chain executor.
	 *
	 * @var ConditionActionExecutor
	 */
	private readonly ConditionActionExecutor $conditionExecutor;

	/**
	 * Wired side-effect dispatcher (spec REQ-AUTD-010 — fixes the verified defect where side-effecting
	 * actions silently no-op in wet runs because no dispatcher was ever passed to the executor).
	 *
	 * @var RuleActionDispatcher
	 */
	private readonly RuleActionDispatcher $actionDispatcher;

	/**
	 * Hot-reload bundle cache.
	 *
	 * @var RuleSetCacheManager
	 */
	private readonly RuleSetCacheManager $cacheManager;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param RuleEvaluators $evaluators The decision table evaluator, condition executor, action dispatcher and rule cache.
	 * @param IUserSession $userSession Current user session.
	 * @param LoggerInterface $logger PSR logger.
	 * @param RuleObjectReader $reader Organisation-scoped reads of rule-engine objects (REQ-BRE-007).
	 * @param StoredDecisionTables $tables A rule set's decision table, held in OpenRegister's decision-tables register (decision 196).
	 * @param AutomationRunLog|null $runLog Records a wet run of an automation's `aut-` rule set (logic-automation-run-log).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		RuleEvaluators $evaluators,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private readonly RuleObjectReader $reader,
		private readonly StoredDecisionTables $tables,
		private readonly ?AutomationRunLog $runLog = null,
	) {
		$this->decisionEvaluator = $evaluators->decisionEvaluator;
		$this->conditionExecutor = $evaluators->conditionExecutor;
		$this->actionDispatcher = $evaluators->actionDispatcher;
		$this->cacheManager = $evaluators->cacheManager;

	}//end __construct()

	/**
	 * Evaluate a RuleSet against a payload.
	 *
	 * @param string $ruleSetSlug The RuleSet slug.
	 * @param array<string,mixed> $payload The input payload.
	 * @param RuleEvaluationOptions|null $options Optional pinned `version` (default: active), `dryRun` (side-effecting
	 *                      actions are suppressed), `maskPii` (mask PII fields in the audit log) and `preview` (a live
	 *                      preview for a form being filled in: no execution log entry is written and no side-effecting
	 *                      action runs, REQ-BQLV-004; a preview answer is never trusted for a save).
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>}
	 *
	 * @throws RuntimeException When the RuleSet is not found / not owned, or on timeout.
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-live-evaluation-leaves-no-log-trail-req-bqlv-004
	 */
	#[\Override]
	public function evaluate(
		string $ruleSetSlug,
		array $payload,
		?RuleEvaluationOptions $options = null,
	): array {
		$given = ($options ?? new RuleEvaluationOptions());
		$options = new RuleEvaluationOptions(
			version: $given->version,
			dryRun: ($given->dryRun === true || $given->preview === true),
			maskPii: $given->maskPii,
			preview: $given->preview
		);
		return $this->evaluateGuarded(evaluation: new RuleSetEvaluation(ruleSetSlug: $ruleSetSlug, payload: $payload, options: $options));

	}//end evaluate()

	/**
	 * Resolve the active rule set another app asks for, and whether that app may call it.
	 *
	 * The one read of rule sets outside a person's scope (design D1): the rule
	 * set is read as the system, so this method alone decides what the app
	 * gets. `not-allowed` unless the app is listed in `callableBy`;
	 * `unknown-rule-set` when no active rule set has the slug, or when more
	 * than one does (two organisations' rule sets are never guessed between).
	 *
	 * @param string $app  The calling app id.
	 * @param string $slug The rule set slug.
	 *
	 * @return array{status:'ok'|'unknown-rule-set'|'not-allowed',ruleSet:array<string,mixed>|null}
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	#[\Override]
	public function resolveForApp(string $app, string $slug): array {
		if (trim($slug) === '') {
			return ['status' => 'unknown-rule-set', 'ruleSet' => null];
		}

		$ruleSet = $this->activeRuleSet(slug: $slug);
		if ($ruleSet === null) {
			return ['status' => 'unknown-rule-set', 'ruleSet' => null];
		}

		if (self::isCallableBy(app: $app, ruleSet: $ruleSet) === false) {
			return ['status' => 'not-allowed', 'ruleSet' => null];
		}

		return ['status' => 'ok', 'ruleSet' => $ruleSet];

	}//end resolveForApp()

	/**
	 * The one active rule set with the slug, or null when there is none or more than one.
	 *
	 * @param string $slug The rule set slug.
	 *
	 * @return array<string,mixed>|null
	 */
	private function activeRuleSet(string $slug): ?array {
		$active = array_values(
			array_filter(
				$this->reader->findAsSystem(schema: self::RULE_SET_SCHEMA, filters: ['slug' => $slug]),
				static fn (array $row): bool => ($row['slug'] ?? null) === $slug && ($row['status'] ?? '') === 'active'
			)
		);
		if (count($active) > 1) {
			$this->logger->warning('Buildiq: more than one active rule set has slug "' . $slug . '"; another app is not given either');
		}

		if (count($active) !== 1) {
			return null;
		}

		return $active[0];
	}//end activeRuleSet()

	/**
	 * Whether the rule set lists the app among those that may call it.
	 *
	 * @param string              $app     The calling app id.
	 * @param array<string,mixed> $ruleSet The rule set.
	 *
	 * @return bool
	 */
	private static function isCallableBy(string $app, array $ruleSet): bool {
		$callableBy = ($ruleSet['callableBy'] ?? []);

		return trim($app) !== '' && is_array($callableBy) === true && in_array($app, $callableBy, true) === true;
	}//end isCallableBy()

	/**
	 * Evaluate a rule set that {@see resolveForApp()} gave another app.
	 *
	 * Every action is suppressed (as a dry run), and one execution log line is
	 * written naming the calling app and the version (design D2 steps 3 and 4).
	 * The rule set is not read again: its tables come from the decision-tables
	 * register under its own key, its condition-action rules from its own
	 * organisation.
	 *
	 * @param string              $app     The calling app id.
	 * @param array<string,mixed> $ruleSet The rule set resolveForApp() answered.
	 * @param array<string,mixed> $payload The checked inputs.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>,version:string}
	 *
	 * @throws RuntimeException On a cycle or an over-deep chain.
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	#[\Override]
	public function evaluateForApp(string $app, array $ruleSet, array $payload): array {
		$options = new RuleEvaluationOptions(dryRun: true, callerApp: $app);
		$evaluation = new RuleSetEvaluation(ruleSetSlug: (string)($ruleSet['slug'] ?? ''), payload: $payload, options: $options);

		$outcome = $this->evaluateGuarded(evaluation: $evaluation, resolved: $ruleSet);
		$outcome['version'] = (string)($ruleSet['version'] ?? '');

		return $outcome;

	}//end evaluateForApp()

	/**
	 * Evaluate a decision table that is not saved yet against a sample payload.
	 *
	 * @param array<string,mixed> $table   The DecisionTable data as the editor holds it.
	 * @param array<string,mixed> $payload The sample inputs.
	 *
	 * @return array{outcome:array<string,mixed>,issues:array{overlaps:array<int,string>,unreachable:array<int,string>}}
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
	 */
	#[\Override]
	public function previewTable(array $table, array $payload): array {
		return [
			'outcome' => $this->decisionEvaluator->evaluate(table: $table, payload: $payload),
			'issues' => $this->decisionEvaluator->detectIssues(table: $table),
		];
	}//end previewTable()

	/**
	 * The bundle of a rule set resolved for a calling app, read without a person's scope.
	 *
	 * Condition-action rules are kept only when they belong to the rule set's
	 * own organisation, so another organisation's rules under the same slug
	 * never join the evaluation.
	 *
	 * @param array<string,mixed> $ruleSet The resolved rule set.
	 *
	 * @return array{ruleSet:array<string,mixed>,decisionTables:array<int,mixed>,conditionRules:array<int,mixed>}
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	private function resolvedBundle(array $ruleSet): array {
		$organisation = self::organisationOf(row: $ruleSet);
		$rules = array_values(
			array_filter(
				$this->reader->findAsSystem(schema: self::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => (string)($ruleSet['slug'] ?? '')]),
				static fn (array $rule): bool => self::organisationOf(row: $rule) === $organisation
			)
		);

		return [
			'ruleSet' => $ruleSet,
			'decisionTables' => $this->tables->forRuleSet(ruleSet: $ruleSet),
			'conditionRules' => $rules,
		];

	}//end resolvedBundle()

	/**
	 * The organisation an OpenRegister object belongs to, or '' when it names none.
	 *
	 * @param array<string,mixed> $row The object.
	 *
	 * @return string
	 */
	private static function organisationOf(array $row): string {
		$self = $row['@self'] ?? [];
		if (is_array($self) === false) {
			return '';
		}

		return (string)($self['organisation'] ?? '');

	}//end organisationOf()

	/**
	 * Evaluate a RuleSet inside the re-entry and depth guards of a call-rule-set chain.
	 *
	 * @param RuleSetEvaluation        $evaluation The rule set, payload and options.
	 * @param array<string,mixed>|null $resolved   A rule set already resolved by {@see resolveForApp()},
	 *                                             or null to resolve it in the caller's scope.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>}
	 *
	 * @throws RuntimeException On a cycle, an over-deep chain, a missing RuleSet or a timeout.
	 */
	private function evaluateGuarded(RuleSetEvaluation $evaluation, ?array $resolved = null): array {
		$this->assertCanEnter(ruleSetSlug: $evaluation->ruleSetSlug);

		++$this->callDepth;
		$this->activeSlugs[] = $evaluation->ruleSetSlug;
		try {
			return $this->evaluateChain(evaluation: $evaluation, resolved: $resolved);
		} finally {
			--$this->callDepth;
			array_pop($this->activeSlugs);
		}

	}//end evaluateGuarded()

	/**
	 * Refuse a rule set that is already active in this chain, or a chain that is too deep.
	 *
	 * Thrown before any state mutation, log write, or side effect for this level.
	 *
	 * @param string $ruleSetSlug The RuleSet slug about to be evaluated.
	 *
	 * @return void
	 *
	 * @throws RuntimeException With code 508 on a cycle or an over-deep chain.
	 */
	private function assertCanEnter(string $ruleSetSlug): void {
		// Re-entry cycle guard: a rule set already active in this chain must not
		// be re-evaluated (self- or mutually-referential call-rule-set).
		if (in_array($ruleSetSlug, $this->activeSlugs, true) === true) {
			throw new RuntimeException(
				'Rule-set cycle detected: "' . $ruleSetSlug . '" is already being evaluated in this chain.',
				508
			);
		}

		// Depth guard: bound the call-rule-set chain length.
		if ($this->callDepth >= self::MAX_CALL_DEPTH) {
			throw new RuntimeException(
				'Rule-set call chain exceeded the maximum depth of ' . self::MAX_CALL_DEPTH . '.',
				508
			);
		}

	}//end assertCanEnter()

	/**
	 * Run a single RuleSet evaluation (re-entry-guarded by {@see evaluateGuarded()}).
	 *
	 * @param RuleSetEvaluation        $evaluation The rule set, payload and options.
	 * @param array<string,mixed>|null $resolved   A rule set resolved for a calling app, or null.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>}
	 *
	 * @throws RuntimeException When the RuleSet is not found / not owned, or on timeout.
	 */
	private function evaluateChain(RuleSetEvaluation $evaluation, ?array $resolved = null): array {
		if ($resolved !== null) {
			$bundle = $this->resolvedBundle(ruleSet: $resolved);
		}

		if ($resolved === null) {
			$bundle = $this->loadBundle(slug: $evaluation->ruleSetSlug, version: $evaluation->options->version);
		}
		if ($bundle === null) {
			throw new RuntimeException('RuleSet "' . $evaluation->ruleSetSlug . '" not found.', 404);
		}

		$answer = $this->runBundle(bundle: $bundle, evaluation: $evaluation);
		$outcome = $this->timedOutcome(answer: $answer, startedAt: $evaluation->startedAt);

		if ($evaluation->options->preview === false) {
			$this->persistLog(run: $this->runRecord(evaluation: $evaluation, bundle: $bundle), outcome: $outcome);
		}

		if ($evaluation->options->dryRun === false) {
			$this->runLog?->ruleSetRan(
				ruleSetSlug: $evaluation->ruleSetSlug,
				payload: $evaluation->payload,
				outcome: $outcome,
				context: [
					'rules' => $bundle['conditionRules'],
					'actor' => (string)($this->userSession->getUser()?->getUID() ?? ''),
				]
			);
		}

		return $outcome;
	}//end evaluateChain()

	/**
	 * Evaluate a loaded bundle by its rule type; a throwing evaluator becomes an error.
	 *
	 * @param array<string,mixed> $bundle     The RuleSet bundle.
	 * @param RuleSetEvaluation   $evaluation The rule set, payload, options and start time.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,errors:array<int,string>}
	 */
	private function runBundle(array $bundle, RuleSetEvaluation $evaluation): array {
		try {
			$ruleType = (string)($bundle['ruleSet']['ruleType'] ?? 'decision-table');

			if ($ruleType === 'decision-table' && $bundle['decisionTables'] !== []) {
				return $this->runDecisionTable(table: $bundle['decisionTables'][0], payload: $evaluation->payload);
			}

			if ($ruleType === 'condition-action') {
				return $this->runConditionRules(rules: $bundle['conditionRules'], evaluation: $evaluation);
			}
		} catch (Throwable $e) {
			return ['result' => [], 'triggeredRules' => [], 'errors' => [$e->getMessage()]];
		}

		return ['result' => [], 'triggeredRules' => [], 'errors' => []];
	}//end runBundle()

	/**
	 * Evaluate the first decision table of a RuleSet.
	 *
	 * @param array<string,mixed> $table   The decision table.
	 * @param array<string,mixed> $payload The input payload.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,errors:array<int,string>}
	 */
	private function runDecisionTable(array $table, array $payload): array {
		$outcome = $this->decisionEvaluator->evaluate($table, $payload);
		$result = $outcome['outputColumns'];
		$triggeredRules = [];
		if ($outcome['triggeredRuleId'] !== null) {
			$triggeredRules[] = $outcome['triggeredRuleId'];
		}

		return ['result' => $result, 'triggeredRules' => $triggeredRules, 'errors' => []];
	}//end runDecisionTable()

	/**
	 * Execute the condition-action rules of a RuleSet.
	 *
	 * Pass the wired dispatcher (spec REQ-AUTD-010) — the executor itself
	 * suppresses dispatch when dry-run is set, so it is always safe to hand the
	 * real dispatcher through here.
	 *
	 * @param array<int,mixed>  $rules      The condition-action rules.
	 * @param RuleSetEvaluation $evaluation The rule set, payload, options and start time.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,errors:array<int,string>}
	 */
	private function runConditionRules(array $rules, RuleSetEvaluation $evaluation): array {
		$outcome = $this->conditionExecutor->execute(
			$rules,
			$evaluation->payload,
			$evaluation->options->dryRun,
			$this->budgetedDispatcher(startedAt: $evaluation->startedAt)
		);

		return [
			'result' => $outcome['result'],
			'triggeredRules' => array_column($outcome['triggeredRules'], 'name'),
			'errors' => $outcome['errors'],
		];
	}//end runConditionRules()

	/**
	 * The action dispatcher behind the evaluation's time budget.
	 *
	 * Once the evaluation has used its budget, no further side-effecting action is
	 * run: the dispatch throws instead, which the executor records as that action's
	 * error (spec REQ-BRE-006 'Evaluation timeout error': no action is executed).
	 *
	 * @param float $startedAt When the evaluation started.
	 *
	 * @return callable(string, array<string,mixed>, array<string,mixed>): mixed
	 */
	private function budgetedDispatcher(float $startedAt): callable {
		$dispatcher = $this->actionDispatcher;

		return static function (string $type, array $params, array $payload) use ($dispatcher, $startedAt): mixed {
			if (self::elapsedMs(startedAt: $startedAt) > self::TIMEOUT_MS) {
				throw new RuntimeException(self::TIMED_OUT . ': the ' . $type . ' action was not run.', 408);
			}

			return $dispatcher($type, $params, $payload);
		};
	}//end budgetedDispatcher()

	/**
	 * Milliseconds since the evaluation started.
	 *
	 * @param float $startedAt When the evaluation started.
	 *
	 * @return int
	 */
	private static function elapsedMs(float $startedAt): int {
		return (int)round((microtime(true) - $startedAt) * 1000.0);
	}//end elapsedMs()

	/**
	 * The evaluation answer with its duration, flagging a run over the time budget.
	 *
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,errors:array<int,string>} $answer    What the evaluators answered.
	 * @param float                                                                                       $startedAt When the evaluation started.
	 *
	 * @return array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>}
	 */
	private function timedOutcome(array $answer, float $startedAt): array {
		$durationMs = self::elapsedMs(startedAt: $startedAt);

		$errors = $answer['errors'];
		if ($durationMs > self::TIMEOUT_MS) {
			$errors[] = self::TIMED_OUT . ' after ' . $durationMs . 'ms (budget ' . self::TIMEOUT_MS . 'ms).';
		}

		return [
			'result' => $answer['result'],
			'triggeredRules' => $answer['triggeredRules'],
			'executionTime' => $durationMs,
			'errors' => $errors,
		];
	}//end timedOutcome()

	/**
	 * What the execution log records about the run itself.
	 *
	 * @param RuleSetEvaluation   $evaluation The rule set, payload and options.
	 * @param array<string,mixed> $bundle     The RuleSet bundle.
	 *
	 * @return array{ruleSetSlug:string,version:string,payload:array<string,mixed>,maskPii:bool,callerApp:string,dryRun:bool}
	 */
	private function runRecord(RuleSetEvaluation $evaluation, array $bundle): array {
		return [
			'ruleSetSlug' => $evaluation->ruleSetSlug,
			'version' => (string)($bundle['ruleSet']['version'] ?? ''),
			'payload' => $evaluation->payload,
			'maskPii' => $evaluation->options->maskPii,
			'callerApp' => $evaluation->options->callerApp,
			'dryRun' => $evaluation->options->dryRun,
		];
	}//end runRecord()

	/**
	 * Load (and cache) a RuleSet bundle: the RuleSet plus its tables/rules.
	 *
	 * Every read goes through {@see RuleObjectReader}, which applies the
	 * schema's RBAC and the caller's organisation (REQ-BRE-007): a rule set
	 * held by another organisation resolves to null, so the caller answers 404.
	 * The decision table is then read from OpenRegister's decision-tables
	 * register under a key derived from that resolved rule set, so it is only
	 * reachable through a rule set the caller could already see.
	 *
	 * The rule set itself is read on every call, never from the cache. The
	 * cache is distributed and shared by every caller, so a bundle keyed by
	 * slug alone handed the first caller's rule set to everyone for the TTL.
	 * The key now carries the resolved rule set's identity, and only its
	 * tables and rules are served from it.
	 *
	 * @param string $slug The RuleSet slug.
	 * @param string|null $version Optional pinned version.
	 *
	 * @return array{ruleSet:array<string,mixed>,decisionTables:array<int,mixed>,conditionRules:array<int,mixed>}|null
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	private function loadBundle(string $slug, ?string $version): ?array {
		$ruleSet = $this->findOne(schema: self::RULE_SET_SCHEMA, filters: ['slug' => $slug]);
		if ($ruleSet === null) {
			return null;
		}

		if ($version !== null && (string)($ruleSet['version'] ?? '') !== $version) {
			// Pinned version requested but the active row is a different one.
			// Without version-history storage we only serve the active row, so
			// a mismatch is a not-found for the pinned request.
			return null;
		}

		$cacheKey = $slug . '#' . $this->identityOf(ruleSet: $ruleSet);
		$cached = $this->cacheManager->get($cacheKey, $version);
		if ($cached !== null) {
			$cached['ruleSet'] = $ruleSet;
			return $cached;
		}

		$bundle = [
			'ruleSet' => $ruleSet,
			'ruleType' => (string)($ruleSet['ruleType'] ?? 'decision-table'),
			'decisionTables' => $this->tables->forRuleSet(ruleSet: $ruleSet),
			'conditionRules' => $this->findMany(schema: self::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => $slug]),
		];

		$this->cacheManager->set($cacheKey, $bundle, $version);
		return $bundle;
	}//end loadBundle()

	/**
	 * What tells this rule set apart from another organisation's rule set with
	 * the same slug: its object id, and its organisation and version.
	 *
	 * @param array<string,mixed> $ruleSet The resolved rule set.
	 *
	 * @return string
	 */
	private function identityOf(array $ruleSet): string {
		$self = [];
		if (is_array($ruleSet['@self'] ?? null) === true) {
			$self = $ruleSet['@self'];
		}

		return implode(
			'|',
			[
				(string)($ruleSet['id'] ?? ($self['id'] ?? ($self['uuid'] ?? ''))),
				(string)($self['organisation'] ?? ''),
				(string)($ruleSet['version'] ?? ''),
			]
		);
	}//end identityOf()

	/**
	 * Persist a RuleExecutionLog audit record.
	 *
	 * @param array{ruleSetSlug:string,version:string,payload:array<string,mixed>,maskPii:bool,callerApp:string,dryRun:bool} $run The run:
	 *        the RuleSet slug and version, the raw input payload, whether to mask PII in the log,
	 *        the app that asked (empty for the API), and whether it was a dry run.
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>} $outcome The answer.
	 *
	 * @return void
	 */
	private function persistLog(array $run, array $outcome): void {
		$log = $this->logRecord(run: $run, outcome: $outcome);

		try {
			$this->objectService->saveObject(
				object: $log,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::EXECUTION_LOG_SCHEMA))
			);
		} catch (Throwable $e) {
			// A failed audit write must not abort the evaluation response, but
			// it is a compliance gap — log at error so ops alerting catches it.
			$this->logger->error(
				'Buildiq: failed to persist RuleExecutionLog',
				['ruleSet' => $run['ruleSetSlug'], 'exception' => $e->getMessage()]
			);
		}

	}//end persistLog()

	/**
	 * The RuleExecutionLog record of a run.
	 *
	 * @param array{ruleSetSlug:string,version:string,payload:array<string,mixed>,maskPii:bool,callerApp:string,dryRun:bool} $run     The run.
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>} $outcome The answer.
	 *
	 * @return array<string,mixed>
	 */
	private function logRecord(array $run, array $outcome): array {
		$log = [
			'ruleSetId' => $run['ruleSetSlug'],
			'ruleSetVersion' => $run['version'],
			'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
			'triggerContext' => 'api',
			'inputPayload' => $this->loggedInput(run: $run),
			...self::outcomeFields(outcome: $outcome),
			'userId' => ($this->userSession->getUser()?->getUID() ?? ''),
			'dryRun' => $run['dryRun'],
			'archived' => false,
		];

		return $this->withCallerApp(log: $log, callerApp: $run['callerApp']);
	}//end logRecord()

	/**
	 * The log fields that come from the evaluation outcome.
	 *
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>} $outcome The answer.
	 *
	 * @return array<string,mixed>
	 */
	private static function outcomeFields(array $outcome): array {
		return [
			'outputResult' => $outcome['result'],
			'triggeredRules' => array_map('strval', $outcome['triggeredRules']),
			'executionDurationMs' => $outcome['executionTime'],
			'errors' => $outcome['errors'],
		];
	}//end outcomeFields()

	/**
	 * The input payload as logged: masked when the run asks for it.
	 *
	 * @param array{payload:array<string,mixed>,maskPii:bool} $run The run.
	 *
	 * @return array<string,mixed>
	 */
	private function loggedInput(array $run): array {
		if ($run['maskPii'] === true) {
			return $this->maskPii(payload: $run['payload']);
		}

		return $run['payload'];
	}//end loggedInput()

	/**
	 * Tag the log with the app that asked, so an auditor sees which app used which rule set version (REQ-BQRX-002).
	 *
	 * @param array<string,mixed> $log       The log record.
	 * @param string              $callerApp The asking app, empty for the API.
	 *
	 * @return array<string,mixed>
	 */
	private function withCallerApp(array $log, string $callerApp): array {
		if ($callerApp === '') {
			return $log;
		}

		$log['triggerContext'] = 'app';
		$log['callerApp'] = $callerApp;

		return $log;
	}//end withCallerApp()

	/**
	 * Recursively mask configured PII fields in a payload.
	 *
	 * @param array<string,mixed> $payload The payload to mask.
	 * @param int $depth Current recursion depth (guards against a deeply-nested payload).
	 *
	 * @return array<string,mixed> A masked copy.
	 */
	private function maskPii(array $payload, int $depth = 0): array {
		// Defence-in-depth: a payload nested beyond the cap is redacted wholesale
		// rather than recursed into, so a pathological structure cannot exhaust
		// the stack while building the audit record.
		if ($depth >= self::MAX_MASK_DEPTH) {
			return ['***' => '***'];
		}

		$masked = [];
		foreach ($payload as $key => $value) {
			if (is_array($value) === true) {
				$masked[$key] = $this->maskPii(payload: $value, depth: ($depth + 1));
				continue;
			}

			if (in_array(strtolower((string)$key), self::PII_FIELDS, true) === true) {
				$masked[$key] = '***';
				continue;
			}

			$masked[$key] = $value;
		}

		return $masked;
	}//end maskPii()

	/**
	 * Find a single object by schema + filters in the shared register.
	 *
	 * @param string $schema The schema slug.
	 * @param array<string,mixed> $filters Equality filters.
	 *
	 * @return array<string,mixed>|null
	 */
	private function findOne(string $schema, array $filters): ?array {
		$rows = $this->findMany(schema: $schema, filters: $filters, limit: 1);
		if ($rows === []) {
			return null;
		}

		return $rows[0];
	}//end findOne()

	/**
	 * Find objects by schema + filters in the shared register, scoped to the
	 * caller's organisation and the schema's RBAC (REQ-BRE-007).
	 *
	 * @param string $schema The schema slug.
	 * @param array<string,mixed> $filters Equality filters.
	 * @param int|null $limit Optional row limit.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	private function findMany(string $schema, array $filters, ?int $limit = null): array {
		return $this->reader->findScoped(schema: $schema, filters: $filters, limit: $limit);
	}//end findMany()
}//end class
