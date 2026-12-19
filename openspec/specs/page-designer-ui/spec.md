---
retrofit: true
---

# page-designer-ui Specification

## Purpose

The Page Designer is Buildiq's three-pane visual editor for an Application
version's manifest. The `PageDesigner` view is a controlled component (manifest
prop in, `update:manifest` / `save-and-preview` events out) that orchestrates a
page list, a menu tree, a per-page-type config sub-editor, undo/redo history,
and an inline validation surface. The route-level hosts (`PageDesignerHost`,
`BuilderHost`) resolve a slug + active version, load the manifest from
OpenRegister, and persist edits. Nine sub-editors under
`src/components/page-editor/` each own one `page.type`; reusable field builders
under `.../fields/` edit list-shaped config (columns, actions, form fields,
layout items, widgets, sidebar tabs/sections).

This capability is observed behaviour of the `PageDesigner`,
`PageDesignerHost`, `BuilderHost`, the `page-editor/*` sub-editors, and the
`page-editor/fields/*` builders. It is the frontend half of the
`buildiq-page-designer` backend capability.

**OpenSpec changes**: [data-registers-runtime](../../changes/data-registers-runtime/), [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

**Status**: in-progress

## Requirements

### Requirement: Controlled designer orchestrates pages, menu, undo/redo and save

The `PageDesigner` view SHALL expose the manifest's `pages` and `menu` as
computed surfaces, dispatch the centre pane to a sub-editor by page type
(`subEditorFor`, `selectedPage`, `selectPage`), maintain an undo/redo history
(`undo`, `redo`, `canUndo`, `canRedo`) over edits, emit `update:manifest` on
every page/menu/config change (`emitManifest`, `onPagesUpdate`, `onMenuUpdate`,
`onConfigUpdate`), gate and emit the save action (`saveAndPreview`,
`canSaveAndPreview`), and bind keyboard shortcuts (`onKeydown`). The `menu` and
`pages` accessors SHALL derive from the controlled manifest prop.


#### Scenario: Edit a page's config

@e2e exclude covered by tests/views/PageDesigner.spec.js > 'onConfigUpdate mutates the correct pages[i].config and re-emits manifest' (vitest)

- **WHEN** the active sub-editor emits a config slice
- **THEN** `PageDesigner` merges it into the manifest and emits `update:manifest`

#### Scenario: Undo a change

@e2e exclude covered by tests/views/PageDesigner.undo-redo.spec.js > 'undo re-emits the previous manifest and enables redo' (vitest)

- **WHEN** the user triggers undo with available history
- **THEN** the manifest reverts to the previous snapshot and `canRedo` becomes true

### Requirement: Route hosts resolve slug plus version and persist the manifest

`PageDesignerHost` and `BuilderHost` SHALL resolve the route slug
(`routeSlug`, `slug`, `appId`, `appUuid`, `applicationUuid`) and the active
version from `?_version=` (`resolveVersion`, `versionSlug`), load the
Application + manifest on `created`/`load`, render a version-not-found state on
404 (`versionNotFound`), supply manifest options / placeholder manifest
(`manifestOptions`, `placeholderManifest`, `cacheKey`), receive
`onManifestUpdate`, and persist edits back to OpenRegister with a PUT (`save`).
A builder deep-link URL SHALL be derived (`builderUrl`).


#### Scenario: Unknown version

@e2e exclude covered by tests/views/PageDesignerHost.spec.js > 'versionNotFound reflects the version-fetch error state' (vitest)

- **WHEN** the resolved `?_version=` slug is unknown or unauthorised
- **THEN** the host renders the version-not-found state instead of the designer

#### Scenario: Persist edits

- **WHEN** the designer emits an updated manifest
- **THEN** the host PUTs it to OpenRegister and reflects the saved state

### Requirement: Per-page-type config sub-editors emit validated slices

Each sub-editor SHALL bind its slice of `page.config`, emit an `update`
upward on edit, and expose a validated-key set. The sub-editors are
`IndexPageEditor`, `DetailPageEditor`, `FormPageEditor`,
`FilesPageEditor`, `DashboardPageEditor`, `ChatPageEditor`, `LogsPageEditor`,
`CustomPageEditor`, `SettingsPageEditor`, and `StubPageEditor`. Each editor
SHALL expose a
`validatedConfigKeys` set marking which keys passed validation. Register/schema
backed editors SHALL fetch their option lists (`fetchRegisters`,
`fetchSchemas`, `fetchSchemaProperties`) and the detail/index editors SHALL
manage the sidebar shape (`sidebarShape`, `setSidebarShape`, `updateSidebar`,
`updateSidebarKey`, `onSidebarToggle`, `sidebarEnabled`). Form/log/chat editors
SHALL manage their transport/submit/source shape (`submitShape`, `sourceShape`,
`transportShape`, `setSubmitHandler`, `setSubmitEndpoint`, `setSourceShape`,
`setTransport`). Editors with a setup composable SHALL wire it in `setup`.


#### Scenario: Edit a config field

@e2e exclude covered by tests/components/page-editor/IndexPageEditor.spec.js > 'column add via ColumnBuilder forwards through update:config' (vitest)

- **WHEN** the user edits a config field in a sub-editor
- **THEN** the editor emits the updated config slice and recomputes
  `validatedConfigKeys`

#### Scenario: Populate register/schema pickers

@e2e exclude covered by tests/components/page-editor/IndexPageEditor.spec.js > 'calls fetchRegisters on mount' (vitest)

- **WHEN** a register/schema-backed sub-editor mounts
- **THEN** it fetches the register, schema, and property option lists

### Requirement: Reusable field builders edit list-shaped config

Each field builder SHALL expose a local working copy of its list, support
add/remove/reorder of rows, edit per-row fields, and emit the updated list
upward. The field builders are `ColumnBuilder`, `ActionBuilder`,
`FormFieldBuilder`, `LayoutItemBuilder`, `WidgetBuilder`, `SidebarTabBuilder`,
`SidebarSectionBuilder`, and `SettingsSectionBuilder`; the menu/page list
editors are `MenuTreeEditor` and `PageListEditor`. Each builder SHALL hold a
local working copy of its list (`localColumns`, `localActions`, `localFields`,
`localItems`, `localWidgets`, `localTabs`, `localSections`), support
add/remove/reorder of rows (`addColumn`/`removeColumn`,
`addAction`/`removeAction`, `addField`/`removeField`, `addItem`/`removeItem`,
`addWidget`/`removeWidget`, `addTab`/`removeTab`, `addSection`/`removeSection`,
`addChild`/`removeChild`/`addEntry`/`removeEntry`, `moveUp`/`moveDown`,
`onReorder`/`onTopLevelReorder`/`onChildrenReorder`), edit per-row fields
(`updateField`, `updateChildField`, `updateActionField`, `updateTabField`,
`updateColumns`, `updateWidget`, `onKeyChange`, `onLabelInput`, `updateNum`),
and emit the updated list upward (`emit`). Row-render helpers (`rowKey`,
`rowLabel`, `schemaPropertyKeys`, `bodyKind`, `setBodyKind`, `stringifyProps`,
`onPropsInput`, `onWidgetPropsInput`) SHALL shape per-row display. The page-list
editor SHALL validate uniqueness and route patterns (`duplicateIds`,
`invalidRoutes`, `hasError`, `confirmAdd`, `startAdd`, `cancelAdd`).


#### Scenario: Add and reorder a row

@e2e exclude covered by tests/components/page-editor/PageListEditor.spec.js > 'vuedraggable @input forwards re-ordered array' (vitest)
@e2e exclude covered by tests/components/page-editor/PageListEditor.spec.js > 'confirmAdd appends a new page with the right DEFAULT_CONFIGS shape' (vitest)

- **WHEN** the user adds a row and moves it up or down
- **THEN** the builder updates its local list and emits the reordered list

#### Scenario: Reject duplicate page ids

@e2e exclude covered by tests/components/page-editor/PageListEditor.spec.js > 'flags duplicate ids and surfaces the error paragraph' (vitest)

- **WHEN** the user adds a page whose id duplicates an existing one
- **THEN** the page-list editor flags the error and blocks confirmation

### Requirement: Inline validation surface and config-field registration

`PageDesigner` SHALL provide a `pageEditorValidator` to descendant sub-editors
(`provide`), let fields register/unregister for validation
(`registerConfigField`, `unregisterConfigField`, `configPathPrefix`,
`configErrorFor`), aggregate validator errors for the right-hand panel
(`validatorErrors`), enforce menu-nesting depth limits (`onDepthViolation`),
and wire its reactive state in `setup`. The `CustomPageEditor` SHALL expose the
customComponents registry keys (`registryKeys`, `otherKeys`,
`validatedConfigKeys`) and stringify free-form props (`stringifyProps`,
`onPropsInput`, `handler`).


#### Scenario: Inline validation mark

@e2e exclude covered by tests/views/PageDesigner.spec.js > 'renders validator errors in the right side panel' (vitest)

- **WHEN** a registered config field fails validation
- **THEN** the field shows its error and it is aggregated into `validatorErrors`

#### Scenario: Depth-limit guard

@e2e exclude covered by tests/views/PageDesigner.spec.js > 'onDepthViolation surfaces the warning paragraph' (vitest)

- **WHEN** a menu edit would exceed the two-level nesting limit
- **THEN** the designer rejects it via `onDepthViolation`

### Requirement: Register/schema pickers surface the Application's declared dataRegisters

`useRegisterPicker(opts)` SHALL accept an optional `opts.dataRegisters` array
(shape `{ register, label? }`, default `[]`, matching the `Application`
schema's `dataRegisters` property). `fetchRegisters()` SHALL label every
returned register entry whose slug matches a `dataRegisters` binding with
`binding.label ?? binding.register`, and SHALL order the result as: the
per-app register first (existing behaviour, unchanged), then entries matching
a `dataRegisters` binding in declaration order, then the remaining registers
unchanged. `IndexPageEditor`, `DetailPageEditor`, and `LogsPageEditor` SHALL
accept a `dataRegisters` prop and forward it into their `useRegisterPicker`
call; `PageDesigner` SHALL resolve the active Application's `dataRegisters`
and pass them to the mounted sub-editor. When `dataRegisters` is absent or
empty, `fetchRegisters()` SHALL return output identical to its pre-existing
behaviour — this requirement is additive and introduces no regression for an
Application with no declared bindings.

@e2e exclude component-contract spec — dataRegisters labelling/hoisting
inside `fetchRegisters()` and the prop pass-through at each sub-editor are
composable- and component-contract behaviour verified by Vitest unit tests
(`useRegisterPicker.spec.js`, `IndexPageEditor.spec.js`); overall picker
mounting and rendering inside the designer route is covered by the existing
buildiq-page-designer Playwright tests

#### Scenario: A bound data register is labelled in the picker

@e2e exclude covered by tests/composables/useRegisterPicker.spec.js > 'labels a matching entry with binding.label when set' (vitest)

- **GIVEN** an Application with
  `dataRegisters: [{ "register": "spectr", "label": "Spectr market intelligence data" }]`
- **WHEN** `IndexPageEditor` mounts and calls `fetchRegisters()`
- **THEN** the `spectr` register entry in the returned list carries
  `label: "Spectr market intelligence data"`

#### Scenario: A bound data register without a label falls back to its slug

@e2e exclude covered by tests/composables/useRegisterPicker.spec.js > 'falls back to the raw slug when binding.label is absent' (vitest)

- **GIVEN** an Application with `dataRegisters: [{ "register": "spectr" }]`
  (no `label`)
- **WHEN** a register/schema-backed sub-editor calls `fetchRegisters()`
- **THEN** the `spectr` register entry's resolved label is `"spectr"`

#### Scenario: An Application with no dataRegisters is unaffected

- **GIVEN** an Application whose `dataRegisters` is absent
- **WHEN** any of `IndexPageEditor`, `DetailPageEditor`, or `LogsPageEditor`
  mounts and calls `fetchRegisters()`
- **THEN** the returned list is unchanged from the pre-existing behaviour —
  only the per-app register is hoisted, no entry carries a new `label` field

### Requirement: A page binds to another app's schema without copying it (REQ-BQCV-023)

The register and schema pickers in the page editors SHALL list every register and schema in the instance the maker may read, not only the app's own. A page bound to another app's schema SHALL read and write that app's records in place. Binding SHALL NOT copy the schema into the app's register or change the other app's schema.

#### Scenario: A maker builds a page on another app's object type

@e2e exclude covered by tests/components/page-editor/IndexPageEditor.foreignSchema.spec.js > 'picks klantbeeld's register and the person schema and saves only the binding' (vitest)

- **GIVEN** a maker editing an index page in the app `vergunningen`, and the app `klantbeeld` owns the schema `person`
- **WHEN** they pick the register of `klantbeeld` and the schema `person` in the page editor and save
- **THEN** the page lists the `person` records of `klantbeeld`
- **AND** the register of `vergunningen` has no `person` schema afterwards
- **AND** the `person` schema of `klantbeeld` is unchanged
