---
retrofit: true
---

# schema-designer-ui Specification

## Purpose

The Schema Designer is Buildiq's visual editor for authoring an
Application version's OpenRegister schemas: their header (slug, title,
description, version), property fields, lifecycle state machine,
relations, widgets, and derived-value blocks (aggregations,
calculations, notifications). The `SchemaDesigner` view orchestrates
list/detail navigation, stages edits in memory, validates them, and
persists via OpenRegister's runtime schema CRUD. Sub-editors emit
their slices upward; modal dialogs gate create/delete actions; the
schemas store resolves the per-app register.

This capability is observed behaviour of the `SchemaDesigner` view,
the `src/components/schema-editor/*` components, the schema modal
dialogs, and the `schemas` store.

## Requirements

### REQ-OBSDUI-001: Schema list panel and create/delete gating

The `SchemaListPanel` SHALL render the version's schemas with a
property count and lifecycle label per row, emit an open event when a
row is activated, and route add/delete intents through confirmation.
`AddSchemaDialog` SHALL validate the new schema's slug/title before
confirming; `DeleteSchemaDialog` SHALL require an explicit confirmation
gate before allowing delete; `DeleteFieldDialog` SHALL confirm
field-level removal. The `schemas` store SHALL resolve the register
slug for a given application (`registerSlugForApp`).


#### Scenario: Open a schema

@e2e exclude covered by tests/components/schema-editor/SchemaListPanel.spec.js > 'REQ-OBSD-001: clicking the row main button emits @open with the schema slug' (the open event) and tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-003: detail mount loads via store.fetchObject and stages the body via schemaToFields' (the designer loads the detail) (vitest)


- **WHEN** the user activates a schema row
- **THEN** the panel emits an open event carrying the schema identity
- **AND** the designer loads that schema's detail

#### Scenario: Guarded delete

@e2e exclude covered by tests/components/schema-editor/SchemaListPanel.spec.js > 'REQ-OBSD-008: delete action surfaces the confirm dialog first and only fires @delete on confirmation' and tests/components/schema-editor/FieldEditor.spec.js > 'REQ-OBSD-003 + REQ-OBSD-008: requestRemove opens the dialog; only confirm fires the removal' (vitest)


- **WHEN** the user requests schema or field deletion
- **THEN** a confirmation dialog gates the destructive action until
  confirmed

### REQ-OBSDUI-002: Field editor authors typed properties

`FieldEditor` SHALL let the user add, remove, reorder (move up/down),
and edit schema fields, exposing type and cardinality option lists,
coercing numeric inputs (`toIntOrNull`, `toNumberOrNull`), validating
field-name uniqueness/presence (`nameError`), and emitting the updated
field array upward. Removal SHALL be guarded by a request/confirm/cancel
flow.


#### Scenario: Add and edit a field

@e2e exclude covered in part by tests/components/schema-editor/FieldEditor.spec.js > 'REQ-OBSD-003 + REQ-BQFT-001: addField emits update:fields with a new text row' and 'REQ-OBSD-003: type-change resets validation map (no leftover string format on a number)' (vitest); the coercion of numeric validation inputs to numbers or null is not asserted by a unit test


- **WHEN** the user adds a field and sets its type and validation
- **THEN** the editor emits the updated fields array
- **AND** numeric validation inputs are coerced to numbers or null

#### Scenario: Reorder fields

@e2e exclude covered by tests/components/schema-editor/FieldEditor.spec.js > 'REQ-OBSD-003: moveUp swaps adjacent fields in the emitted order' and 'REQ-OBSD-003: moveDown swaps adjacent fields and is a no-op at the tail' (vitest)


- **WHEN** the user moves a field up or down
- **THEN** the field order in the emitted array changes accordingly

### REQ-OBSDUI-003: Lifecycle editor authors the state machine

`LifecycleEditor` SHALL let the user add/remove/edit states,
transitions, and per-transition actions, expose action/state option
lists, validate state-name correctness (`stateNameValid`), track the
number of initial states (`initialCount`), enforce exactly one initial
state via `setInitial`, and emit updated states and transitions upward.


#### Scenario: Define a state machine

@e2e exclude covered by tests/components/schema-editor/LifecycleEditor.spec.js > 'REQ-OBSD-004: addState — first state is flagged initial', 'REQ-OBSD-004: setInitial — only the chosen state is marked initial' and 'REQ-OBSD-004: addTransition wires from/to to the first two states' (vitest)


- **WHEN** the user adds states, marks one initial, and adds
  transitions between them
- **THEN** the editor emits the updated states and transitions
- **AND** marking a new initial state clears the previous one

### REQ-OBSDUI-004: Relations, widgets, and derived-value editors

`RelationEditor` SHALL author schema relations (add/remove/update with
cardinality and target-schema option lists, emitting the relations
array). `WidgetEditor` SHALL author `x-openregister-widgets` rows
(add/remove/update, JSON-validating each widget's config and emitting
the widgets array). The `AggregationEditor`, `CalculationEditor`, and
`NotificationEditor` SHALL render a formatted, human-readable summary
of their respective derived-value blocks.


#### Scenario: Author a relation

@e2e exclude covered by tests/components/schema-editor/RelationEditor.spec.js > 'adds a blank relation targeting the first schema' and 'maps a picked target and cardinality option to its value, with fallbacks on clear' (vitest)


- **WHEN** the user adds a relation with a target schema and cardinality
- **THEN** the editor emits the updated relations array

#### Scenario: Invalid widget config blocks

@e2e exclude covered by tests/components/schema-editor/WidgetEditor.spec.js > 'flags invalid JSON config and clears the flag once it parses' (vitest)


- **WHEN** a widget's config JSON is malformed
- **THEN** the widget row surfaces a config error

### REQ-OBSDUI-005: Designer stages, validates, and persists schema edits

The `SchemaDesigner` view SHALL resolve the active ApplicationVersion,
load the schema list and a selected schema's detail, stage edits in
memory, and compose a canonical schema body from the staged slices
(`composeSchemaBody`, `bodyToStaged`). Save SHALL be gated
(`canSave`) by: dirty-state (`hasStagedChanges`), field-name uniqueness
(`fieldNamesUnique`), exactly one initial lifecycle state
(`hasInitialLifecycleState`), and no widget config errors. Save SHALL
persist via the schemas store / OR runtime CRUD; discard SHALL revert
staged edits; add/delete SHALL update the list. Each sub-editor change
handler (`onFieldsChange`, `onStatesChange`, `onTransitionsChange`,
`onRelationsChange`, `onWidgetsChange`, `onHeaderChange`) SHALL update
the staged body.


#### Scenario: Save a valid edit

@e2e exclude covered by tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-006: save() composes a JSON-Schema body and calls store.saveObject with id' (vitest)


- **WHEN** the staged schema is dirty and passes all validation gates
- **THEN** Save is enabled and persists the composed body via the store

#### Scenario: Validation blocks save

@e2e exclude covered by tests/views/SchemaDesigner.methods.spec.js > 'canSave is false while saving, on a lifecycle or name error, or on a widget config error' (vitest)


- **WHEN** field names collide or no initial lifecycle state is set
- **THEN** `canSave` is false and Save is disabled

### Requirement: A maker declares that a field takes its value from a registry (REQ-BQRF-001)

The field editor SHALL show a section "Value source" for fields of type
`string` and `object`, with the choices "Typed in" and "From a registry". It
MUST NOT add a registry-specific entry to the type picker. "From a registry"
SHALL show a provider picker filled from integriq's `GET /api/property-sources`
(the provider label, with the identifier it keys on as a secondary line) and a
mode choice "Look it up every time" (`live`) or "Use it as a starting value"
(`default`). Saving SHALL write `x-openregister-property-source` with
`provider`, `mode` and `config` on the property. Choosing "Typed in" SHALL
remove the key.

@e2e tests/e2e/schema-designer-registry-field.spec.ts

#### Scenario: A KvK-backed field is declared

@e2e exclude covered by tests/components/schema-editor/FieldEditor.registrySource.spec.js > 'declares a KvK field, live, with an empty config' (vitest)


- **GIVEN** integriq is installed and publishes the provider `kvk` labelled "KvK organisation", keyed on `kvkNummer`
- **WHEN** a maker edits the field `kvkNummer` of type `string`, chooses "From a registry", picks "KvK organisation" and "Look it up every time", and saves the schema
- **THEN** the property `kvkNummer` carries `x-openregister-property-source` with `provider` "kvk", `mode` "live" and `config` `{}`

#### Scenario: The section is not offered for a number

@e2e exclude covered by tests/components/schema-editor/FieldEditor.registrySource.spec.js > 'offers no section for a number, and changing to integer drops the declaration' (vitest)


- **WHEN** a maker edits a field of type `integer`
- **THEN** no "Value source" section is shown

#### Scenario: Going back to typed in removes the declaration

@e2e exclude covered by tests/components/schema-editor/FieldEditor.registrySource.spec.js > 'going back to typed in removes the declaration' (vitest)


- **GIVEN** a field with a `kvk` declaration
- **WHEN** the maker chooses "Typed in" and saves
- **THEN** the property no longer carries `x-openregister-property-source`

### Requirement: An existing declaration survives a session without integriq (REQ-BQRF-002)

When integriq is not installed or `GET /api/property-sources` fails, the
section SHALL show the note "Registry lookups need the integriq app." For a
field that already carries a declaration, the section SHALL show its provider
and mode as read-only text, and a save MUST write the declaration back
unchanged, including its `config`. The editor MUST resolve integriq's path
through `fleetAppPath('integriq', ...)` and MUST NOT hard-code an app id.


#### Scenario: A declaration is kept when integriq is missing

@e2e exclude covered by tests/components/schema-editor/FieldEditor.registrySource.spec.js > 'without integriq shows the note and the source read-only, and a save keeps it' (vitest)

- **GIVEN** a field `adres` with `x-openregister-property-source` `{"provider": "bag", "mode": "default", "config": {"x": 1}}`
- **AND** integriq is not installed
- **WHEN** a maker changes the description of another field and saves
- **THEN** `adres` still carries the declaration with `config` `{"x": 1}`

### Requirement: The fields table shows the registry source and a refusal lands on its field (REQ-BQRF-003)

The "Format" column of the fields table SHALL show "{provider label}, live" or
"{provider label}, starting value" for a field with a declaration. When
OpenRegister refuses the schema save over a property-source declaration, the
designer SHALL show the refusal on the field it names and open that field.

@e2e tests/e2e/schema-designer-registry-field.spec.ts

#### Scenario: The table shows the source

@e2e tests/e2e/schema-designer-registry-field.spec.ts
- **GIVEN** the field `kvkNummer` reads `kvk` live
- **WHEN** a maker opens the schema
- **THEN** its "Format" cell reads "KvK organisation, live"

#### Scenario: An unknown provider is refused on its field

@e2e exclude covered by tests/components/schema-editor/FieldEditor.registrySource.spec.js > 'shows a refusal on the field it names' (vitest)

- **GIVEN** a field whose declaration names a provider OpenRegister refuses
- **WHEN** the maker saves the schema
- **THEN** the refusal message shows on that field and the field is opened
- **AND** the schema is not reported as saved
