---
status: done
---

# buildiq-schema-designer Specification

## Purpose

Ships the visual Schema Designer that gives non-technical authors direct authoring
power over the data model of their virtual app — replacing the deploy-time
`lib/Settings/{app}_register.json` pattern. Scoped to the current virtual app's
register namespace, the designer composes a JSON Schema body with declarative
`x-openregister-*` extension blocks (lifecycle, aggregations, calculations,
notifications, relations, widgets) through typed sub-editors. Every
behaviour-shaping field is declarative — no free-text PHP, no JavaScript callbacks,
no service-class references; the editor is code, but the product is declarative
(canonical ADR-031 example). Persists via OR's runtime schema CRUD endpoint (chain
spec `openregister-runtime-schema-api`), surfaces confirm-before-destructive flows
for delete-field / delete-schema, and runs live client-side validation that
disables Save until the staged change is valid.

## Requirements

### Requirement: Schema list panel scoped to the virtual app's register namespace

The Buildiq schema designer SHALL render a list of schemas scoped to
the current virtual app's OpenRegister register namespace. The list
SHALL be reached at `/index.php/apps/buildiq/builder/{slug}/schemas`
and rendered by `SchemaDesigner.vue` via the
`SchemaListPanel.vue` sub-component. For each schema the panel SHALL
display the slug, title, version, count of properties, and the
declared lifecycle state count (or "none"). The panel SHALL expose
an **Add Schema** action and per-row **Open**, **Rename**, and
**Delete** actions. The list SHALL load via the Pinia store layer
that wraps OR's runtime schema list endpoint (chain spec
`openregister-runtime-schema-api`) and SHALL NOT bypass that endpoint
with direct DB reads.

**ID:** REQ-OBSD-001

#### Scenario: Designer lists the schemas of the current virtual app

@e2e tests/e2e/openbuild-schema-designer-list.spec.ts

- **WHEN** an authenticated user navigates to
  `/index.php/apps/buildiq/builder/hello-world/schemas`
- **AND** the virtual app's register namespace contains a
  `hello-message` schema
- **THEN** the schema list panel renders one row for `hello-message`
- **AND** the row shows the slug, title, version, and property count

#### Scenario: Schemas from other virtual apps are not listed

@e2e tests/e2e/openbuild-schema-designer-list.spec.ts

- **WHEN** an authenticated user navigates to
  `/index.php/apps/buildiq/builder/hello-world/schemas`
- **AND** a different virtual app's register namespace contains a
  `customer` schema
- **THEN** the schema list panel does NOT render the `customer` row

### Requirement: Add Schema flow captures slug, title, description, version

When the user activates the **Add Schema** action, the designer SHALL
render a guided form via `SchemaHeaderForm.vue` capturing:

@e2e exclude mixed spec — POST to OR's runtime schema CRUD endpoint and `409 Conflict` duplicate-slug response are OR REST + Newman contracts; `SchemaHeaderForm.vue` validation and route-to-detail navigation require the runtime-schema-api chain spec to be applied; covered by Newman REST tests

- `slug` — required, kebab-case, MUST be unique within the virtual
  app's register namespace.
- `title` — required, free-text.
- `description` — optional, free-text.
- `version` — required, semver pattern (MAJOR.MINOR.PATCH), defaulting
  to `0.1.0` on first save.

On submit the designer SHALL POST the new schema to OR's runtime
schema CRUD endpoint (chain spec `openregister-runtime-schema-api`)
and on success SHALL route the user to the schema's detail view
(`/builder/{slug}/schemas/{newSchemaSlug}`). Validation errors
returned by the runtime endpoint SHALL surface inline on the failing
field.

**ID:** REQ-OBSD-002

#### Scenario: Valid Add Schema submission persists and routes to the schema

@e2e exclude covered by tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-002: addSchema POSTs via store.saveObject and routes to the new detail page' (vitest)

- **WHEN** the user submits the Add Schema form with
  `slug: customer`, `title: "Customer"`, `version: 0.1.0`
- **AND** no `customer` schema exists in the virtual app's register
- **THEN** the designer POSTs to the runtime schema endpoint
- **AND** on `201 Created` the router navigates to
  `/builder/{slug}/schemas/customer`

#### Scenario: Duplicate slug is rejected before route change

@e2e exclude covered by tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-002: addSchema surfaces a duplicate-slug error (409) as a thrown Error' (vitest)

- **WHEN** the user submits the Add Schema form with a slug that
  already exists in the namespace
- **THEN** the runtime endpoint returns `409 Conflict`
- **AND** the form surfaces the conflict inline on the `slug` field
- **AND** the router does NOT navigate away from the form

### Requirement: Field editor manages property add, remove, reorder, type, and validation

The schema detail view SHALL render the schema's `properties` map as
an ordered list of `FieldRow.vue` rows. For each property the user
SHALL be able to:


- Add a new property (appended; `FieldTypePicker.vue` chooses one of
  `string`, `number`, `integer`, `boolean`, `array`, `object`,
  `relation`).
- Remove a property (after a confirm-before-destructive dialog per
  REQ-OBSD-008).
- Reorder via drag-handle (the new order MUST be reflected in the
  saved JSON Schema's property order).
- Edit `name` (kebab-case or camelCase, unique within the schema),
  `required` flag, `default`, `description`, and the type-specific
  validation set:
  - `string`: `pattern`, `format`, `minLength`, `maxLength`, `enum`
  - `number` / `integer`: `minimum`, `maximum`, `multipleOf`, `enum`
  - `array`: `items` (recursive schema), `minItems`, `maxItems`
  - `object`: `properties` (recursive)
  - `relation`: target schema slug, cardinality (one / many),
    inverse-of property name (optional)
  - `boolean`: no extra validation beyond `default`

Changes SHALL be staged in the Pinia store and persisted only when the
user activates **Save** (REQ-OBSD-006). Live validation feedback
(REQ-OBSD-006) SHALL apply to each row.

**ID:** REQ-OBSD-003

#### Scenario: Adding a string property with a regex validation

@e2e exclude covered by tests/components/schema-editor/FieldEditor.rows.spec.js > 'string inputs set format and pattern, parse lengths as integers, and blank removes the rule' (vitest)

- **WHEN** the user adds a new property `email` of type `string`
- **AND** sets `format: email` and `required: true`
- **AND** clicks Save
- **THEN** the persisted JSON Schema contains
  `properties.email = { type: "string", format: "email" }`
- **AND** the schema's top-level `required` array contains `"email"`

#### Scenario: Reordering two properties is reflected on reload

@e2e exclude covered by tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-003: moving body above title is saved as x-property-order and renders that way on reload' + tests/components/schema-editor/FieldEditor.rows.spec.js > 'move up / down swap neighbours; the first cannot go up and the last cannot go down' (vitest)

- **WHEN** the user drags property `body` above property `title`
- **AND** clicks Save
- **AND** the user reloads the schema detail view
- **THEN** `body` is rendered above `title`

### Requirement: Visual lifecycle editor authors x-openregister-lifecycle declaratively

The schema detail view SHALL render a `LifecycleEditor.vue` panel that
lets the user author the schema's `x-openregister-lifecycle` block in
full per ADR-031. The editor SHALL support:


- Adding / removing **states** (each with a kebab-case `name` and a
  human-readable `label`).
- Designating exactly one state as `initial` (radio-style selection).
- Adding **transitions** (`from` state → `to` state), with an optional
  human-readable `label` and an optional condition expression.
- Authoring `on_transition` **actions** per transition: notification
  send, related-object upsert / archive, audit-event emit, webhook
  dispatch — chosen from a typed list whose options match the
  declarative action vocabulary recognised by OR's declarative engine
  (ADR-031).

The editor SHALL NOT permit authoring imperative code (no free-text
PHP, no script blocks); every action SHALL be a typed declarative
record. The editor's output, when serialised, SHALL match the
`x-openregister-lifecycle` JSON Schema shape consumed by OR's
declarative engine on schema reload (chain spec
`openregister-runtime-schema-api`).

**ID:** REQ-OBSD-004

#### Scenario: Author a draft → published → archived lifecycle

@e2e exclude covered by tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-004: a draft -> published -> archived lifecycle saves as one declarative x-openregister-lifecycle block' (vitest)

- **WHEN** the user adds three states (`draft`, `published`,
  `archived`) and three transitions (`draft → published`,
  `published → archived`, `archived → draft`)
- **AND** marks `draft` as the initial state
- **AND** adds an `on_transition` action of type "audit-event-emit"
  to the `draft → published` transition
- **AND** clicks Save
- **THEN** the persisted schema contains an `x-openregister-lifecycle`
  block declaring three states, three transitions, and one
  `on_transition.audit-event-emit` record on the
  `draft → published` transition
- **AND** the persisted schema contains NO imperative service-class
  reference

#### Scenario: Removing the only initial-state designation surfaces a validation error

@e2e exclude covered by tests/views/SchemaDesigner.methods.spec.js > 'canSave is false while saving, on a lifecycle or name error, or on a widget config error' (vitest)

- **WHEN** the user removes the only state marked `initial`
- **THEN** the editor surfaces "exactly one initial state is required"
- **AND** the Save button is disabled until the user designates a new
  initial state

### Requirement: Sub-editors for aggregations, calculations, notifications, relations, widgets

The schema detail view SHALL render five further declarative
sub-editors, each surfaced under a collapsible section:


- `AggregationEditor.vue` — adds entries to
  `x-openregister-aggregations`. Each entry is a typed record:
  `{ name, operation (count | sum | avg | min | max), source
  (property path or related schema slug), filter (optional) }`.
- `CalculationEditor.vue` — adds entries to
  `x-openregister-calculations`. Each entry is a typed record:
  `{ name, expression (formula DSL or rollup spec), depends_on
  (array of property names) }`. The editor SHALL NOT accept free-text
  PHP or JavaScript; the expression DSL is the declarative
  vocabulary recognised by OR's calculation engine (ADR-031).
- `NotificationEditor.vue` — adds entries to
  `x-openregister-notifications`. Each entry is a typed record:
  `{ event (lifecycle transition or CRUD event), channel
  (email | webhook | in-app), template (named template slug),
  recipient (relation path or fixed role) }`.
- `RelationEditor.vue` — adds entries to `x-openregister-relations`.
  Each entry is a typed record: `{ name, target (schema slug),
  cardinality (one | many), inverse_of (optional property name on the
  target schema) }`.
- `WidgetEditor.vue` — adds entries to `x-openregister-widgets`. Each
  entry is a typed record: `{ slot (named page slot), widget
  (canonical widget id), config (typed map per widget) }` so the
  page editor (chain spec #5) can render the widget without
  re-authoring metadata.

All five editors SHALL produce declarative JSON output and SHALL NOT
accept free-text code in any field that affects runtime behaviour.

**ID:** REQ-OBSD-005

#### Scenario: Add a count aggregation over a related collection

- **WHEN** the user opens the `AggregationEditor` on a `customer`
  schema
- **AND** adds an entry `{ name: "open_orders", operation: "count",
  source: "orders", filter: "status = 'open'" }`
- **AND** clicks Save
- **THEN** the persisted schema contains
  `x-openregister-aggregations.open_orders` with the typed record
  exactly as authored
- **AND** OR's declarative engine reloads the schema and exposes
  `open_orders` as a computed property (chain spec contract)

#### Scenario: Calculation editor rejects free-text PHP

- **GIVEN** the calculation editor builds an expression from parts
  (field, value, operator), with no free-text expression field
- **WHEN** the user types `<?php return ... ?>` into a value part
- **THEN** it is kept as a plain text value in the declarative
  expression, never as code

@e2e exclude covered by tests/components/schema-editor/CalculationEditor.spec.js > 'keeps typed PHP as a plain text value, never as code' (vitest)

### Requirement: Live validation and explicit Save persist to OR's runtime schema CRUD

The designer SHALL run **live client-side validation** on every edit:
field name uniqueness, slug pattern, semver pattern, required-field
checks, and the typed-record shape of every declarative sub-editor.
Validation results SHALL surface inline per row / section and SHALL
disable the **Save** action until the staged change is valid.


The designer SHALL NOT auto-save. The user SHALL persist staged
changes explicitly via the **Save** action. On Save the designer
SHALL:

1. Compose the schema's JSON Schema body (including every
   `x-openregister-*` block) from the staged store state.
2. PUT the composed body to OR's runtime schema CRUD endpoint
   (chain spec `openregister-runtime-schema-api`).
3. On `200 OK`, refresh the local store from the response and surface
   a success toast.
4. On `4xx` or `5xx`, surface the failing error message inline and
   keep the staged state unchanged so the user can correct and retry.

The runtime endpoint SHALL trigger OR's declarative-engine reload and
cache invalidation (per chain spec #3); the designer SHALL NOT
duplicate that work.

**ID:** REQ-OBSD-006

#### Scenario: Invalid staged state disables Save until corrected

@e2e exclude covered by tests/views/SchemaDesigner.methods.spec.js > 'canSave is false while saving, on a lifecycle or name error, or on a widget config error' (vitest)

- **WHEN** the user removes the only `initial` lifecycle state
- **THEN** the designer's live validator surfaces the error inline
- **AND** the **Save** button is disabled

#### Scenario: Successful save round-trips through the runtime endpoint

@e2e exclude covered by tests/views/SchemaDesigner.spec.js > 'REQ-OBSD-006: save() composes a JSON-Schema body and calls store.saveObject with id' (vitest)

- **WHEN** the user clicks Save with a valid staged schema
- **THEN** the designer PUTs the composed JSON Schema body to OR's
  runtime schema CRUD endpoint
- **AND** on `200 OK` the local store is refreshed from the response
- **AND** a success toast is surfaced

### Requirement: Designer output is declarative-only (ADR-031 compliance)

The schema designer's serialised output SHALL be valid JSON Schema
with declarative `x-openregister-*` extension blocks only. The
designer SHALL NOT serialise references to PHP service classes,
JavaScript callbacks, file paths, or any other imperative artefact.
Every behaviour-shaping field in every sub-editor SHALL be expressed
as a typed declarative record drawn from OR's declarative vocabulary
(ADR-031). This is the canonical example of the ADR-031 principle
applied to a code-only spec: the editor is code, but its product
is declarative.

@e2e exclude pure static-analysis contract — verifying that the persisted JSON Schema body contains zero PHP class names or executable code strings is a static/structural assertion on the serialised output, verified by Newman schema-validation tests and the declarative-vocabulary JSON Schema lint; no Playwright-testable UI surface

**ID:** REQ-OBSD-007

#### Scenario: Designer output contains no imperative references

- **WHEN** the user saves any schema authored in the designer
- **THEN** the persisted JSON Schema body contains zero references to
  PHP class names, file paths, or executable code strings
- **AND** every `x-openregister-*` block validates against the
  declarative-vocabulary JSON Schema published by OR (chain spec #3)

### Requirement: Confirm-before-destructive on delete-field and delete-schema

The designer SHALL surface a confirmation dialog before performing
either of the following destructive actions:


- **Delete property** — a `FieldRow.vue` remove action. The dialog
  SHALL warn that existing objects of this schema may have data in the
  property that will become unreachable after save, and SHALL require
  an explicit second click to confirm.
- **Delete schema** — a `SchemaListPanel.vue` per-row delete action.
  The dialog SHALL warn that all objects of this schema may be
  affected (the destructive scope is defined by OR's runtime schema
  DELETE endpoint, chain spec #3), and SHALL require the user to type
  the schema slug into a confirmation field before the **Delete**
  button activates.

In both cases, cancelling the dialog SHALL leave the staged store
state unchanged.

**ID:** REQ-OBSD-008

#### Scenario: Delete-field requires a confirmation click

@e2e tests/e2e/openbuild-schema-designer-field-removal-and-numbers.spec.ts
- **WHEN** the user clicks the remove action on a `FieldRow.vue`
- **THEN** a confirmation dialog renders
- **AND** the property is NOT removed from the staged store until the
  user clicks the dialog's **Confirm** button

#### Scenario: Delete-schema requires typing the slug

@e2e tests/e2e/openbuild-schema-designer-delete-schema.spec.ts
- **WHEN** the user clicks the delete action on a schema row
- **AND** the confirmation dialog renders with a typed-slug
  confirmation field
- **THEN** the dialog's **Delete** button is disabled until the user
  types the schema's slug exactly
- **AND** cancelling the dialog leaves the schema in the list

### Requirement: A text field can be an automatic number (REQ-OBSD-009)

The schema designer SHALL let the maker turn a string field into an automatic number, written as OpenRegister's `x-openregister-generated` keyword with `sequence`, `format` and `resetOn`. The designer SHALL show an example of the next number, SHALL refuse a format without a `{seq:n}` placeholder, and SHALL remove the keyword when the setting is switched off.

**ID:** REQ-OBSD-009

#### Scenario: Invoice numbers
@e2e tests/e2e/openbuild-schema-designer-field-removal-and-numbers.spec.ts
- **GIVEN** a schema Factuur with a text field `nummer`
- **WHEN** the maker switches on Automatic number with format `INV-{year}-{seq:4}` and restart each year
- **THEN** the property carries `x-openregister-generated: { sequence: "factuur", format: "INV-{year}-{seq:4}", resetOn: "year" }`
- **AND** the designer shows the example `INV-2026-0001`

#### Scenario: A format without a counter
@e2e tests/e2e/openbuild-schema-designer-field-removal-and-numbers.spec.ts
- **WHEN** the maker enters the format `INV-{year}`
- **THEN** the designer says the format needs a counter such as `{seq:4}` and does not save it

### Requirement: Icon-only action buttons carry an accessible name

Every `NcButton` in the schema designer's sub-editors (`LifecycleEditor.vue`, `WidgetEditor.vue`, `RelationEditor.vue`, and the shared editor pattern they follow) that renders only an icon in its `#icon` template slot — with no visible text label — SHALL carry an `:aria-label` (or equivalent accessible-name prop) describing the action, sourced through `t('buildiq', '...')` with an English-language key.

#### Scenario: Remove-state button exposes its action to assistive technology

@e2e tests/e2e/openbuild-schema-designer-a11y-labels.spec.ts
- **GIVEN** the Lifecycle sub-editor rendering a list of states
- **WHEN** a screen reader user tabs to the remove-state icon button
- **THEN** the accessible name SHALL announce "Remove state" (or the localized equivalent), not a bare "button"

#### Scenario: Remove-transition, remove-action, remove-widget, remove-relation buttons are equally labelled

@e2e tests/e2e/openbuild-schema-designer-a11y-labels.spec.ts
- **GIVEN** the Lifecycle, Widget, and Relation sub-editors
- **WHEN** a screen reader user reaches any icon-only remove button in these editors
- **THEN** each SHALL announce a distinct, action-specific accessible name ("Remove transition", "Remove action", "Remove widget", "Remove relation")

### Requirement: A maker links one object type to another (REQ-BQCV-003)

The schema designer SHALL let a maker give a field the relation type, pick the target schema and choose one or many. The saved schema SHALL carry the relation on that property, and the Relations section SHALL list it with its target and cardinality. OpenRegister SHALL resolve the relation when the record is read, so a built app shows the linked record.

#### Scenario: A request points at the person who made it

@e2e exclude covered by tests/vitest/SchemaRelationField.spec.js > 'a request points at the person who made it: applicant is a relation to person with cardinality one' (vitest)

- **GIVEN** an app with the schemas request and person
- **WHEN** a maker adds the field applicant to request with type relation, target person and cardinality one, and saves
- **THEN** the saved request schema marks applicant as a relation to person with cardinality one
- **AND** the Relations section lists applicant with target person

#### Scenario: A many relation keeps a list

@e2e tests/e2e/openbuild-schema-designer-relations.spec.ts
- **GIVEN** the schema project
- **WHEN** a maker adds the field members as a relation to person with cardinality many and saves
- **THEN** the saved schema stores members as a list of person references

### Requirement: A field carries required, length, range and pattern rules (REQ-BQCV-021)

The field editor in the schema designer SHALL let a maker mark a field as required and set validation rules on it: a minimum and maximum length for text, a minimum and maximum value for numbers, and a pattern for text. The rules SHALL be saved into the schema property, so every form and API write on that schema is checked against them.

#### Scenario: A maker sets a length and a pattern on a text field

@e2e tests/e2e/openbuild-schema-designer-field-validation.spec.ts
- **GIVEN** a maker editing the field `postcode` in the schema designer
- **WHEN** they mark it required, set the maximum length to 7 and the pattern to `^[1-9][0-9]{3} ?[A-Z]{2}$`, and save
- **THEN** the schema property `postcode` is required and carries `maxLength: 7` and that `pattern`
- **AND** a record saved with the value `12345` is refused with a message that names the field

#### Scenario: A maker sets a range on a number field

@e2e tests/e2e/openbuild-schema-designer-field-validation.spec.ts
- **GIVEN** a number field `age`
- **WHEN** the maker sets the minimum to 0 and the maximum to 120 and saves
- **THEN** a record with `age` 130 is refused and a record with `age` 40 is saved
