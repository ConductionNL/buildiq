# automation-approval-action

## ADDED Requirements

### Requirement: A maker can hold the change until it is approved (REQ-BQHC-001)

The "Require approval" action SHALL offer a switch "Hold the change until it is
approved" and, when it is on, a list of the trigger schema's properties the
hold guards. They SHALL be stored on the action as `holdChange.enabled` and
`holdChange.properties`. The switch SHALL be disabled, with the reason, when
the trigger is a lifecycle transition or a delete.

@e2e tests/e2e/automation-approval-holds-the-change.spec.ts

#### Scenario: A maker holds a supplier's bank account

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
