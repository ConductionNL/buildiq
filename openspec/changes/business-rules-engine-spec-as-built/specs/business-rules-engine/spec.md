## MODIFIED Requirements

### Requirement: REQ-BRE-007 Per-tenant isolation and multitenancy

RuleSet objects SHALL be automatically scoped to the tenant via OpenRegister's multitenancy layer. A RuleSet created by TenantA is not visible to TenantB, and cross-tenant rule-evaluation API calls are forbidden (return 403).

#### Scenario: Tenant isolation

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testRuleSetHeldByAnotherOrganisationResolvesNotFound, tests/Unit/Controller/RulesControllerTest.php::testEvaluateNotFound and ::testSchemaOfAnotherOrganisationsRuleSetIsNotFound (phpunit; the 404 for another organisation's rule set is asserted, the RuleSet list scoping is OpenRegister's multitenancy layer)

- **GIVEN** TenantA creates a RuleSet `proprietary-pricing`
- **WHEN** TenantB queries `/api/rules/proprietary-pricing/evaluate` (or tries to read the RuleSet)
- **THEN** the API returns 404 (not found) — not 403 (forbidden) to avoid information leakage
- **AND** TenantB cannot see `proprietary-pricing` in their RuleSet list

### Requirement: REQ-BRE-009 Audit trail for every rule execution

Every call to the runtime-evaluation API SHALL produce a `RuleExecutionLog` record carrying: `ruleSetId`, `ruleSetVersie`, `tijdstip`, `triggerContext` (e.g., "form-submit:loan-application"), `inputPayload` (with optional PII masking), `outputResultaat`, `geraaktRegels` (array of rule IDs that matched), `executieDuurMs`, `fouten` (error messages if any), `userId` (authenticated user who triggered the evaluation, if applicable).

#### Scenario: Log creation on evaluation

@e2e exclude covered by tests/Unit/Service/RuleEngineServiceTest.php::testAnEvaluationPersistsAnExecutionLogWithEveryAuditedField (phpunit; the log is written to OpenRegister, its REST read is OpenRegister's)

- **GIVEN** an evaluation of `/api/rules/loan-eligibility/evaluate`
- **WHEN** the RuleEngineService completes the evaluation
- **THEN** a RuleExecutionLog is persisted with all required fields
- **AND** the log is queryable via OR REST: `GET /api/rules-execution-logs?ruleSetId=loan-eligibility`

#### Scenario: Audit trail queryable for compliance

@e2e exclude covered by tests/Unit/BackgroundJob/RuleExecutionLogCleanupTest.php::testPurgesOnlyOldRecords (phpunit; a log inside the 90-day window is left untouched; the date and rule-set filtered read is OpenRegister's)

- **GIVEN** a regulator requests audit of all loan decisions from March 2026
- **WHEN** the auditor queries `RuleExecutionLog` filtered by date and RuleSet ID
- **THEN** every logged evaluation (input, output, triggered rules) is visible
- **AND** no execution log is deleted before its retention window of 90 days has passed

### Requirement: REQ-BRE-010 Impact analysis: list the apps that call a rule set

The system SHALL identify the apps that have called a RuleSet via the runtime API in the past 30 days, from the RuleExecutionLog, and report each with its call count and the time of its last call. Notifying those apps' owners is planned (REQ-BRE-024); today the report is the whole of the behaviour.

#### Scenario: Callers of a rule set are listed

- **GIVEN** a RuleSet `invoice-routing` that the invoicing app has called 50 times in the past month
- **WHEN** the impact analysis runs for it
- **THEN** the report lists the invoicing app with 50 calls and the time of its last call
- **AND** an app that last called it more than 30 days ago is not listed

@e2e exclude covered by tests/Unit/Service/RuleImpactAnalysisServiceTest.php::testAnalyzeReturnsConsumerAppsFromTwoApps, ::testLastCallAtIsTheMostRecent and ::testOldEntriesExcluded (phpunit)

### Requirement: REQ-BRE-013 Cleanup job for aged execution logs

A background job `RuleExecutionLogCleanup` (TimedJob, 7-day interval) SHALL purge RuleExecutionLog records older than the retention window (90 days). Purged logs cannot be recovered. The job does not archive: no log is marked or moved before it is deleted.

#### Scenario: Old logs are purged

- **GIVEN** RuleExecutionLog records from March 2026, and a 90-day retention window
- **WHEN** the cleanup job runs in late June 2026
- **THEN** the March logs are deleted
- **AND** logs younger than 90 days are left untouched

@e2e exclude covered by tests/Unit/BackgroundJob/RuleExecutionLogCleanupTest.php::testPurgesOnlyOldRecords and ::testNoRecordsNoDeletes (phpunit)

## ADDED Requirements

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
