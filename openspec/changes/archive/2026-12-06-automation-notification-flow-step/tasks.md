# Tasks

## 1. Build

- [x] 1.1 `AutomationFlowBuilder::notificationConfig` writes `recipients`, `title`, `message` (subject as title, and as message when none), drops `channels`
- [x] 1.2 Recipients: strings pass, `{kind: user|group, id}` records become ids, nothing reachable refuses at compile time
- [x] 1.3 Unit tests: the node dialect, a Dutch-only subject and an explicit message, the access-list refusal; compile golden re-recorded (only the 20 manual-trigger notification cases change)
- [x] 1.4 A record step with no field to write refuses at compile time (OpenRegister's object-write refuses it at publish); the inbound-trigger test fixture wrote `mapping` instead of the editor's `fieldMapping` and is corrected

## 2. Test

- [x] 2.1 Live on NC34 + PG16: a manual automation with a group recipient compiles, publishes and notifies
  - Done 6 Dec 2026 (pipelinq overflow): NC 34 + PostgreSQL 16 (php -S), OpenRegister main 3b245e37, buildiq development 09b5b76, `occ buildiq:seed-hello-world-fixture`. A manual automation on `hello-message` with one notification action (recipients `[{kind: group, id: beheerders}]`, subject `{nl, en}`) created through `POST /api/automations` (201); compile 200 and enable 200 (was a 500). OpenRegister's flow holds `openregister.send-notification` with `{"recipients": ["beheerders"], "title": "Message {{ title }} checked", "message": "Message {{ title }} checked"}`. `POST /api/automations/{uuid}/run` on record "Welkom Fenna" answered 202; after `cron.php` the run log reads outcome succeeded, step send-notification succeeded. Fenna (in beheerders) has the notification "Message Welkom Fenna checked"; admin (not in the group) has none.

## 3. Follow-up

- [x] 3.1 Let the editor pick users or groups for a notification (or have OpenRegister's flow node resolve an object's access list), so a flow notification can be authored from the UI
  - Product decision: which of the two; queued as a DECISION on the state branch.
  - Decided 6 Dec 2026 (helper lane, the reversible and narrower option): the editor lets a maker pick users and groups; OpenRegister's flow node is not changed and nobody gains a new way to read an object's access list. The compiler already accepted `{kind: user|group, id}` (1.2).
  - Done (REQ-BQNF-003): `src/dialogs/notificationRecipients.js` (option values, labels, `runsAsFlow` mirroring `AutomationFlowBuilder::wantsFlow`, the refusal) and one multi-select "Tell" on the notification step in `AutomationEditDialog.vue`: the access list, every group from the OCS group list, and users from Nextcloud's `/core/autocomplete/get` (users only, no admin-only user list). A bare id string round-trips unchanged. An empty step, and an access-list-only step in an automation that runs as a flow, cannot be saved and say why. Tests: `tests/dialogs/notificationRecipients.spec.js` (5), `AutomationEditDialogPickers.spec.js` (the picker end to end), the email-trigger test now names a group. Vitest: the same 27 failures in 9 files as on development 44da985 before and after, none in the touched files; eslint clean on the touched files; `test:l10n`, `test:l10n:parity` (nl), `check:l10n-js` green (6 keys, nl translated; the generator also repaired `en_US.js`, whose `{,` on development was a syntax error).
