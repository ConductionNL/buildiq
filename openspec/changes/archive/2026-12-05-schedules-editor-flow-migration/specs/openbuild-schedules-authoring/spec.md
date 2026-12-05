## MODIFIED Requirements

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

- **WHEN** the developer adds a scheduled task, keeps "Run a flow", picks a
  flow and saves
- **THEN** the entry has `action: "openregister:flow"` and `arguments.flowId`
  set to the picked flow's uuid
- **AND** "Run a synchronization" is not among the action options

#### Scenario: A stored synchronization schedule stays and can move to a flow

- **WHEN** the developer edits an entry with `action:
  "openconnector:synchronization"`
- **THEN** the dialog shows that action with its synchronization picker and
  saves it unchanged
- **AND WHEN** the developer switches the action to "Run a flow" and picks a
  flow
- **THEN** the entry has `action: "openregister:flow"` and only
  `arguments.flowId`

#### Scenario: Target picker degrades to free text when the list can't load

- **WHEN** the flow (or synchronization) list cannot be fetched (OpenRegister
  absent, route 404, or network error)
- **THEN** the picker falls back to a plain text field for a raw id
- **AND** any already-stored id remains visible and is preserved on save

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

- **WHEN** an entry would carry both an `interval` and a `cron`
- **THEN** validation reports the one-of violation and the entry cannot be
  saved

#### Scenario: Neither interval nor cron is rejected

- **WHEN** an entry has neither `interval` nor `cron`
- **THEN** validation reports that a cadence is required and the entry cannot
  be saved

#### Scenario: Malformed cron is rejected

- **WHEN** the developer enters a cron that is not a well-formed 5-field
  expression (e.g. `0 2 * *`)
- **THEN** validation reports the cron shape error and the entry cannot be
  saved

#### Scenario: Missing synchronization for the sync action is rejected

- **WHEN** the action is `openconnector:synchronization` and
  `arguments.synchronizationId` is empty
- **THEN** validation reports the missing synchronization and the entry cannot
  be saved

#### Scenario: A flow without its id is rejected

- **WHEN** an entry has `action: "openregister:flow"` and no non-blank
  `arguments.flowId` (a `synchronizationId` does not count)
- **THEN** validation reports `buildiq.schedule.error.flow-required` and the
  entry cannot be saved
