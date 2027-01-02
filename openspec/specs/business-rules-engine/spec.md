# business-rules-engine Specification

**OpenSpec changes**: [harden-xss-dos-csrf](../../changes/archive/2026-10-07-harden-xss-dos-csrf/) _(archived 2026-10-07)_, [harden-rules-authz-and-audit-parity](../../changes/harden-rules-authz-and-audit-parity/), [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

## Purpose
TBD - created by archiving change business-rules-engine. Update Purpose after archive.

## Requirements

### Requirement: REQ-BRE-001 RuleSet schema declaration with lifecycle

The system SHALL declare a `RuleSet` schema in `lib/Settings/buildiq-rules_register.json` (OpenAPI 3.0.0) carrying properties: `uuid` (UUID-format, required, auto-generated), `naam` (string, required, slug-format), `beschrijving` (string, optional), `versie` (semver-pattern, required, auto-managed on activation), `status` (enum `draft|test|active|archived`, default `draft`, required), `eigenaarApp` (string, required, buildiq-app-slug that owns this RuleSet), `geactiveerdOp` (date-time, nullable), `gedeactiveerdOp` (date-time, nullable), `ingangsdatum` (date, nullable), `einddatum` (date, nullable). The schema SHALL declare `x-openregister-lifecycle` with states `draft → test → active → archived` (no backward transitions except draft ↔ test). No custom PHP `RuleSetLifecycleService` class SHALL be created — the lifecycle is handled entirely by OpenRegister's lifecycle engine.

#### Scenario: Valid RuleSet created in draft state

@e2e exclude spec drift, asserted as declared by tests/Unit/Settings/RuleSetCreationDefaultsTest.php::testARuleSetWithoutAStatusIsCreatedAsANeverActivatedDraft (phpunit; OpenRegister creates the object from the schema's declared defaults and lifecycle, so the declaration is what is asserted): status draft, lifecycle initial draft and no activation time, but the declared version default is `1.0.0`, not the `0.0.0` this scenario names, and the properties are named in English (`name`, `description`, `version`, `activatedOn`)

- **GIVEN** an analyst supplies `naam: "loan-eligibility"`, `beschrijving: "..."`, and no `status` field
- **WHEN** the analyst POSTs the RuleSet to the OR REST endpoint
- **THEN** OR creates the object with `status: "draft"`, a fresh `uuid`, `versie: "0.0.0"`, and `geactiveerdOp: null`
- **AND** the OR audit trail records the creation event

#### Scenario: Disallowed lifecycle transition rejected

@e2e exclude covered by tests/Unit/Settings/RuleSetLifecycleDeclarationTest.php::testAnActiveRuleSetCannotReturnToDraft (phpunit; the lifecycle is declared on the schema and OpenRegister's engine enforces it, so the declaration is what is asserted)

- **GIVEN** a RuleSet with `status: "active"`
- **WHEN** the system attempts to transition the RuleSet to `draft` (backward transition)
- **THEN** OR returns a 4xx error indicating the transition is not allowed
- **AND** no state change occurs

#### Scenario: Test state transition allowed

@e2e exclude covered by tests/Unit/Settings/RuleSetLifecycleDeclarationTest.php::testADraftRuleSetMayMoveToTest (phpunit; declaration asserted, OpenRegister's engine applies it)

- **GIVEN** a RuleSet with `status: "draft"` and at least one TestCase passes
- **WHEN** the analyst transitions the RuleSet to `test`
- **THEN** OR allows the transition and sets `status: "test"`
- **AND** the audit trail records the transition with timestamp

---

### Requirement: REQ-BRE-002 DecisionTable schema for DMN-based multi-condition rules

The system SHALL declare a `DecisionTable` schema in the same register carrying properties: `uuid` (UUID), `ruleSetId` (relation to RuleSet, required), `hitPolicy` (enum `unique|first|priority|any|collect|rule-order`, default `first`, required), `inputColumns` (array of {naam, type [string|number|integer|boolean], expressiePad}, required, min 1), `outputColumns` (array of {naam, type, defaultwaarde}, required, min 1), `regels` (array of rule objects, each containing condities [map of inputColumn→condition-expression] and waardes [map of outputColumn→value], required, min 1).

#### Scenario: Grid editor creates a DecisionTable with three input columns

@e2e tests/e2e/business-rules-engine.spec.ts
- **GIVEN** an analyst opens the DecisionTableEditor for a new RuleSet (New rule set) and names it
- **WHEN** the analyst adds three input columns (age, income, creditScore) next to the decision output column
- **THEN** the editor accepts the definition and displays a grid with three input columns + one output column
- **AND** clicking "Save" stores the RuleSet in draft under a slug made from its name, with its DecisionTable
- **AND** reopening it shows the three columns and the rule again

#### Scenario: FEEL expression validation on cell edit

@e2e tests/e2e/business-rules-engine.spec.ts
- **GIVEN** the DecisionTableEditor shows an input cell for the `age` column
- **WHEN** the analyst types an invalid expression (`age = 18` instead of `age == 18`)
- **THEN** the cell is outlined red and the editor shows the error: `Syntax error: unknown operator "=", expected "=="`
- **AND** the analyst cannot save the rule until the expression is fixed

#### Scenario: Hit-policy preview shows overlaps

- **GIVEN** a DecisionTable with three rules:
  - Rule 1: `age >= 18 and income >= 2000` → `decision: approve`
  - Rule 2: `age >= 21 and income >= 1500` → `decision: fast-track`
  - Rule 3: default → `decision: review`
- **WHEN** the editor is set to `hitPolicy: "first"` and the analyst enters an applicant aged 25 with income 3000
- **THEN** the preview shows "Rule 1 matches (highest priority)" with output `approve`
- **AND** when the analyst switches to `hitPolicy: "unique"`, the editor warns: "Rules 1 and 2 overlap for age ≥ 21 with income ≥ 2000" (the intersection of both rules' conditions; under `first` an overlap is allowed and the editor stays quiet)

@e2e exclude covered by tests/dialogs/DecisionTableEditor.preview.spec.js > 'posts the unsaved table with the sample payload and names the winning rule' (vitest; the server side in tests/Unit/Controller/RulePreviewControllerTest.php (phpunit); the warning in tests/dialogs/DecisionTableEditor.overlap.spec.js)

---

### Requirement: REQ-BRE-003 ConditionActionRule schema for sequential workflow decisions

The system SHALL declare a `ConditionActionRule` schema carrying properties: `uuid` (UUID), `ruleSetId` (relation, required), `naam` (string, required), `prioriteit` (integer, default 0, required), `salience` (integer, default 0, required), `conditie` (string, FEEL-subset expression, required), `acties` (array of {type [set-veld|start-workflow|send-notification|call-rule-set], parameters}, required, min 1), `actief` (boolean, default true). The engine SHALL evaluate rules in descending order of `prioriteit`, then descending `salience`. It SHALL execute actions in declaration order. If an action fails, the chain stops (unless the action includes a `continueOnError: true` flag).

#### Scenario: Multiple rules with priority ordering

@e2e exclude covered by tests/Unit/Service/ConditionActionExecutorTest.php::testPriorityAndSalienceOrdering (phpunit)

- **GIVEN** a RuleSet with three ConditionActionRules:
  - Rule A: `prioriteit: 200`, condition `invoice.total > 5000`, action `send-notification to finance-director`
  - Rule B: `prioriteit: 100`, condition `invoice.total > 1000`, action `send-notification to manager`
  - Rule C: `prioriteit: 100`, condition `true`, action `log invoice`
- **WHEN** the engine evaluates a payload with `{ invoice: { total: 6000 } }`
- **THEN** the engine fires Rule A (highest priority), executes its action, then evaluates Rule B (next priority, salience determines order), then Rule C
- **AND** all three rules' actions execute because there is no explicit stop condition (unless design.md Decision 4 specifies otherwise)

#### Scenario: Action chain with notification + workflow

@e2e exclude covered by tests/Unit/Service/ConditionActionRuleScenariosTest.php::testTheChainRunsNotificationThenWorkflow and ::testAFailedNotificationDoesNotStartTheWorkflow (phpunit)

- **GIVEN** a ConditionActionRule with condition `complaint.severity == "critical"` and actions:
  - Action 1: `send-notification` to complaints-manager
  - Action 2: `start-workflow` id `escalation-chain`
- **WHEN** the condition matches
- **THEN** both actions execute in order: notification sent first, workflow started second
- **AND** if the notification fails, the workflow is NOT started (stop on first error)

---

### Requirement: REQ-BRE-004 Test-case driven sandbox validation

The system SHALL declare a `TestCase` schema carrying properties: `uuid` (UUID), `ruleSetId` (relation, required), `naam` (string, required), `beschrijving` (string, optional), `inputPayload` (JSON object, required), `verwachtResultaat` (JSON object, required), `laatsteTestResultaat` (enum `niet-uitgevoerd|geslaagd|gefaald`, default `niet-uitgevoerd`), `laatsteTestOutput` (JSON, optional). A "Run all tests" action in the frontend SHALL iterate all TestCases for a RuleSet, execute each against the current active version, compare `actuele output` with `verwachtResultaat`, and display pass/fail per case.

#### Scenario: TestCase passes

@e2e tests/e2e/business-rules-engine.spec.ts
- **GIVEN** a TestCase with:
  - `inputPayload: { applicant: { age: 25, income: 3000, creditScore: 650 } }`
  - `verwachtResultaat: { decision: "approve" }`
- **WHEN** the analyst clicks "Run all tests" in the rule set's test sandbox
- **THEN** the engine evaluates the DecisionTable/ConditionActionRule against the payload and obtains `{ decision: "approve" }`
- **AND** the sandbox shows "Passed: 1 / 1" and the test case reads "Passed"

#### Scenario: A test run records each case's last result

- **GIVEN** the TestCase of the scenario above
- **WHEN** the analyst runs the tests
- **THEN** `laatsteTestResultaat: "geslaagd"` and `laatsteTestOutput: { decision: "approve" }` are recorded on the TestCase

@e2e exclude covered by tests/Unit/Service/RuleSetVersioningServiceTest.php::testATestRunRecordsEachCasesLastResult (phpunit; the schema stores them as lastTestResult passed|failed and lastTestOutput since the column rename)

#### Scenario: TestCase fails and diff is shown

@e2e tests/e2e/business-rules-engine.spec.ts
- **GIVEN** the same TestCase but the DecisionTable was modified such that output is now `{ decision: "review" }`
- **WHEN** the analyst runs the tests
- **THEN** the test case reads "Failed" with a red diff under it:
  ```
  Expected: {"decision":"approve"}
  Actual: {"decision":"review"}
  ```
- **AND** a passing case next to it reads "Passed" with no diff

#### Scenario: Promotion to active blocked if tests fail

@e2e exclude covered by tests/Unit/Service/RuleSetVersioningServiceTest.php::testPromoteBlockedByFailingTest (phpunit)

- **GIVEN** a RuleSet in `test` status with one failing TestCase
- **WHEN** the analyst clicks "Activate version"
- **THEN** the activation is refused with the error "Cannot activate RuleSet — failing test cases: <names of the failing cases>"
- **AND** the RuleSet remains in `test` status

---

### Requirement: REQ-BRE-005 Versioning on activation with semver auto-increment

When a RuleSet transitions from `test` to `active`, the system SHALL automatically increment the `versie` semver: patch version for rule additions/modifications, minor for schema/column changes, major for breaking changes (column removal). The previous active version SHALL be archived, and the new version SHALL have `geactiveerdOp: now()`.

#### Scenario: Patch-version increment on rule change

- **GIVEN** an active RuleSet with `versie: "1.0.0"`
- **WHEN** the analyst modifies a DecisionTable row and transitions from `test` to `active`
- **THEN** the system increments `versie: "1.0.1"` and sets `geactiveerdOp: "2026-05-22T10:15:00Z"`
- **AND** the previous version `1.0.0` is archived (still queryable by consumers, but no longer the default active version)
- @e2e exclude covered by tests/Unit/Service/RuleSetVersioningServiceTest.php testPromotionOfAChangedRuleBumpsThePatchAndStampsTheActivation (the bump to the next patch and the activation stamp; PHPUnit, run green locally)

#### Scenario: Minor-version increment on column addition

@e2e exclude covered by tests/Unit/Service/RuleSetVersioningServiceTest.php::testPromotionAfterAColumnAdditionBumpsTheMinorVersion (phpunit)

- **GIVEN** a DecisionTable with two input columns
- **WHEN** the analyst adds a third input column and promotes to active
- **THEN** the system increments `versie` to minor (e.g., `1.0.0` → `1.1.0`)

---

### Requirement: REQ-BRE-006 Runtime evaluation API with synchronous execution

The system SHALL provide a PHP runtime service `RuleEngineService` and a controller endpoint `POST /api/rules/{ruleSetSlug}/evaluate` accepting a JSON payload and optional `dryRun: true` flag. The service SHALL load the active RuleSet by slug, evaluate DecisionTables and ConditionActionRules against the payload, execute actions (unless `dryRun: true`), log the execution in `RuleExecutionLog`, and return JSON containing `result` (the output), `triggeredRules` (array of triggered rule IDs), `executionTime` (milliseconds), and `errors` (empty when there are none).

#### Scenario: Synchronous evaluation with output
<!-- @e2e exclude covered by tests/Unit/Controller/RulesControllerTest.php::testEvaluateOk and tests/Unit/Service/RuleEngineServiceTest.php::testEvaluateLoanApprove (phpunit) — the route answers 200 with the decision, and the engine returns the approve result with the triggered rules and writes one execution log -->

- **GIVEN** an active RuleSet `loan-eligibility` v1.0.0
- **WHEN** an integrator POSTs to `/api/rules/loan-eligibility/evaluate` with payload `{ applicant: { age: 25, income: 3000, creditScore: 650 } }`
- **THEN** the service returns HTTP 200 with:
  ```json
  {
    "result": { "decision": "approve", "reason": "All criteria met" },
    "triggeredRules": ["rule-1"],
    "executionTime": 12,
    "errors": []
  }
  ```
- **AND** a RuleExecutionLog record is created with input, output, rule IDs, and duration

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testEvaluateLoanApprove (phpunit), tests/Unit/Controller/RulesControllerTest.php::testEvaluateOk (phpunit)

#### Scenario: Dry-run mode suppresses actions

- **GIVEN** the same RuleSet with a ConditionActionRule that sends a notification
- **WHEN** the integrator POSTs with `dryRun: true`
- **THEN** the service evaluates the rule and returns the outcome, but does NOT send the notification
- **AND** the log entry includes `dryRun: true`

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testADryRunIsLoggedAsADryRunAndSendsNothing (phpunit; the API forwards dryRun in tests/Unit/Controller/RulesControllerTest.php::testEvaluateForwardsDryRunAndVersion)

#### Scenario: Evaluation timeout error

- **GIVEN** a RuleSet whose evaluation runs longer than its 500ms budget (design default; a
  runaway FEEL expression is already refused with 422 by the expression bounds below)
- **WHEN** the evaluation exceeds 500ms
- **THEN** the service returns HTTP 408 (Request Timeout) with an error starting "Rule evaluation timed out"
- **AND** no side-effecting action is dispatched once the budget is spent; each one it skips is
  reported as `Rule evaluation timed out: the <type> action was not run.`

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceBundleCoverageTest.php::testActionPastTheTimeBudgetIsNotDispatched (phpunit), tests/Unit/Controller/RulesControllerTest.php::testEvaluateTimeout (phpunit)

---

### Requirement: REQ-BRE-007 Per-tenant isolation and multitenancy

RuleSet objects SHALL be automatically scoped to the tenant via OpenRegister's multitenancy layer. A RuleSet created by TenantA is not visible to TenantB, and cross-tenant rule-evaluation API calls are forbidden (return 403).

#### Scenario: Tenant isolation

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testRuleSetHeldByAnotherOrganisationResolvesNotFound, tests/Unit/Controller/RulesControllerTest.php::testEvaluateNotFound and ::testSchemaOfAnotherOrganisationsRuleSetIsNotFound (phpunit; the 404 for another organisation's rule set is asserted, the RuleSet list scoping is OpenRegister's multitenancy layer)

- **GIVEN** TenantA creates a RuleSet `proprietary-pricing`
- **WHEN** TenantB queries `/api/rules/proprietary-pricing/evaluate` (or tries to read the RuleSet)
- **THEN** the API returns 404 (not found) — not 403 (forbidden) to avoid information leakage
- **AND** TenantB cannot see `proprietary-pricing` in their RuleSet list

---

### Requirement: REQ-BRE-008 Hot-reload within 30 seconds

When a RuleSet version transitions to `active`, the runtime SHALL evict its cached entry and reload within 30 seconds. In-flight rule evaluations (those that began before the cache refresh) continue to use the old version. New requests after the refresh use the new version.

#### Scenario: New version active after cache refresh

- **GIVEN** an active RuleSet v1.0.0 in the runtime cache
- **WHEN** the analyst activates a new version v1.0.1
- **THEN** within 30 seconds, the runtime cache is invalidated and reloaded
- **AND** a subsequent request for `/api/rules/{slug}/evaluate` uses v1.0.1
- **AND** no application restart or downtime occurs

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testANewlyActivatedVersionIsServedDespiteTheCachedOldOne (phpunit; the cache key carries the rule set's version, so the next request loads the new one, and RuleSetCacheManager's TTL is 30 s)

---

### Requirement: REQ-BRE-009 Audit trail for every rule execution

Every call to the runtime-evaluation API SHALL produce a `RuleExecutionLog` record carrying: `ruleSetId`, `ruleSetVersie`, `tijdstip`, `triggerContext` (e.g., "form-submit:loan-application"), `inputPayload` (with optional PII masking), `outputResultaat`, `geraaktRegels` (array of rule IDs that matched), `executieDuurMs`, `fouten` (error messages if any), `userId` (authenticated user who triggered the evaluation, if applicable).

#### Scenario: Log creation on evaluation

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testAnEvaluationPersistsAnExecutionLogWithEveryAuditedField (phpunit; the log is written to OpenRegister, its REST read is OpenRegister's)

- **GIVEN** an evaluation of `/api/rules/loan-eligibility/evaluate`
- **WHEN** the RuleEngineService completes the evaluation
- **THEN** a RuleExecutionLog is persisted with all required fields
- **AND** the log is queryable via OR REST: `GET /api/rules-execution-logs?ruleSetId=loan-eligibility`

#### Scenario: Audit trail queryable for compliance

@e2e exclude covered in part by tests/Unit/Service/RuleEngineServiceTest.php::testAnEvaluationPersistsAnExecutionLogWithEveryAuditedField (phpunit; every evaluation writes its input, output and triggered rules to RuleExecutionLog) and tests/Unit/BackgroundJob/RuleExecutionLogCleanupTest.php::testPurgesOnlyOldRecords (a log inside the 90-day window is left untouched). The read filtered by date and rule set is OpenRegister's and has no buildiq test yet

- **GIVEN** a regulator requests audit of all loan decisions from March 2026
- **WHEN** the auditor queries `RuleExecutionLog` filtered by date and RuleSet ID
- **THEN** every logged evaluation (input, output, triggered rules) is visible
- **AND** no execution log is deleted before its retention window of 90 days has passed

---

### Requirement: REQ-BRE-010 Impact analysis: list the apps that call a rule set

The system SHALL identify the apps that have called a RuleSet via the runtime API in the past 30 days, from the RuleExecutionLog, and report each with its call count and the time of its last call. Notifying those apps' owners is planned (REQ-BRE-024); today the report is the whole of the behaviour.

#### Scenario: Callers of a rule set are listed

- **GIVEN** a RuleSet `invoice-routing` that the invoicing app has called 50 times in the past month
- **WHEN** the impact analysis runs for it
- **THEN** the report lists the invoicing app with 50 calls and the time of its last call
- **AND** an app that last called it more than 30 days ago is not listed

@e2e exclude covered by tests/Unit/Service/RuleImpactAnalysisServiceTest.php::testAnalyzeReturnsConsumerAppsFromTwoApps, ::testLastCallAtIsTheMostRecent and ::testOldEntriesExcluded (phpunit)

---

### Requirement: REQ-BRE-011 FEEL-subset expression parsing and validation

The system SHALL implement a FEEL-subset parser supporting: comparisons (`==`, `!=`, `<`, `>`, `<=`, `>=`), ranges (`5..10`), list membership (`in (1, 2, 3)`), logical operators (`and`, `or`, `not`), null checks (`is null`, `is not null`), and arithmetic (`+`, `-`, `*`, `/`). The parser SHALL raise a descriptive exception if an unsupported operator or syntax is encountered. Re-parsing an already-resolved string SHALL be a no-op.

#### Scenario: Valid FEEL expressions parsed

@e2e exclude covered by tests/Unit/Service/ExpressionEvaluatorTest.php::testWellFormedExpressionsParseAndEvaluate (phpunit) and tests/Unit/Service/FeelLexerTest.php::testSpecExpressionsWithDoubleQuotesParse (phpunit)

- **GIVEN** expressions: `age >= 18`, `status in ("active", "pending")`, `amount >= 1000 and amount <= 5000`
- **WHEN** the parser processes these
- **THEN** they parse successfully and produce an evaluable condition object

@e2e exclude covered by tests/Unit/Service/FeelLexerTest.php::testSpecExpressionsWithDoubleQuotesParse (phpunit)

#### Scenario: Invalid syntax rejected

@e2e exclude covered by tests/Unit/Service/FeelParserTest.php::testRejectsSingleEquals (phpunit)

- **GIVEN** expression `age = 18` (single `=` instead of `==`)
- **WHEN** the parser processes it
- **THEN** it raises an exception: `Syntax error at position 4: unknown operator "=" (use "==" for equality).` (the position counts from 0)

---

### Requirement: REQ-BRE-012 Visual editor feedback: overlap and completeness detection

The DecisionTableEditor SHALL display warnings when: (a) two rules overlap (their condition sets intersect), (b) a rule row is unreachable (shadowed by an earlier rule), or (c) the decision table does not cover all possible input combinations (gaps in coverage). These warnings SHALL be non-blocking (do not prevent save) but highly visible.

#### Scenario: Overlap warning

- **GIVEN** a table with two rules:
  - Rule 1: `age >= 18 and income >= 2000`
  - Rule 2: `age >= 21 and income >= 1500`
- **WHEN** the analyst sets `hitPolicy: "unique"` (which requires no overlaps)
- **THEN** the editor shows a yellow warning: "Rules 1 and 2 overlap for age ≥ 21 with income ≥ 2000" (the intersection of both rules' conditions)

@e2e exclude covered by tests/dialogs/DecisionTableEditor.overlap.spec.js > 'warns under unique which rules overlap and where' (vitest; the range arithmetic in tests/vitest/utils/ruleOverlap.spec.js)

#### Scenario: Unreachable rule detection

@e2e tests/e2e/business-rules-engine.spec.ts
- **GIVEN** two rules with `hitPolicy: "first"`:
  - Rule 1: no condition (matches everything)
  - Rule 2: `age >= 18` (can never be reached, shadowed by Rule 1)
- **WHEN** the analyst views the table
- **THEN** the editor highlights Rule 2 with a gray background and the message "This rule is unreachable (shadowed by rule 1)"
- **AND** the editor warns that a catch-all rule appears before other rules

---

### Requirement: REQ-BRE-013 Cleanup job for aged execution logs

A background job `RuleExecutionLogCleanup` (TimedJob, 7-day interval) SHALL purge RuleExecutionLog records older than the retention window (90 days). Purged logs cannot be recovered. The job does not archive: no log is marked or moved before it is deleted.

#### Scenario: Old logs are purged

- **GIVEN** RuleExecutionLog records from March 2026, and a 90-day retention window
- **WHEN** the cleanup job runs in late June 2026
- **THEN** the March logs are deleted
- **AND** logs younger than 90 days are left untouched

@e2e exclude covered by tests/Unit/BackgroundJob/RuleExecutionLogCleanupTest.php::testPurgesOnlyOldRecords and ::testNoRecordsNoDeletes (phpunit)

### Requirement: REQ-BRE-020 Rule matching is delegated, translation is not

The system SHALL delegate rule matching and hit-policy selection to
OpenRegister's shared decision-table evaluator, and SHALL NOT keep its own
implementation of either.

The system SHALL translate between buildiq's decision-table dialect and the
shared evaluator's, because the two are not the same dialect. A decision that a
table reaches today MUST be the decision it reaches after delegation.

#### Scenario: The table is translated into the shared shape

- **GIVEN** a table with `inputColumns`, `outputColumns` and rules carrying `conditions` and `values`
- **WHEN** it is evaluated
- **THEN** the shared evaluator receives positional `inputs`, `outputs` and
  `inputEntries`, and each rule's id is its own index

@e2e exclude covered by tests/Unit/Service/DecisionTableEvaluatorTest.php::testTranslatesTheTableIntoTheSharedShape (phpunit)

#### Scenario: buildiq's cell spellings are translated

- **GIVEN** cells reading `==7`, `18..65`, `*` and `any`
- **THEN** the shared evaluator receives `=7`, `[18..65]`, `-` and `-`
- **AND** an untranslated `*` would be read as a literal and stop matching, which
  is a changed decision with no error raised

@e2e exclude covered by tests/Unit/Service/DecisionTableEvaluatorTest.php::testTranslatesBuildiqCellDialects (phpunit)

#### Scenario: A decision is unchanged by delegation

@e2e exclude covered in part by tests/Unit/Service/DecisionTableEvaluatorTest.php::testReturnsTheWinningRulesValues, ::testReturnsTheSecondRuleWhenItIsTheWinner, ::testCollectReturnsEveryMatchingRulesValues and ::testUniqueViolationBecomesARuntimeException (the output columns and the triggered rule for each hit policy, with the shared evaluator answering; mutation-checked on `triggeredRuleId`); a service result with no page of its own. No test evaluates the shipped loan-eligibility table before and after delegation (phpunit)

- **GIVEN** the shipped loan-eligibility table under each hit policy
- **WHEN** the same payload is evaluated before and after delegation
- **THEN** the output columns and the triggered rule MUST be identical

### Requirement: REQ-BRE-021 An unresolved input column falls through, it does not refuse

When an input column's `expressionPath` does not resolve in the payload, the
system SHALL fail only the conditions that test that column, and SHALL let the
table fall through to its remaining rules and then to the output columns'
declared defaults.

The system MUST NOT refuse the whole table. The shared evaluator coerces every
declared input before matching and raises `type_mismatch` on a null, so the
unresolved columns and the rules testing them SHALL be withheld from it.

#### Scenario: A payload missing a column still decides

- **GIVEN** a table whose rules test `creditScore`, and a payload carrying no `creditScore`
- **WHEN** it is evaluated
- **THEN** those rules MUST NOT match, and the table MUST return its catch-all
  rule or its declared defaults rather than raising

@e2e exclude covered by tests/Unit/Service/DecisionTableEvaluatorTest.php::testAnUnresolvedColumnDropsOutWithTheRulesThatTestIt (phpunit)

#### Scenario: A wildcard rule survives an unresolved column

- **GIVEN** the same payload and a catch-all rule with no conditions
- **THEN** the catch-all MUST still match

@e2e exclude covered by tests/Unit/Service/DecisionTableEvaluatorTest.php::testAWildcardRuleSurvivesAnUnresolvedColumn (phpunit)

### Requirement: REQ-BRE-022 An unrecognised hit policy still decides

The system SHALL treat a hit policy it does not recognise as `first`, as it did
before delegation, and SHALL translate `rule-order` to the shared evaluator's
`FIRST`.

The shared evaluator refuses a policy it does not implement, so without this a
table with a typo'd policy would begin erroring instead of deciding.

#### Scenario: A typo'd policy decides as first

- **GIVEN** a table declaring `hitPolicy: output-order`
- **THEN** it MUST be evaluated as `FIRST`

@e2e exclude covered by tests/Unit/Service/DecisionTableEvaluatorTest.php::testAnUnknownHitPolicyFallsBackToFirst (phpunit)

### Requirement: Rule-set resolution MUST be authorization-scoped, and its documentation MUST be accurate

Rule-set, decision-table, and test-case resolution SHALL run through an
authorization-scoped OpenRegister query (`searchObjects`, which applies the
caller's RBAC + organisation scope) rather than raw `findAll`, so a rule-set the
caller is not authorized to access resolves to not-found instead of being
evaluated, read, or tested by slug. The docblocks in `RuleEngineService`,
`RulesController`, and the `/api/rules/*` entries in `appinfo/routes.php` MUST
describe the isolation actually enforced (organisation + schema-RBAC scope) and
MUST NOT claim a per-tenant "foreign slug → 404 / no IDOR" guarantee that is not
enforced.

#### Scenario: A caller cannot evaluate a rule-set outside their authorization scope
- **WHEN** an authenticated caller POSTs to `/api/rules/{slug}/evaluate` for a
  rule-set outside their RBAC/organisation scope
- **THEN** resolution returns not-found and the rule-set is not evaluated

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testOutOfScopeRuleSetResolvesNotFound (phpunit)

#### Scenario: schema and test-all resolution are equally scoped

@e2e exclude covered by tests/Unit/Controller/RulesControllerTest.php::testSchemaOfAnotherOrganisationsRuleSetIsNotFound and ::testTestAllOnAnotherOrganisationsRuleSetIsNotFound (phpunit)
- **WHEN** the same caller requests `/api/rules/{slug}/schema` or
  `/api/rules/{slug}/test-all` for an out-of-scope rule-set
- **THEN** both resolve to not-found via the same authorization-scoped path

#### Scenario: An authorized caller resolves their own rule-set normally
- **WHEN** a caller evaluates a rule-set within their authorization scope
- **THEN** it resolves and evaluates as before, with no behaviour change

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testResolutionUsesAuthorizationScopedSearch (phpunit)

### Requirement: FEEL expression evaluation MUST be bounded against resource exhaustion

The business-rules engine SHALL enforce hard limits before and during FEEL
expression parsing and evaluation, so that no single expression can exhaust the
PHP call stack or process memory. The engine MUST enforce a maximum source
length in `FeelParser::parse()`, a maximum recursion depth threaded through the
recursive-descent parse methods and through `ExpressionEvaluator::evaluate()`,
and a maximum AST node count. Exceeding any limit SHALL raise an
`InvalidArgumentException` (surfaced as HTTP 422), not a fatal error. The
existing post-evaluation 500 ms timer is retained for reporting but is NOT relied
upon as the resource bound.

#### Scenario: Over-length expression is rejected before parsing
- **WHEN** a stored FEEL expression exceeds the maximum source length
- **THEN** `FeelParser::parse()` throws `InvalidArgumentException` and no
  recursive descent is attempted

@e2e exclude covered by tests/Unit/Service/FeelParserTest.php::testRejectsOverLengthExpression (phpunit)

#### Scenario: Over-deep expression is rejected during parsing
- **WHEN** an expression nests parentheses or unary operators beyond the maximum
  recursion depth
- **THEN** the parser throws `InvalidArgumentException` before the PHP call stack
  is exhausted

@e2e exclude covered by tests/Unit/Service/FeelParserTest.php::testRejectsOverDeepNesting (phpunit)

#### Scenario: A well-formed expression within the limits evaluates normally
- **WHEN** an expression is within the length, depth, and node-count limits
- **THEN** it parses and evaluates to its correct result with no behaviour change

@e2e exclude covered by tests/Unit/Service/ExpressionEvaluatorTest.php::testWellFormedExpressionsParseAndEvaluate (phpunit)

### Requirement: `call-rule-set` dispatch MUST prevent unbounded re-entry

The engine SHALL prevent unbounded re-entry when a condition-action rule
dispatches a `call-rule-set` action. It MUST track the evaluation chain (a
recursion-depth counter and the set of rule-set slugs already active in the
current chain, threaded through `RuleEngineService::evaluate()`) and MUST refuse
re-entry that exceeds a maximum depth or that re-enters a rule-set already active
in the chain. A refused re-entry SHALL fail closed with an error result and MUST
NOT recurse, write further execution logs, or fire further side effects for the
refused level.

#### Scenario: Self-referential rule set is refused
- **WHEN** a rule set contains a `call-rule-set` action targeting itself
- **THEN** the re-entry is refused and evaluation returns an error result without
  a stack-overflow fatal

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testCallRuleSetSelfReferenceIsRefused (phpunit)

#### Scenario: Mutually-referential rule sets are refused past the cap
- **WHEN** rule set A calls B and B calls A
- **THEN** the chain is stopped at the depth cap or on the repeated slug, and no
  further side effects fire for the refused level

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testMutuallyReferentialRuleSetsAreRefused (phpunit)

#### Scenario: Legitimate distinct-slug nesting within the cap succeeds
- **WHEN** a rule set calls a distinct rule set nested within the depth cap
- **THEN** the nested evaluation completes normally

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testDistinctSlugNestingWithinTheCapSucceeds (phpunit)

### Requirement: The evaluate payload MUST be size-bounded before it is logged

`RulesController::evaluate` SHALL reject a request payload that exceeds a maximum
size before it is passed to evaluation or written to a `RuleExecutionLog`, and
the PII-masking traversal SHALL enforce a maximum recursion depth. This prevents
unbounded log rows and a secondary recursion vector.

#### Scenario: Oversized payload is rejected before logging
- **WHEN** an evaluate request carries a payload larger than the maximum size
- **THEN** the request is rejected (413/422) and no `RuleExecutionLog` row is
  written

@e2e exclude covered by tests/Unit/Controller/RulesControllerTest.php::testEvaluateRejectsOversizedPayload (phpunit; the engine, which writes the log, is never reached)

### Requirement: A rule set's decision table is held in OpenRegister's decision-tables register

A rule set's decision table SHALL be stored in OpenRegister's `decision-tables`
register (schema `decision-table`, owned by OpenRegister, decision 196) under the
key `buildiq.<organisation>.<rule-set-slug>`, or `buildiq.<rule-set-slug>` for a
rule set without an organisation and for a shipped seed. The stored table SHALL
carry `owner: buildiq`, the input columns with their expression paths, the output
columns with their defaults, and rules as positional entries in OpenRegister's
cell grammar. Evaluating a rule set SHALL read its table through OpenRegister's
DecisionTableStore and SHALL answer what the same table answered when it was a
buildiq row.

@e2e exclude the mapping and the read are covered by StoredDecisionTablesTest and RuleEngineServiceTest; equivalence with the old answers is cross-checked against OpenRegister's real evaluator in the PR

#### Scenario: A rule set evaluates its stored table

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testEvaluateLoanApprove (phpunit; the table is stored in OpenRegister's shape, read back and evaluated, and an eligible applicant gets the approve row) and tests/Unit/Service/StoredDecisionTablesTest.php::testAStoredTableReadsBackAsTheAuthoredTable (phpunit)

- GIVEN rule set `loan-eligibility` in organisation A and a table under `buildiq.<A>.loan-eligibility`
- WHEN the rule set is evaluated with an eligible applicant
- THEN the result is the table's `approve` row, as before the move

#### Scenario: Two organisations do not share a table
<!-- @e2e exclude covered by tests/Unit/Service/StoredDecisionTablesTest.php::testTheKeyCarriesTheOrganisation (phpunit) — the same slug in two organisations gives two different table keys; goes red when the organisation drops out of the key -->

- GIVEN rule sets called `loan-eligibility` in organisations A and B
- THEN their tables are held under two different keys

### Requirement: The table editor writes OpenRegister's row

`PUT /api/rules/{ruleSetSlug}/decision-table` SHALL accept the editor's authoring
shape, SHALL be refused with 403 for a caller who is not an administrator, 404 for
a rule set the caller cannot resolve, and 422 with OpenRegister's reason when
OpenRegister refuses the table, and SHALL otherwise replace the row the key names.

@e2e exclude the editor's save is covered by RulesControllerTest; a journey needs an instance with openregister#4572 installed

#### Scenario: An administrator saves a table
<!-- @e2e exclude covered by tests/Unit/Controller/RulesControllerTest.php::testAnAdministratorsTableIsStoredInOpenRegister (phpunit) — the table is written once to the decision-tables register under the rule set's key in the stored shape; goes red when the key or shape changes -->

- GIVEN an administrator editing rule set `event-fee`
- WHEN the table is saved
- THEN OpenRegister holds it under the rule set's key in the stored shape

#### Scenario: A non-administrator cannot save a table
<!-- @e2e exclude covered by tests/Unit/Controller/RulesControllerTest.php::testANonAdministratorCannotWriteATable (phpunit) — a non-administrator gets 403 and saveObject is never called -->

- GIVEN a signed-in user who is not an administrator
- WHEN they save a table
- THEN the answer is 403 and nothing is written

### Requirement: Existing tables move on upgrade

Repair step `MoveDecisionTablesToOpenRegister` SHALL move every table of buildiq's
old `decision-table` schema into OpenRegister's register under its rule set's key,
SHALL leave a key OpenRegister already holds untouched, and only when every table
moved SHALL rename the old schema's slug to `buildiq-decision-table-moved`. When
OpenRegister's register is not readable it SHALL move nothing and rename nothing.

@e2e exclude a repair step has no UI; covered by MoveDecisionTablesToOpenRegisterTest

#### Scenario: Every table moves and the old slug is released

@e2e exclude covered by tests/Unit/Repair/MoveDecisionTablesToOpenRegisterTest.php::testEveryTableMovesAndTheOldSchemaIsRenamed (phpunit; both tables are held under their organisation's key and the old schema is renamed to `buildiq-decision-table-moved`)

- GIVEN two old tables and OpenRegister's register present
- WHEN the repair step runs
- THEN both are in OpenRegister and the old schema is called `buildiq-decision-table-moved`

#### Scenario: A refused table keeps the old slug

@e2e exclude covered by tests/Unit/Repair/MoveDecisionTablesToOpenRegisterTest.php::testARefusedTableKeepsTheOldSchemaItsSlug (phpunit)

- GIVEN an old table OpenRegister's validator refuses
- WHEN the repair step runs
- THEN that table stays where it was and the old schema keeps `decision-table`

### Requirement: A rule set can be exported as a file (REQ-BQCV-017)

The rule sets page SHALL offer an Export action on each rule set. Export SHALL download one JSON file that holds the rule set's metadata together with its decision tables, condition-action rules and test cases, so the file can be imported elsewhere. Execution logs SHALL NOT be part of the file.

#### Scenario: A maker exports a rule set

@e2e tests/e2e/business-rules-engine.spec.ts
- **GIVEN** a rule set with one decision table and two test cases
- **WHEN** a maker chooses Export on that rule set
- **THEN** the browser downloads a JSON file named after the rule set's slug
- **AND** the file holds the decision table and both test cases, and no execution logs

### Requirement: REQ-BRE-023 Global rules are read-only for tenants (planned)

This requirement is planned and not built: no code reads `isGlobal` today. A rule marked `isGlobal: true` SHALL be read-only for all tenants, and a tenant SHALL be able to create an override rule that modifies the outcome.

#### Scenario: Global rule with tenant override

- **GIVEN** the platform has a global rule `gdpr-compliance` with `isGlobal: true`
- **WHEN** TenantA tries to edit it
- **THEN** the edit is refused with "This rule is global (read-only)"
- **AND** TenantA can create an override rule that modifies the outcome

@e2e exclude planned, not built: no code reads `isGlobal` yet, so there is nothing to test

### Requirement: REQ-BRE-024 Callers are notified when a rule set version is activated (planned)

This requirement is planned and not built: no code sends the notification today. When a RuleSet version is activated, the owners of the apps that called it in the past 30 days (REQ-BRE-010) SHALL receive a notification through OpenRegister's notifications.

#### Scenario: Notification on rule update

- **GIVEN** a RuleSet `invoice-routing` that the invoicing app has called 50 times in the past month
- **WHEN** a new version is activated
- **THEN** the invoicing app's owner receives a notification: "Rule set 'invoice-routing' updated from v1.0.0 to v1.0.1. 50 calls in past 30 days."
- **AND** the notification links to the RuleExecutionLog

@e2e exclude planned, not built: no code sends the notification yet, so there is nothing to test
