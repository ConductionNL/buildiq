# buildiq-application-register Specification

## Purpose

@e2e exclude pure-backend schema/data spec — all scenarios are OR REST + repair-step contracts verified by Newman/PHPUnit; no UI surface in this spec

Declares the OR-backed registry that stores every virtual app's `Application`
record (logical half of the ADR-002 two-object versioning model — `productionVersion`
pointer, no manifest, a plain publication status), plus the `BuiltAppRoute` slug index that powers
runtime slug-to-Application lookup. Adds the optional top-level `icon`/`iconDark`
ref fields (per ADR-001, sibling to manifest), the `permissions` RBAC block
(populated for legacy seeds via an idempotent migration), and multi-tenant
scoping via OR's standard `organisation` field (ADR-022). Lifecycle relocates to
`ApplicationVersion` under the versioned model — Application keeps a plain
`status` enum (`draft`, `published`, `archived`) but no state machine.

**OpenSpec changes**: [unify-apps-with-app-type](../../changes/archive/2026-06-20-unify-apps-with-app-type/) _(archived 2026-06-20)_
[data-registers-schema-declaration](../../changes/data-registers-schema-declaration/)
[github-app-repo-format](../../changes/archive/2026-11-21-github-app-repo-format/) _(archived 2026-11-21)_
[apply-v2-channels](../../changes/apply-v2-channels/)

**Status**: in-progress

## Requirements

### Requirement: Application schema registered in OpenRegister

The system SHALL declare an `Application` schema in
`lib/Settings/openbuild_register.json` under the `buildiq` register namespace.
Under the versioned model (ADR-002) the Application schema SHALL define the following
top-level properties: `uuid` (string, UUID-format), `slug` (string, kebab-case
pattern), `name` (string, required), `description` (string, optional), `permissions`
(object, optional — RBAC block per REQ-OBA-006), `productionVersion` (relation
→ ApplicationVersion, optional — names which ApplicationVersion end users see at the
canonical URL), `appType` (enum `virtual` | `hybrid`, default `virtual` — the unified-app
discriminator), and `baseRef` (object `{ kind, id, manifestVersion? }`, optional — for a
`hybrid` app `baseRef.kind` is `"fleet-app"` and `baseRef.id` is the installed Nextcloud
app id the hybrid app customizes).

The Application schema SHALL NOT define `manifest`, `version`, `status`, or
`currentVersion` — those properties move to the new `ApplicationVersion` schema or
disappear entirely (`currentVersion` is retired per ADR-002 §Decision). The schema
SHALL be imported into OpenRegister at app install / post-migration time via the
existing repair step. The `appType` and `baseRef` properties are additive — an
Application record with no `appType` SHALL be treated as `virtual` on read.

**ID:** REQ-OBA-001

#### Scenario: Schema is available after install

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheApplicationSchemaIsListedWithTheVersionedModel (phpunit)

- **WHEN** the Buildiq app is installed and its repair step runs
- **THEN** OpenRegister exposes the `buildiq` register containing the
  `Application` schema with the versioned-model property set above including
  `appType` and `baseRef`
- **AND** the schema's properties match the declaration in
  `lib/Settings/openbuild_register.json`

#### Scenario: Application object is created via OR REST

- **WHEN** a client POSTs a payload to OR's REST endpoint for the
  `buildiq/application` namespace with valid `slug`, `name`, and `permissions`
- **THEN** OR persists the object, returns 201, and the returned object carries an
  OR-assigned `uuid` and the submitted fields
- **AND** the returned object has no `manifest`, `version`, `status`, or
  `currentVersion` field

#### Scenario: appType defaults to virtual when omitted

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testAppTypeDefaultsToVirtual (phpunit)

- **WHEN** an Application is created without an `appType` field
- **THEN** the persisted/read object SHALL be treated as `appType: "virtual"`

### Requirement: Manifest blob is structurally valid

The `manifest` property of every `Application` object SHALL validate against the canonical
app-manifest schema at `@conduction/nextcloud-vue/src/schemas/app-manifest.schema.json`
(v1.4.0 or later). The system SHALL reject save operations whose `manifest` blob fails schema
validation, returning a 4xx response that identifies the failing property path.

**ID:** REQ-OBA-002

The `Application` schema SHALL additionally declare two optional top-level properties —
`icon` and `iconDark` — each of shape `{ "ref": "<filename>" }` referencing an OR-attached
SVG file on the Application record (per ADR-001). These properties live as siblings to
`slug`, `name`, `manifest`, `version`, and `permissions` on the `application` schema in
`lib/Settings/openbuild_register.json`. They are deliberately outside the `manifest` object
because they are buildiq-side admin metadata about the virtual app, not part of the
manifest blob the citizen developer designs and the runtime serves to `CnAppRoot` — so this
spec does not touch `app-manifest.schema.json` and carries no upstream coupling.

#### Scenario: Application with valid top-level icon fields is accepted

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit)

- **WHEN** a client saves an Application carrying
  `"icon": { "ref": "app-icon.svg" }` and `"iconDark": { "ref": "app-icon-dark.svg" }` at the
  top level (sibling to `manifest`)
- **THEN** OR persists the object and returns 2xx with no validation error

#### Scenario: Application without icon fields is still accepted

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit)

- **WHEN** a client saves an Application that omits both `icon` and `iconDark`
- **THEN** OR persists the object and returns 2xx — the fields are optional

#### Scenario: Top-level `icon` field with wrong shape is rejected

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaRefusesTheObject (phpunit)

- **WHEN** a client saves an Application carrying `"icon": "inline-data-url"`
  (a string instead of `{ ref: ... }`)
- **THEN** OR returns a 4xx validation error identifying `icon` as the failing path

#### Scenario: `icon` inside the manifest object is ignored

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit)

- **WHEN** a client saves an Application whose `manifest` blob contains an `icon` key
  (e.g. `"manifest": { "version": "1.0.0", "menu": [...], "pages": [...], "icon": {...} }`)
- **THEN** OR accepts the save (the manifest's `additionalProperties` posture is opaque to
  this spec), but the buildiq icon-serving endpoint and nav-entry rendering SHALL ignore
  the value — only the top-level `icon` / `iconDark` fields drive icon resolution

#### Scenario: Application object is created via OR REST (unchanged from prior revision)

- **WHEN** a client POSTs a payload to OR's REST endpoint for the `buildiq/application`
  namespace with a valid `manifest`, `slug`, `name`, `version`, and `status: draft`
- **THEN** OR persists the object, returns 201, and the returned object carries an OR-assigned
  `uuid` and the submitted fields

### Requirement: Declarative lifecycle drives state transitions

Under the versioned model, the `Application` schema SHALL NOT declare a
`status`-based state machine in `x-openregister-lifecycle` — lifecycle is per-version
now. The Application's previous `draft | published | archived` lifecycle SHALL
relocate to the `ApplicationVersion` schema (see capability
`application-versions`, REQ-OBV-106).

The Application schema MAY retain `x-openregister-lifecycle` only for any cross-row
hooks (e.g. integrity guards) — it SHALL NOT carry a `states` block or `transitions`
in v1 of this change. No `ApplicationLifecycleService` SHALL be written.

**ID:** REQ-OBA-003

#### Scenario: Application status is a plain enum without a state machine

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testStatusIsAPlainEnumWithoutAStateMachine (phpunit)

- **WHEN** the Buildiq repair step runs and imports the Application schema
- **THEN** the imported schema declares `status` as an enum of `draft`, `published`
  and `archived`, defaulting to `draft`
- **AND** the schema's `x-openregister-lifecycle`, if present, carries no `states` or
  `transitions` block: the Publish and Unpublish actions set `status` directly

### Requirement: BuiltAppRoute index for slug lookup

The system SHALL declare a `BuiltAppRoute` schema in
`lib/Settings/openbuild_register.json` with properties `slug` (string, required,
kebab-case pattern) and `applicationUuid` (string, UUID-format, required). The `slug`
property SHALL be unique within an organisation. The `BuiltAppRoute` row SHALL be
created or updated by the `on_transition` action that fires when an
`ApplicationVersion` transitions from `draft` to `published` (the action is declared
on `ApplicationVersion`'s lifecycle — see `application-versions`/REQ-OBV-106, not on
`Application`'s). The `applicationUuid` field on the route record points at the
parent Application (i.e. `ApplicationVersion.application.uuid`).

**ID:** REQ-OBA-004

#### Scenario: Publishing the first version creates a BuiltAppRoute

- **WHEN** an Application with `slug: hello-world` has its first ApplicationVersion
  transition from `draft` to `published`
- **THEN** a `BuiltAppRoute` object exists with `slug: hello-world` and
  `applicationUuid` matching the Application's `uuid`

#### Scenario: Slug uniqueness is enforced per organisation

- **WHEN** an admin attempts to create a second Application with `slug: hello-world`
  in the same organisation
- **THEN** OR returns a 4xx error citing the slug conflict
- **AND** no second `BuiltAppRoute` is created

### Requirement: Multi-tenant scoping via OR organisation

Every `Application` and `BuiltAppRoute` object SHALL inherit
OpenRegister's `organisation` field for multi-tenant scoping. List,
read, write, and lifecycle operations SHALL only return / accept
objects in the caller's organisation scope, enforced by OR's existing
authorization layer (ADR-022 — no app-local RBAC duplication).

**ID:** REQ-OBA-005

#### Scenario: Cross-organisation reads are blocked

- **WHEN** a user in organisation A requests Applications owned by
  organisation B
- **THEN** OR returns an empty list (or a 403, per its standard
  contract) — the cross-org objects are not visible

### Requirement: Application schema carries a permissions block

The system SHALL extend the `Application` schema in `lib/Settings/openbuild_register.json` with an optional `permissions` property of shape:

```json
{
  "permissions": {
    "type": "object",
    "properties": {
      "owners":  { "type": "array", "items": { "type": "string" } },
      "editors": { "type": "array", "items": { "type": "string" } },
      "viewers": { "type": "array", "items": { "type": "string" } }
    },
    "additionalProperties": false
  }
}
```

**ID:** REQ-OBA-006

Each array element is a Nextcloud group ID (`gid`) string. The
property is optional in the schema so that legacy Applications
created by spec #1's repair step (the seeded `hello-world`
Application) remain schema-valid; a migration step (see
REQ-OBA-007) populates a default value for every existing
Application on apply. New Applications created after this spec
lands carry `permissions` from the moment of creation by virtue of
REQ-OBRBAC-001 in the `buildiq-rbac` capability. The Buildiq
repair step that imports the register configuration SHALL update
the schema in place idempotently via
`ConfigurationService::importFromApp()` (memory rule). No new
schema is introduced; the `permissions` property is a declarative
addition to `Application` per ADR-031 (no service class).

#### Scenario: Schema declares the permissions property after install

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheOptionalApplicationPropertiesAreDeclared (phpunit)

- **WHEN** the Buildiq app is installed (or upgraded) and its
  repair step runs
- **THEN** the `Application` schema in the `buildiq` register
  exposes the `permissions` property with the shape above
- **AND** the property is omittable (legacy Application objects
  without it remain schema-valid)

#### Scenario: Saving an Application with a permissions block round-trips

@e2e exclude the schema accepts the block, covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit, data set 'a permissions block'); storing and returning it is OpenRegister's own behaviour and needs a live stack

- **WHEN** a client PUTs an Application via OR REST with
  `permissions = { owners: ["team-alpha"], editors: ["qa-alpha"], viewers: [] }`
- **THEN** OR persists the object and a subsequent GET returns the
  same `permissions` block byte-for-byte

#### Scenario: Saving with extra properties is rejected

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testAPermissionsBlockWithAnUnknownKeyIsRefused (phpunit)

- **WHEN** a client PUTs an Application with
  `permissions = { owners: ["x"], admins: ["y"] }` (note the
  unknown `admins` key)
- **THEN** OR rejects the save with a 4xx citing the unknown
  property under `permissions`

### Requirement: Migration populates permissions for pre-existing Applications

The Buildiq repair step SHALL include an idempotent migration
that, for every existing `Application` object whose `permissions`
property is missing or null, populates `permissions.owners` with the
system organisation's `admin` group, and sets `editors` and
`viewers` to empty arrays. The migration SHALL skip any Application
that already has a non-empty `permissions.owners`. The seeded
`hello-world` Application from spec #1 (which has no `permissions`
field) is the canonical case the migration covers; after this
spec's apply phase, every Application in every installed instance
has a populated `permissions` field.

**ID:** REQ-OBA-007

#### Scenario: Pre-existing Application receives a default permissions block

- **GIVEN** an existing Application with `slug: hello-world` and no
  `permissions` field (the spec #1 seed)
- **WHEN** this spec's repair step runs
- **THEN** the Application's `permissions.owners` contains the
  `admin` group of its organisation
- **AND** `permissions.editors = []` and `permissions.viewers = []`

#### Scenario: Migration is idempotent

- **WHEN** the migration runs a second time on an already-migrated
  install
- **THEN** no Application is changed
- **AND** no duplicate audit entries are produced

### Requirement: Application carries a productionVersion relation

The `Application` schema SHALL be extended with a `productionVersion` property of
type relation (OR's first-class relation type — not a raw UUID string per ADR-002
§Decision). The relation SHALL point at exactly one `ApplicationVersion` row.
The property SHALL be optional (an Application that has not yet had its production
version chosen — e.g. immediately after creation, before the creation wizard
finishes — carries no `productionVersion`).

When populated, `productionVersion` SHALL satisfy the integrity guard in
`application-versions`/REQ-OBV-105: the referenced ApplicationVersion's
`application` relation MUST point back at this Application. Mismatched pointers
SHALL be rejected with a 422 response.

**ID:** REQ-OBA-008

#### Scenario: Schema declares productionVersion as an optional relation

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testProductionVersionIsAnOptionalRelation (phpunit)

- **WHEN** the Buildiq repair step runs and imports the Application schema
- **THEN** the imported schema exposes `productionVersion` as a relation property
  referencing `applicationVersion`
- **AND** the property is omittable

#### Scenario: Pointing at a foreign ApplicationVersion is rejected

- **GIVEN** an Application X and an ApplicationVersion V whose `application`
  relation points at a different Application Y
- **WHEN** a client saves `X.productionVersion = V`
- **THEN** the response is `422` citing the back-reference mismatch
- **AND** X's `productionVersion` is unchanged

### Requirement: AppOverride schema is removed in favour of hybrid Applications

The `AppOverride` schema SHALL be removed from `lib/Settings/openbuild_register.json` in
this change (clean break) — fleet-app customizations are stored exclusively as hybrid
`Application` records (`appType: "hybrid"`) per the `unified-app-model` capability. The
removal SHALL be ordered after the migration (which copies every `AppOverride` row into a
hybrid Application and then deletes the source row), so no readable data is orphaned. The
`/api/app-overrides/{appId}` shim SHALL source its delta solely from the hybrid
Application — there is no legacy `AppOverride` read path.

**ID:** REQ-OBA-009

#### Scenario: AppOverride schema is absent after migration

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheRegisterHasNoAppOverrideSchema and tests/Unit/Service/AppOverrideServiceTest.php::testFindByAppIdReturnsVersionDelta (phpunit)

- **WHEN** the Buildiq register is imported after this change and the migration has run
- **THEN** the `buildiq` register SHALL NOT contain an `AppOverride` schema
- **AND** every former override SHALL be readable as a hybrid `Application`
- **AND** the `/api/app-overrides/{appId}` shim SHALL resolve its delta from the hybrid
  Application without any legacy fallback

### Requirement: Application schema carries an optional dataRegisters binding array

The system SHALL extend the `Application` schema in
`lib/Settings/openbuild_register.json` (via a `register.d/` fragment per
ADR-037 — see design.md Decision 2) with an optional `dataRegisters` array
property, sibling to `baseRef`, of shape:

```json
{
  "dataRegisters": {
    "type": "array",
    "default": [],
    "items": {
      "type": "object",
      "required": ["register"],
      "additionalProperties": false,
      "properties": {
        "register": { "type": "string", "pattern": "^[a-z0-9][a-z0-9-]*[a-z0-9]$" },
        "label": { "type": "string" }
      }
    }
  }
}
```

Each entry names a shared, non-versioned OpenRegister register (by slug)
that the `Application` binds to alongside its own per-version register
(`ApplicationVersion.register`, ADR-002). `dataRegisters` is declarative
schema metadata only (ADR-031) — this requirement introduces no service
class, no route, and no validation that a referenced register slug exists in
OpenRegister at save time (see design.md Non-Goals). This is the schema
surface SPECTR-NEXTCLOUD-PLAN.md §4.2 / hydra ADR-050 decision #2 locks for
Buildiq; the consumers (builder pickers, promotion-skip regression
coverage, export inclusion, designer UI) are out of scope for this
requirement and land in the follower spec `data-registers-runtime`.

**ID:** REQ-OBA-010

#### Scenario: Schema declares dataRegisters after install

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheOptionalApplicationPropertiesAreDeclared (phpunit)

- **WHEN** the Buildiq app is installed (or upgraded) and its repair step
  runs
- **THEN** the `Application` schema in the `buildiq` register exposes the
  `dataRegisters` property with the shape above
- **AND** the property is omittable — existing Application objects created
  before this change remain schema-valid

#### Scenario: Saving an Application with a dataRegisters binding round-trips

@e2e exclude the schema accepts the binding, covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit, data set 'one data register binding'); storing and returning the array is OpenRegister's own behaviour and needs a live stack

- **WHEN** a client PUTs an Application via OR REST with
  `dataRegisters = [{ "register": "spectr", "label": "Spectr market intelligence data" }]`
- **THEN** OR persists the object and a subsequent GET returns the same
  `dataRegisters` array byte-for-byte

#### Scenario: Saving an Application with multiple bindings round-trips

@e2e exclude the schema accepts both bindings, covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit, data set 'two data register bindings'); storing and returning the array in order is OpenRegister's own behaviour and needs a live stack

- **WHEN** a client PUTs an Application via OR REST with
  `dataRegisters = [{ "register": "brp-personen" }, { "register": "bag-adressen", "label": "BAG adressen" }]`
- **THEN** OR persists the object and a subsequent GET returns both entries,
  in order, byte-for-byte
- **AND** the entry without a `label` round-trips with no `label` key present

#### Scenario: Application without dataRegisters is still accepted

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit)

- **WHEN** a client saves an Application that omits `dataRegisters` entirely
- **THEN** OR persists the object and returns 2xx — the property is optional
  and defaults to an empty array on read

#### Scenario: Binding missing the required register slug is rejected

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaRefusesTheObject (phpunit)

- **WHEN** a client PUTs an Application with
  `dataRegisters = [{ "label": "No slug given" }]` (missing the required
  `register` key)
- **THEN** OR rejects the save with a 4xx citing the missing `register`
  property under the failing array index

#### Scenario: Binding with an unrecognised sub-property is rejected

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaRefusesTheObject (phpunit)

- **WHEN** a client PUTs an Application with
  `dataRegisters = [{ "register": "spectr", "readOnly": true }]` (note the
  unknown `readOnly` key)
- **THEN** OR rejects the save with a 4xx citing the unknown property under
  the failing `dataRegisters` array entry

#### Scenario: Register slug pattern is enforced

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaRefusesTheObject (phpunit)

- **WHEN** a client PUTs an Application with
  `dataRegisters = [{ "register": "Not_A-Valid-Slug!" }]`
- **THEN** OR rejects the save with a 4xx citing the `register` value as not
  matching the kebab-case pattern

### Requirement: Application schema carries GitHub linkage fields

The `Application` schema in `lib/Settings/openbuild_register.json` SHALL be
extended with two optional, additive top-level properties that record the app's
GitHub home:

- `githubRepo` — object `{ owner: string, name: string }` naming the GitHub
  repository the app is linked to (its round-trip home). Optional.
- `githubDefaultBranch` — string, the branch that push/pull operations target
  (resolved from the repo's default branch at link time, admin-overridable).
  Optional.

Both properties SHALL be omittable so that every existing `Application` object
(including the seeded `hello-world` app) remains schema-valid without a data
migration. The properties are purely declarative (stored data, no state machine,
no calculation) per ADR-031 — no service class is introduced by this requirement.
They are set by the owner round-trip capability (`github-app-sync`) and read by
the shop and sync surfaces; a runtime that never touches GitHub never populates
them. The schema SHALL be re-imported via the existing repair step
(`ConfigurationService::importFromApp()`), gated by an `info.xml` + schema-version
bump per the OpenRegister version-gate rule.

**ID:** REQ-OBA-011

#### Scenario: Schema declares the GitHub linkage fields after install

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheOptionalApplicationPropertiesAreDeclared (phpunit)

- **WHEN** the Buildiq repair step runs (fresh install or upgrade)
- **THEN** the `Application` schema in the `buildiq` register exposes optional
  `githubRepo` (`{ owner, name }`) and `githubDefaultBranch` properties
- **AND** an Application object that omits both remains schema-valid

#### Scenario: Saving an Application with a githubRepo round-trips

- **WHEN** a client saves an Application with
  `githubRepo = { owner: "conduction", name: "permit-tracker" }` and
  `githubDefaultBranch = "main"`
- **THEN** OR persists the object and a subsequent GET returns the same
  `githubRepo` and `githubDefaultBranch` values

#### Scenario: Legacy Application without linkage fields stays valid

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheOptionalApplicationPropertiesAreDeclared (phpunit)

- **GIVEN** an existing Application (e.g. the seeded `hello-world`) with no
  `githubRepo` or `githubDefaultBranch`
- **WHEN** this change's repair step re-imports the schema
- **THEN** the Application remains schema-valid and unmodified (the fields are
  omittable; no migration back-fills them)

### Requirement: Manifest-carrying schema declares optional baseRef and manifestDelta

The system SHALL declare two optional, additive top-level properties, `baseRef` and
`manifestDelta`, on the manifest-carrying schema (`ApplicationVersion` per ADR-002,
where the `manifest` blob lives) in `lib/Settings/openbuild_register.json`. An object
that omits both SHALL be valid, and the existing `manifest` blob property SHALL remain
on the schema for legacy and standalone apps.

#### Scenario: The two properties carry the delta contract's shape

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheDeltaPropertiesCarryTheContractShape (phpunit)

- **WHEN** the manifest-carrying schema in `lib/Settings/openbuild_register.json` is read
- **THEN** `baseRef` SHALL be a structured reference identifying what the design extends (an OpenBuilt template, another OpenBuilt app, or a fleet app's bundled manifest), with an optional pin to a specific base version
- **AND** `manifestDelta` SHALL be an object carrying the keyed structural delta (page entries keyed by `page.id`, widget entries keyed by `widget.id`, the `{ "$op": "remove" }` deletion marker and the optional `__order` reorder key) as defined by the `@conduction/nextcloud-vue` `manifest-delta-merge-and-flex-columns` contract

#### Scenario: Object with baseRef and manifestDelta is accepted

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit)

- **WHEN** a client saves a manifest-carrying object with a `baseRef` and a
  `manifestDelta` (and no whole-manifest blob)
- **THEN** OR persists the object and returns 2xx with no validation error

#### Scenario: Object without delta fields is still accepted

@e2e exclude covered by tests/Unit/Settings/ApplicationSchemaContractTest.php::testTheSchemaAcceptsTheObject (phpunit)

- **WHEN** a client saves a manifest-carrying object that omits both `baseRef` and
  `manifestDelta` and carries only a `manifest` blob
- **THEN** OR persists the object and returns 2xx — the new fields are optional and the
  blob remains the resolution source

#### Scenario: Resolved manifest validates against the canonical schema

- **WHEN** a `baseRef` + `manifestDelta` object is resolved into a merged manifest
- **THEN** the merged manifest SHALL validate against the canonical app-manifest schema
  at `@conduction/nextcloud-vue/src/schemas/app-manifest.schema.json`

### Requirement: Delta storage replaces the whole-manifest blob for delta-mode apps

For an app that extends a base, the manifest-carrying object SHALL store the
`baseRef` + `manifestDelta` pair instead of a frozen whole-manifest blob. The stored
`manifestDelta` SHALL be the minimal keyed diff between the resolved base and the edited
manifest (the `diffManifest` output), so the stored object does not duplicate base
content that is unchanged.

#### Scenario: Editing one page stores a minimal delta, not a full blob

- **WHEN** a delta-mode app changes one page and the change is persisted
- **THEN** the stored `manifestDelta` SHALL contain only the changed entry keyed by its
  id
- **AND** the object SHALL NOT store a whole-manifest blob duplicating the unchanged base
  pages

### Requirement: Installing a linked app provisions its bound infrastructure

Installing an application from a linked GitHub repository SHALL provision the registers and
connectors the application is bound to, not only its manifest. An installed application
whose bindings resolve to nothing is not installed.

The install response SHALL carry a `channels` report so that the caller can distinguish an
application that is installed and runnable from one that is installed but missing the
infrastructure or credentials it needs.

#### Scenario: An installed application resolves its bindings
- **WHEN** an application declaring one bound data register and four connector kinds is
  installed from its repository onto a clean instance
- **THEN** the bound register exists on the instance
- **AND** every declared connector resolves at its published UUID
- **AND** the response `channels` report accounts for every declared item

#### Scenario: A partially installable application says so
- **WHEN** the same application is installed onto an instance without `openconnector`
- **THEN** the response reports the connectors channel as skipped with its reason
- **AND** the caller can tell from the response that the application is not yet runnable
