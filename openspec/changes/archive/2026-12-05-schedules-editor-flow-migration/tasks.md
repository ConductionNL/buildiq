## 1. Audit — classic-dialect call sites (do now)

- [x] 1.1 Confirm the exact `schedules-editor` call sites reading/writing the classic OpenConnector dialect (re-grepped 2026-08-16, files may move — re-verify before starting section 3):
  - `src/dialogs/ScheduleEditDialog.vue:449` — `fetchSynchronizations()`, `GET /apps/openregister/api/objects/openconnector/synchronization`
  - `src/dialogs/ScheduleEditDialog.vue:272,297` — writes `action: "openconnector:synchronization"`
  - `src/components/SchedulesSection.vue:174` — branches display on `schedule.action === 'openconnector:synchronization'`
  - `src/services/manifestValidation/schedules.js:24,115` — `SCHEDULE_ACTIONS = ['openconnector:synchronization']`, requires `arguments.synchronizationId`
- [x] 1.2 Decide (with whoever owns Automations) whether `src/dialogs/AutomationEditDialog.vue` (own, independent `fetchSynchronizations()` at line 929, same endpoint) is folded into this change's scope or tracked as a separate migration — it is NOT part of `schedules-editor` and is not assumed in-scope here.
  > Decided 24 Nov: in scope. `AutomationEditDialog.vue` no longer fetches synchronizations itself, but its `run-synchronization` action (picker at line ~284) compiles in `AutomationCompilerService::compileSchedulesBackend()` into a `manifest.schedules[]` entry with the same `openconnector:synchronization` action and `arguments.synchronizationId`. Both writers produce the one shape section 4 replaces, so migrating one without the other would leave a second writer of the retired dialect. Section 4 therefore covers the dialog's picker and the compiler's emitted literal as well.
- [x] 1.3 Re-run the grep for `openconnector/synchronization` and `openconnector:synchronization` across `src/` immediately before starting section 3 work — this app moves fast and file locations/line numbers above will drift.
  > Done 5 Dec 2026 (buildiq lane): call sites unchanged from 1.1/1.2 apart from the picker loader, now `src/services/connectorSynchronizations.js` (register resolved as integriq/openconnector), and the compiler literal in `AutomationCompilerService::compileSchedulesBackend()`.

## 2. Define the Flow-native target shape (research now, cannot finalize until section 4 unblocks)

- [x] 2.1 Once OpenRegister's `flow-sync-decomposition` design solidifies, confirm what a "list the Flows a schedule can target" endpoint looks like — likely `GET /apps/openregister/api/objects/<register>/flow` (or a dedicated flow-listing route); today no such stable, addressable "flow that replaces a synchronization" exists to query.
  > Decided 5 Dec: `GET /apps/openregister/api/flows` (FlowController::index, `results[]` with uuid + name), already read by `creationFlows.js`. The flow that replaced a synchronization is an ordinary flow since flow-sync-decomposition shipped in integriq flow-native-synchronization (archived, openregister#12228), so listing flows is enough.
- [x] 2.2 Decide the manifest-shape equivalent of `action: "openconnector:synchronization"` + `arguments.synchronizationId` — candidate: `action: "openregister:flow"` + `arguments.flowId`, but naming should follow whatever vocabulary hydra `adr-092-openconnector-dialect-retirement` settles on fleet-wide, not be invented locally.
  > Decided 5 Dec: `action: "openregister:flow"` + `arguments.flowId` (the flow uuid). ADR-092 (merged in hydra) names OpenRegister Flow as the one target and settles no other literal; `flowId` is the config key of the node it compiles to (`openregister.sub-flow`, SubFlowNode reads `flowId`). OpenRegister maps it in `ScheduleActionNodes` (openregister PR, same change).
- [x] 2.3 Answer the paradigm question before writing UI tasks: does scheduling stay "pick one thing to run" (same `NcSelect` + picker shape, only the data source and action literal change — i.e. `AutomationEditDialog.vue` and `ScheduleEditDialog.vue` need NOT change structurally), or does a Flow target expose parameters/inputs that a classic Synchronization never had (in which case the dialog needs a new input-mapping sub-UI, not just a swapped picker)? This determines whether section 4 is a small diff or a redesign.
  > Decided 5 Dec: "pick one thing to run". A sub-flow step takes a flow id; inputs are the flow's own business. Both dialogs keep their picker shape; only the data source and the literal change.
- [x] 2.4 If 1.2 concluded `AutomationEditDialog.vue` is in-scope, decide whether its `fetchSynchronizations()` and `ScheduleEditDialog.vue`'s copy should be deduplicated into one shared composable/service at migration time (both are currently independent copies of the same call).
  > Decided 24 Nov: yes. At migration time the flow-target list goes into one service (next to `src/services/creationFlows.js`, which already reads `/apps/openregister/api/flows`) used by both dialogs, and the action literal and argument key live in one constant shared by `schedules.js`, `SchedulesSection.vue` and the compiler's PHP counterpart, so the next rename touches one place per language.
- [x] 2.5 Confirm with the schedules-editor design (`openspec/changes/schedules-editor/design.md`) whether the `arguments` bag's shape assumptions (single scalar id) hold for a Flow target, or whether validation (`schedules.js`) needs a more general "action-specific argument shape" contract instead of one hard-coded field per action.
  > Decided 5 Dec: one scalar id per action holds. Validation reads the argument key from one map (`SCHEDULE_ACTION_ARGUMENTS` in `src/services/scheduleTargets.js`) with an error code per action (`flow-required`, `synchronization-required`).

## 3. BLOCKED — do not start until both land

- [x] 3.1 **Gate:** OpenRegister `flow-sync-decomposition` ships the decomposed nodes (`openconnector.source-paginate`, `openconnector.change-detect`, `openconnector.contract-resolve`, `openconnector.contract-write`) AND a stable way to list/address "the flow that used to be a synchronization." Check `openregister/openspec/changes/flow-sync-decomposition/tasks.md` exists and has entries checked before treating this as unblocked — as of 2026-08-16 that change has no `tasks.md` at all (implementation not started).
  > Unblocked 5 Dec: openregister flow-sync-decomposition built (integriq#4343 #4344 #4346), verified live against TenderNed and archived (openregister#12223 #12228).
- [x] 3.2 **Gate:** hydra `adr-092-openconnector-dialect-retirement` is merged, giving the fleet a stable ADR number and canonical vocabulary to cite in shipped code/docs (not the abandoned ADR-091 attempt, not an invented placeholder).
  > Unblocked: `openspec/architecture/adr-092-openconnector-dialect-retirement.md` is on hydra's default branch.
- [x] 3.3 Re-confirm the 2026-08-31 policy target is still live once 3.1/3.2 resolve — a decomposition change with no `tasks.md` yet on 2026-08-16 makes that date tight; if it slips, this change's own timeline slips with it and should say so rather than silently miss the date.
  > The 2026-08-31 date slipped; ADR-092 decision 3 keeps `synchronization-run` deprecated-but-present until every consumer moves. So this change keeps the classic action valid (dual-read) and stops offering it for new schedules and automations.

## 4. Implementation (placeholder — do not start; write real tasks only once section 3 is unblocked)

- [x] 4.1 Replace `fetchSynchronizations()` with the Flow-native equivalent decided in 2.1/2.2, in every file identified by section 1 (re-audited per 1.3).
  > Done: ScheduleEditDialog lists flows through `fetchScheduleTargets()`; AutomationEditDialog gains a `run-flow` action with a flow picker (`fetchScheduleFlows()`), compiled by `AutomationCompilerService::scheduleCall()` to `openregister:flow`. The classic synchronization stays offered only where an entry/automation already uses it.
- [x] 4.2 Update `schedules.js` validation to the new action literal + argument shape from 2.2/2.5.
  > Done: `SCHEDULE_ACTIONS` = flow + synchronization, per-action argument check.
- [x] 4.3 Update `SchedulesSection.vue` display branching to the new action literal.
  > Done: SchedulesSection says "Run a flow" with the flow id, or the classic summary.
- [x] 4.4 If 2.4 concluded a shared composable is warranted, extract it before or alongside the `AutomationEditDialog.vue` change.
  > Done: `src/services/scheduleTargets.js` holds the literals, the argument map and the flow loader for both dialogs; OpenRegister `ScheduleActionNodes` is the PHP counterpart.
- [x] 4.5 Data migration for any already-persisted `manifest.schedules[]` entries carrying `action: "openconnector:synchronization"` — needs its own plan (in-place rewrite vs. dual-read fallback) once the target shape is final; not assumed here.
  > Decided: dual-read, no rewrite. Stored `openconnector:synchronization` entries stay valid and keep running (ADR-092 decision 3); editing one can move it to a flow. A rewrite needs a flow per synchronization, which only the owner of the data can choose.
- [x] 4.6 Update Vitest specs (`tests/components/SchedulesSection.spec.js`, `tests/services/schedulesValidation.spec.js`) for the new action/argument shape.
  > Done: schedulesValidation, scheduleTargets (new), SchedulesSection, ScheduleEditDialog, automationMatrix and AutomationEditDialogPickers specs; full vitest 615 files / 5615 tests green.

## Acceptance Criteria (for this planning change only)

- The classic-dialect call sites listed in section 1 are accurate as of the audit date.
- The blocking dependencies (openregister `flow-sync-decomposition`, hydra `adr-092-openconnector-dialect-retirement`) are named precisely, including the ADR-091 numbering collision, so a future reader does not cite a stale number.
- No `.vue`, `.js`, or schema files change as part of this proposal — section 4 stays unstarted placeholders until section 3's gates clear.
