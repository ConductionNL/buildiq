---
kind: code
depends_on: [openregister:records-change-held-for-approval]
---

# Proposal: automation-approval-holds-the-change

## Why

**buildiq matrix, rows `acc-four-eyes-data-change` and `logic-approval-before-save`**,
owned by OpenRegister's change `records-change-held-for-approval`, whose task
4.2 asks for this change.

"Require approval" in the automation editor compiles to an OpenRegister
approval chain that starts after the record is written
(`AutomationCompilerService::compileDialectBackend()`, `applyApprovalChain()`).
A changed bank account is live while the approver still has to look at it, and
a rejected new record has already been stored.

OpenRegister can now hold the write itself. An approval chain with a
`gate.change` block (`properties`, `on`, `exempt`) and `onApprove: applyChange`
stores the change as a pending change, answers `202`, starts the chain's task,
refuses the submitter as approver, and applies the change only on approval
(`docs/features/four-eyes-approval-of-sensitive-fields.md` in OpenRegister).
Nothing in buildiq writes that block, so a maker cannot ask for it.

## What changes

- The "Require approval" action gets a switch "Hold the change until it is
  approved" and, when it is on, the fields the hold guards, chosen from the
  trigger schema's properties.
- The compiler writes the chain with `gate.change` and `onApprove:
  applyChange` instead of a chain that runs after the write. The trigger
  decides `on`: "record created" holds a create, "record updated" holds an
  update.
- The editor and the compiler refuse what OpenRegister cannot hold: a hold on
  a lifecycle-transition or a delete trigger, a hold without fields, or a field
  the schema does not have.

## Who benefits

A maker who needs four-eyes on master data (a supplier's bank account, a
salary) without writing a flow. The approver keeps using "My approvals".

## Out of scope

- Exempt groups. OpenRegister supports `exempt`; v1 writes none, so every
  writer is held, the approver group included.
- Several approval steps. One approval action is one chain position, as today.
