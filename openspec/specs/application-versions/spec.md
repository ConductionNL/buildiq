---
status: in-progress
---

# application-versions Specification

**OpenSpec changes**: [layered-versioned-app-deltas](../../changes/layered-versioned-app-deltas/), [version-lifecycle-and-switcher](../../changes/archive/2026-06-26-version-lifecycle-and-switcher/) _(archived 2026-06-26)_, [github-app-repo-format](../../changes/archive/2026-11-21-github-app-repo-format/) _(archived 2026-11-21)_, [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

## Purpose

@e2e exclude pure-backend schema/lifecycle/CRUD spec — all scenarios are OR REST contracts and service-layer logic verified by Newman/PHPUnit; no UI surface in this spec

Defines the `ApplicationVersion` schema and its lifecycle — the deployable runtime
half of ADR-002's two-object versioning model (`Application` logical + N
`ApplicationVersion` deployable). Each version owns its own per-version OR register
so production data is structurally isolated from dev/staging data, declares its own
`draft → published → archived` lifecycle (publishing now lives per-version, not on
Application), enforces a cycle-free linear `promotesTo` chain, auto-bumps `semver`
on manifest content changes, and exposes a CRUD endpoint family that the creation
wizard and detail page surfaces consume. `Application.productionVersion` becomes
the explicit production pointer, set by admin action and ownership-validated on
every save.

## Requirements

### Requirement: ApplicationVersion schema declared in OpenRegister

The system SHALL declare an `ApplicationVersion` schema in
`lib/Settings/openbuild_register.json` under the `buildiq` register namespace
(Schema.org analogue: `SoftwareApplication`). The schema SHALL define properties:

- `name` (string, required) — human-readable display label set by the admin
  (e.g. `"Production"`, `"Staging"`, `"Development"`).
- `slug` (string, required, kebab-case pattern `^[a-z0-9][a-z0-9-]*[a-z0-9]$`,
  min 2, max 48) — URL-safe form (e.g. `"production"`, `"staging"`, `"development"`).
- `manifest` (object, required) — the JSON manifest blob, validated against
  `@conduction/nextcloud-vue/src/schemas/app-manifest.schema.json` v1.4.0+.
- `register` (string, required) — name of the per-version OR register that holds
  this version's schemas and objects. Convention:
  `buildiq-{appSlug}-{versionSlug}` (e.g. `buildiq-hello-world-production`).
  Actual register provisioning is out of scope for this spec and owned by the
  creation-wizard capability.
- `semver` (string, required, pattern
  `^[0-9]+\\.[0-9]+\\.[0-9]+(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$`) —
  this version's semantic version. Initial value `0.1.0`.
- `status` (string, enum `draft | published | archived`, default `draft`) — lifecycle
  state, per-version.
- `application` (relation → Application, required) — back-reference to the parent
  Application.
- `promotesTo` (relation → ApplicationVersion, optional) — single optional downstream
  in the linear promotion chain. Terminal versions have `promotesTo: null`.

The schema SHALL be imported into OpenRegister at app install / post-migration time
via `ConfigurationService::importFromApp()` in the existing repair step.

**ID:** REQ-OBV-101

#### Scenario: Schema is available after install

@e2e exclude covered by tests/Unit/Settings/ApplicationVersionSchemaDeclarationTest.php::testTheSchemaIsListedInTheBuildiqRegisterWithItsProperties (phpunit)

- **WHEN** the Buildiq repair step runs on a fresh install
- **THEN** OpenRegister exposes the `buildiq/applicationVersion` schema with the
  declared properties
- **AND** the schema appears in OR's standard schema listing for the `buildiq`
  register namespace

#### Scenario: ApplicationVersion row is created via OR REST

- **WHEN** a client POSTs a payload (carrying `name`, `slug`, `manifest`, `register`,
  `semver`, `status`, and an `application` relation) to OR's REST endpoint for the
  `buildiq/applicationVersion` namespace
- **THEN** OR persists the object, returns 201, and the returned object carries an
  OR-assigned `uuid` and the submitted fields

### Requirement: Initial semver is 0.1.0 on creation

The system SHALL set `semver` to the plain string `0.1.0` on every newly created
`ApplicationVersion` row that does not supply a `semver` value at creation time. No
prerelease tag, no build metadata. The default applies whether the row is created by
the creation wizard, by the API directly, or by any other consumer.

**ID:** REQ-OBV-102

#### Scenario: Fresh ApplicationVersion defaults to 0.1.0

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveCreateDefaultsSemverAndStampsHash (phpunit)

- **GIVEN** a client creates a new ApplicationVersion without supplying `semver`
- **WHEN** the create succeeds
- **THEN** the persisted row's `semver` is the literal string `0.1.0`

#### Scenario: Explicit semver at creation is honoured

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveCreateKeepsAnExplicitSemver (phpunit)

- **WHEN** a client creates an ApplicationVersion with `semver: 2.5.0`
- **THEN** the persisted row's `semver` is `2.5.0` (the auto-bump does not override
  an explicitly-supplied value at creation)

### Requirement: Manifest content change auto-bumps the patch component

The system SHALL maintain `ApplicationVersion.semver` by patch-bumping it whenever
the saved `manifest` content differs from the previously-saved `manifest` content.
The comparison SHALL be a stable SHA-256 hash over the canonicalised JSON of
`manifest` (recursively sorted keys, no whitespace, normalised number/string
encoding). The previous hash SHALL be persisted on the row in a mapper-internal
`manifestHash` field. Saves that change ONLY metadata (`name`, `description`,
`register`, `permissions`, or any non-`manifest` property) SHALL NOT bump `semver`.
The bump increments the patch component (e.g. `0.1.0 → 0.1.1`, `1.4.7 → 1.4.8`).
Minor and major bumps remain manual (explicit `semver` value on the save payload).

**ID:** REQ-OBV-103

The hash-diff logic SHALL live in `ApplicationVersionService::onSave()`, called on
the existing OR save path (per ADR-031 §Exceptions(2) — stateful diff is outside
declarative calc vocabulary).

#### Scenario: Manifest content change bumps patch

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveManifestChangeBumpsPatch (phpunit)

- **GIVEN** an ApplicationVersion with `semver: 0.1.0` and a stored `manifestHash`
- **WHEN** a client saves the same row with a manifest whose canonical-JSON hash
  differs from the stored hash
- **THEN** the persisted `semver` is `0.1.1`
- **AND** the persisted `manifestHash` matches the new manifest's canonical hash

#### Scenario: Metadata-only change does not bump

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveMetadataOnlyEditDoesNotBump (phpunit)

- **GIVEN** an ApplicationVersion with `semver: 0.2.3` and an unchanged manifest
- **WHEN** a client saves the row with only `name` and `description` modified (the
  `manifest` blob is byte-identical to the previously-saved one)
- **THEN** the persisted `semver` remains `0.2.3`
- **AND** the persisted `manifestHash` is unchanged

#### Scenario: Whitespace-only manifest change does not bump

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveReorderedManifestDoesNotBump (phpunit)

- **GIVEN** an ApplicationVersion with `semver: 0.1.5`
- **WHEN** a client saves the row with a manifest that re-orders keys but has
  identical semantic content (the canonicalised JSON is byte-equal)
- **THEN** the persisted `semver` remains `0.1.5`

### Requirement: Cycle prevention on the promotesTo chain

The system SHALL reject any `ApplicationVersion` save where setting `promotesTo`
would create a cycle in the linear promotion chain. The check SHALL walk
`promotesTo` forward from the proposed target up to a hard cap of 100 hops; if the
current row's `uuid` is encountered along the walk, the save is rejected with a
422 response naming the conflict. Self-loops (`promotesTo` equal to the current
row's `uuid`) SHALL be rejected by an `x-openregister-validations` same-row check.
Broader cycle detection SHALL run as
`ApplicationVersionService::guardNoCycle()` (per ADR-031 §Exceptions(1) —
cross-row validation).

**ID:** REQ-OBV-104

#### Scenario: Self-loop is rejected

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testGuardNoCycleRejectsSelfLoop and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testACyclicPromotesToIsRefusedBeforeAnySave (phpunit)

- **WHEN** a client saves an ApplicationVersion with `promotesTo` pointing at its
  own `uuid`
- **THEN** the save fails with 422 citing the self-reference
- **AND** no row is updated

#### Scenario: Indirect cycle is rejected

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testGuardNoCycleDetectsIndirectCycle and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testACyclicPromotesToIsRefusedBeforeAnySave (phpunit)

- **GIVEN** three ApplicationVersion rows A, B, C with `A → B → C` (chain via
  `promotesTo`)
- **WHEN** a client saves C with `promotesTo = A`
- **THEN** the save fails with 422 citing the cycle through B
- **AND** no row is updated

#### Scenario: Valid linear extension succeeds

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testGuardNoCycleAcceptsLinearExtension (phpunit)

- **GIVEN** three ApplicationVersion rows A, B, C where A and B already form
  `A → B` and C has no `promotesTo`
- **WHEN** a client saves B with `promotesTo = C`
- **THEN** the save succeeds (`A → B → C`)

### Requirement: Production version is set explicitly on Application

The `Application.productionVersion` relation pointer SHALL be set explicitly by the
admin (e.g. via the creation wizard's preset or the detail-page version switcher,
both out of scope for this spec). It SHALL NOT be derived from chain terminality.
This survives chain reshaping — inserting or removing versions in the chain SHALL
NOT cause `productionVersion` to silently change.

On every Application save (or `productionVersion` change), the system SHALL verify
that the referenced ApplicationVersion's `application` relation points back at this
Application. Mismatches SHALL be rejected with a 422 response. Implementation:
`ApplicationVersionService::guardProductionVersionOwnership()`, invoked from the
Application pre-save path (per ADR-031 §Exceptions(1) — cross-row).

**ID:** REQ-OBV-105

#### Scenario: Setting productionVersion to a valid version succeeds

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testGuardProductionVersionOwnershipAcceptsValidVersion (phpunit)

- **GIVEN** an Application X and an ApplicationVersion V whose `application` points
  at X
- **WHEN** a client sets `X.productionVersion = V`
- **THEN** the save succeeds

#### Scenario: Setting productionVersion to a foreign version is rejected

@e2e exclude covered in part by tests/Unit/Service/ApplicationVersionServiceTest.php::testGuardProductionVersionOwnershipRejectsForeignVersion (the guard refuses with "back-reference mismatch") and tests/Unit/Listener/ProductionVersionGuardListenerTest.php::testStopsPropagationOnGuardFailure (the listener stops the save when the guard fails); the 422 itself is OpenRegister's answer to the stopped save and is not asserted here (phpunit)

- **GIVEN** an Application X and an ApplicationVersion V whose `application` points
  at a different Application Y
- **WHEN** a client sets `X.productionVersion = V`
- **THEN** the save fails with 422 citing the back-reference mismatch
- **AND** X's `productionVersion` is unchanged

#### Scenario: Inserting an intermediate version does not change productionVersion

- **GIVEN** an Application X with `productionVersion = V_prod` and a chain
  `V_dev → V_prod`
- **WHEN** the admin inserts a new ApplicationVersion `V_stage` with
  `V_dev.promotesTo = V_stage` and `V_stage.promotesTo = V_prod`
- **THEN** `X.productionVersion` is still `V_prod`

### Requirement: Lifecycle on ApplicationVersion drives BuiltAppRoute upsert

The `ApplicationVersion` schema SHALL declare its state machine via
`x-openregister-lifecycle` with states (`draft`, `published`, `archived`) and
transitions (`draft → published`, `published → archived`, `archived → draft`). The
`on_transition` action on the `draft → published` edge SHALL upsert a
`BuiltAppRoute` row keyed by the parent Application's `slug` and pointing at the
parent Application's `uuid`. This action is **relocated** from the Application
schema (chain spec `buildiq-application-register` REQ-OBA-004) — published-ness
is per-version under the new model.

**ID:** REQ-OBV-106

#### Scenario: Publishing an ApplicationVersion upserts BuiltAppRoute

@e2e exclude covered in part by tests/Unit/ApplicationVersionLifecycleSchemaTest.php::testPublishUpsertsBuiltAppRoute (phpunit): the publish transition declares the upsert of the BuiltAppRoute keyed on the slug, with the application uuid in its payload; the row itself is written by OpenRegister and no test here runs the transition

- **GIVEN** an Application `<slug>` with at least one ApplicationVersion in
  `draft`
- **WHEN** an authorised user transitions that ApplicationVersion from `draft` to
  `published`
- **THEN** a `BuiltAppRoute` row exists with `slug: <slug>` and `applicationUuid`
  matching the parent Application's `uuid`

#### Scenario: Disallowed transition is rejected

@e2e exclude covered in part by tests/Unit/ApplicationVersionLifecycleSchemaTest.php::testDisallowedTransitionIsAbsent and ::testThreeTransitionsAreDeclared (phpunit): the lifecycle declares only draft to published, published to archived and the reopen, so draft to archived does not exist; OpenRegister enforces the refusal and no test here attempts it

- **WHEN** a client attempts a transition not declared on the lifecycle (e.g.
  `draft → archived` directly)
- **THEN** the system returns a 4xx error
- **AND** the version's `status` is unchanged
- **AND** no audit entry is recorded

### Requirement: ApplicationVersion CRUD endpoints

The system SHALL expose `ApplicationVersionsController` at
`/index.php/apps/buildiq/api/applications/{slug}/versions` with the following
methods:

- `GET /` — list ApplicationVersions for the named Application (filtered by the
  parent Application's `slug`).
- `GET /{versionSlug}` — fetch one ApplicationVersion by `slug`.
- `POST /` — create a new ApplicationVersion. When the create payload does NOT supply a
  `register` value, the create path SHALL inherit the `register` of the parent
  Application's current production version (`Application.productionVersion.register`) so
  the new version SHARES production's data register (manifest-only versioning, design.md
  Decision 2). When the payload DOES supply a `register`, that value SHALL be honoured
  unchanged (the per-version register convention remains available for the creation
  wizard / promotion paths). The create path SHALL NOT mint an
  `buildiq-{appSlug}-{versionSlug}` register on this UI's behalf.
- `PUT /{versionSlug}` — update one ApplicationVersion. Triggers the semver
  auto-bump (REQ-OBV-103) and cycle guard (REQ-OBV-104).
- `DELETE /{versionSlug}?strategy=<delete-now|orphan-grace|keep-register>` —
  delete one ApplicationVersion using the named strategy (see REQ-OBV-108).

All endpoints SHALL carry `#[NoAdminRequired]` and SHALL respect the parent
Application's `permissions` RBAC block (owners/editors for write, viewers for
read). All endpoints SHALL be registered in `appinfo/routes.php`.

**ID:** REQ-OBV-107

#### Scenario: List endpoint returns versions for one app

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsRowsTest.php::testIndexListsOnlyThisApplicationsVersions (phpunit)

- **WHEN** an authenticated user with viewer access GETs
  `/api/applications/hello-world/versions`
- **THEN** the response is `200 application/json` with an array of ApplicationVersion
  rows whose `application` relation points at the `hello-world` Application

#### Scenario: Cross-app slug returns no versions

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testAnUnknownApplicationIs404 (phpunit)

- **WHEN** an authenticated user GETs `/api/applications/<slug>/versions` for a
  slug that has no Application
- **THEN** the response is `404`

#### Scenario: Create returns 201 with auto-defaulted semver

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testCreateBindsTheApplicationAndAnswers201 and tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveCreateDefaultsSemverAndStampsHash (phpunit)

- **WHEN** an authenticated owner POSTs a valid ApplicationVersion payload omitting
  `semver`
- **THEN** the response is `201` and the returned row has `semver: "0.1.0"`

#### Scenario: Create without a register inherits the production register

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testCreateInheritsTheInlineProductionRegister (phpunit)

- **GIVEN** an Application `hello-world` whose production version's `register` is
  `buildiq-hello-world-production`
- **WHEN** an authenticated owner POSTs a create payload that omits `register`
- **THEN** the created ApplicationVersion's `register` is
  `buildiq-hello-world-production` (inherited from the production version)
- **AND** no new register is provisioned

#### Scenario: Create with an explicit register honours the supplied value

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testCreateBindsTheApplicationAndAnswers201 (phpunit)

- **WHEN** an authenticated owner POSTs a create payload carrying
  `register: "buildiq-hello-world-staging"`
- **THEN** the created ApplicationVersion's `register` is
  `buildiq-hello-world-staging` (the supplied value is not overridden)

### Requirement: Version-deletion endpoint accepts a strategy

The system SHALL accept the `?strategy=` query parameter on `DELETE` with three
values:

- `delete-now` — drop the per-version register named in
  `ApplicationVersion.register` (and every object inside it) immediately, then
  delete the ApplicationVersion row.
- `orphan-grace` — mark the per-version register as orphaned (set an orphan flag
  on the register row, e.g. `_self.orphanedAt = <ISO timestamp>` or an equivalent
  mechanism exposed by the OR floor), delete the ApplicationVersion row, leave the
  register data intact. A background job (out of scope for this spec) prunes
  orphaned registers after 30 days.
- `keep-register` — delete the ApplicationVersion row only; leave the register
  untouched for manual recovery.

The endpoint SHALL reject deletion of the ApplicationVersion currently pointed at
by `Application.productionVersion` with a 422 response naming the constraint.
Strategy-branching logic lives in
`ApplicationVersionService::deleteVersion($versionUuid, $strategy)`.

**ID:** REQ-OBV-108

#### Scenario: delete-now drops the register and the version row

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testDeleteVersionDeleteNowDropsRegister and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testDestroyDeletesWithTheStrategy (phpunit)

- **GIVEN** an ApplicationVersion `V` whose `register` is `buildiq-<slug>-staging`
  and at least one object inside that register
- **WHEN** an authenticated owner sends `DELETE …/versions/staging?strategy=delete-now`
- **THEN** the per-version register `buildiq-<slug>-staging` no longer exists
- **AND** the ApplicationVersion row `V` no longer exists
- **AND** the response is `204`

#### Scenario: orphan-grace flags the register and drops the version row

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testDeleteVersionOrphanGraceStampsRegisterConfiguration and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testDestroyDeletesWithTheStrategy (phpunit)

- **WHEN** an authenticated owner sends
  `DELETE …/versions/staging?strategy=orphan-grace`
- **THEN** the per-version register row carries an orphan-mark flag with a
  timestamp
- **AND** the ApplicationVersion row no longer exists
- **AND** the register's objects remain intact

#### Scenario: keep-register drops only the version row

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testDeleteVersionKeepRegisterDoesNotDropRegister and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testDestroyDeletesWithTheStrategy (phpunit)

- **WHEN** an authenticated owner sends
  `DELETE …/versions/staging?strategy=keep-register`
- **THEN** the per-version register and its objects remain untouched
- **AND** the ApplicationVersion row no longer exists

#### Scenario: Deleting the production version is rejected

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testDeleteVersionRefusesProductionVersion and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testDestroyRefusalsMapToTheirCodes (phpunit)

- **GIVEN** an Application X with `productionVersion = V_prod`
- **WHEN** a client sends `DELETE …/versions/<V_prod's slug>?strategy=delete-now`
- **THEN** the response is `422` citing the production-version constraint
- **AND** neither `V_prod` nor its register is modified

#### Scenario: Missing or unknown strategy is rejected

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testDestroyWithoutAStrategyIs400 and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testDestroyRefusalsMapToTheirCodes (phpunit)

- **WHEN** a client sends `DELETE …/versions/staging` without a `strategy` query
  param (or with an unknown value)
- **THEN** the response is `400` citing the missing/invalid strategy

### Requirement: Release endpoint sets production, publishes, and demotes the previous production

The system SHALL expose an owner-only release operation on the parent Application that, for
a chosen `ApplicationVersion`, atomically in intent:

1. verifies the caller is an **owner** of the parent Application (reusing the
   `ApplicationPublishController` owner gate / `ApplicationVersionOwnerGuard`); a
   non-owner SHALL receive `403`. Nextcloud admins SHALL NOT be auto-granted.
2. transitions the chosen version `draft → published` via the existing per-version
   `x-openregister-lifecycle` (firing the BuiltAppRoute upsert, REQ-OBV-106). If the
   chosen version is already `published`, this step is a no-op.
3. sets `Application.productionVersion` to the chosen version's uuid, validated by
   `ApplicationVersionService::guardProductionVersionOwnership` (back-reference check;
   mismatch → `422`).
4. demotes the previously production version (if any and if different) by setting its
   `status` to `archived`, so it no longer holds the production role. A previous
   production that is still a `draft` (an unpublished version serving as production —
   the common seed state) is NOT archived, because `x-openregister-lifecycle` has no
   `draft → archived` transition; it is demoted by the pointer move alone and left as a
   `draft` the maintainer can keep editing or delete. Only a `published` previous
   production transitions to `archived`.

After a successful release exactly one version is the Application's production version
(single-production invariant) — enforced by the single-valued `productionVersion`
pointer regardless of the previous production's resulting status. The endpoint SHALL be registered in `appinfo/routes.php` and
SHALL carry `#[NoAdminRequired]` (the owner check lives in the method body).

The endpoint SHALL NOT drop or mint any register. When the chosen version shares
production's register (the manifest-only case), the demoted previous production keeps its
register row untouched.

**ID:** REQ-OBV-110

#### Scenario: Owner releases a draft to production

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testReleaseVersionPublishesPointsAndArchivesPrevious and tests/Unit/Controller/ApplicationVersionsControllerTest.php::testReleaseOwnerReturns200 (phpunit)

- **GIVEN** an Application X with `productionVersion = V_old` (`V_old.status: published`)
  and a draft `V_new` whose `application` points at X
- **WHEN** an owner calls the release endpoint for `V_new`
- **THEN** the response is `200`
- **AND** `X.productionVersion` is `V_new`
- **AND** `V_new.status` is `published`
- **AND** `V_old.status` is `archived`

#### Scenario: Releasing when the previous production is an unpublished draft

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceEdgeCoverageTest.php::testAPreviousProductionThatIsMissingOrDraftIsNotArchived (phpunit)

- **GIVEN** an Application X whose `productionVersion = V_old` and `V_old.status: draft`
  (an unpublished version serving as production — the seed state) and a draft `V_new`
- **WHEN** an owner releases `V_new`
- **THEN** `X.productionVersion` is `V_new` and `V_new.status` is `published`
- **AND** `V_old.status` remains `draft` (no `draft → archived` transition exists; it is
  demoted by the pointer move alone)
- **AND** exactly one production version exists (the single-valued pointer)

#### Scenario: Release of a foreign version is rejected

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testReleaseVersionRejectsForeignVersion and tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testReleaseOutcomesForAnOwnerGroup (phpunit)

- **GIVEN** a version `V_foreign` whose `application` points at a different Application Y
- **WHEN** an owner of X calls the release endpoint for `V_foreign`
- **THEN** the response is `422` citing the back-reference mismatch
- **AND** `X.productionVersion` is unchanged

#### Scenario: Non-owner is rejected

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testReleaseIsOwnerOnly (phpunit)

- **GIVEN** a caller listed in `permissions.editors` (not `owners`) on Application X
- **WHEN** the caller calls the release endpoint
- **THEN** the response is `403`
- **AND** no version status or production pointer is changed

#### Scenario: Nextcloud admin without owner role is rejected

@e2e exclude covered by tests/Unit/Controller/ApplicationVersionsControllerBehaviourTest.php::testANextcloudAdminWhoIsNoOwnerCannotRelease (phpunit)

- **GIVEN** a Nextcloud admin who is NOT in X's `permissions.owners`
- **WHEN** the admin calls the release endpoint
- **THEN** the response is `403` (admin power does NOT auto-grant release)

### Requirement: Delete must not drop a register shared with production

The system SHALL NOT drop a register that is shared with production. When an
`ApplicationVersion`'s `register` is the SAME as the parent Application's
production version's `register` (the manifest-only / shared-register case, design.md
Decision 2), the deletion endpoint SHALL NOT execute the `delete-now` strategy's
register-drop step — dropping a register shared by production would destroy production
data. A `delete-now` request against such a version SHALL be treated as `keep-register`
(drop the version row only, leave the register intact), or rejected with a `422` naming
the shared-register constraint. The production version itself remains undeletable
(REQ-OBV-108).

**ID:** REQ-OBV-111

#### Scenario: delete-now on a production-shared draft does not drop the register

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testDeleteNowOnProductionSharedRegisterDoesNotDrop (phpunit)

- **GIVEN** a draft `V_draft` whose `register` equals the production version's `register`
- **WHEN** an owner sends `DELETE …/versions/<V_draft slug>?strategy=delete-now`
- **THEN** the shared register and its objects remain intact
- **AND** the `V_draft` row is removed (or the request is rejected with `422` naming the
  shared-register constraint, with nothing deleted)

#### Scenario: delete-now on a version with its own register still drops it

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testDeleteVersionDeleteNowDropsRegister (phpunit)

- **GIVEN** a version whose `register` is NOT shared with production
- **WHEN** an owner sends `DELETE …/versions/<slug>?strategy=delete-now`
- **THEN** that version's register is dropped and the version row removed (REQ-OBV-108
  behaviour unchanged)

### Requirement: ApplicationVersion declares scope and owner for per-user deltas

The system SHALL extend the `ApplicationVersion` schema in
`lib/Settings/openbuild_register.json` with two optional properties that
distinguish a shared admin delta from a per-user delta WITHOUT introducing a new
OpenRegister schema:

- `scope` (string, enum `admin | user`, default `admin`) — an
  `ApplicationVersion` with no `scope` SHALL be treated as `admin` on read
  (legacy default), preserving today's behaviour for every existing row.
- `owner` (string) — the owning Nextcloud user UID, set ONLY on `scope: user`
  rows.

The schema SHALL declare an `x-openregister-validations` same-row rule asserting
`owner != null` when `scope == 'user'`. The existing lifecycle, semver auto-bump,
cycle guard, and CRUD contract (REQ-OBV-101 … REQ-OBV-108) SHALL be unchanged
except that LIST and GET of `scope: user` rows SHALL be filtered to the owning
caller (cross-user rows are never returned).

@e2e exclude pure-backend schema/CRUD contract — the scope/owner fields, validation rule, and owner-filtered list are OR-REST + service-layer contracts verified by Newman/PHPUnit; consistent with this spec's existing backend-only posture

**ID:** REQ-OBV-109

#### Scenario: Legacy version with no scope reads as admin

@e2e exclude covered in part by tests/Unit/Lifecycle/ApplicationVersionOwnerGuardTest.php::testOwnerMayPublish and ::testEditorIsDenied (phpunit): a version payload with no `scope` is authorised by the parent Application's owner role, as an admin-scope row is; the unchanged semver behaviour is not asserted there

- **GIVEN** an existing `ApplicationVersion` row persisted before this change with
  no `scope` field
- **WHEN** the row is read
- **THEN** it is treated as `scope: admin`
- **AND** its lifecycle and semver behaviour are unchanged

#### Scenario: User-scoped row requires an owner

@e2e exclude covered by tests/Unit/Settings/RegisterValidationsTest.php::testConditionsNameTheViolation (phpunit)

- **WHEN** a client POSTs an `ApplicationVersion` with `scope: user` and no
  `owner`
- **THEN** the create is rejected by the `user-scope-requires-owner` validation
  rule

#### Scenario: List of user-scoped versions is owner-filtered

- **GIVEN** user A and user B each own a `scope: user` `ApplicationVersion` for
  the same Application
- **WHEN** user A lists the Application's versions
- **THEN** user A sees the admin version(s) and their own user version, but NOT
  user B's user version

### Requirement: ApplicationVersion carries GitHub provenance fields

The `ApplicationVersion` schema in `lib/Settings/openbuild_register.json` SHALL be
extended with two optional, additive properties that record the exact GitHub
provenance of a version:

- `commitSha` — string, the exact Git commit a version was pushed to (on publish
  to GitHub) or pulled from (on import). Optional.
- `sourceRef` — string, the branch/tag/ref a *pulled* version was imported from
  (e.g. `refs/heads/main` or a tag name). Optional.

Both properties SHALL be omittable so that every existing `ApplicationVersion`
object remains schema-valid without a data migration, and SHALL be absent on
versions with no GitHub provenance. The properties are purely declarative per
ADR-031 (stored provenance metadata, no state machine, no calculation) and SHALL
NOT alter the existing lifecycle (REQ-OBV-106) or the manifest-content semver
auto-bump (REQ-OBV-103) — a `commitSha` / `sourceRef` write is metadata and SHALL
NOT by itself bump `semver`. The schema SHALL be re-imported via
`ConfigurationService::importFromApp()`, gated by an `info.xml` + schema-version
bump per the OpenRegister version-gate rule.

**ID:** REQ-OBV-112

#### Scenario: Schema declares the provenance fields after install

@e2e exclude covered by tests/Unit/Settings/ApplicationVersionSchemaDeclarationTest.php::testTheProvenanceFieldsAreOptionalStrings (phpunit)

- **WHEN** the Buildiq repair step runs (fresh install or upgrade)
- **THEN** the `ApplicationVersion` schema exposes optional `commitSha` and
  `sourceRef` properties
- **AND** an ApplicationVersion object that omits both remains schema-valid

#### Scenario: Saving provenance fields round-trips without bumping semver

@e2e exclude covered by tests/Unit/Service/ApplicationVersionServiceTest.php::testOnSaveProvenanceOnlyEditKeepsSemver (phpunit)

- **GIVEN** an ApplicationVersion with `semver: 0.3.0` and an unchanged `manifest`
- **WHEN** a client saves the row with only `commitSha` and `sourceRef` set (the
  `manifest` blob is byte-identical to the previously-saved one)
- **THEN** OR persists the `commitSha` and `sourceRef` values
- **AND** the persisted `semver` remains `0.3.0` (provenance metadata does not
  trigger the manifest auto-bump)

#### Scenario: Legacy ApplicationVersion without provenance stays valid

@e2e exclude covered by tests/Unit/Settings/ApplicationVersionSchemaDeclarationTest.php::testTheProvenanceFieldsAreOptionalStrings (phpunit)

- **GIVEN** an existing ApplicationVersion with no `commitSha` or `sourceRef`
- **WHEN** this change's repair step re-imports the schema
- **THEN** the version remains schema-valid and unmodified (the fields are
  omittable; no migration back-fills them)

### Requirement: A maker rolls a version back to an earlier manifest (REQ-BQCV-015)

The version history SHALL offer a rollback on each earlier saved state of a version. After the maker confirms, the system SHALL write that earlier manifest to the version through the manifest endpoint, so the manifest and the version link are both kept, and the version history SHALL show the rollback as a new save.

#### Scenario: A maker undoes a broken page change

@e2e exclude covered by tests/vitest/views/VersionRollbackScenarios.spec.js > 'A maker undoes a broken page change: confirming writes the earlier manifest, with permits, through the manifest endpoint' (vitest)

- **GIVEN** a development version whose latest save removed the page `permits`
- **WHEN** a maker opens the version history, picks the save before it and confirms the rollback
- **THEN** the version's manifest again holds the page `permits`
- **AND** the version history lists the rollback as the newest save

#### Scenario: Cancelling changes nothing

@e2e exclude covered by tests/vitest/views/VersionRollbackScenarios.spec.js > 'Cancelling changes nothing: no manifest or application write' (vitest)

- **GIVEN** the same version
- **WHEN** the maker opens the rollback confirmation and cancels
- **THEN** the manifest is unchanged
