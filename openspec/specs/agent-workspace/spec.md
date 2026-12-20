# agent-workspace Specification

**OpenSpec changes**: [agent-workspace](../../changes/archive/2026-07-24-agent-workspace/) _(archived 2026-07-24)_, [ai-agents-knowledge-and-run-trace](../../changes/archive/2026-11-20-ai-agents-knowledge-and-run-trace/) _(archived 2026-11-20)_

**Status**: done

## Purpose

Named, tool-scoped AI agents layered on top of the existing `ai-copilot`
plan/execute engine (ADR-022 consume-not-rebuild). An `Agent` is a persistent,
reusable configuration — instructions, an explicit subset of the eight
`BuildiqToolProvider` tools it may invoke, and a per-run action cap — never
a wider capability surface than the bare copilot. Every agent run is
transparently logged (prompt, plan, every tool call's arguments and result,
outcome), addressing the market-wide "trust gap" evidence (Budibase Agents,
Retool Agents' tool-chip transparency, NocoBase AI Employees) with the same
plan/approve/execute/rollback architecture `ai-copilot` already ships.

## Requirements

### Requirement: Agent entity declares a named, tool-scoped configuration

The system SHALL declare an `Agent` schema in the `buildiq` register
namespace with properties `uuid`, `applicationSlug`, `name`, `instructions`
(free text), `modelTaskType`, `enabledTools` (array, each value one of the
eight `BuildiqToolProvider` tool names), and `maxActionsPerRun` (positive
integer). `enabledTools` SHALL be validated against the eight-tool catalogue
at save time — an unknown tool name SHALL be rejected.

@e2e exclude declarative OR schema-level enum validation
(`lib/Settings/register.d/70-agent-workspace.json`) — save-time rejection is
OpenRegister's own JSON-Schema validator, not app UI logic; no Playwright
surface exercises it distinctly from any other schema-validated save.

#### Scenario: Agent with a valid tool subset saves

@e2e exclude covered by tests/dialogs/AgentEditDialog.spec.js > 'saving a new agent posts to the generic OpenRegister agent endpoint' (vitest)

- **WHEN** an editor creates an `Agent` with
  `enabledTools: ["buildiq.upsertPage", "buildiq.addWidget"]`
- **THEN** the `Agent` record is created

#### Scenario: Unknown tool name is rejected

- **WHEN** an editor attempts to create an `Agent` with
  `enabledTools: ["buildiq.deleteApp"]` (not in the catalogue)
- **THEN** the save is rejected with a validation error naming the unknown
  tool

### Requirement: Agents page provides CRUD and a per-agent chat panel

The system SHALL provide `AgentsPage.vue` listing every `Agent` belonging to
the current Application, with create/edit via `AgentEditDialog.vue`
(`src/dialogs/`), and a chat panel per agent reusing `CopilotPanel.vue` with
that agent's `agentId`, `instructions`, and `enabledTools` passed as props.
Sending a message in an agent's chat panel SHALL call
`POST /api/copilot/plan` with that agent's `agentId`; approving a proposal
SHALL call `POST /api/copilot/execute` with the same `agentId`.

#### Scenario: Agent chat plans and executes scoped to that agent

@e2e exclude covered by tests/components/CopilotPanel.spec.js > 'sending a message with an agentId includes it in the plan request' and 'approving a proposal with an agentId includes it in the execute request' (vitest)

- **WHEN** a developer opens an agent's chat panel and asks it to add a page
- **THEN** the plan request carries that agent's `agentId`
- **AND** approving the resulting proposal executes with the same `agentId`

### Requirement: Every agent run is transparently logged and reviewable

The system SHALL persist an `AgentRun` record for every plan+execute (or
plan+discard) interaction issued with an `agentId`: `agentId`, `prompt`, the
returned `plan`, an ordered `toolCalls[]` (each `{tool, arguments, result}`),
and `outcome` (`applied`|`rolled-back`|`discarded`|`plan-rejected`). The
Agents page SHALL provide a run-history list per agent rendering these
records, including each tool call's arguments and result (the Retool
tool-chip transparency pattern) — never a summarised or redacted view of
what actually ran. Run-history read access SHALL be restricted server-side
to owners/editors of the agent's parent Application, matching the existing
`buildiq-rbac` posture for anything execute-adjacent.

#### Scenario: A discarded proposal is still logged

@e2e exclude backend audit-log contract — verified by PHPUnit
(`CopilotServiceTest::testDiscardLogsDiscardedOutcome`,
`AgentRunLoggerTest`); the discard UI flow itself (no execute request sent)
is the same panel path REQ-OBAIC-007's "Discarding a proposal changes
nothing" e2e scenario already exercises.

- **WHEN** a developer discards a proposal in an agent's chat panel
- **THEN** an `AgentRun` record exists with `outcome: "discarded"` and an
  empty `toolCalls[]`

#### Scenario: Run history shows every tool call's arguments and result

@e2e exclude covered by tests/components/AgentRunHistory.spec.js > 'renders each run with outcome badge, prompt, and tool-call detail' (vitest)

- **WHEN** a developer opens the run-history list for an agent with a
  previously applied run
- **THEN** each tool call in that run renders its `tool` name, its
  `arguments`, and its `result`

#### Scenario: A non-owner/non-editor cannot read an agent's run history

@e2e exclude authorization matrix — role-denied 403 is verified by PHPUnit
(`AgentsControllerTest::testRunsReturns403ForViewerOnlyCaller`) with role
fixtures Playwright's single-admin global-setup cannot represent, matching
REQ-OBAIC-005's identical exclusion rationale for the bare copilot's
viewer-denial scenario.

- **WHEN** a caller who holds neither an owners nor an editors role on the
  agent's parent Application requests `GET /api/agents/{uuid}/runs`
- **THEN** the endpoint returns 403 and no run row is returned

### Requirement: An agent's tool scope can never exceed the base copilot catalogue

`enabledTools` SHALL always be validated, both at `Agent` save time and at
every plan/execute request time, as a subset of the eight-tool
`BuildiqToolProvider` catalogue. No configuration path, prompt content, or
client request SHALL be able to grant an agent a tool outside that
catalogue.

@e2e exclude backend allow-list-narrowing contract — verified by PHPUnit
with a mocked TaskProcessing manager
(`CopilotServiceTest::testPlanRejectsStepOutsideAgentsNarrowerAllowList`,
`testExecuteRejectsStepOutsideAgentsAllowList`), matching REQ-OBAIC-002's
identical nondeterministic-LLM exclusion rationale.

#### Scenario: Agent-scoped requests never exceed the base allow-list

- **GIVEN** any `Agent` configuration
- **WHEN** that agent's plan/execute requests are validated server-side
- **THEN** the effective allow-list is always a subset of the eight-tool
  catalogue, regardless of the agent's `instructions` content

### Requirement: Agents run only from their own chat surface in v1

The system SHALL NOT provide any mechanism, in this change, for an
automation, schedule, webhook, or other non-chat trigger to invoke an
`Agent`'s plan/execute path. Automation-triggered agent invocation is
explicitly deferred to a follow-up change.

@e2e exclude negative/absence assertion — verified by static inspection of
the automation action-type enum (`AutomationCompilerService`/
`AutomationEditDialog.vue`'s fixed `send-notification|run-synchronization|
object-op|webhook|approval|generateDocument` list has no `invokeAgent` kind);
there is no UI state to drive in a browser to prove an absence.

#### Scenario: No automation action kind can invoke an agent

- **WHEN** the automation editor's action-type list is inspected
- **THEN** no action kind exists that invokes an `Agent`

### Requirement: The agent workspace schema is namespaced (REQ-AW-020)

This app's agent schema slug SHALL be `buildAgent` and SHALL NOT be `agent`.

A schema slug is global per organisation and `SchemaMapper::find()` matches
`LOWER(slug)`, so a bare `agent` resolved to hermiq's AI agent or to this app's
workspace pointer depending on which row was reached first.

The lookup for hermiq's own agent SHALL keep using `agent`, because that is
hermiq's slug and it does not move.

A repair step SHALL rename the row IN PLACE before the register import. The
import matches an existing schema by `(application, slug)` and CREATES a new one
when that misses, so a slug change in the shipped fragment alone creates a
second schema and orphans every object on the first, without erroring.

The rename SHALL be scoped to this app's own rows, matching BOTH `buildiq` and
`openbuild` as the owning application. Without the application filter it would
rename hermiq's row, which is the damage it exists to prevent; without the old
spelling it would silently do nothing on an install that has not yet migrated
its application id, which is the install that still needs it.

It SHALL refuse when both slugs exist and when the old slug is duplicated.

#### Scenario: The slug is renamed in place

- **GIVEN** an install carrying a buildiq-owned `agent` schema
- **WHEN** the repair step runs
- **THEN** the row keeps its schema id, and so its shard table and objects.

@e2e exclude covered by tests/Unit/Repair/RenameAgentSchemaSlugTest.php::testRenamesTheSlugInPlace (phpunit)

#### Scenario: hermiq's row is not touched

- **WHEN** the step looks for rows to rename
- **THEN** the query is filtered on this app's application ids.

@e2e exclude covered by tests/Unit/Repair/RenameAgentSchemaSlugTest.php::testTheLookupIsScopedToThisAppsRows (phpunit)

#### Scenario: An ambiguous install is refused

- **GIVEN** both `agent` and `buildAgent` exist under this app
- **WHEN** the step runs
- **THEN** it warns and renames neither.

@e2e exclude covered by tests/Unit/Repair/RenameAgentSchemaSlugTest.php::testRefusesWhenBothSlugsExist (phpunit)

### Requirement: The app detail page leads to its agents (REQ-BQAG-003)

The actions menu of the app detail page SHALL offer "Agents" to the same roles
that see "Automations". Choosing it SHALL open the Agents page with that app
preselected through the `app` query parameter. The Agents page SHALL preselect
the app named in `app` when the caller can see it.

#### Scenario: A maker opens the agents of an app

@e2e exclude covered by tests/components/AgentsPage.spec.js > 'preselects the app named in ?app= and lists its agents (REQ-BQAG-003)' (vitest)

- **GIVEN** a maker on the detail page of app `permits`
- **WHEN** they open the actions menu and choose "Agents"
- **THEN** the Agents page opens with `permits` selected and its agents listed

### Requirement: A run keeps its model steps (REQ-BQAG-004)

Every `AgentRun` SHALL carry `modelSteps[]`, one per language model call made
for that turn, each with its attempt number, kind (`plan` or `repair`), start
time, duration, status, task type, prompt size, the raw answer capped at 20,000
characters, and the parse or validator message that caused a repair. It SHALL
carry `knowledgeUsed[]` and `durationMs`. When the steps cannot be found, the
run SHALL be saved with empty `modelSteps` and `traceMissing: true`. Steps SHALL
only attach to a run of the same agent and the same user.

#### Scenario: A repaired plan shows both attempts

@e2e exclude covered by tests/components/AgentRunHistory.spec.js > 'lists a repaired run's model steps above its tool calls, with the refusal and knowledge used (REQ-BQAG-005)' (vitest)

- **GIVEN** an agent whose first model answer was not valid JSON and whose repair succeeded
- **WHEN** the maker applies the plan
- **THEN** the saved run has two model steps, the first with the parse error as its refusal and the second with status successful

#### Scenario: A lost trace is recorded as lost

- **GIVEN** a plan whose cached trace expired before the maker applied it
- **WHEN** the run is saved
- **THEN** it carries `traceMissing: true` and an empty `modelSteps`, and its tool calls as before

@e2e exclude covered by tests/Unit/Service/AgentRunLoggerTraceTest.php::testAnExpiredTraceIsRecordedAsLost (phpunit)

### Requirement: The run history shows the model steps (REQ-BQAG-005)

The run history of an agent SHALL list each run's model steps above its tool
calls, with attempt, duration, status and refusal visible, and the raw answer
behind a disclosure. It SHALL list the knowledge files used. Access SHALL stay
limited to owners and editors of the agent's app.

#### Scenario: A colleague sees why a run took two calls

@e2e exclude covered by tests/components/AgentRunHistory.spec.js > 'lists a repaired run's model steps above its tool calls, with the refusal and knowledge used (REQ-BQAG-005)' (vitest)

- **GIVEN** a colleague with editor access to app `permits` and a run with a repair
- **WHEN** they open the agent's run history
- **THEN** they see "Attempt 1, repair needed" with the parse error, then "Attempt 2" with its duration, then the tool calls
