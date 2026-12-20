# openbuild-schedules-authoring Specification

## Purpose
Defines the Schedules section of the Buildiq page designer, where an app owner lists, adds, edits and removes the schedules in an application's manifest: a cadence written as an interval or a validated cron expression, an allow-listed action with its synchronization argument, an enabled switch and a stable id. Invalid entries are blocked with a message, and edits are saved through the existing ApplicationVersion save, with no endpoint of their own.

## Requirements

### Requirement: Schedules section renders the app's schedules as a list (REQ-OBSA-001)

The system SHALL render a **Schedules** section in the Buildiq page designer
(`SchedulesSection.vue`, mounted in `PageDesignerHost.vue` beside the Theme,
Workflow-attachments and Document-attachments sections) that lists every entry
in the current `manifest.schedules[]` array. The section is a controlled
component: it reads its data from the `:manifest` prop and emits all changes
via `@update:manifest`; it never calls a save API of its own.

**ID:** REQ-OBSA-001

#### Scenario: Existing schedules render as a list

@e2e exclude covered by tests/components/SchedulesSection.spec.js > 'lists existing schedules with id + cadence summary' (vitest)

- **WHEN** the page designer opens an app whose `manifest.schedules` contains
  one or more entries
- **THEN** the Schedules section lists each entry with its id, cadence summary,
  action and enabled state
- **AND** an app whose `manifest.schedules` is absent or empty renders an empty
  Schedules section with an "add" affordance and no error

#### Scenario: Add opens the edit dialog

@e2e exclude covered by tests/components/SchedulesSection.actions.spec.js > 'Add opens the dialog for a new task, and its save appends it' (vitest)

- **WHEN** the developer activates "Add schedule"
- **THEN** the standalone `ScheduleEditDialog` (an `NcModal` in
  `src/dialogs/`) opens with default values (enabled = true, no id yet, cadence
  and action unset)

### Requirement: Cadence preset writes interval or validated cron (REQ-OBSA-002)

The edit dialog SHALL present a **Cadence** `NcSelect` with presets Hourly /
Daily / Weekly / Monthly / Custom. Non-custom presets write an `interval` in
seconds (Hourly = 3600, Daily = 86400, Weekly = 604800, Monthly = 2592000);
"Custom" reveals a 5-field `cron` `NcTextField` with live validation. A saved
entry SHALL carry exactly one of `interval` or `cron`, never both.

**ID:** REQ-OBSA-002

#### Scenario: Selecting a non-custom preset writes interval

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'a non-custom preset writes an interval and no cron' (vitest)

- **WHEN** the developer selects the "Daily" cadence preset and saves the
  entry
- **THEN** the entry written to `manifest.schedules` has `interval: 86400` and
  no `cron` key

#### Scenario: Custom writes a validated cron and clears interval

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'custom cron writes a validated cron and no interval' (vitest)

- **WHEN** the developer selects "Custom" and enters a valid 5-field cron
  (e.g. `0 2 * * *`) and saves
- **THEN** the entry has `cron: "0 2 * * *"` and no `interval` key

#### Scenario: Switching cadence enforces the one-of invariant

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'switching a cron entry to Weekly writes the interval and drops the cron' (vitest)

- **WHEN** the developer changes an entry that had a `cron` back to the
  "Weekly" preset
- **THEN** the written entry has `interval: 604800` and the previous `cron`
  key is removed — the manifest never carries both `interval` and `cron`

### Requirement: Action select and synchronization picker write the action arguments (REQ-OBSA-003)

The edit dialog SHALL present an **Action** `NcSelect` (`:input-label`) whose
first option "Run a flow" maps to `action: "openregister:flow"`, and a
**target picker** `NcSelect` that, for that action, lists OpenRegister's flows
(`GET /apps/openregister/api/flows`) and writes the chosen flow's uuid to
`arguments.flowId`. "Run a synchronization" (`action:
"openconnector:synchronization"`, `arguments.synchronizationId`) is the classic
dialect ADR-092 retires: the dialog SHALL offer it only for an entry that
already uses it, so a stored schedule stays editable and can move to a flow,
and no new schedule adopts it. The action-to-argument map lives in one module
(`src/services/scheduleTargets.js`), mirrored by OpenRegister's
`ScheduleActionNodes`.

**ID:** REQ-OBSA-003

#### Scenario: Choosing a flow writes both fields

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'a new schedule runs a flow: action + arguments.flowId' (vitest)

- **WHEN** the developer adds a scheduled task, keeps "Run a flow", picks a
  flow and saves
- **THEN** the entry has `action: "openregister:flow"` and `arguments.flowId`
  set to the picked flow's uuid
- **AND** "Run a synchronization" is not among the action options

#### Scenario: A stored synchronization schedule stays and can move to a flow

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'an entry on the classic synchronization keeps it and may move to a flow' (vitest)

- **WHEN** the developer edits an entry with `action:
  "openconnector:synchronization"`
- **THEN** the dialog shows that action with its synchronization picker and
  saves it unchanged
- **AND WHEN** the developer switches the action to "Run a flow" and picks a
  flow
- **THEN** the entry has `action: "openregister:flow"` and only
  `arguments.flowId`

#### Scenario: Target picker degrades to free text when the list can't load

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'degrades to a free-text flow id field when the list cannot load' (vitest)

- **WHEN** the flow (or synchronization) list cannot be fetched (OpenRegister
  absent, route 404, or network error)
- **THEN** the picker falls back to a plain text field for a raw id
- **AND** any already-stored id remains visible and is preserved on save

### Requirement: Enabled switch and stable id (REQ-OBSA-004)

The edit dialog SHALL present an **Enabled** `NcCheckboxRadioSwitch`
(`type="switch"`, default true) writing the entry's `enabled` boolean, and a
stable **id** (auto-derived kebab-case slug from a human label, or typed in an
id field) that is unique within `manifest.schedules[]`.

**ID:** REQ-OBSA-004

#### Scenario: Enabled defaults on and toggles off

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'enabled defaults on and toggles off' (vitest)

- **WHEN** a new entry is created and left untouched
- **THEN** it is written with `enabled: true`
- **AND** toggling the switch off writes `enabled: false`

#### Scenario: id is a unique slug

@e2e exclude covered by tests/components/ScheduleEditDialog.spec.js > 'enforces id uniqueness against other entries' (vitest)

- **WHEN** the developer names a new schedule "Nightly BRP sync"
- **THEN** the entry id is derived as a kebab-case slug (e.g. `nightly-brp-sync`)
- **AND** attempting to save a second entry with an id already used in
  `manifest.schedules[]` is blocked with a uniqueness message

### Requirement: Edit updates in place and remove deletes the entry (REQ-OBSA-005)

The Schedules section SHALL let the developer edit an existing entry (opening
the dialog pre-filled and writing changes back to the same array position,
preserving its `id`) and remove an entry (deleting it from
`manifest.schedules[]`). Both emit `@update:manifest`.

**ID:** REQ-OBSA-005

#### Scenario: Edit updates the same entry in place

@e2e exclude covered by tests/components/SchedulesSection.actions.spec.js > 'Edit opens the dialog on that task, and its save replaces it in place' (vitest)

- **WHEN** the developer opens an existing schedule, changes its cadence from
  Daily to Weekly, and saves
- **THEN** the same array entry is updated (`interval: 604800`) with its `id`
  unchanged and no duplicate entry is added

#### Scenario: Remove deletes the entry

@e2e exclude covered by tests/components/SchedulesSection.actions.spec.js > 'Remove asks first; confirming drops only that task' (vitest)

- **WHEN** the developer removes a schedule entry
- **THEN** that entry is deleted from `manifest.schedules[]` and the section
  emits the updated manifest

### Requirement: Invalid entries are blocked with a message (REQ-OBSA-006)

The system SHALL run `services/manifestValidation/schedules.js` (wired into
`useManifestValidator`) and block an invalid entry with a clear message rather
than writing it. An entry is invalid when it has both or neither of
`interval`/`cron`, a malformed cron, an action not on the allow-list
(`openregister:flow`, `openconnector:synchronization`), a missing
`arguments.flowId` for the flow action or `arguments.synchronizationId` for the
sync action, or a duplicate/empty id.

**ID:** REQ-OBSA-006

#### Scenario: Both interval and cron is rejected

@e2e exclude covered by tests/services/schedulesValidation.spec.js > 'rejects both interval and cron (one-of)' (vitest)

- **WHEN** an entry would carry both an `interval` and a `cron`
- **THEN** validation reports the one-of violation and the entry cannot be
  saved

#### Scenario: Neither interval nor cron is rejected

@e2e exclude covered by tests/services/schedulesValidation.spec.js > 'rejects neither interval nor cron' (vitest)

- **WHEN** an entry has neither `interval` nor `cron`
- **THEN** validation reports that a cadence is required and the entry cannot
  be saved

#### Scenario: Malformed cron is rejected

@e2e exclude covered by tests/services/schedulesValidation.spec.js > 'rejects a malformed cron' (vitest)

- **WHEN** the developer enters a cron that is not a well-formed 5-field
  expression (e.g. `0 2 * *`)
- **THEN** validation reports the cron shape error and the entry cannot be
  saved

#### Scenario: Missing synchronization for the sync action is rejected

@e2e exclude covered by tests/services/schedulesValidation.spec.js > 'rejects a missing synchronization id for the sync action' (vitest)

- **WHEN** the action is `openconnector:synchronization` and
  `arguments.synchronizationId` is empty
- **THEN** validation reports the missing synchronization and the entry cannot
  be saved

#### Scenario: A flow without its id is rejected

@e2e exclude covered by tests/services/schedulesValidation.spec.js > 'requires the flow id, not a synchronization id' (vitest)

- **WHEN** an entry has `action: "openregister:flow"` and no non-blank
  `arguments.flowId` (a `synchronizationId` does not count)
- **THEN** validation reports `buildiq.schedule.error.flow-required` and the
  entry cannot be saved

### Requirement: Edits persist via the existing ApplicationVersion save (REQ-OBSA-007)

The system SHALL persist schedule edits through the page designer's existing
save path — `PageDesignerHost.save()` writes the whole ApplicationVersion
manifest (a PATCH of `manifest`, since a full-object PUT trips the reserved
`register` property), and `schedules[]` rides along as a top-level manifest key. This
change SHALL NOT add a new endpoint, store, or save method for schedules.

**ID:** REQ-OBSA-007

#### Scenario: Schedules survive the manifest round-trip

@e2e exclude covered by tests/views/PageDesignerHost.spec.js > 'save() carries a schedule added in the Schedules section and leaves the other manifest keys alone (REQ-OBSA-007)' (vitest)

- **WHEN** the developer adds a schedule and triggers the page designer save
- **THEN** the ApplicationVersion save payload's `manifest.schedules` contains
  the new entry
- **AND** every other top-level manifest key (pages, theme, workflows,
  documents) is unchanged by the schedules edit
