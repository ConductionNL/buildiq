# Tasks: automation-approval-holds-the-change

- [ ] **T01**: `holdChange: {enabled, properties}` on the approval action in `lib/Settings/register.d/40-automations.json` (design D1). Verify: register-fragment test that a stored automation without it loads unchanged.
- [ ] **T02**: Compile the hold onto the chain: `gate.change` with `properties` and `on` from the trigger, `onApprove: applyChange`, in the plan and so in the hash (design D2, REQ-BQHC-002). Verify: PHPUnit in `tests/Unit/Service/AutomationCompilerServiceTest.php` for a created and an updated trigger, and drift when a field is added.
- [ ] **T03**: Refuse a hold on a transition or delete trigger, without fields, with an unknown field, with `onApprove`/`onReject` lists, or beside an OpenRegister without change gates (design D3, REQ-BQHC-003). Verify: PHPUnit, one case per refusal.
- [ ] **T04**: The switch and the field picker in `src/dialogs/AutomationEditDialog.vue`, stored through `src/dialogs/automationPersistedActions.js` (design D4, REQ-BQHC-001). Verify: Vitest for the stored shape and the disabled switch on a transition trigger.
- [ ] **T05**: Strings in `l10n` (en, nl, and the other locales per the l10n rules): "Hold the change until it is approved", "Fields the hold guards", the refusal messages.
- [ ] **T06**: `tests/e2e/automation-approval-holds-the-change.spec.ts`: a maker holds `iban` on updates; a colleague changes it and the record still shows the old value; a second user approves in "My approvals" and the new value is on the record. Live on Nextcloud with OpenRegister main.
- [ ] **T07**: Set `acc-four-eyes-data-change` and `logic-approval-before-save` to `built` once T02, T04 and T06 are merged.
