# ai-copilot Specification

## Purpose

The prompt-to-app surface: a natural-language brief is turned into a
validated plan of builder operations (create app, upsert schema/page/menu
item, add widget, promote version), which a human reviews and explicitly
approves before anything is applied. Execution dispatches every approved
step through `BuildiqToolProvider::invokeTool()` — the exact handler
classes, RBAC, OR object locking and manifest caps the MCP tool surface
already uses, so there is no duplicated builder logic. The LLM call rides
Nextcloud's `OCP\TaskProcessing` API (`TextToText`, NC 30+), so the feature
degrades to fully absent (no button, no panel) when no provider is
configured. Two entry points share this contract: the creation wizard's
"Generate with AI" flow and a chat-style copilot panel in the page
designer.

**OpenSpec changes**: [ai-copilot-prompt-to-app](../../changes/archive/2026-07-11-ai-copilot-prompt-to-app/) _(archived 2026-07-11)_, [agent-workspace](../../changes/archive/2026-07-24-agent-workspace/) _(archived 2026-07-24)_

**Status**: done

## Requirements
### Requirement: Copilot availability is probed and the feature degrades gracefully

The system SHALL expose `GET /api/copilot/health` returning **200** when the
server supports Task Processing (NC ≥ 30, `OCP\TaskProcessing\IManager`
available) **and** a `TextToText` provider is configured, and **503** with a
machine-readable `reason` (`unsupported_server` | `no_provider`) otherwise.
Every copilot entry point (wizard button, builder panel toggle) SHALL be
hidden when health is not 200. When health is 503 and the current user is an
NC admin, the wizard's Step 1 SHALL show a hint pointing at the Nextcloud AI
provider settings; non-admins see no copilot trace at all.

**ID:** REQ-OBAIC-001

@e2e exclude provider-availability probe — the 200/503 branches and the
admin-vs-non-admin hint are verified by PHPUnit
(`CopilotServiceTest::testHealthReports*`); a Playwright run against the
seeded e2e fixture always sees health()===200 (a real TaskProcessing
provider is configured for the other REQ-OBAIC-006/007 specs to run at
all), so the 503-hidden-UI branch has no environment to exercise in this
harness.

#### Scenario: Health reports 200 with a configured provider

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testHealthReportsAvailableWhenProviderConfigured and tests/Unit/Controller/CopilotControllerTest.php::testHealthReturns200WhenAvailable (phpunit)

- **WHEN** the server runs NC 30+ and a `TextToText` TaskProcessing provider
  is configured
- **THEN** `GET /api/copilot/health` returns 200 with `{ "status": "ok" }`

#### Scenario: Health reports 503 without a provider

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testHealthReportsNoProviderWhenTextToTextMissing, ::testHealthReportsUnsupportedServerWhenManagerUnresolvable and tests/Unit/Controller/CopilotControllerTest.php::testHealthReturns503WithReason (phpunit)

- **WHEN** no `TextToText` provider is configured (or the server predates
  `OCP\TaskProcessing`)
- **THEN** `GET /api/copilot/health` returns 503 with
  `reason: "no_provider"` (or `"unsupported_server"`)
- **AND** no copilot write endpoint performs any work in this state —
  `POST /api/copilot/plan` and `/api/copilot/execute` also return 503

#### Scenario: Entry points hidden and admin hint shown when unavailable

- **WHEN** `GET /api/copilot/health` returns 503 and a user opens the
  Create-application wizard and the page designer
- **THEN** neither the "Generate with AI" button nor the copilot panel
  toggle is rendered
- **AND** an NC admin additionally sees a hint in wizard Step 1 linking to
  the Nextcloud AI provider settings, while a non-admin sees no hint

### Requirement: A natural-language brief produces a validated builder-operation plan

`POST /api/copilot/plan` SHALL accept `{ brief, appSlug?, agentId? }` (brief
1–2000 chars; `appSlug` optional kebab-case slug of an existing target app;
`agentId` optional reference to an `Agent`), call the LLM through
`OCP\TaskProcessing` (`TextToText`) with a constrained system prompt
embedding the tool catalogue (prefixed with the resolved agent's
`instructions` when `agentId` is present), and return a plan
`{ summary, steps[] }` where every step is `{ tool, arguments }` with `tool`
restricted to the effective allow-list and `arguments` valid against that
tool's `inputSchema` from `BuildiqToolProvider::getToolDescriptors()`. The
effective allow-list SHALL be the eight allow-listed operations
(`buildiq.createApp`, `buildiq.upsertSchema`, `buildiq.upsertPage`,
`buildiq.addWidget`, `buildiq.upsertMenuItem`, `buildiq.promoteVersion`,
`buildiq.listApps`, `buildiq.getAppManifest`) when no `agentId` is given,
or the server-side intersection of that catalogue with the resolved agent's
`enabledTools` when `agentId` is given — an agent SHALL NEVER expand the
allow-list beyond the eight-tool catalogue. Unparsable LLM output SHALL
trigger exactly one repair round-trip; a second failure SHALL return **422**
`plan_invalid` with a user-safe message. Planning SHALL perform **zero
writes**. When `agentId` is present and the plan's step count would exceed
the agent's `maxActionsPerRun`, the endpoint SHALL return **422** naming the
violated `max_actions_per_run` cap.

**ID:** REQ-OBAIC-002

@e2e exclude nondeterministic-LLM backend contract — plan parsing, the
single repair retry, allow-list enforcement and the zero-writes guarantee
are verified by PHPUnit with a mocked TaskProcessing manager
(`tests/Unit/Service/CopilotServiceTest.php`,
`tests/Unit/Service/CopilotPlanValidatorTest.php`); the user-visible
plan-render path is covered by the wizard and panel Playwright specs under
REQ-OBAIC-006/007.

#### Scenario: A brief yields an allow-listed, schema-valid plan

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanHappyPathPerformsZeroWrites and tests/Unit/Service/CopilotPlanValidatorTest.php::testValidMultiStepPlanPasses (phpunit)

- **WHEN** a user posts `{ "brief": "A tool library: members borrow tools" }`
  and the mocked LLM returns a plan containing `createApp`, two
  `upsertSchema`, two `upsertPage` and one `upsertMenuItem` step
- **THEN** the response is 200 with that `summary` and `steps[]`, every step
  passing the corresponding tool `inputSchema`
- **AND** no Application, ApplicationVersion, schema or manifest was written

#### Scenario: A step outside the allow-list is rejected

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanRejectsStepOutsideAllowList and tests/Unit/Service/CopilotPlanValidatorTest.php::testRejectsToolOutsideAllowList and ::testRejectsMissingRequiredArgument (phpunit)

- **WHEN** the LLM output contains a step `{ "tool": "buildiq.deleteApp" }`
  (not in the catalogue) or `upsertPage` arguments missing the required
  `route`
- **THEN** the endpoint returns 422 `plan_invalid` naming the offending step
  index and nothing is applied

#### Scenario: Unparsable output gets exactly one repair retry

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanRetriesExactlyOnceThenFails (phpunit): two LLM calls, then 422 plan_invalid

- **WHEN** the LLM returns non-JSON prose twice in a row
- **THEN** the service issues exactly one repair re-prompt, then returns 422
  `plan_invalid` — never a third LLM call

#### Scenario: An agent-scoped plan step outside that agent's narrower list is rejected

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanRejectsStepOutsideAgentsNarrowerAllowList and ::testExecuteRejectsStepOutsideAgentsAllowList (phpunit)

- **GIVEN** an `Agent` with `enabledTools: ["buildiq.upsertPage"]`
- **WHEN** a plan request carries that agent's `agentId` and the LLM output
  contains an `buildiq.upsertSchema` step
- **THEN** the endpoint returns 422 `plan_invalid`, even though
  `upsertSchema` is in the bare eight-tool catalogue

#### Scenario: An agent-scoped plan exceeding maxActionsPerRun is rejected

- **GIVEN** an `Agent` with `maxActionsPerRun: 3`
- **WHEN** a plan request carrying that agent's `agentId` yields a 4-step
  plan
- **THEN** the endpoint returns 422 naming the violated `max_actions_per_run`
  cap

### Requirement: The plan response carries a predicted manifest for review and validation

For every ApplicationVersion a plan would mutate, the plan response SHALL
include the **predicted manifest** (the current manifest with all
manifest-mutating steps applied in memory) alongside the current one. The
server SHALL enforce the manifest caps (256 KB, 100 pages, 30 menu items,
50 widgets per page) on the predicted manifest at plan time. The frontend
SHALL validate each predicted manifest with the canonical manifest v2
validator (`validateManifest` from `@conduction/nextcloud-vue`) and SHALL
keep the Approve action disabled while any predicted manifest is invalid —
failed validation means nothing can be applied.

**ID:** REQ-OBAIC-003

@e2e exclude manifest-cap + validator backend contract — the 256KB/100-page/
30-menu-item/50-widget caps and the predicted-manifest computation are
verified by PHPUnit (`CopilotServiceTest::testPredictManifests*`); the
step-list + manifest-diff render (this requirement's UI surface) is
implicitly exercised whenever REQ-OBAIC-006/007's e2e specs render a
`CopilotProposal`/`copilot-plan-review` card, but no scenario there asserts
the diff area specifically, so this scenario stays excluded rather than
falsely claimed.

#### Scenario: Review shows the operations and a manifest diff

@e2e exclude covered by tests/components/CopilotProposal.spec.js > 'renders the summary and every step' (vitest) and tests/components/CopilotProposal.spec.js > 'mounts one ManifestDiff per touched version' (vitest)

- **WHEN** a plan targeting an existing app returns with a predicted
  manifest
- **THEN** the review UI lists every proposed step (tool + key arguments)
  and renders a before/after manifest diff

#### Scenario: A v2-invalid predicted manifest blocks approval

@e2e exclude covered by tests/components/CopilotProposal.spec.js > 'Approve is disabled while canApprove is false' (vitest) and tests/components/CopilotProposal.spec.js > 'shows the validation-failed hint when canApprove is false' (vitest)

- **WHEN** the predicted manifest fails the canonical manifest v2 validator
- **THEN** the Approve action is disabled and the validation errors are
  shown to the user, and no execute request can be sent for that plan

#### Scenario: A cap-busting plan is rejected server-side

- **WHEN** a plan's predicted manifest would exceed 100 pages
- **THEN** `POST /api/copilot/plan` returns 422 naming the violated cap
  (verified by PHPUnit; no UI surface renders a plan that was never
  returned)

### Requirement: An approved plan executes atomically through the MCP handler layer

`POST /api/copilot/execute` SHALL accept the reviewed plan verbatim plus the
optional `agentId` it was planned with, re-validate it server-side
(effective allow-list per the resolved agent when `agentId` is present,
per-tool `inputSchema`, predicted caps — the server never trusts the
client's review), snapshot the manifest of every ApplicationVersion the plan
touches, and dispatch each step in order through
`BuildiqToolProvider::invokeTool()` — the same handler classes, RBAC
checks, OR object locks and caps as the MCP surface, with no duplicated
builder logic. On any step failure the service SHALL restore all snapshotted
manifests, delete an application created by this plan **with its data**
(`ApplicationDeletionService` with `deleteData: true`, so the per-version
registers and the schemas inside them go too: this plan created them
moments earlier, so no user data is at risk), and return **422** with the
failed step index, the handler's error envelope, and a `rollback` report
naming the app it removed and any resource it could not. A failed plan
leaves no plan-created state behind. On success it SHALL return the
ordered per-step results. When
`agentId` is present, the service SHALL persist an `AgentRun` record (see
`agent-workspace`) capturing the prompt, plan, each tool call's arguments and
result, and the final outcome, regardless of success, rollback, or
plan-rejection.

Outside MCP agents reach the same handlers through `BuildiqToolProvider`, and SHALL write only
under a plan a person approved, as `openbuild-mcp-surface` says. The Copilot and an outside agent
therefore share one approval rule: `plan()` performs zero writes and returns a predicted manifest
for review, and only an explicitly approved plan may be executed.

**ID:** REQ-OBAIC-004

@e2e exclude backend atomicity contract — snapshot/rollback, created-app
compensation, step ordering and the invokeTool dispatch (asserting the same
handler instances run) are verified by PHPUnit with mocked
ObjectService/handlers (`tests/Unit/Service/CopilotServiceTest.php`); the
happy execute path is exercised end-to-end by the wizard and panel
Playwright specs under REQ-OBAIC-006/007, which create and mutate real apps.

#### Scenario: A successful plan applies every step and reports per-step results

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testExecuteDispatchesInOrderAndReturnsResults (phpunit)

- **WHEN** an approved 5-step plan executes and every handler succeeds
- **THEN** the response lists 5 ordered step results (each the handler's
  success payload) and the target app's manifest contains the new pages,
  menu items and schemas

#### Scenario: A mid-plan failure rolls everything back

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testExecuteRollsBackOnMidPlanFailure and ::testRollbackReportsWhatItRemovedAndWhatItCouldNot (phpunit)

- **WHEN** step 4 of a 5-step plan returns `isError` from its handler
- **THEN** the manifests of all touched versions are restored to their
  pre-plan snapshots, an app created in step 1 is deleted along with its
  registers and schemas, and the response is 422 carrying the failed step
  index, the handler's error message, and a `rollback` report naming what
  was removed and what was not

#### Scenario: Execution reuses the handlers, not a copy

- **WHEN** an `upsertPage` step executes with a `javascript:` route
- **THEN** it is rejected by `UpsertPageHandler`'s own route-injection guard
  (issue #167) — proving the copilot path runs the identical handler
  validation

#### Scenario: An outside agent's write needs the same approval

- **WHEN** an MCP client calls `buildiq.upsertPage` without an approved plan
- **THEN** the call is refused
- **AND** the same call inside an approved plan runs `UpsertPageHandler` as the Copilot does

#### Scenario: An agent-scoped execute persists a transparent run record

- **GIVEN** an approved plan executed with `agentId` set
- **WHEN** execution completes, whether successfully or via rollback
- **THEN** an `AgentRun` record exists capturing the prompt, plan, every
  tool call's arguments and result, and the final outcome

### Requirement: Copilot writes are RBAC-guarded like the wizard and the MCP tools

Plan and execute requests targeting an **existing** application SHALL
require the caller to hold an owners or editors role on that Application
(admin bypass permitted and logged, matching
`AbstractToolHandler::requireWriteRole`); otherwise the endpoint SHALL
return 403 with a user-safe message. Plans containing `createApp` SHALL
require the same permission as the creation wizard: any authenticated user
(`#[NoAdminRequired]`), with the caller becoming owner of the created
application. Both controller methods SHALL declare their auth posture via
Nextcloud attributes, and the endpoints SHALL reject **hybrid** target apps
with 422 `unsupported_target` (copilot edits virtual apps only).

**ID:** REQ-OBAIC-005

@e2e exclude authorization matrix — role-denied 403, admin-bypass logging,
caller-becomes-owner and the hybrid-app rejection are verified by PHPUnit
(`tests/Unit/Controller/CopilotControllerTest.php`,
`tests/Unit/Service/CopilotServiceTest.php`) with role fixtures that
Playwright's single-admin global-setup cannot represent; the authed happy
path is implicitly covered by the REQ-OBAIC-006/007 e2e specs.

#### Scenario: A viewer cannot execute against someone else's app

@e2e exclude covered by tests/Unit/Controller/CopilotControllerTest.php::testExecuteReturns403ForViewerRole and tests/Unit/Service/CopilotServiceTest.php::testExecuteDeniesViewerOnlyCaller (phpunit)

- **WHEN** a user holding only a viewers role on app `tool-library` posts an
  execute request targeting it
- **THEN** the response is 403 and no step runs

#### Scenario: Creation requires only authentication and grants ownership

- **WHEN** an authenticated non-admin user executes a plan whose first step
  is `createApp`
- **THEN** the app is created with that user in its owners permission
  bucket, mirroring the wizard's behaviour

@e2e exclude covered by tests/Unit/Service/ApplicationCreationOrganisationScopeTest.php::testTheCallerBecomesTheSoleOwnerOfANewApp (phpunit) and tests/Unit/Service/CopilotServiceTest.php::testExecuteCreateAppOnlyRequiresNoExistingAppRole (phpunit)

#### Scenario: A hybrid app is not a valid target

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanRejectsHybridTargetBeforeLlmCall (phpunit): 422 unsupported_target and no task is scheduled

- **WHEN** a plan request names a hybrid application as `appSlug`
- **THEN** the response is 422 `unsupported_target` and no LLM call is made

### Requirement: The creation wizard offers a prompt-to-app path

Step 1 of `CreateApplicationWizard.vue` (`Step1Basics.vue`) SHALL render a
health-gated **"Generate with AI"** button that opens the standalone
`CopilotGenerateDialog` (`NcModal` in `src/dialogs/`, per the
modal-isolation gate). The dialog flow SHALL be: describe the app (brief
textarea) → generating state → review the proposed plan (summary, proposed
schemas / pages / menu items as a step list, canonical-validator verdict) →
**Confirm & create** → execute → route to the created application, closing
the wizard. Cancel/discard at any stage SHALL apply nothing.

**ID:** REQ-OBAIC-006

#### Scenario: Generate with AI creates the described app after confirmation

@e2e tests/e2e/copilot-wizard-generate.spec.ts
- **WHEN** a user opens the wizard, activates "Generate with AI", enters a
  brief, and the plan review shows a `createApp` step plus schemas and pages
- **AND** the user activates "Confirm & create"
- **THEN** the app is created with those schemas and pages, the wizard
  closes, and the browser navigates to the new application

#### Scenario: Cancelling the review applies nothing

@e2e tests/e2e/copilot-wizard-generate.spec.ts
- **WHEN** a user generates a plan in the dialog and then cancels instead of
  confirming
- **THEN** no execute request is sent and no application is created

#### Scenario: The button is absent without a provider

@e2e tests/e2e/copilot-wizard-generate.spec.ts
- **WHEN** `GET /api/copilot/health` returns 503
- **THEN** Step 1 renders the manual wizard exactly as today, with no
  "Generate with AI" button

### Requirement: The builder offers a copilot side panel with approve-before-apply

`PageDesignerHost.vue` SHALL render a health-gated toolbar toggle that opens
`CopilotPanel.vue` — a chat-style side panel scoped to the currently edited
virtual application and version. Each user message SHALL produce one
assistant turn whose proposed operations render as a `CopilotProposal` card:
the step list plus a manifest diff (reusing `ManifestDiff.vue`) with
**Approve** and **Discard** actions. The panel SHALL send an execute request
only on Approve — the copilot SHALL NOT mutate any manifest, schema or
application without an explicit approval (no silent mutations), and a
Discarded proposal SHALL leave no trace in the app.

**ID:** REQ-OBAIC-007

#### Scenario: Approving a proposal applies it to the open app

@e2e tests/e2e/copilot-panel.spec.ts
- **WHEN** the user asks the panel to "add a suppliers page with a table
  widget" and approves the proposed operations
- **THEN** an execute request runs those steps and the designer's manifest
  now contains the new page and widget

#### Scenario: Discarding a proposal changes nothing

@e2e tests/e2e/copilot-panel.spec.ts
- **WHEN** the user discards a rendered proposal
- **THEN** no execute request is sent and the app's manifest is unchanged

#### Scenario: No write happens before approval

@e2e tests/e2e/copilot-panel.spec.ts
- **WHEN** a proposal is rendered in the panel and the user has not yet
  acted on it
- **THEN** no request to `/api/copilot/execute` (nor any manifest PUT) has
  been issued since the proposal was requested

### Requirement: The wizard reads a document from Files (REQ-BQCH-005)

"Generate with AI" SHALL offer "Add a document", which opens the Nextcloud file
picker. The plan request SHALL carry the picked file id. The server SHALL open
the file as the requesting user and SHALL answer 404 when that user cannot read
it.

#### Scenario: A maker generates an app from a requirements file

@e2e exclude covered by tests/dialogs/CopilotGenerateDialog.spec.js > 'picks a document, shows its name under the brief, and sends only its id' (vitest)

- **GIVEN** a maker with `Eisen tuinvergunning.md` in their Files
- **WHEN** they open "Generate with AI", click "Add a document", pick the file and click Generate
- **THEN** the review shows schemas and pages drawn from the document, and the file name under the brief

#### Scenario: Someone else's file is not read

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanAnswers404ForAnUnreadableDocument (phpunit)

- **GIVEN** a file id that belongs to another user and is not shared with the maker
- **WHEN** the maker's plan request carries that id
- **THEN** the endpoint answers 404 and no text task is scheduled

### Requirement: A document is read whole, in a type the server can read (REQ-BQCH-008)

Plain text and Markdown SHALL be accepted. Other types SHALL be accepted only
once OpenRegister serves their text; until then the dialog SHALL say which types
work. A document over 60,000 characters SHALL be refused with a message that
names the limit, and SHALL NOT be cut.

#### Scenario: A long document is refused, not cut

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanRefusesAnOversizedDocument (phpunit) and tests/dialogs/CopilotGenerateDialog.spec.js > 'shows the server refusal for an unsupported or oversized document' (vitest)

- **GIVEN** a maker with a 70,000 character Markdown file in their Files
- **WHEN** they pick it in "Generate with AI" and click Generate
- **THEN** the dialog says the document is longer than 60,000 characters and no text task is scheduled

#### Scenario: A PDF is refused naming the types that work

@e2e exclude covered by tests/Unit/Service/CopilotServiceTest.php::testPlanRefusesAnUnsupportedDocumentType (phpunit) and tests/dialogs/CopilotGenerateDialog.spec.js > 'shows the server refusal for an unsupported or oversized document' (vitest)

- **GIVEN** OpenRegister does not yet serve the text of a PDF
- **WHEN** a maker picks a PDF and clicks Generate
- **THEN** the dialog says plain text (.txt) and Markdown (.md) files can be read

### Requirement: The plan carries user stories (REQ-BQCH-006)

A plan SHALL carry `stories[]`, each with a role, a goal, an optional benefit and
`servedBy[]` indexes into the plan's steps. The plan validator SHALL refuse a
story without a role or goal, and a `servedBy` index that does not point at a
schema or page step. The review SHALL list the stories before the schemas, each
with the names of the schemas and pages that serve it.

#### Scenario: The review shows stories first

@e2e exclude covered by tests/dialogs/CopilotGenerateDialog.spec.js > 'lists the stories first, each with the schemas and pages that serve it' (vitest)

- **GIVEN** a maker who generated a plan from a requirements document
- **WHEN** the review opens
- **THEN** a "User stories" group comes first, and the story "As an applicant I want to track my permit" shows the page `Mijn aanvragen` under it

### Requirement: The created app keeps its stories (REQ-BQCH-007)

Executing a plan SHALL save its stories on the created `Application` as
`stories[]`. The app detail page SHALL list them with the pages and schemas that
serve each one.

#### Scenario: A colleague reads why a page exists

- **GIVEN** an app created from a plan with three stories
- **WHEN** a colleague opens the app detail page
- **THEN** a stories widget lists the three stories and the pages each one led to
