# automation-designer Specification

**OpenSpec changes**: [automation-approval-steps](../../changes/archive/2026-07-23-automation-approval-steps/) _(archived 2026-07-23)_, [automation-document-action](../../changes/archive/2026-07-24-automation-document-action/) _(archived 2026-07-24)_, [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

**Status**: done

## Purpose
TBD - created by archiving change automation-designer. Update Purpose after archive.

## Requirements

### Requirement: Automations page lists automations per application version (REQ-AUTD-001)

The system SHALL render an **Automations** page
(`src/views/AutomationsPage.vue`, registered in `src/registry.js` and routed
via a `src/manifest.d/40-automations.json` fragment, mirroring the
business-rules page) that lists every `automation` object belonging to the
currently selected Application and ApplicationVersion. Each row SHALL show
name, trigger summary, action summary, enabled state, and a drift badge when
the compiled artifacts no longer match the automation definition. The page
SHALL offer a version selector consistent with the ApplicationVersion chain
so an editor can inspect a non-production version's automations.

**ID:** REQ-AUTD-001

#### Scenario: Existing automations render for the selected version

- **WHEN** the Automations page opens for an application version that has
  automations
- **THEN** each automation renders as a row with its name, trigger summary,
  action summary and enabled state

#### Scenario: Empty state renders without error

- **WHEN** the Automations page opens for a version with no automations
- **THEN** an empty state with a "New automation" affordance renders and no
  error is shown

#### Scenario: Switching versions switches the list

- **WHEN** the editor selects a different ApplicationVersion in the version
  selector
- **THEN** the list shows only automations whose `versionUuid` matches the
  selected version

### Requirement: Automation editor composes trigger, condition and actions (REQ-AUTD-002)

The system SHALL provide a standalone `AutomationEditDialog`
(`src/dialogs/`, `NcModal`-based per the modal-isolation gate) in which an
editor composes exactly one TRIGGER (object created / object updated / object
deleted / lifecycle transition on a chosen schema and transition action /
cron schedule reusing the schedules-editor cadence presets / manual), an
optional CONDITION (a FEEL-subset expression or a reference to an existing
rule set), and one or more typed ACTIONS (`send-notification`,
`run-synchronization`, `object-op` create/update on a schema, `webhook`
POST, `approval` — assignee is an NC group, with optional on-approve and
on-reject follow-up action lists composed from the same typed-action
vocabulary; `generateDocument` — a Docudesk `templateId` picked from the same
template list the Documents section already renders, plus an `output` mode
of `attach`, `download-link`, or `notify`). Schema, transition,
synchronization, NC-group and Docudesk-template pickers SHALL be populated
from OpenRegister/Nextcloud/Docudesk REST and degrade to free-text ids when
a list cannot load. All selects SHALL carry `:input-label`. The
`generateDocument` action SHALL render disabled with the missing-app hint
when `useAppStatus('docudesk')` reports Docudesk absent, mirroring
`docudesk-document-templates` REQ-DDT-005.

**ID:** REQ-AUTD-002

#### Scenario: Compose an event-triggered notification

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'REQ-AUTD-002 scenario 1: composes an event-triggered notification' (vitest)

- **WHEN** the editor creates an automation with trigger "object created" on
  schema `permit` and a `send-notification` action with a subject and
  recipients, and saves
- **THEN** an `automation` object is persisted with
  `trigger: {type: "object-created", schema: "permit"}` and the typed
  notification action

#### Scenario: Compose a scheduled flow run

- **WHEN** the editor creates an automation with trigger "schedule", cadence
  preset Daily, and a `run-flow` action with a picked flow (or a typed flow
  id when no flow list loads), and saves
- **THEN** the persisted automation carries
  `trigger: {type: "schedule", interval: 86400}` and the `run-flow` action
  with the chosen `flowId`
- **AND** the classic `run-synchronization` action is offered only to an
  automation that already uses one (schedules-editor-flow-migration,
  ADR-092 decision 3)

#### Scenario: Compose a manual automation with a condition

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'REQ-AUTD-002 scenario 3: composes a manual automation with a condition + object-op' (vitest)

- **WHEN** the editor creates an automation with trigger "manual", condition
  `payload.amount > 1000` (FEEL subset), and an `object-op` create action on a
  schema with a field mapping, and saves
- **THEN** the persisted automation carries the FEEL condition and the typed
  `object-op` action

#### Scenario: Compose an approval action with on-approve and on-reject follow-ups

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'automation-approval-steps: composes an approval action with on-approve and on-reject follow-ups' (vitest)

- **WHEN** the editor creates an automation with trigger "object created" on
  schema `permit-application`, an `approval` action assigned to NC group
  `permit-reviewers`, an on-approve `object-op` status update, and an
  on-reject `send-notification`, and saves
- **THEN** the persisted automation carries the typed `approval` action with
  `assigneeGroup: "permit-reviewers"` and both follow-up action lists

#### Scenario: Compose a document-generation action

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'automation-document-action REQ-AUTD-002 scenario 4: composes a document-generation action' (vitest)

- **WHEN** the editor creates an automation with trigger "lifecycle
  transition" on schema `permit-application` transition `approve`, a
  `generateDocument` action with a picked template and `output: "attach"`,
  and saves
- **THEN** the persisted automation carries the typed `generateDocument`
  action with `templateId` and `output: "attach"`

#### Scenario: Document-generation action is disabled without Docudesk

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'automation-document-action REQ-AUTD-002: generateDocument action is disabled without Docudesk' (vitest)

- **GIVEN** Docudesk is not installed
- **WHEN** the editor opens the action-type picker
- **THEN** `generateDocument` renders disabled with the missing-app hint

### Requirement: Unsupported trigger and action combinations are blocked fail-closed (REQ-AUTD-003)

The system SHALL enforce the v1 compilation matrix (design.md Decision 2 of
`automation-designer`, extended by design.md Decision 1 of
`automation-approval-steps` and design.md Decision 2 of
`automation-document-action`) in both the editor and the compiler: a
trigger/action combination or a condition placement that no existing
declarative primitive can express (e.g. object created + `object-op`, a
condition on a plain object-event or schedule trigger, an `approval` action
on a `schedule` or `manual` trigger, a `generateDocument` action on a
`schedule` or `manual` trigger) SHALL be blocked with an explicit message
naming the unsupported combination. The system SHALL NOT silently drop, stub,
or partially compile an unsupported automation. `approval` and
`generateDocument` on an event/lifecycle-transition trigger ARE supported
(see the compilation requirement below) and SHALL NOT be blocked.

**ID:** REQ-AUTD-003

#### Scenario: Unsupported action for an event trigger is blocked in the editor

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'REQ-AUTD-003: blocks an unsupported action for an event trigger and prevents save' (vitest)

- **WHEN** the editor selects trigger "object created" and then attempts to
  add a `run-flow` action (a `webhook` action on an object event runs as an
  OpenRegister flow since `logic-automation-actions-that-run`, so it is no
  longer blocked)
- **THEN** the editor blocks the combination with a message stating it is not
  yet expressible declaratively and the automation cannot be saved in that
  shape

#### Scenario: Condition on a schedule trigger is blocked

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'REQ-AUTD-003: blocks a condition on a schedule trigger' (vitest)

- **WHEN** the editor selects trigger "schedule" and enters a FEEL condition
- **THEN** validation reports that conditions are only supported on manual
  triggers in v1 and the automation cannot be saved with the condition

#### Scenario: Approval action on a schedule trigger is blocked

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'automation-approval-steps REQ-AUTD-003: approval action on a schedule trigger is blocked' (vitest)

- **WHEN** the editor selects trigger "schedule" and attempts to add an
  `approval` action
- **THEN** the editor blocks the combination with a message stating approval
  actions are only supported on object-event and lifecycle-transition
  triggers in v1

#### Scenario: Approval action on an event trigger is accepted

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'automation-approval-steps: composes an approval action with on-approve and on-reject follow-ups' (vitest)

- **WHEN** the editor selects trigger "object created" and adds an `approval`
  action with an assignee group
- **THEN** the editor accepts the combination and the automation can be saved

#### Scenario: generateDocument action on a schedule trigger is blocked

@e2e exclude covered by tests/dialogs/AutomationEditDialog.spec.js > 'automation-document-action REQ-AUTD-002/003: generateDocument on a schedule trigger is blocked' (vitest)

- **WHEN** the editor selects trigger "schedule" and attempts to add a
  `generateDocument` action
- **THEN** the editor blocks the combination with a message stating
  document-generation actions are only supported on object-event and
  lifecycle-transition triggers in v1

### Requirement: An automation is managed as one unit with provenance (REQ-AUTD-005)

The system SHALL record in each automation's `provenance` block every
artifact its last compile produced (`notificationKeys`, `lifecycleActions`,
`scheduleIds`, `ruleSetSlug`, `openconnectorObjects`, `compiledHash`).
Editing an automation SHALL recompile and upsert by the namespaced ids,
removing provenance-listed artifacts no longer produced. Deleting an
automation SHALL remove exactly the provenance-listed artifacts and then the
automation object, leaving hand-authored (non-`aut-` prefixed) entries
untouched. When a compiled artifact was hand-edited (recomputed hash
mismatch), the list SHALL show a drift warning and offer a
"Recompile (overwrite)" action in which the automation definition wins.

**ID:** REQ-AUTD-005

#### Scenario: Delete removes exactly the compiled artifacts

- **WHEN** the editor deletes an automation whose provenance lists a
  notification key and a schedules entry
- **THEN** that notification entry and that schedules entry are removed
- **AND** a hand-authored notification entry on the same schema (key without
  the `aut-` prefix) is untouched

#### Scenario: Drift is surfaced and recompile restores the definition

- **WHEN** a compiled schedules entry is hand-edited in the page designer and
  the Automations page is opened
- **THEN** the automation's row shows a drift warning
- **AND** activating "Recompile (overwrite)" restores the artifact to the
  automation definition's compiled shape

### Requirement: Enable and disable toggle the compiled artifacts as a unit (REQ-AUTD-006)

The system SHALL let an authorised user enable or disable an automation from
the list. Disabling SHALL recompile with every artifact inert (notification
entry `enabled: false`, schedules entry `enabled: false`, ConditionActionRule
`actief: false`, compiled lifecycle actions removed while provenance retains
them); enabling SHALL restore them. Artifacts SHALL remain in place while
disabled so re-enabling never loses configuration.

**ID:** REQ-AUTD-006

#### Scenario: Disable makes every compiled artifact inert

- **WHEN** the editor disables an enabled scheduled automation
- **THEN** its `manifest.schedules[]` entry has `enabled: false`
- **AND** the automation row shows the disabled state

#### Scenario: Re-enable restores the compiled state

- **WHEN** the editor re-enables that automation
- **THEN** the schedules entry has `enabled: true` again with its other
  fields unchanged

### Requirement: Dry-run test panel evaluates an automation without side effects (REQ-AUTD-007)

The system SHALL provide a test panel (`AutomationTestPanelModal`,
`src/modals/`, mirroring `RuleSetTestSandboxModal`) that accepts a sample
JSON payload and calls `POST /api/automations/{uuid}/dry-run`. The endpoint
SHALL compile the automation in-memory to its rules-backend representation
and evaluate it through the existing rule engine with `dryRun: true`,
returning whether the condition matched, the would-be actions (marked
dry-run/skipped), errors, and duration. For an automation carrying an
`approval` action, the dry-run response and `AutomationsController::status()`
SHALL additionally report the aggregate state (`none|pending|approved
|rejected`) of the automation's most recently initialised approval chain
instantiation, read from OR's `ApprovalStep`s for the compiled chain. A dry
run SHALL NOT dispatch any side effect, SHALL NOT initialise a real approval
step, and SHALL NOT modify any compiled artifact.

**ID:** REQ-AUTD-007

#### Scenario: Dry-run shows would-be actions without executing them

- **WHEN** the editor opens the test panel of a manual automation whose
  condition matches the entered sample payload and runs the test
- **THEN** the panel lists each action as would-be executed (dry-run,
  skipped) with no errors
- **AND** no notification, object write, webhook or synchronization run is
  dispatched

#### Scenario: Non-matching condition reports no actions

- **WHEN** the editor runs the test with a payload that does not satisfy the
  automation's condition
- **THEN** the panel reports the condition did not match and lists no
  would-be actions

#### Scenario: Dry-run of an approval automation reports would-be approval, not a real step

- **WHEN** the editor runs a dry-run test of an automation with an `approval`
  action against a matching sample payload
- **THEN** the panel lists the `approval` action as would-be executed
  (dry-run, skipped)
- **AND** no `ApprovalStep` is created in OpenRegister

#### Scenario: Status reports the live approval state

@e2e exclude covered by tests/Unit/Service/AutomationCompilerServiceTest.php::testApprovalStateReportsTheNewestSequenceStatus (phpunit)

- **WHEN** an automation's compiled `approval` action has an in-flight
  `pending` `ApprovalStep` for the most recently triggered object
- **THEN** `AutomationsController::status()` reports `approvalState:
  "pending"` for that automation

### Requirement: RBAC — editors author and test, owners enable on production (REQ-AUTD-008)

The system SHALL authorise the effectual automation routes
(`compile`, `enable`, `disable`, `dry-run`) in `AutomationsController` via
`PermissionResolver::matchesCaller()`: authoring, dry-running and enabling on
a non-production version require the caller to match
`['owners','editors']` on the Application; enabling (or editing while
enabled) an automation on the version currently set as the Application's
production version requires `['owners']` with `allowAdminBypass: false`.
Unauthorised calls SHALL receive `403` with a JSON error body before any
compile side effect. UI affordance-hiding SHALL NOT be relied on as the
security boundary.

**ID:** REQ-AUTD-008

#### Scenario: Editor authors and enables on a draft version

- **WHEN** a user in an `editors` group creates and enables an automation on
  a non-production version
- **THEN** the automation is saved, compiled and enabled

#### Scenario: Editor cannot enable on the production version

- **WHEN** the same editor attempts to enable an automation on the
  Application's production version
- **THEN** the enable call returns `403` and the automation stays disabled
- **AND** an owner performing the same enable succeeds

### Requirement: Automations are version-scoped and cloned on version branch (REQ-AUTD-009)

Each automation SHALL carry `applicationSlug` and `versionUuid` and SHALL
compile only into that version's register schemas and manifest. When the
version-branch flow in `ApplicationVersionService` creates a new
ApplicationVersion from a source version, the system SHALL clone the source
version's automations to the new version (new object uuids, new `aut-<uuid8>`
rule-set slugs) and recompile them there, so `promotesTo` chain members never
share a mutable compiled artifact.

@e2e exclude backend version-branch contract — asserted by PHPUnit on the
`ApplicationVersionService` clone hook and compiler re-keying; the
version-branch UI flow itself is covered by existing versionRouting /
version-rollback Playwright suites, and per-version listing is covered by the
REQ-AUTD-001 version-selector scenario

**ID:** REQ-AUTD-009

#### Scenario: Branching a version clones and re-keys its automations

- **WHEN** a new ApplicationVersion is branched from a version that has a
  manual automation compiled to rule set `aut-<uuid8>`
- **THEN** the new version has its own automation object with a new uuid and
  a distinct `aut-` rule-set slug, compiled into the new version's resources
- **AND** disabling the clone does not change the source version's artifacts

### Requirement: The rules engine dispatches side-effect actions through a wired dispatcher (REQ-AUTD-010)

The system SHALL wire a `RuleActionDispatcher` into
`RuleEngineService::evaluate()` (fixing the verified defect at
`lib/Service/RuleEngineService.php:142` where no dispatcher is passed and
side-effect actions silently no-op in wet runs) and SHALL extend
`ConditionActionExecutor`'s typed action vocabulary with `object-op`
(dispatched via OpenRegister `ObjectService::saveObject`) and `webhook`
(HTTP POST via Nextcloud's client service against the compiled target
config). Dry-run evaluation SHALL continue to suppress all dispatch. This
completes the documented ADR-031 §Exceptions code path; no new engine is
added.

@e2e exclude backend engine contract — dispatch wiring, new action types and
dry-run suppression are asserted by PHPUnit on RuleEngineService /
ConditionActionExecutor / RuleActionDispatcher; the user-visible surface is
covered by the REQ-AUTD-007 dry-run Playwright scenarios

**ID:** REQ-AUTD-010

#### Scenario: Wet evaluation dispatches a send-notification action

- **WHEN** a rule set whose triggered rule carries a `send-notification`
  action is evaluated with `dryRun: false`
- **THEN** the dispatcher is invoked for that action and a Nextcloud
  notification is produced

#### Scenario: Dry-run still suppresses dispatch

- **WHEN** the same rule set is evaluated with `dryRun: true`
- **THEN** the dispatcher is not invoked and the action is reported as
  dry-run/skipped

#### Scenario: object-op action writes through ObjectService

- **WHEN** a triggered rule carries an `object-op` create action for a schema
  and evaluation runs wet
- **THEN** exactly one object is created in that schema via
  `ObjectService::saveObject` with the mapped fields

### Requirement: Automations compile deterministically to declarative primitives or one OpenRegister flow (REQ-BQAR-001)

The system SHALL compile a saved automation (`AutomationCompilerService`)
only to existing declarative primitives, a listener-backed integration or one
OpenRegister flow (REQ-BQAR-001a to 001d), deterministically and idempotently.
No new imperative execution engine is introduced in buildiq.

@e2e exclude backend compilation contract, asserted by PHPUnit; the user-visible
halves are REQ-AUTD-001/002/005's Playwright scenarios

**ID:** REQ-BQAR-001 (replaces REQ-AUTD-004)

#### Scenario: Recompilation is idempotent

- **WHEN** an unchanged automation is compiled twice
- **THEN** the second compile produces byte-identical artifacts and the
  `provenance.compiledHash` is unchanged

### Requirement: Notifications and scheduled syncs compile to their dialects (REQ-BQAR-001a)

The system SHALL compile event/transition + `send-notification` to an
`x-openregister-notifications` entry on the target schema keyed
`aut-<slug>-<n>`, and schedule + `run-synchronization` to a
`manifest.schedules[]` entry with id `aut-<slug>-<n>` and action
`openconnector:synchronization`, valid against the existing schedules validator.

#### Scenario: Event notification compiles to the notifications dialect

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an enabled automation with trigger "object created" on `permit`
  and one `send-notification` action is compiled
- **THEN** the `permit` schema in the version's register carries an
  `x-openregister-notifications` entry keyed `aut-<slug>-1` with
  `trigger.type: "created"`, the mapped channels/recipients/subject and
  `enabled: true`

#### Scenario: Scheduled sync compiles to a schedules entry

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an enabled automation with a Daily schedule trigger and a
  `run-synchronization` action is compiled
- **THEN** the version's `manifest.schedules[]` contains an entry
  `{id: "aut-<slug>-1", enabled: true, interval: 86400, action:
  "openconnector:synchronization", arguments: {synchronizationId}}` that
  passes `validateSchedules`

### Requirement: Flow actions compile to one OpenRegister flow (REQ-BQAR-001b)

The system SHALL compile an automation with a `manual` trigger, or holding a flow
action (`object-op` or `webhook` outside an approval, or `rule-decision`), to one
OpenRegister flow named `aut-<slug>`, saved through OpenRegister's
`FlowService::save()`, bound in `Application.flows`, and named in
`provenance.flowUuid`. A lifecycle transition + a flow action SHALL be refused
with the combination named, until OpenRegister can start a flow on a transition.

#### Scenario: Manual automation compiles to an OpenRegister flow

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** a manual automation with a FEEL condition and an `object-op`
  action is compiled
- **THEN** an OpenRegister flow named `aut-<slug>` exists with an
  `openregister.trigger-manual` node, an `openregister.filter` node holding
  the condition as JSONLogic and an `openregister.object-write` node, it is
  bound in the app's `Application.flows`, and the automation's
  `provenance.flowUuid` names it

#### Scenario: A record step on a lifecycle transition is refused

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an automation with trigger "lifecycle transition" and an
  `object-op` action is compiled
- **THEN** `AutomationCompilerService` throws
  `UnsupportedAutomationCombinationException` naming the combination, and no
  lifecycle action record is written

### Requirement: Approval actions compile to an OpenRegister approval chain (REQ-BQAR-001c)

The system SHALL compile event/lifecycle-transition + `approval` to an
OpenRegister `ApprovalChain` named `aut-<slug>` (one step, `role` = the assignee
group), upserted via OR's approval-chains API and instantiated against the
trigger object's uuid via `ApprovalService::initializeChain()` at trigger-fire
time. On-approve/on-reject follow-up actions SHALL dispatch through a typed
listener on OR's `ApprovalStepApprovedEvent`/`ApprovalStepRejectedEvent`, never
a new approval engine.

#### Scenario: Approval action compiles to an OR approval chain

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an enabled automation with trigger "object created" on
  `permit-application` and one `approval` action assigned to group
  `permit-reviewers` is compiled
- **THEN** an OR `ApprovalChain` named `aut-<slug>` exists with one step
  `{order: 1, role: "permit-reviewers"}`
- **AND** the automation's `provenance.approvalChainName` names it

#### Scenario: Trigger firing initialises an approval step

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an object is created that matches an enabled automation's
  `approval` action trigger
- **THEN** `ApprovalService::initializeChain()` is called for that object's
  uuid against the compiled chain, creating a `pending` `ApprovalStep`

#### Scenario: Approval outcome dispatches the configured follow-up

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an `ApprovalStep` compiled from an automation's `approval` action
  is approved
- **THEN** the automation's on-approve follow-up actions are dispatched
- **AND** no on-reject follow-up action is dispatched

### Requirement: Document generation runs through Docudesk's route (REQ-BQAR-001d)

The system SHALL compile event/lifecycle-transition + `generateDocument` to a
validated action config, dispatched at trigger-fire time by
`DocumentGenerationListener` through `DocumentGenerationService`, which calls
Docudesk's `POST /apps/docudesk/api/correspondence/generate` route impersonating
the Application owner's session, never a Docudesk PHP class import (see
`automation-document-action` and `docudesk-document-templates` REQ-DDT-006).

#### Scenario: Document-generation action fires via the pinned Docudesk route

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an object matching an enabled automation's `generateDocument`
  trigger is created/transitioned
- **THEN** `DocumentGenerationService` calls
  `POST /apps/docudesk/api/correspondence/generate` with `dataRefs` naming
  that object, impersonating the Application owner
- **AND** no Docudesk PHP class is imported anywhere in the call path

#### Scenario: Missing Docudesk fails the compile, not the runtime

@e2e exclude backend compilation contract, asserted by PHPUnit (see REQ-BQAR-001)

- **WHEN** an automation carrying a `generateDocument` action is compiled on
  an instance where Docudesk is absent
- **THEN** `AutomationCompilerService` throws
  `UnsupportedAutomationCombinationException` naming the missing `docudesk`
  dependency

### Requirement: A record step runs outside an approval (REQ-BQAR-002)

An automation with an `object-op` action on an object or manual trigger SHALL
compile the action to `openregister.object-write` in its flow. The target schema
SHALL be one of the schemas of the automation's app version, and a target outside
it SHALL be refused at compile.

#### Scenario: A new permit creates an inspection record

@e2e exclude covered by tests/Unit/Service/Automation/AutomationFlowBuilderTest.php::testANewPermitCreatesAnInspectionRecord (phpunit)

- **GIVEN** a maker's automation on `vergunning` with trigger "Object created" and a record step that creates an `inspectie` with `vergunning` set to the new record's id
- **WHEN** an app user creates a `vergunning`
- **THEN** an `inspectie` record exists that points at it, and the flow's run log shows the write

#### Scenario: A target schema from another app is refused

- **GIVEN** a record step whose target schema slug belongs to a different app
- **WHEN** the maker saves the automation
- **THEN** the save fails and names the schema as outside this app

### Requirement: A webhook step calls a configured source (REQ-BQAR-003)

The webhook step SHALL name an integriq source and a path instead of a URL, and
SHALL compile to `openconnector.source-call` with method POST and the payload
template as body. A webhook step without a source SHALL be refused on save.
Without integriq the webhook kind SHALL be disabled with the reason.

#### Scenario: A maker posts new requests to the planning system

@e2e exclude covered by tests/Unit/Service/Automation/AutomationFlowBuilderTest.php::testAWebhookCallsAConfiguredSource (phpunit)

- **GIVEN** an integriq source `planning` the maker may use
- **WHEN** they add a webhook step with source `planning`, path `/intake` and a payload template, and save
- **THEN** the compiled flow holds an `openconnector.source-call` node with source `planning` and endpoint `/intake`

### Requirement: A condition gates the actions (REQ-BQAR-004)

A FEEL condition SHALL compile to an `openregister.filter` node holding the
JSONLogic translation of the expression, and an expression the translator cannot
express SHALL be refused at compile with the part named. A rule-set condition
SHALL compile to an `openregister.decision-table` node and a filter on its
result, so the actions run only when the rule set says so.

#### Scenario: Only large claims start the step

@e2e exclude covered by tests/Unit/Service/Automation/AutomationFlowBuilderTest.php::testAFeelConditionGatesTheSteps (phpunit)

- **GIVEN** a manual automation with condition `bedrag > 1000` and a record step
- **WHEN** an app user runs it on a claim of 500
- **THEN** the run stops at the filter and no record is written

### Requirement: A step decides with a rule set (REQ-BQAR-005)

The composer SHALL offer "Decide with a rule set": a decision table rule set, an
input mapping from record fields to its columns, and an output field. It SHALL
compile to `openregister.decision-table` with the table translated as the rules
engine translates it, and `openregister.object-write` of the result onto the
record. A condition-action rule set SHALL be refused. Activating a new version
of a referenced rule set SHALL recompile the automations that copy it.

#### Scenario: The fee category is decided on creation

- **GIVEN** an active decision table `leges-categorie` with inputs `oppervlakte` and `type`
- **WHEN** a maker adds "Decide with a rule set" on `aanvraag` created, mapping both fields and writing to `categorie`, and an app user creates an `aanvraag`
- **THEN** the record's `categorie` holds the table's decision

#### Scenario: A new rule version reaches the flow

- **GIVEN** an automation that copies `leges-categorie` version 1.0.0
- **WHEN** an administrator activates version 1.0.1
- **THEN** the automation recompiles and its provenance names version 1.0.1

@e2e exclude covered by tests/Unit/Service/RuleSetVersioningServiceTest.php::testPromotionRecompilesTheAutomationsThatUseTheRuleSet (phpunit)

### Requirement: App users run manual automations from a record (REQ-BQAR-006)

A built app SHALL offer a runtime action on detail pages that lists the app's
enabled manual automations for the record's schema. `POST
/api/automations/{uuid}/run` SHALL refuse a caller without a use role on the
app, a caller who cannot read the record, and an automation that is not manual
and enabled.

#### Scenario: A clerk runs an automation on one record

- **GIVEN** an app user with the use role on app `permits` viewing `vergunning` 42
- **WHEN** they open the actions menu and choose "Send to inspection"
- **THEN** the automation's flow starts for record 42 and the menu confirms it started

@e2e exclude covered by tests/Unit/Controller/AutomationsControllerManualRunTest.php::testAUserOfTheAppStartsTheFlowOnTheRecord (phpunit)

#### Scenario: A user of another app cannot run it

- **GIVEN** a signed-in colleague without a role on app `permits`
- **WHEN** they call `POST /api/automations/{uuid}/run` for that app's automation
- **THEN** the route answers 403 and no flow run starts

@e2e exclude covered by tests/Unit/Controller/AutomationsControllerManualRunTest.php::testACallerWithoutARoleIsForbidden (phpunit)

### Requirement: Stuck automations are moved or disabled with a reason (REQ-BQAR-007)

A repair step SHALL remove the `related-object-upsert` and `webhook-dispatch`
lifecycle records and the manual-trigger rule sets that earlier compiles wrote,
recompile each affected automation to a flow, and disable any it cannot compile
with the reason recorded and shown on the automations page.

#### Scenario: A transition webhook is disabled and says why

@e2e exclude covered by tests/Unit/Repair/MoveStuckAutomationsToFlowsTest.php::testMovesDisablesAndLeavesAlone (phpunit) and tests/components/AutomationsPage.spec.js > 'REQ-BQAR-007: a disabled automation says why it was disabled' (vitest)

- **GIVEN** an automation compiled before this change with a lifecycle transition trigger and a webhook step
- **WHEN** the app upgrades
- **THEN** its lifecycle record is gone, the automation is disabled, and the automations page says "Record and webhook steps cannot run on a lifecycle transition yet."

### Requirement: The app leads to its business rules (REQ-BQAR-008)

The actions menu of the app detail page SHALL offer "Business rules" next to
"Automations", opening the business rules page with the app preselected, and
that page SHALL list the rule sets owned by the app and the global ones.

#### Scenario: A maker finds the app's rule sets

@e2e exclude covered by tests/components/ApplicationDetailActionsAutomations.spec.js > 'opens the business rules page with this app preselected' and tests/components/RuleSetsPage.spec.js > 'lists the rule sets the app owns and the global ones' (vitest)

- **GIVEN** a maker on the detail page of app `permits`
- **WHEN** they choose "Business rules" in the actions menu
- **THEN** the business rules page lists the rule sets owned by `permits` and the global rule sets

### Requirement: Every run of an automation that buildiq dispatches is recorded (REQ-BQRL-001)

The system SHALL write one `automation-run` record per run of one automation on
one subject at every point where buildiq dispatches an automation: the `manual`
trigger evaluated by `RuleEngineService`, `AutomationApprovalTriggerListener`,
`ApprovalOutcomeListener` and `DocumentGenerationListener`. The record MUST
carry the automation uuid, the version uuid, the compiled hash, the trigger,
the subject, the start time, the duration, the outcome (`succeeded`, `failed`,
`skipped`, `waiting`), a reason for `failed` and `skipped`, and one step per
action with its own outcome and message. The record MUST NOT carry the input
payload. A failure to write the record SHALL be logged at error level and MUST
NOT abort the automation.

@e2e tests/e2e/automation-runs.spec.ts

#### Scenario: A manual run with a failing action is recorded with the failure

- **GIVEN** an automation "Nieuw ticket melden" with the `manual` trigger and two actions
- **WHEN** a maker runs it on ticket T-1 and the second action fails with "Webhook answered 500"
- **THEN** one `automation-run` record exists for that automation and subject T-1
- **AND** its outcome is `failed`
- **AND** its first step has outcome `succeeded` and its second step has outcome `failed` with message "Webhook answered 500"

#### Scenario: A false condition is a skipped run with its reason

- **GIVEN** an automation with the condition `prioriteit = "hoog"`
- **WHEN** it is triggered on a ticket whose `prioriteit` is "laag"
- **THEN** the run is recorded with outcome `skipped`
- **AND** its reason names the condition that was false

#### Scenario: An approval run waits and is completed by the decision

@e2e exclude covered by tests/Unit/Service/AutomationRunRecorderTest.php::testAWaitingRunIsCompletedByTheDecision (phpunit)

- **GIVEN** an automation "Klacht ter goedkeuring" with an approval action and a document action on approve
- **WHEN** complaint C-2026-0412 takes the transition `indienen`
- **THEN** a run is recorded with outcome `waiting` and the step "approval requested"
- **WHEN** a team lead approves the task
- **THEN** the same run is updated with the decision step and the document step, and its outcome becomes `succeeded`

#### Scenario: A recorder failure does not stop the automation

@e2e exclude covered by tests/Unit/Service/Automation/ManualAutomationRunCoverageTest.php::testARecorderThatCannotWriteDoesNotStopTheRun and tests/Unit/Service/AutomationRunRecorderTest.php::testAFailingWriteDoesNotThrow (phpunit)

- **GIVEN** the `automation-run` schema cannot be written
- **WHEN** an automation runs
- **THEN** its actions still run
- **AND** an error is logged naming the automation

### Requirement: A maker reads the runs of an automation they may edit (REQ-BQRL-002)

The system SHALL expose `GET /api/automations/{uuid}/runs` with the filters
`outcome`, `since`, `until`, `limit` (default 25) and `offset`, newest first,
and a `summary` with `lastRunAt`, `lastOutcome` and `lastError`. The endpoint
MUST apply the same authorization as `GET /api/automations/{uuid}/status`: a
caller who may not edit the automation's application receives the same refusal
the status endpoint gives. The `automation-run` schema MUST NOT be readable by
non-admins through OpenRegister's object API.

@e2e tests/e2e/automation-runs.spec.ts

#### Scenario: An editor reads the runs

- **GIVEN** a user who is an editor of the application Pipelinq
- **WHEN** they request the runs of an automation in that application
- **THEN** they receive its runs, newest first, with the summary

#### Scenario: A user who may not edit the application reads nothing

- **GIVEN** a signed-in user with no role on the application Pipelinq
- **WHEN** they request the runs of one of its automations
- **THEN** the response is the refusal `status` gives for that user
- **AND** no run is returned

@e2e exclude covered by tests/Unit/Controller/AutomationsControllerRunsTest.php::testAUserWithoutARoleReadsNothing (phpunit)

#### Scenario: Filtering on failures

- **WHEN** an editor requests the runs with `outcome=failed`
- **THEN** only runs with outcome `failed` are returned

### Requirement: The Automations page shows the last run and opens the run log (REQ-BQRL-003)

Each automation row on the Automations page SHALL show a last-run line under
its action summary ("Last run 7 Oct 14:02, succeeded", "Last run failed: Webhook
answered 500", or "No run in the last 90 days") and SHALL offer a "Runs" button
between "Test" and "Edit". The button SHALL open a runs dialog in `src/modals/`
with a table of runs (time, trigger, object, outcome, duration), an outcome
filter, and per run the table "Action | Outcome" that the test panel uses. The
object cell SHALL link to the object.

@e2e tests/e2e/automation-runs.spec.ts

#### Scenario: A failed last run is visible on the list

- **GIVEN** the last run of "Nieuw ticket melden" failed with "Webhook answered 500"
- **WHEN** a maker opens the Automations page
- **THEN** that row shows "Last run failed: Webhook answered 500"

#### Scenario: The run detail reads like a test result

@e2e exclude covered by tests/modals/AutomationRunsModal.spec.js > 'lists the runs and expands one into the action and outcome table with its duration' (vitest)

- **WHEN** a maker opens "Runs" on an automation and expands a run
- **THEN** a table with the columns "Action" and "Outcome" lists each action of that run
- **AND** the run's duration shows under the table

#### Scenario: An automation that never ran says so

@e2e exclude covered by tests/modals/AutomationRunsModal.spec.js > 'says there was no run, with no empty table' (vitest)

- **GIVEN** an automation with no run record
- **WHEN** a maker opens its runs dialog
- **THEN** the dialog says "No run in the last 90 days"
- **AND** shows no empty table

### Requirement: A step that OpenRegister executes is labelled, never invented (REQ-BQRL-004)

For an action that compiles to an artifact OpenRegister or integriq executes
without buildiq (a notification, a typed lifecycle action, a schedule), the
runs dialog MUST NOT show a success or failure that OpenRegister did not
record. The compiler SHALL give each compiled notification the key
`aut-<automation uuid>-<position>` and each typed lifecycle action the key
`aut-<automation uuid>`, and the runs endpoint SHALL read OpenRegister's
outcome records under that key (`GET /api/automation-outcomes`, under the
caller's own access) and answer each as a run of its own with
`source: openregister`, one step, the outcome (`sent` and `done` as succeeded,
`partial` and `failed` as failed, `skipped` as skipped), the reason, and for a
notification the number of people it reached. An outcome whose key belongs to
another automation MUST NOT be shown. An action OpenRegister keeps no record of
SHALL be listed with the outcome "Runs in OpenRegister. No per-run record
yet." When every action of an automation runs outside buildiq and none leaves
a record, the dialog SHALL say "This automation runs entirely in OpenRegister"
and show no run rows. A schedule action SHALL link to the synchronization log
in integriq.

@e2e tests/e2e/automation-runs.spec.ts

#### Scenario: A notification's runs come from OpenRegister's record

@e2e exclude covered by tests/modals/AutomationRunsModal.spec.js > 'shows what OpenRegister sent for a notification-only automation, with no invented duration or label' (vitest)

- **GIVEN** an automation on object creation whose only action is "Send notification"
- **AND** OpenRegister recorded that notification as sent to 2 people for object `T-7`
- **WHEN** a maker opens its runs dialog
- **THEN** a run row for `T-7` shows the outcome "succeeded" and no duration
- **AND** its detail lists the step "send-notification" as "succeeded: Sent to 2 people"
- **AND** the last-run line on the Automations page counts that run

#### Scenario: An automation with no record anywhere does not fake a log

@e2e exclude covered by tests/modals/AutomationRunsModal.spec.js > 'says an automation with no record anywhere runs entirely in OpenRegister and reads nothing' (vitest)

- **GIVEN** an automation on object creation whose only action is a webhook
- **WHEN** a maker opens its runs dialog
- **THEN** the dialog says "This automation runs entirely in OpenRegister"
- **AND** no run row is shown

#### Scenario: Another automation's outcomes are not shown

@e2e exclude covered by tests/Unit/Service/AutomationOutcomeKeysTest.php::testOnlyTheAutomationsOwnKeysMatch (phpunit)

- **GIVEN** two automations whose uuids start with the same characters
- **WHEN** a maker opens the runs of one of them
- **THEN** no outcome recorded under the other automation's key is shown

#### Scenario: A mixed automation labels the OpenRegister step

@e2e exclude covered by tests/utils/automationRuns.spec.js > 'labels the OpenRegister steps of a mixed automation, never with a success' (vitest)

- **GIVEN** an approval automation that also calls a webhook OpenRegister executes
- **WHEN** a maker expands a run
- **THEN** the webhook step shows "Runs in OpenRegister. No per-run record yet."

### Requirement: Old runs are pruned and the last run stays (REQ-BQRL-005)

A daily background job SHALL delete `automation-run` records older than 90
days. The summary of REQ-BQRL-002 MUST be computed from the newest remaining
record. Run records MUST NOT be copied when an application version is branched,
and MUST stay when their automation is deleted, until the prune job removes them.

@e2e exclude a 90-day retention cannot be driven in a browser run; covered by PHPUnit on AutomationRunPruneJob with a fixed clock

#### Scenario: A run older than 90 days is removed

- **GIVEN** a run record started 91 days ago and one started yesterday
- **WHEN** the prune job runs
- **THEN** the old record is deleted and the one from yesterday stays

#### Scenario: Deleting an automation keeps its runs

- **WHEN** a maker deletes an automation that ran yesterday
- **THEN** its run record from yesterday still exists

### Requirement: Changing a published flow leaves running flows on their version (REQ-BQCV-018)

A flow bound to an app SHALL NOT be edited in place once published. Editing it SHALL create a draft version, and publishing that draft SHALL make it the version new runs start on, while every run already started SHALL keep running on the version it started with until it ends.

#### Scenario: A changed flow does not move a running case

@e2e exclude covered by tests/vitest/flowVersionKeepsRunningCases.spec.js > 'A changed flow does not move a running case: draft, change, publish make version 4 the one new runs start on' (vitest)

- **GIVEN** a published flow at version 3 with one run in progress
- **WHEN** a maker opens the flow from the automations page, creates a draft, changes a step and publishes it
- **THEN** the flow's current version is 4 and a new run starts on version 4
- **AND** the run that was in progress continues on version 3

#### Scenario: A published flow is not edited in place

@e2e exclude covered by tests/vitest/flowVersionKeepsRunningCases.spec.js > 'A published flow is not edited in place: the edit is refused and a draft version is offered' (vitest)

- **GIVEN** a published flow
- **WHEN** a maker opens it in the flow editor
- **THEN** the editor refuses direct edits and offers to create a draft version

### Requirement: A status change starts an automation (REQ-BQCV-028)

An automation whose trigger is a lifecycle transition SHALL run when a record of the bound schema moves through that transition, and only then. Its condition SHALL be evaluated against the record after the transition, and its actions SHALL run when the condition holds.

#### Scenario: A record moves to the status the automation listens for

@e2e exclude covered by tests/Unit/Service/AutomationCompilerServiceTest.php::testAStatusChangeAutomationListensToItsTransitionOnly (phpunit)

- **GIVEN** an automation on the schema `request` with the trigger "transition submitted to in review" and the action "send a notification to the group reviewers"
- **WHEN** a request moves from submitted to in review
- **THEN** the automation runs once and the reviewers get the notification

#### Scenario: Another transition does not start it

@e2e exclude covered by tests/Unit/Service/AutomationCompilerServiceTest.php::testAStatusChangeAutomationListensToItsTransitionOnly (phpunit)

- **WHEN** a request moves from in review to closed
- **THEN** the automation does not run

### Requirement: A notification step in a flow is written in the node's own keys (REQ-BQNF-001)

When an automation compiles to an OpenRegister flow, each `send-notification` action MUST become an `openregister.send-notification` step whose config holds only `recipients`, `title` and `message`. The subject (a `{nl,en}` map, English first, or a plain string) MUST be the title, and also the message when the action names none. Recipients MUST be user or group ids or `{{ field }}` placeholders; a `{kind: user|group, id}` record MUST become its id. A step that names nobody a flow can reach, such as only an `object-acl` record, MUST be refused at compile time with a plain reason.

#### Scenario: A manual automation tells a group

- **GIVEN** a manual automation with a notification to group `beheerders` and subject `{nl: "Vergunning binnen", en: "Permit received"}`
- **WHEN** it compiles
- **THEN** the flow step config is `{recipients: ["beheerders"], title: "Permit received", message: "Permit received"}`
- **AND** OpenRegister's publish gate accepts it

#### Scenario: The access list cannot be reached from a flow

- **GIVEN** a manual automation whose notification goes to `{kind: object-acl, permission: manage}` only
- **WHEN** it compiles
- **THEN** compiling is refused with a reason that names users or groups
- **AND** no flow is published

### Requirement: A record step in a flow writes at least one field (REQ-BQNF-002)

A `object-op` action compiled into an OpenRegister flow MUST map at least one value onto a field (`fieldMapping`). A step with an empty mapping MUST be refused at compile time with a plain reason, because OpenRegister's object-write node refuses a write with nothing to write and the flow could never publish.

#### Scenario: A create step without a mapping

- **GIVEN** a manual automation with a create step on schema `inspectie` and an empty `fieldMapping`
- **WHEN** it compiles
- **THEN** compiling is refused with a reason that asks for a field to write

### Requirement: The composer lets a maker pick users and groups to tell (REQ-BQNF-003)

The automation composer MUST offer, for each `send-notification` step, one recipient picker holding "People who can manage the record" (`{kind: object-acl, permission: manage}`), every Nextcloud group (`{kind: group, id}`) and the users Nextcloud's own autocomplete finds for what the maker types (`{kind: user, id}`). A recipient stored as a bare id MUST round-trip unchanged. A step with no recipient MUST NOT be savable. When the automation compiles to a flow (a manual or inbound trigger, or a record, webhook, rule-decision, AI or run-automation step beside it), a step whose only recipient is the access list MUST NOT be savable, with a reason that asks for users or groups, the same step the compiler refuses (REQ-BQNF-001).

#### Scenario: A maker picks a group and a user for a manual automation

- **GIVEN** a manual automation with a notification step that still holds the default access list
- **WHEN** the maker opens the composer
- **THEN** saving is refused with a reason that asks for users or groups
- **WHEN** the maker searches "fen" and picks group `beheerders` and user `fenna`
- **THEN** the step stores `[{kind: group, id: beheerders}, {kind: user, id: fenna}]`
- **AND** the composer allows saving

#### Scenario: A record trigger keeps the access list

- **GIVEN** an automation on `object-created` whose only step is a notification to the access list
- **WHEN** the maker opens the composer
- **THEN** saving is allowed, because the schema dialect resolves the access list
