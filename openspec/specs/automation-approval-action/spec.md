# automation-approval-action Specification

**OpenSpec changes**: [automation-approval-steps](../../changes/archive/2026-07-23-automation-approval-steps/) _(archived 2026-07-23)_, [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

**Status**: done

## Purpose

The `approval` automation action kind: assignee is an NC group (group-only in
v1 — OR's `ApprovalStep.role` has no per-user primitive), compiled to an OR
`ApprovalChain` instantiation bound to the trigger object, on-approve/
on-reject follow-up compilation via typed listeners on OR's approval events,
and the "My approvals" runtime widget that lists and decides the viewer's
pending steps by calling OpenRegister's approval-steps REST surface directly
(ADR-022 consume-not-rebuild — Buildiq never implements an approval
engine).

## Requirements

### Requirement: My Approvals runtime widget lists pending steps for the viewer's groups

The system SHALL provide a `MyApprovalsWidget` page-widget type, placeable on
any built-app page, that calls OpenRegister's `GET /api/approval-steps` and
filters the result client-side to steps whose `role` is present in the
current viewer's NC groups (supplied via `IInitialState`, never a DOM
attribute read). The widget SHALL offer approve/reject actions that call
OpenRegister's `POST /api/approval-steps/{id}/approve` and
`/api/approval-steps/{id}/reject` directly — Buildiq SHALL NOT expose an
intermediate pass-through controller for these calls.

#### Scenario: Widget shows only steps the viewer's groups can act on

@e2e exclude covered by tests/components/MyApprovalsWidget.spec.js > 'asks the task API for open tasks with its own parameters, not status' and 'lists the open tasks OpenRegister returns for the viewer, by title' (vitest): the widget asks OpenRegister's flow-tasks API for the pooled and the assigned scope and shows what comes back, filtering nothing itself, so it lists only what OpenRegister scopes to the viewer's user and groups. Spec drift in the wording: the rows are tasks of the flow-tasks API with `candidateGroups`, not `ApprovalStep`s with a `role`

- **WHEN** a viewer in NC group `permit-reviewers` opens a page carrying the
  `MyApprovalsWidget`
- **THEN** the widget lists pending `ApprovalStep`s whose `role` is
  `permit-reviewers`
- **AND** does not list pending steps assigned to other groups

#### Scenario: Approve action calls OpenRegister directly

@e2e exclude covered by tests/components/MyApprovalsWidget.spec.js > 'approve completes the task with an approving outcome' (vitest): Approve posts to OpenRegister's `/api/flow-tasks/{id}/complete` with outcome `approved` and no buildiq controller is called. Spec drift in the wording: the verb is the task lifecycle's `complete`, not `POST /api/approval-steps/{id}/approve`, which OpenRegister removed

- **WHEN** a viewer clicks Approve on a listed step
- **THEN** the frontend calls OpenRegister's
  `POST /api/approval-steps/{id}/approve` directly
- **AND** no Buildiq controller method mediates the call

#### Scenario: Empty state when no steps are assigned

@e2e exclude covered by tests/components/MyApprovalsWidget.spec.js > 'renders an empty state when no task is waiting for the viewer' (vitest)

- **WHEN** the viewer's groups match no pending `ApprovalStep`
- **THEN** the widget renders an empty state and no approve/reject controls

### Requirement: Buildiq introduces no new approval authorization logic

All approval authorization (role/group membership, separation-of-duties) SHALL be enforced exclusively by OpenRegister's `ApprovalService`. Buildiq
SHALL NOT duplicate, pre-check, or bypass that authorization in the widget,
the compiler, or any listener — an approve/reject call that OR's own checks
would reject SHALL be rejected by OR, not filtered out silently beforehand in
a way that could mask a bug.

#### Scenario: Non-member approve attempt is rejected by OpenRegister, not masked

@e2e exclude not a buildiq behaviour: the rejection is OpenRegister's, and buildiq's side is the absence of a check. `decide()` in src/components/runtime/MyApprovalsWidget.vue claims and completes the task and, on any failure, shows 'Could not approve this step.'; it asks nobody's group membership itself, so no buildiq test can hold a 403 that OpenRegister answers

- **WHEN** a viewer who is not a member of a step's assigned group somehow
  triggers an approve call for that step
- **THEN** OpenRegister's `verifyRole` check rejects the call with `403`
- **AND** Buildiq performs no separate authorization check that would
  produce a different outcome

### Requirement: A maker names the fields an approver fills in (REQ-BQTF-001)

The "Require approval" action in the automation editor SHALL offer an optional
ordered list "Fields the approver fills in", chosen from the properties of the
trigger's schema, each with a "Required" switch. The list SHALL be stored on
the action as `form.fields[]` with `field` and `required`. Saving MUST be
refused, naming the field, when a chosen field is not in the schema, is
`readOnly`, is hidden, or is a relation or array field. An empty list SHALL
leave the approval exactly as it is without a form.

@e2e tests/e2e/automation-approval-form.spec.ts

#### Scenario: A maker asks the approver for two fields

@e2e tests/e2e/automation-approval-form.spec.ts

- **GIVEN** an automation "Klacht ter goedkeuring" on schema `klacht` with a "Require approval" action
- **WHEN** the maker adds `bedrag` (required) and `motivering` (not required) to "Fields the approver fills in" and saves
- **THEN** the action stores `form.fields` as `bedrag` required and `motivering` not required, in that order

#### Scenario: A read-only field is refused at save

@e2e exclude covered by tests/Unit/Service/Automation/ApprovalFormDeclarationTest.php::testAReadOnlyFieldIsRefusedByName (phpunit)

- **GIVEN** the property `zaaknummer` of `klacht` is `readOnly`
- **WHEN** the maker adds `zaaknummer` to the list and saves
- **THEN** the save is refused with a message naming `zaaknummer`

### Requirement: The form is compiled into the approval chain, or refused (REQ-BQTF-002)

The compiler SHALL write a non-empty field list as
`form: {kind: "fields", fields: [...]}` on the approval chain position it
compiles, and the compiled hash MUST include it. While OpenRegister does not
carry a chain position's form into the tasks it opens, the compiler MUST refuse
a non-empty field list with the message "Approval forms need OpenRegister to
carry a form into the task" and MUST NOT compile the approval without it.

@e2e exclude depends on an OpenRegister capability that is not on development yet; covered by PHPUnit on AutomationCompilerService for both the refusal and the compiled chain

#### Scenario: The chain carries the form

@e2e exclude covered by tests/Unit/Service/Automation/ApprovalFormDeclarationTest.php::testTheChainFormKeepsTheDeclaredOrder (phpunit): the chain position's form is kind `fields` with both fields in the declared order

- **GIVEN** OpenRegister accepts a form on a chain position
- **WHEN** the automation with `bedrag` and `motivering` compiles
- **THEN** the chain position carries `form.kind` "fields" and both fields in order

#### Scenario: Without OpenRegister support the form is refused, not dropped

@e2e exclude covered by tests/Unit/Service/Automation/ApprovalFormDeclarationTest.php::testAValidFormIsRefusedWhenOpenRegisterCannotCarryIt (phpunit)

- **GIVEN** OpenRegister does not accept a form on a chain position
- **WHEN** the maker saves an approval with one field in the list
- **THEN** the save is refused with "Approval forms need OpenRegister to carry a form into the task"

#### Scenario: Changing the fields shows as drift

@e2e exclude covered in part by tests/Unit/Service/Automation/LiveApprovalFormDriftTest.php::testARemovedFieldReadsBackAsADifferentForm (phpunit): the live chain's form is read back in the compiled shape, so a removed field differs from the compiled form; the badge on the Automations page is not run here

- **GIVEN** a compiled automation with a form
- **WHEN** someone removes `motivering` from the chain position outside buildiq
- **THEN** the Automations page shows the drift badge for that automation

### Requirement: An approver fills in the form before approving (REQ-BQTF-003)

In the "My approvals" widget, a task whose form state is `ready` SHALL show
"{n} fields to fill in" on its row, and "Approve" SHALL open the nextcloud-vue
task form component with that task's form. Confirming SHALL complete the task
with `outcome` "approved" and the typed values as `data`. A task whose form is
`broken` or `unresolvable` SHALL show OpenRegister's reason on its row and
MUST disable "Approve". "Reject" MUST NOT send `data`. A task without a form
SHALL complete on "Approve" as it does today. buildiq MUST NOT validate the
values itself.

@e2e tests/e2e/automation-approval-form.spec.ts

#### Scenario: Approving with a form writes the values

@e2e tests/e2e/automation-approval-form.spec.ts
- **GIVEN** an open approval task for complaint C-2026-0412 asking for `bedrag` (required) and `motivering`
- **WHEN** a team lead clicks "Approve", fills in `bedrag` 450 and confirms
- **THEN** the task completes with outcome `approved`
- **AND** complaint C-2026-0412 has `bedrag` 450

#### Scenario: A missing required field keeps the dialog open

@e2e tests/e2e/automation-approval-form.spec.ts
- **WHEN** the team lead confirms without filling in `bedrag`
- **THEN** the dialog stays open with `motivering` still filled in
- **AND** `bedrag` is marked as required
- **AND** the task is still open

#### Scenario: A broken form cannot be approved

@e2e exclude covered by tests/components/runtime/MyApprovalsWidget.spec.js > 'shows each form state on its row, and offers Approve only without a form or with a ready one' (vitest)

- **GIVEN** the schema `klacht` dropped `bedrag` after the task was opened
- **WHEN** the team lead opens "My approvals"
- **THEN** the row shows the reason that `bedrag` no longer exists
- **AND** "Approve" is disabled

#### Scenario: An approval without a form is unchanged

@e2e exclude covered by tests/components/runtime/MyApprovalsWidget.spec.js > 'approves a row without a form directly, and rejects a row with a form without data' (vitest)

- **GIVEN** an approval task with no form
- **WHEN** the team lead clicks "Approve"
- **THEN** the task completes at once with outcome `approved`

### Requirement: An approval step holds the run until it is approved (REQ-BQCV-029)

An approval action in an automation SHALL stop the run at that step and put a pending approval in front of the named person or group. The run SHALL continue with the on-approve actions when one of them approves, and with the on-reject actions when one of them rejects. Nothing after the approval step SHALL run while the approval is pending.

#### Scenario: The run waits for the group and continues on approval

@e2e exclude covered in part by tests/Unit/Listener/ApprovalOutcomeListenerTest.php::testApprovedDispatchesOnApproveFollowUps (phpunit): when the approval task completes with outcome approved, the on-approve follow-up actions are dispatched and the on-reject ones are not. The wait half (the request unchanged while the task is open, the managers seeing it) is OpenRegister's flow engine pausing the chain at the task, not buildiq code

- **GIVEN** an automation on `request` whose actions are "ask the group managers for approval", then on approve "set status to approved"
- **WHEN** a request triggers the automation
- **THEN** the managers see a pending approval and the request's status is not changed yet
- **WHEN** a manager approves
- **THEN** the request's status is set to approved

#### Scenario: A rejection takes the other path

@e2e exclude covered by tests/Unit/Listener/ApprovalOutcomeListenerTest.php::testRejectedDispatchesOnRejectFollowUps (phpunit)

- **WHEN** a manager rejects the pending approval
- **THEN** the on-reject actions run and the on-approve actions do not

### Requirement: A maker can hold the change until it is approved (REQ-BQHC-001)

The "Require approval" action SHALL offer a switch "Hold the change until it is
approved" and, when it is on, a list of the trigger schema's properties the
hold guards. They SHALL be stored on the action as `holdChange.enabled` and
`holdChange.properties`. The switch SHALL be disabled, with the reason, when
the trigger is a lifecycle transition or a delete.

@e2e tests/e2e/automation-approval-holds-the-change.spec.ts

#### Scenario: A maker holds a supplier's bank account

@e2e exclude covered by tests/dialogs/approvalHold.spec.js > 'stores the hold on the approval action while it is on' and tests/dialogs/approvalHold.spec.js > 'turns the hold on and picks the fields' (vitest)

- **GIVEN** an automation "Bankrekening wijzigen" on schema `leverancier` with the trigger "record updated" and a "Require approval" action for group `financieel-beheer`
- **WHEN** the maker turns on "Hold the change until it is approved", picks `iban` and saves
- **THEN** the action stores `holdChange` as enabled with the properties `iban`

### Requirement: The hold compiles to an OpenRegister change gate (REQ-BQHC-002)

For an approval action with a hold, the compiler SHALL write the approval chain
with `gate.change.properties` set to the held fields, `gate.change.on` set to
`create` for a "record created" trigger and `update` for a "record updated"
trigger, and `onApprove: applyChange`. The hold MUST be part of the compiled
hash. An approval action without a hold SHALL compile exactly as before.

@e2e tests/e2e/automation-approval-holds-the-change.spec.ts

#### Scenario: A changed bank account waits for the second person

@e2e tests/e2e/automation-approval-holds-the-change.spec.ts
- **GIVEN** the automation above is compiled and enabled
- **WHEN** a colleague changes `iban` on a supplier
- **THEN** the supplier still shows the old `iban` and "My approvals" shows the change to `financieel-beheer`
- **AND** after a member of `financieel-beheer` other than the colleague approves, the supplier shows the new `iban`

### Requirement: A hold OpenRegister cannot apply is refused (REQ-BQHC-003)

Saving and compiling SHALL be refused, with a message that names the cause, for
a hold on a lifecycle-transition or delete trigger, a hold without fields, a
held field the trigger schema does not have, a hold together with `onApprove`
or `onReject` action lists, and a hold beside an OpenRegister without change
gates.

@e2e exclude refusals at save and compile; covered by PHPUnit on AutomationCompilerService, one case per refusal

#### Scenario: A hold on a transition trigger is refused

- **GIVEN** an automation with the trigger "lifecycle transition" and a "Require approval" action
- **WHEN** the maker saves it with a hold
- **THEN** the save is refused with a message that a transition cannot be held
