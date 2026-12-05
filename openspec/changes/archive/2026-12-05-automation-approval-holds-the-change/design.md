# Design: automation-approval-holds-the-change

## D1: the stored action

The approval action in `lib/Settings/register.d/40-automations.json` gains
`holdChange: {enabled: boolean, properties: string[]}`. Absent or
`enabled: false` keeps today's behaviour, so every stored automation compiles
as before and its compiled hash does not move.

## D2: what the compiler writes

`compileDialectBackend()` copies `holdChange` onto `$plan['approvalChain']`.
`upsertApprovalChain()` then writes, for a hold:

```json
"aut-<slug>": {
  "approvers": [{ "role": "<assigneeGroup>" }],
  "gate": { "change": { "properties": ["iban", "bic"], "on": ["update"] } },
  "onApprove": "applyChange",
  "enabled": true
}
```

`on` follows the trigger: `object-created` gives `["create"]`,
`object-updated` gives `["update"]`. The hold is part of the plan, so it is in
the compiled hash and a changed field list shows as drift.

## D3: what is refused

At save and at compile, each with a message that names the cause:

- a hold on a `lifecycle-transition` trigger (OpenRegister refuses a chain that
  gates both a transition and a change) or an `object-deleted` trigger;
- a hold with no fields, or a field not in the trigger schema;
- a hold together with `onApprove` or `onReject` action lists. The chain's
  `onApprove` is `applyChange`; running other actions after it is a later
  change.
- an OpenRegister without the change gate (no `Listener\ChangeGateListener`):
  "Holding a change needs OpenRegister with change gates".

## D4: the editor

Under the assignee group, an `NcCheckboxRadioSwitch` "Hold the change until it
is approved" and, when on, an `NcSelect` (multiple) "Fields the hold guards"
over the trigger schema's properties. The switch is disabled with the reason
on a trigger that cannot hold. Dutch: "Houd de wijziging vast tot ze is
goedgekeurd", "Velden die worden vastgehouden".
