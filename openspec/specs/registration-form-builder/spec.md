# registration-form-builder Specification

**OpenSpec changes**: [forms-per-case-type](../../changes/archive/2026-11-25-forms-per-case-type/) (REQ-OBRF-004 to 009), [registration-form-builder](../../changes/archive/2026-11-25-registration-form-builder/) (REQ-OBRF-001 to 003) _(archived 2026-11-25)_.

## Purpose

One type carries several registration forms, each named, each for an
audience, each able to preset a field the filer must not see. Extends
`registration-form-builder`. Requested by the dossiq competitor analysis,
register row Q1.15.

## Requirements

### Requirement: A registration form is bound to one type value (REQ-OBRF-001)

Buildiq SHALL declare a `registrationForm` schema with `targetApp`,
`register`, `schema`, `typeProperty`, `typeValue`, manifest-shaped `fields[]`,
`steps[]` with a `phase` label, `formLogic`, `allowSaveForLater` and a
`draft`, `published` lifecycle, and a `formDraft` schema with
`registrationFormId`, `userId`, `values`, `step` and `updatedAt`. Drafts SHALL
be readable and writable only by their owner and SHALL expire after 30 days.

**ID:** REQ-OBRF-001

#### Scenario: A draft is private to its owner

- **WHEN** user A saves a draft and user B lists drafts for the same form
- **THEN** user B's list does not contain A's draft
- @e2e exclude RBAC on the draft schema; covered by PHPUnit against the imported register

### Requirement: The form builder groups questions per phase with rules and steps (REQ-OBRF-002)

The form page sub-editor SHALL author a `registrationForm`: an "applies to"
panel, steps with a phase label, `visibleWhen` rules and validation from
`form-editor-logic`. Saving SHALL validate field names against the target
schema and warn on an unknown field.

**ID:** REQ-OBRF-002

#### Scenario: An admin builds a two-phase registration form

@e2e exclude covered by tests/components/RegistrationFormEditor.steps.spec.js > 'writes two steps with their phase labels and keeps the rest of the form' (vitest)

- **WHEN** an admin binds a form to `dossiq/case` `caseType = bouwvergunning`, adds steps "Aanvrager" and "Bouwwerk", a rule and publishes
- **THEN** one published `registrationForm` exists with two steps carrying those phase labels
- e2e: `tests/e2e/registration-form-builder.spec.ts`

### Requirement: The form and the user's drafts are a data-provider leaf (REQ-OBRF-003)

Buildiq SHALL register a leaf `buildiq-registration-form` of kind
`data-provider`, storage strategy `app-local`. Placed on a type object, its
`list` SHALL return the published form for that type value and the calling
user's drafts; its `create` SHALL append a `formDraft` for the calling user
only. The provider SHALL NOT create the target object and SHALL NOT call any
action in the consuming app. The drafts travel as the top-level `drafts` key
of the list answer, which the provider SHALL declare to OpenRegister
(`DeclaresListExtraKeys`) so its object-integration route passes it through
beside the `{items, results, total, nextCursor}` envelope.

**ID:** REQ-OBRF-003

#### Scenario: dossiq fetches the form for a case type

- **WHEN** dossiq's create dialog asks the provider to `list` for the `bouwvergunning` case type
- **THEN** the published form and the user's drafts are returned and `CnFormDialog` renders the steps
- e2e: `tests/e2e/registration-form-leaf.spec.ts`

#### Scenario: Save for later appends a draft

- **WHEN** a user saves a half-filled form for later
- **THEN** the provider's `create` stores a `formDraft` with the values and the current step, and the next `list` returns it
- @e2e exclude the append runs in buildiq's DI context; covered by PHPUnit on `RegistrationFormLeafProvider::create()`

### Requirement: Several forms per type value, one default per audience (REQ-OBRF-004)

`registrationForm` SHALL carry `name`, `audience` and `isDefault`.
Uniqueness SHALL be `(targetApp, register, schema, typeProperty,
typeValue, name)`. At most one published form per `(type tuple,
audience)` SHALL be `isDefault`.

**ID:** REQ-OBRF-004

#### Scenario: Three forms bind to one case type

@e2e exclude covered by tests/Unit/Service/RegistrationFormValidatorTest.php::testThreeFormsOneForEachAudienceAllStandAsDefaults (phpunit)

- **WHEN** an admin publishes `client-intake`, `desk-intake` and `architect-intake` for `dossiq/case` `caseType = bouwvergunning` with audiences `client`, `internal`, `supplier`
- **THEN** all three exist published and each is the default of its audience
- e2e: `tests/e2e/registration-form-builder.spec.ts`

#### Scenario: A second client default is refused

- **WHEN** an admin marks a second `client` form for the same type as default
- **THEN** validation refuses it and names the existing default
- @e2e exclude uniqueness is a schema-validation invariant; covered by PHPUnit on the register import

### Requirement: A form presets fields, hidden or visible (REQ-OBRF-005)

A form SHALL carry `presets[]` of `{field, value, hidden}`. A preset is a
fixed value for OpenRegister's form destination validator: a `field` absent
from the target schema, or a value its property refuses, is a finding, and a
form with findings saves only as a draft and cannot be published (amended by
`forms-are-valid-against-their-destination`, decisions 179 and 189; this
replaces "Saving SHALL warn"). The served form SHALL
omit a hidden preset field from `fields[]` and SHALL set `default` on a
visible one. The leaf SHALL return `presets[]` beside the form, and
buildiq SHALL NOT write the target object.

**ID:** REQ-OBRF-005

#### Scenario: The citizen never sees the channel field

@e2e exclude covered by tests/Unit/Service/RegistrationFormSeedTest.php::testTheCitizenNeverSeesTheChannelField (phpunit)

- **WHEN** `client-intake` presets `intakeChannel = portal` as hidden and dossiq's journey asks the leaf for the `client` default
- **THEN** the served `fields[]` has no `intakeChannel` and `presets[]` carries it, so the journey writes `portal` on submit
- e2e: `tests/e2e/registration-form-leaf.spec.ts`

#### Scenario: A visible preset is pre-filled and editable

- **WHEN** `architect-intake` presets `applicantRole = gemachtigde` as visible
- **THEN** the served field carries `default = gemachtigde` and stays in `fields[]`
- @e2e exclude served-shape transformation; covered by PHPUnit on `RegistrationFormLeafProvider::list()`

### Requirement: The leaf serves by audience and by name (REQ-OBRF-006)

`buildiq-registration-form`'s `list` SHALL accept optional `audience` and
`name`. Without a filter it SHALL return every published form for the
type, defaults first; with `audience` the forms of that audience, default
first; with `name` that form. Every entry SHALL carry `name`, `audience`,
`isDefault` and `presets[]`.

**ID:** REQ-OBRF-006

#### Scenario: dossiq asks for the desk default

- **WHEN** dossiq's create dialog asks the leaf for `audience = internal` on the `bouwvergunning` type
- **THEN** `desk-intake` is returned first with `isDefault = true`, and `CnFormDialog` renders its steps
- e2e: `tests/e2e/registration-form-leaf.spec.ts`

#### Scenario: The leaf is asked on the type object
The consumer places the leaf on the type object (dossiq `caseType/<id>`), because OpenRegister's
integration route only reaches a host that exists. A form is bound to that host when its `register`
and its `typeValue` equal the host's register and id; its `schema` names the object the form
creates (`case`), not the host's, and is not compared.

- **WHEN** dossiq asks `GET /api/objects/dossiq/caseType/<id>/integrations/buildiq-registration-form` with `audience = internal`
- **THEN** the published form `{register: dossiq, schema: case, typeValue: <id>, audience: internal}` is returned, and a form with the same type value in another register is not
- @e2e exclude covered by PHPUnit on the provider (RegistrationFormLeafProviderContractTest::testTheFormIsServedOnItsTypeObject)

#### Scenario: An unknown name returns nothing

- **WHEN** a consumer asks for `name = nope`
- **THEN** the list is empty and no error is raised
- @e2e exclude covered by PHPUnit on the provider

### Requirement: A form declares the intake channel it serves (REQ-OBRF-007)

`registrationForm` SHALL carry `channel`, an open string validated against
the consuming schema's own channel property when one is declared on the
form's `typeProperty` target. The form SHALL name that property in
`channelProperty`, the same way it names the type-carrying property in
`typeProperty`; the system SHALL NOT infer it from a property name, because
a save refused on a pattern match is worse than a save not refused at all.
A form that names no `channelProperty`, or names one the target schema
declares without an enum, SHALL NOT be channel-checked. Uniqueness SHALL
become `(targetApp, register, schema, typeProperty, typeValue, name)`,
unchanged, and at most one published form per `(type tuple, audience,
channel)` SHALL be `isDefault`. A form without a `channel` SHALL serve every
channel.

The save path SHALL read the target schema's declared properties and the
`channelProperty` enum and hand both to the rules, so the preset and field
warnings and the channel refusal actually run. When the target schema cannot
be read the save SHALL succeed and SHALL carry a warning saying the checks
did not run, because a check that silently did not run is indistinguishable
from one that passed.

**ID:** REQ-OBRF-007

#### Scenario: The portal and the desk get different forms for one case type

@e2e exclude covered by tests/Unit/Service/RegistrationFormValidatorTest.php::testASecondDefaultOnAnotherChannelIsAccepted (phpunit)

- **WHEN** an admin publishes `client-intake` with `channel = portal` and `desk-intake` with `channel = desk` for `dossiq/case` `caseType = bouwvergunning`
- **THEN** both are published and each is the default of its own channel
- e2e: `tests/e2e/registration-form-builder.spec.ts`

#### Scenario: A channel the consumer does not know is refused

- **WHEN** an admin saves a form with `channelProperty = intakeChannel`, `channel = fax`, and dossiq's `case.intakeChannel` enum does not list it
- **THEN** the save is refused and the editor names the values the consumer accepts
- @e2e exclude validation against the target schema's enum; covered by PHPUnit on the save path

#### Scenario: A target schema that cannot be read is said out loud

- **WHEN** an admin saves a form whose register holds no schema by that slug
- **THEN** the form is stored and the answer carries a warning saying the field and channel checks did not run
- @e2e exclude a save-path warning shape; covered by PHPUnit on `RegistrationFormAuthoringService`

### Requirement: The form owns field order and grouping (REQ-OBRF-008)

A form SHALL carry `sections[]` of `{name, label, order}` and an `order` and
optional `section` on each entry of `fields[]`. The served form SHALL list
fields in the stored order, grouped into the declared sections, and SHALL NOT
fall back to the schema's property order. A `section` naming no declared
section SHALL be refused on save.

**ID:** REQ-OBRF-008

#### Scenario: The citizen's form asks four fields in the order the admin set

- **WHEN** an admin puts four fields in a section called `uw gegevens`, orders them, and dossiq's portal journey asks the leaf for the `client` default
- **THEN** the served form lists the four fields in that order inside that section
- e2e: `tests/e2e/registration-form-leaf.spec.ts`

#### Scenario: An unknown section is refused

- **WHEN** a field points at a section the form does not declare
- **THEN** the save is refused and the editor names the sections that exist
- @e2e exclude a cross-field validation rule; covered by PHPUnit on the register import

### Requirement: The leaf serves by channel, and the channel comes back with the form (REQ-OBRF-009)

`buildiq-registration-form`'s `list` SHALL accept an optional `channel`
beside `audience` and `name`. With `channel` it SHALL return the forms of
that channel, the default first, and then the forms that declare no channel.
Every served entry SHALL carry `channel`, `isPublic` and `confirmationText`,
so the consumer writes the channel from the form rather than setting it after
the write.

**ID:** REQ-OBRF-009

#### Scenario: dossiq writes the channel the form declared

- **WHEN** dossiq's portal journey asks the leaf for `audience = client`, `channel = portal` and submits the form
- **THEN** the served entry carries `channel = portal` and dossiq writes `case.intakeChannel = portal` with the case rather than afterwards
- e2e: `tests/e2e/registration-form-leaf.spec.ts`

#### Scenario: A channel with no form of its own falls back

- **WHEN** a consumer asks for `channel = post` and only a channel-less form is published for the type
- **THEN** the channel-less form is returned
- @e2e exclude serving order; covered by PHPUnit on `RegistrationFormLeafProvider::list()`

#### Scenario: A public form reaches the portal marked public

- **WHEN** an admin ticks public on `client-intake` and writes its confirmation text
- **THEN** the served entry carries `isPublic: true` and the text, and portaliq renders both
- @e2e exclude the rendering half is portaliq's; covered by PHPUnit on the served shape

### Requirement: A registration form can carry a fee to pay on submit (REQ-OBRF-010)

A registration form SHALL accept an optional `fee` with `amount` (greater than zero), `currency` (default `EUR`) and `description`. A form with a fee SHALL NOT be saved unless its sign-in level is `substantial` or higher. The served form SHALL carry the fee beside `minTrust`, so the portal can ask for payment after submit.

**ID:** REQ-OBRF-010

#### Scenario: A permit with a fee

@e2e exclude covered by tests/components/RegistrationFormEditorFee.spec.js > 'writes the amount as a number, the currency in capitals and the line' (vitest)
- **GIVEN** a registration form "Evenementenvergunning" with sign-in level `substantial`
- **WHEN** the maker sets a fee of 25 EUR with the line "Leges evenementenvergunning" and saves
- **THEN** the form is saved with the fee
- **AND** the served form carries `fee: { amount: 25, currency: "EUR", description: "Leges evenementenvergunning" }`

#### Scenario: A fee on an anonymous form

@e2e exclude covered by tests/components/RegistrationFormEditorFee.spec.js > 'says why a fee below sign-in level substantial cannot be saved' (vitest)
- **GIVEN** a registration form without a sign-in level
- **WHEN** the maker sets a fee and saves
- **THEN** the save is refused with the reason that a form with a fee needs sign-in at level substantial
