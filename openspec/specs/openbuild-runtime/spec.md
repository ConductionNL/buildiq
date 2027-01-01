---
retrofit_extensions:
  - REQ-OBR-MCP-001
  - REQ-OBR-MCP-002
  - REQ-OBR-MCP-003
  - REQ-OBR-MCP-004
---

# buildiq-runtime Specification

**OpenSpec changes**: [public-forms-runtime](../../changes/archive/2026-07-23-public-forms-runtime/) _(archived 2026-07-23)_, [fix-builder-nav-route-and-identity](../../changes/fix-builder-nav-route-and-identity/), [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

**Status**: in-progress

## Purpose

The Buildiq runtime: foundational shell + per-slug manifest serving, plus every
delta later archived chains have layered on the same capability. Defines the
slug-keyed manifest endpoint backed by the `BuiltAppRoute` index, the nested
`CnAppRoot` mount under `/builder/:slug/*` (inner router resolves path segments
after the slug), the seeded hello-world Application (idempotent), and the tabbed
Application editor (Design / Raw JSON). Layers added by subsequent archives —
schema-designer routes mounted under the outer router (orthogonal to the
runtime-preview mount), a Publish action with version-snapshot toast, a
draft-vs-published indicator with "modified since last publish" marker, a
VersionHistory panel + audit-clean rollback, a ManifestDiff side-by-side view,
and the RBAC overlay (403-before-payload gate on the manifest endpoint,
group-filtered list view, role-gated editor controls, group set provided via
`IInitialState` per ADR-004) — all live here alongside the ApplicationCard
icon / no-Live-chip refinement.

## Requirements

### Requirement: Manifest endpoint per virtual-app slug

The system SHALL expose the per-slug manifest endpoint and SHALL resolve a base + delta pair into a complete merged manifest when the active version carries a `baseRef`, while serving a legacy blob unchanged otherwise.

@e2e exclude pure-backend REST endpoint verified by Newman/manifest-endpoint.spec.ts; no separate UI surface

**ID:** REQ-OBR-001

#### Scenario: The endpoint is routed for any signed-in user

@e2e exclude covered by tests/Unit/Controller/ManifestEndpointRouteTest.php::testTheManifestEndpointIsRoutedForAnySignedInUser (phpunit)

- **WHEN** `appinfo/routes.php` is read (ADR-016)
- **THEN** `GET /index.php/apps/buildiq/api/applications/{slug}/manifest` is routed to `ApplicationsController::getManifest`
- **AND** that method carries `#[NoAdminRequired]`, with a route-auth posture that treats the manifest as readable by an authenticated user

#### Scenario: Endpoint returns the stored manifest

@e2e exclude covered by tests/unit/Controller/ApplicationsControllerTest.php::testGetManifestReturnsManifestForViewer (phpunit)

- **WHEN** an authenticated user requests
  `/index.php/apps/buildiq/api/applications/hello-world/manifest`
- **AND** a published `Application` with `slug: hello-world` exists
  in their organisation
- **THEN** the response is `200 application/json` and the body is the
  resolved manifest for the active `ApplicationVersion`

#### Scenario: Unknown slug returns 404

@e2e exclude covered by tests/Unit/Controller/ApplicationsControllerManifestLookupCoverageTest.php::testAnUnknownSlugIsNotFound (phpunit)

- **WHEN** an authenticated user requests the manifest for a slug
  that has no matching `BuiltAppRoute` and no matching `Application`
- **THEN** the response is `404` with a JSON error body

#### Scenario: An app outside the caller's organisation is not found

@e2e exclude covered by tests/Unit/Controller/ApplicationsControllerOrganisationScopeTest.php::testTheManifestOfAnotherOrganisationsAppIsNotFound (phpunit)

- **WHEN** an authenticated user requests the manifest for a published `Application` that is not in their organisation scope
- **THEN** the response is `404`, as for an unknown slug

#### Scenario: The permissions gate answers before any manifest is emitted

@e2e exclude covered by tests/Unit/Controller/ApplicationsControllerManifestLookupCoverageTest.php::testAUserTheApplicationDoesNotAdmitGetsNoManifest (phpunit; the legacy blob branch; 403, the resolver is never asked and no manifest is in the answer)

- **WHEN** an authenticated user whom the Application's `permissions` do not admit requests its manifest
- **THEN** the per-Application `permissions` gate refuses the call before either resolution branch runs, unchanged from prior behaviour
- **AND** the response carries no manifest payload, for a legacy blob app and a delta-mode app alike

#### Scenario: An app without a route entry still resolves

@e2e exclude covered by tests/unit/Controller/ApplicationsControllerTest.php::testGetManifestFindsAnAppWithoutARouteEntry and ::testGetManifestFallbackIgnoresAHitWithAnotherSlug, and tests/Unit/Controller/ApplicationsControllerManifestLookupCoverageTest.php::testAnAppWithoutARouteEntryResolvesBySlug (phpunit)

- **GIVEN** an `Application` with `slug: hello-world` and no `BuiltAppRoute`
- **WHEN** one of its owners requests its manifest
- **THEN** the response is `200` with the production manifest
- **AND** the lookup by the `Application`'s own `slug` matches `{slug}` exactly and applies the same role checks as a lookup through a `BuiltAppRoute`

#### Scenario: Manifest name always reflects the Application's authoritative display name

@e2e exclude covered by tests/unit/Controller/ApplicationsControllerTest.php::testGetManifestOverridesStaleBlobNameWithApplicationName and ::testGetManifestSuppliesNameWhenBlobHasNone, and tests/Unit/Controller/ApplicationsControllerManifestLookupCoverageTest.php::testAStaleManifestNameIsReplacedByTheApplicationName and ::testAManifestWithoutANameGetsTheApplicationName (phpunit)

- **WHEN** an authenticated user requests the manifest for a published Application whose
  `name` field is `"Pet Store"` but whose stored manifest blob has a `name` of `"pet-store"`
  (or has no `name` field at all)
- **THEN** the response body's top-level `name` is `"Pet Store"`, not `"pet-store"` and not
  absent
- **AND** the name is injected into the resolved manifest before it is returned, following the same additive-projection pattern as `runtime.user.isOwner` (`injectOwnerSignal`)

#### Scenario: Manifest name matches an already-consistent manifest blob

@e2e exclude covered by tests/unit/Controller/ApplicationsControllerTest.php::testGetManifestKeepsConsistentName, and tests/Unit/Controller/ApplicationsControllerManifestLookupCoverageTest.php::testAnAlreadyConsistentManifestNameIsUnchanged (phpunit)

- **WHEN** an authenticated user requests the manifest for a published Application whose
  `name` field and stored manifest blob `name` are already identical
- **THEN** the response body's top-level `name` is unchanged and equal to both

#### Scenario: Legacy blob app serves unchanged

@e2e exclude covered by tests/Unit/Service/ManifestResolverDeltaTest.php::testTheServingPathLeavesAStoredBlobAlone and ::testANamedVersionIsMergedAndALegacyBlobIsNot (phpunit)

- **WHEN** an authenticated, authorised user requests the manifest for an
  app whose active `ApplicationVersion` has a `manifest` blob and no `baseRef`
- **THEN** the response is `200 application/json` and the body is the stored
  blob returned byte-for-byte, with no base resolution attempted

#### Scenario: Delta-mode app serves a merged manifest

@e2e exclude covered by tests/Unit/Service/ManifestResolverDeltaTest.php::testTheProductionVersionServesItsDeltaOverItsBase and ::testServedManifestMergesAVersionDirectly (phpunit)

- **WHEN** an authenticated, authorised user requests the manifest for an
  app whose active `ApplicationVersion` has a `baseRef` and a `manifestDelta`
- **THEN** the endpoint resolves the base, applies the delta server-side, and
  responds `200 application/json` with the merged manifest
- **AND** the response body contains neither the raw `baseRef` nor `manifestDelta`
- **AND** orphaned-delta diagnostics are omitted from the response

### Requirement: A published virtual app runs in its own standalone shell

`/builder/{slug}` (no sub-path) SHALL be served by
`DashboardController::builder`, which boots the `src/builder.js` webpack entry.
That entry SHALL mount the virtual app's **own** `CnAppRoot` as the
**top-level** shell, with its menu, pages and router built from
`GET /api/applications/{slug}/manifest`.

The Buildiq SPA SHALL NOT wrap it. Rendering the app inside Buildiq's shell
nests one `NcContent` in another — double chrome — and, worse, shares Buildiq's
router, which holds none of the app's page routes, so page content never
resolves.

**ID:** REQ-OBR-002

#### Scenario: A published app renders in its own shell, not inside Buildiq's

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an authenticated user navigates to
  `/index.php/apps/buildiq/builder/hello-world`
- **THEN** the index page declared in the `hello-world` manifest renders
- **AND** the app's own navigation is the one present
- **AND** Buildiq's own shell navigation is **not** rendered around it

> **Rewritten 2026-08-25.** This requirement previously mandated the opposite:
> a **nested** `CnAppRoot` inside the Buildiq shell, with the outer `CnAppNav`,
> header and chrome staying visible, mounted by `BuilderHost.vue`.
>
> The product deliberately moved away from that, and `src/builder.js` states
> why in its own header — double chrome, and a shared router that cannot resolve
> the app's pages. `appinfo/routes.php` maps the bare `/builder/{slug}` to
> `dashboard#builder`, a standalone page with its own webpack entry.
> `BuilderHost.vue` still exists and is still registered, but only ever mounts
> for builder sub-paths that fall through to the SPA catch-all — never for the
> runtime route this scenario navigates to.
>
> So `[data-testid="buildiq-builder-host"]` was genuinely absent while the app
> itself rendered correctly, and the e2e asserting the nested mount could not
> pass. It was left `test.skip` with a note recommending precisely this rewrite;
> this is that rewrite. The requirement now describes what ships, and the
> scenario asserts the property that actually matters — one shell, not two.

### Requirement: A virtual app's own routes resolve on its own router

The standalone runtime entry SHALL build its router from the app's own
manifest, so that the app's index, detail, form and dashboard pages resolve
from within its shell — by navigation inside the app, and by deep link.

Designer surfaces (`/builder/{slug}/pages`, `/builder/{slug}/schemas`) SHALL
remain in the Buildiq SPA and are NOT part of the virtual app's router.

**ID:** REQ-OBR-003

#### Scenario: A detail page inside a virtual app resolves

@e2e tests/e2e/virtual-app-detail-page.spec.ts
- **WHEN** an authenticated user opens a row from the app's index page
- **THEN** the app's `detail` page for that schema renders

> **Rewritten 2026-08-25**, with REQ-OBR-002. The previous wording described an
> **outer** Buildiq router forwarding an opaque path suffix to an **inner**
> router — machinery that belongs to the nested-mount design the product
> abandoned. There is no outer router in this path any more: the standalone
> entry owns the only router, built from the app's own manifest.
>
> The scenario is now written around opening a row rather than deep-linking a
> hardcoded all-zero uuid, because that uuid never existed in any fixture — a
> detail of the old scenario that guaranteed it could not be asserted even if
> the architecture had matched.
- **AND** the detail page renders for the requested object id

### Requirement: Seeded hello-world Application exercises index, detail, form

The repair step SHALL seed a single Application with `slug:
hello-world`, `status: published`, a `manifest` declaring at least
one `type: index`, one `type: detail`, and one `type: form` page over
a seeded `hello-message` schema in the Buildiq register, plus three
sample `hello-message` objects. The seed SHALL be idempotent (safe to
re-run) and SHALL only run when no `Application` with `slug:
hello-world` exists in the system organisation scope.

**ID:** REQ-OBR-004

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

#### Scenario: Fresh install renders the seeded virtual app

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** the Buildiq app is installed on a fresh Nextcloud
- **AND** an administrator navigates to
  `/index.php/apps/buildiq/builder/hello-world`
- **THEN** the seeded index page lists the three sample
  `hello-message` objects
- **AND** opening one of them renders the seeded detail page
- **AND** the seeded form page is reachable from the index actions

#### Scenario: Re-running the repair step is idempotent

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

- **WHEN** the repair step runs a second time on an already-seeded
  install
- **THEN** no duplicate `hello-world` Application is created
- **AND** no duplicate `hello-message` objects are created

### Requirement: Textarea manifest editor saves to the Application object

The Buildiq shell SHALL render a **tabbed Application editor** for
the `manifest` field of an `Application` object, composed of two
sibling tabs sharing one in-flight manifest state:

1. **"Design"** (default tab) — mounts the visual `PageDesigner.vue`
   shipped by the `buildiq-page-designer` capability. The designer
   authors the manifest through structured per-page-type sub-editors
   and a menu-tree editor; see the `buildiq-page-designer`
   capability spec for its full requirements.
2. **"Raw JSON"** — the original JSON `<textarea>`-based editor (the
   integrator-only fallback path).

Both tabs SHALL:
(a) load the current `manifest` blob from OR via the standard OR REST
API at view mount; (b) validate the edited blob client-side using
`validateManifest` from `@conduction/nextcloud-vue` and refuse to save
when validation fails, surfacing the failing JSON path in the
shared error surface; (c) on successful validation, PUT the updated
Application back to OR via the same REST endpoint used by spec #1.
The shared in-flight manifest state SHALL persist across tab switches
without saving, so edits made in one tab are visible in the other on
tab change.

**ID:** REQ-OBR-005

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

#### Scenario: Invalid edit is blocked before save

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an integrator pastes a manifest blob missing the required
  `pages` array into the Raw JSON tab and clicks Save
- **THEN** the shared error surface cites the missing `pages` field
- **AND** no PUT request is sent to OR
- **AND** the Design tab disables its inputs and surfaces the parse
  / validation error in its side-panel error list

#### Scenario: Valid edit persists and reloads

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an integrator pastes a valid manifest blob in the Raw JSON
  tab and clicks Save
- **THEN** the editor sends a PUT to OR's Application endpoint
- **AND** reloading the editor surfaces the new manifest in both tabs

#### Scenario: Default tab is Design

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** the user opens the Application editor view for an existing
  Application
- **THEN** the Design tab is selected by default
- **AND** the Raw JSON tab is accessible as a sibling tab

#### Scenario: Unsaved edits survive a tab switch

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** the user edits a page title in the Design tab and switches
  to the Raw JSON tab without saving
- **THEN** the textarea's JSON content reflects the unsaved page title
- **AND** the dirty indicator persists across the tab switch

### Requirement: Schema designer routes mounted under the builder host

The Buildiq frontend router SHALL register two new routes under the
existing `/builder/:slug/*` host (from `bootstrap-buildiq`
REQ-OBR-002 / REQ-OBR-003):

- `/index.php/apps/buildiq/builder/:slug/schemas` — schema list.
- `/index.php/apps/buildiq/builder/:slug/schemas/:schemaId` —
  schema detail / designer.

Both routes SHALL be rendered by `src/views/SchemaDesigner.vue` and
SHALL be registered under the Buildiq **outer** router (not the
nested-CnAppRoot inner router). The Schemas surface is a meta-tool
that authors the data model OF a virtual app and SHALL stay scoped to
the Buildiq shell so the user can navigate between schema authoring
and the virtual app's runtime preview without re-mounting the nested
CnAppRoot. The existing `/builder/:slug/*` virtual-app preview route
from `bootstrap-buildiq` SHALL continue to mount the nested
CnAppRoot for the runtime preview and SHALL be unaffected by this
addition.

**ID:** REQ-OBR-006a

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

_Disambiguation note: original `REQ-OBR-006` from the
`buildiq-schema-editor` archive delta. Suffix `a` assigned 2026-05-24
to disambiguate from `REQ-OBR-006b` (Publish action, from
`buildiq-versioning`) and `REQ-OBR-006c` (Manifest 403 RBAC gate,
from `buildiq-rbac`) per ADR-037._

#### Scenario: Schema list route renders the designer, not the virtual app

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an authenticated user navigates to
  `/index.php/apps/buildiq/builder/hello-world/schemas`
- **THEN** the Buildiq outer shell renders `SchemaDesigner.vue`
- **AND** the nested `CnAppRoot` for `hello-world` is NOT mounted on
  this route

#### Scenario: Virtual-app preview route still mounts the nested CnAppRoot

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an authenticated user navigates to
  `/index.php/apps/buildiq/builder/hello-world`
- **THEN** the nested `CnAppRoot` for `hello-world` mounts per
  REQ-OBR-002 (bootstrap-buildiq)
- **AND** the Schemas menu entry is reachable from the outer shell's
  navigation

### Requirement: Schemas menu entry surfaced in the builder host

`src/views/BuilderHost.vue` SHALL surface a **Schemas** menu entry in
the Buildiq outer-shell secondary navigation while the user is in a
virtual app's builder context. Activating the entry SHALL route to
`/builder/{slug}/schemas`. The entry SHALL be visible to any user
authorised to read the virtual app's Application object; chain spec
`buildiq-rbac` (#7) MAY narrow this visibility further. The menu
entry SHALL use a translation key (`buildiq.builder.menu.schemas`)
in both `l10n/en.json` and `l10n/nl.json`.

**ID:** REQ-OBR-007a

_Disambiguation note: original `REQ-OBR-007` from the
`buildiq-schema-editor` archive delta. Suffix `a` assigned 2026-05-24
to disambiguate from `REQ-OBR-007b` (Draft-vs-published indicator, from
`buildiq-versioning`) and `REQ-OBR-007c` (List filters by role, from
`buildiq-rbac`) per ADR-037._

#### Scenario: Schemas entry appears in the builder context

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an authenticated user opens
  `/index.php/apps/buildiq/builder/hello-world`
- **THEN** the outer shell's secondary navigation includes a
  **Schemas** entry
- **AND** clicking the entry navigates to
  `/builder/hello-world/schemas`

### Requirement: Application editor exposes a Publish action

`ApplicationEditor.vue` (REQ-OBR-005) SHALL render a "Publish"
action button alongside the existing Save action. Clicking Publish
SHALL: (a) require the textarea manifest to validate cleanly via
`validateManifest`; (b) on validation success, PUT any pending
manifest changes to OR and then call the Application's
`draft → published` lifecycle transition endpoint; (c) on
transition success, surface a confirmation toast naming the new
`ApplicationVersion` `uuid` returned in the response; (d) on
transition failure (e.g. slug-conflict per REQ-OBA-004), surface an
inline error and leave the manifest in draft state. The button
SHALL be disabled while the lifecycle call is in flight.

**ID:** REQ-OBR-006b

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

_Disambiguation note: original `REQ-OBR-006` from the
`buildiq-versioning` archive delta. Suffix `b` assigned 2026-05-24
to disambiguate from `REQ-OBR-006a` (Schema designer routes) and
`REQ-OBR-006c` (Manifest 403 RBAC gate) per ADR-037._

#### Scenario: Successful publish creates a snapshot

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an integrator opens the editor for a draft Application,
  edits the manifest validly, and clicks Publish
- **THEN** the manifest is saved to OR
- **AND** the lifecycle transition is invoked
- **AND** the confirmation toast surfaces with the newly created
  `ApplicationVersion` `uuid`

#### Scenario: Validation blocks publish

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an integrator clicks Publish while the manifest is
  invalid
- **THEN** no save or lifecycle call is sent
- **AND** the editor surfaces the validation error inline (same
  contract as Save)

### Requirement: Draft-vs-published indicator surfaces lifecycle state (REQ-OBR-007b)

The Buildiq shell SHALL surface the Application's current
`status` (and a marker for "has unpublished draft changes") in two
places: (1) each row of the Application list view carries a small
status badge (`draft` / `published` / `archived`); (2) the editor
header for an open Application carries the same badge plus a
"draft modified since last publish" indicator when the in-textarea
manifest differs from the most recent `ApplicationVersion.manifest`.
The badge SHALL use Nextcloud CSS variables for colour (no
hardcoded colour literals — per ADR-010).

**ID:** REQ-OBR-007b

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

_Disambiguation note: original `REQ-OBR-007` from the
`buildiq-versioning` archive delta. Suffix `b` assigned 2026-05-24
to disambiguate from `REQ-OBR-007a` (Schemas menu entry) and
`REQ-OBR-007c` (List filters by role) per ADR-037._

#### Scenario: Newly published Application shows published badge

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an Application has been published and its draft has not
  yet been modified
- **THEN** both the list row and the editor header show a
  `published` badge
- **AND** no "draft modified since last publish" indicator is
  shown

#### Scenario: Edited draft shows modified indicator

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an integrator has edited an Application's manifest after
  the most recent publish but before publishing again
- **THEN** the editor header shows the `draft` badge with a
  "modified since last publish" marker
- **AND** the list row reflects the same state

### Requirement: VersionHistory.vue lists snapshots for an Application

The Buildiq shell SHALL render a `VersionHistory.vue` panel
inside `ApplicationEditor.vue` (collapsible / a sibling tab,
implementer's choice) listing every `ApplicationVersion` row for
the current Application in reverse-chronological order (newest
first). Each row SHALL display `version`, `publishedAt` (localised),
`publishedBy`, and any `notes`. Releasing a version stamps
`publishedAt` (UTC), `publishedBy` (the releasing owner) and the
`notes` sent with the release on the `ApplicationVersion` row
(register fragment `26-version-publication.json`).

**ID:** REQ-OBR-008a

_Disambiguation note: original `REQ-OBR-008` from the
`buildiq-versioning` archive delta. Suffix `a` assigned 2026-05-24
to disambiguate from `REQ-OBR-008b` (Editor UIs gate destructive
actions per role, from `buildiq-rbac`) per ADR-037._

#### Scenario: History panel renders snapshots

- **WHEN** an integrator opens an Application that has three
  `ApplicationVersion` rows
- **THEN** the version-history panel renders three rows in
  newest-first order
- **AND** each row shows `version`, `publishedAt`, `publishedBy`,
  and `notes`

@e2e exclude covered by tests/vitest/views/VersionHistory.publication.spec.js > 'shows when, by whom and with which notes each row was published' (vitest; newest-first order in tests/vitest/views/VersionHistory.rows.spec.js; the stamp in tests/Unit/Service/ApplicationVersionServiceTest.php::testReleaseVersionStampsThePublication, phpunit)

#### Scenario: History panel is empty for a never-published Application

- **WHEN** an integrator opens a `draft` Application that has no
  `ApplicationVersion` rows yet
- **THEN** the version-history panel renders an empty state
- **AND** no console error is emitted from the empty-list fetch

### Requirement: Rollback action restores a chosen snapshot

Each row in the `VersionHistory.vue` panel SHALL carry a "Roll back
to this version" action. Clicking it SHALL: (a) prompt for
confirmation in a modal naming the target `version`; (b) on
confirmation, PUT the chosen snapshot's `manifest` onto the
Application as the new draft manifest, set the Application's
`version` per REQ-OBV-003, and leave the Application's `status` as
`draft`; (c) refresh the editor so the textarea reflects the
restored manifest. Per design.md Decision 3 the rollback is
audit-clean — it does **not** delete or mutate existing
`ApplicationVersion` rows. The confirmation modal SHALL live in
its own SFC under `src/modals/` per Hydra modal-isolation gate
(ADR-004).

**ID:** REQ-OBR-009a

_Disambiguation note: original `REQ-OBR-009` from the
`buildiq-versioning` archive delta. Suffix `a` assigned 2026-05-24
to disambiguate from `REQ-OBR-009b` (Caller's group set via
IInitialState, from `buildiq-rbac`) per ADR-037._

#### Scenario: Rollback restores manifest and stays in draft

- **WHEN** an integrator clicks "Roll back to this version" on the
  oldest row in the history panel and confirms in the modal
- **THEN** the Application's draft manifest is byte-equal to the
  chosen snapshot's manifest
- **AND** the Application's status is `draft`
- **AND** no `ApplicationVersion` row has been deleted

#### Scenario: Cancelling the confirmation aborts the rollback

@e2e exclude covered by tests/vitest/views/VersionRollbackScenarios.spec.js > 'Cancelling changes nothing: no manifest or application write' (vitest)

- **WHEN** the integrator opens the confirmation modal and clicks
  Cancel
- **THEN** no PUT is sent to OR
- **AND** the textarea content is unchanged

### Requirement: ManifestDiff.vue renders a side-by-side diff

The Buildiq shell SHALL ship a `ManifestDiff.vue` component
rendering a client-side side-by-side diff between two manifest
blobs. The component SHALL: (a) accept `from` and `to`
`ApplicationVersion` UUIDs (or the literal `draft` for either) as
props; (b) fetch both manifests via the diff endpoint defined in
REQ-OBV-005; (c) compute the diff client-side via `jsdiff` (or an
equivalent library — per design.md Decision 5); (d) render added
lines, removed lines, and unchanged lines with NL Design
colour-coded tokens using Nextcloud CSS variables. By default the
editor SHALL preselect `from=draft` and `to=<currentVersion>` when
the diff view is opened.

**ID:** REQ-OBR-010

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

#### Scenario: Default diff shows current draft vs latest published

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an integrator opens the diff view from the editor of an
  Application that has been published at least once
- **THEN** the component fetches the diff endpoint with
  `from=draft` and `to=<currentVersion>`
- **AND** the side-by-side rendering shows the diff between the
  two manifests
- **AND** the diff is computed client-side (no second round-trip
  to a server-side diff service)

#### Scenario: Arbitrary snapshot pair can be diffed

- **WHEN** an integrator picks two arbitrary `ApplicationVersion`
  rows in the "Compare" and "With" fields of the app's Diff tab
- **THEN** `ManifestDiff.vue` mounts with those two UUIDs
- **AND** the rendered diff is the difference between the two
  versions' manifests

@e2e exclude covered by tests/components/tabs/ApplicationDiffTab.spec.js > 'diffs any two versions the user picks' (vitest), tests/vitest/components/ManifestDiff.spec.js > 'fetches both sides of the diff' (vitest)

### Requirement: Manifest endpoint returns 403 for unauthorised callers

`ApplicationsController::getManifest` SHALL be extended with a
permissions check that runs after the organisation-scope resolution
and before any branch that returns the manifest payload. The check
SHALL compute the caller's group set via
`IGroupManager::getUserGroups()` and the Application's authorised
groups as
`permissions.owners ∪ permissions.editors ∪ permissions.viewers`.
If the two sets do not intersect — and the caller is not exercising
the audited admin bypass declared in REQ-OBRBAC-006 — the controller
SHALL respond `403 Forbidden` with a JSON body of shape
`{ "error": "forbidden", "code": "buildiq.rbac.no_role" }`. The
existing 404 branch (slug not found) is preserved; the 403 branch
SHALL be ordered before the manifest-body emission and SHALL NOT
leak any Application metadata (no name, no description, no manifest
fragment). Implementation is a single in-controller check — no new
service class — per ADR-022 §Exceptions(1).


**ID:** REQ-OBR-006c

_Disambiguation note: original `REQ-OBR-006` from the
`buildiq-rbac` archive delta. Suffix `c` assigned 2026-05-24 to
disambiguate from `REQ-OBR-006a` (Schema designer routes) and
`REQ-OBR-006b` (Publish action) per ADR-037._

#### Scenario: Caller without a role gets 403 (not 200, not 404)

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** an authenticated user requests
  `/index.php/apps/buildiq/api/applications/hello-world/manifest`
- **AND** the Application exists in the user's organisation but no
  group the user belongs to appears in its `permissions`
- **THEN** the response is `403`
- **AND** the response body contains only the error envelope above
- **AND** the response body does NOT contain the Application's
  manifest, name, or description
- @e2e exclude backend manifest-403 endpoint; rbac-403.spec.ts covers the UI no-access screens (kept from the former requirement-level exclusion)

#### Scenario: Caller in any role gets 200

@e2e exclude covered by tests/unit/Controller/ApplicationsControllerTest.php::testGetManifestReturnsManifestForViewer, ::testGetManifestPassesForEditor and ::testGetManifestPassesForOwner (phpunit)

- **WHEN** an authenticated user in group `team-alpha` requests the
  manifest for an Application whose `permissions.editors`
  contains `team-alpha`
- **THEN** the response is `200 application/json` and the body is
  the stored `manifest` blob

### Requirement: Application list view filters by caller's roles

The system SHALL ensure the frontend Application list (the entry view of the Buildiq shell, currently `ApplicationEditor.vue`'s list mode) renders only Applications on which the caller has at least one role.

The list view SHALL prefer OR-side filtering: if the Application
schema declares an `x-openregister-authorization` rule that
expresses the role intersection, the OR REST list endpoint returns
the pre-filtered set and the frontend renders it directly.

If the declarative path is not available, the frontend SHALL filter
in JS using the caller's group set, which is provided to the
frontend via `IInitialState::provideInitialState('buildiq',
'currentUserGroups', [...])` consumed by `loadState` (per ADR-004 —
no `document.getElementById().dataset` reads).

**ID:** REQ-OBR-007c

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

_Disambiguation note: original `REQ-OBR-007` from the
`buildiq-rbac` archive delta. Suffix `c` assigned 2026-05-24 to
disambiguate from `REQ-OBR-007a` (Schemas menu entry) and
`REQ-OBR-007b` (Draft-vs-published indicator) per ADR-037._

#### Scenario: User sees only authorised applications

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** user `bob` (in groups `team-alpha`, `qa-shared`) opens
  the Buildiq shell
- **AND** the organisation contains Applications A (`permissions.owners
  = ["team-alpha"]`), B (`permissions.editors = ["other-team"]`),
  and C (`permissions.viewers = ["qa-shared"]`)
- **THEN** the Application list shows A and C
- **AND** B is absent (not greyed out, not visible)

#### Scenario: Empty list when user has no roles

- **WHEN** an authenticated user with no role on any Application in
  their organisation opens the Buildiq shell
- **THEN** the Application list is empty
- **AND** the empty-state UI explains "No apps you can open yet.
  Create one, or ask an app owner to give you access."
- @e2e exclude covered by tests/manifest/appsEmptyState.spec.js 'explains the empty list on the Apps index page' and 'is translated for Dutch readers' (the Apps index page carries that empty text, in English and Dutch; vitest). Which apps appear for a user without roles is decided by OpenRegister's own role filter.

@e2e exclude covered by tests/components/AppsEmptyState.spec.js > 'explains that an owner has to grant access' (vitest; the list itself is filtered server-side by ApplicationsController::listMine)

### Requirement: Editor UIs gate destructive actions per role

The system SHALL gate role-restricted actions in the Buildiq editor views (currently the textarea editor `ApplicationEditor.vue`; the visual editors arriving in chain specs #5 and #6 when they land) via a shared `useRole(application)` composable that returns the caller's effective role (`owner | editor | viewer | none`). The
mapping in REQ-OBRBAC-004 is the canonical source. UI controls
SHALL be:

- **viewer** — textarea (or visual editor) rendered read-only;
  Save / Publish / Archive / Delete / Transfer / Permissions
  controls are hidden (`v-if`).
- **editor** — textarea (or visual editor) is editable; Save is
  enabled; Publish / Archive / Delete / Transfer / Permissions
  controls are hidden.
- **owner** — all controls visible and enabled, including the
  Permissions panel and the Permission history panel.

A user whose role is `none` cannot reach the editor at all
(REQ-OBR-007c ensures the Application doesn't appear in their
list; REQ-OBR-006c ensures direct-URL access returns 403).

**ID:** REQ-OBR-008b

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts

_Disambiguation note: original `REQ-OBR-008` from the
`buildiq-rbac` archive delta. Suffix `b` assigned 2026-05-24 to
disambiguate from `REQ-OBR-008a` (VersionHistory panel, from
`buildiq-versioning`) per ADR-037._

#### Scenario: Editor sees Save but not Publish

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** a user with only the `editor` role opens an Application
- **THEN** the manifest textarea is editable
- **AND** the Save button is enabled
- **AND** the Publish, Archive, Delete, Transfer-ownership, and
  Permissions buttons are not rendered

#### Scenario: Owner sees all controls

@e2e tests/e2e/spec-coverage/buildiq-runtime.spec.ts
- **WHEN** a user with the `owner` role opens an Application
- **THEN** every control listed in REQ-OBRBAC-004 is visible and
  enabled
- **AND** the Permission history panel is reachable

### Requirement: Caller's group set is provided via initial state

The Buildiq PHP layer SHALL provide the caller's Nextcloud group
IDs to the frontend via
`IInitialState::provideInitialState('buildiq',
'currentUserGroups', string[])`, written from the relevant
controller's `index` action (or a dedicated `InitialStateProvider`
service registered in `lib/AppInfo/Application.php`). The frontend
SHALL consume this value through `loadState('buildiq',
'currentUserGroups')` from `@nextcloud/initial-state`. The
frontend SHALL NOT read group membership from any DOM
data-attribute, fetch endpoint, or `document.getElementById`
pattern (ADR-004 hard rule; enforced by the
`gate-initial-state` Hydra gate).

@e2e exclude pure-backend PHP IInitialState contract — loadState value verified by PHPUnit; no Playwright-accessible surface to assert server-side initial state injection

**ID:** REQ-OBR-009b

_Disambiguation note: original `REQ-OBR-009` from the
`buildiq-rbac` archive delta. Suffix `b` assigned 2026-05-24 to
disambiguate from `REQ-OBR-009a` (Rollback action, from
`buildiq-versioning`) per ADR-037._

#### Scenario: Frontend sees the caller's groups

@e2e exclude covered by tests/vitest/composables/useRole.spec.js > 'returns the loadState array when set' (vitest)

- **WHEN** the Buildiq shell boots for user `bob` (in groups
  `team-alpha`, `qa-shared`)
- **THEN** `loadState('buildiq', 'currentUserGroups')` returns
  `["team-alpha", "qa-shared"]`
- **AND** no DOM data-attribute access is needed to obtain the
  groups

### Requirement: ApplicationCard renders icon and omits redundant Live chip

`ApplicationCard.vue` SHALL render the Application's icon in front of the app title using an
`<img>` element whose `src` is the URL of the icon-serving light endpoint
(`/index.php/apps/buildiq/icons/{slug}.svg`). The image SHALL carry a descriptive `alt`
attribute (the app's name). The component SHALL omit the `Live` chip that was previously
conditionally rendered on `app.currentVersion` (line 30 of the original file); the
lifecycle-status pill (line 23) already communicates "Published" state to the user and the
Live chip produces duplicate signalling. The `ob-app-card__chip--live` CSS rule and the
`v-if="app.currentVersion"` conditional SHALL be removed.

@e2e exclude already covered — all four scenarios verified by applicationCard.spec.ts; adding duplicate tags would double-count the same test

**ID:** REQ-OBR-013

#### Scenario: Published app card shows icon before the title

@e2e exclude covered by tests/components/ApplicationCard.spec.js > 'renders the app name, slug chip, and icon img' (vitest)

- **WHEN** a user views the virtual apps index and a published Application has an icon
  registered at the icon endpoint
- **THEN** each ApplicationCard renders an `<img>` element with
  `src="/index.php/apps/buildiq/icons/{slug}.svg"` before the app name heading

#### Scenario: Card icon falls back gracefully when endpoint returns an error

@e2e exclude covered by tests/components/ApplicationCard.iconFallback.spec.js > 'swaps a failing icon for the bundled app.svg' (vitest)

- **WHEN** the icon endpoint returns a non-200 response (e.g. slug not found)
- **THEN** the `<img>` element's `@error` handler replaces the src with a transparent 1×1
  placeholder or the Buildiq default icon path, so no broken-image icon appears in the card

#### Scenario: Live chip is absent from all ApplicationCards

@e2e exclude covered by tests/components/ApplicationCard.spec.js > 'never shows a "Live" chip regardless of currentVersion field' (vitest)

- **WHEN** a user views the virtual apps index and one Application has `currentVersion` set
- **THEN** no element with class `ob-app-card__chip--live` or text "Live" is rendered on
  any card — the Published status pill on the same card is the sole visual indicator

#### Scenario: Card layout and existing fields are not disrupted

- **WHEN** the icon is rendered in front of the title
- **THEN** the title heading, description paragraph, version chip, role chip, and slug chip
  continue to render in their expected positions and the card's click navigation to
  VirtualAppDetail is unaffected

### Requirement: MCP tool-provider contract

The Buildiq MCP surface SHALL be implemented by a class
(`OCA\Buildiq\Mcp\BuildiqToolProvider`) that implements
`OCA\OpenRegister\Mcp\IMcpToolProvider`. The provider SHALL declare its
host Nextcloud app id (`buildiq`), expose a static tool catalogue of
read tools (`buildiq.listApps`, `buildiq.getAppManifest`) and write
tools covering virtual-app lifecycle (`buildiq.createApp`,
`buildiq.promoteVersion`) and draft-version authoring
(`buildiq.upsertSchema`, `buildiq.upsertPage`, `buildiq.addWidget`,
`buildiq.upsertMenuItem`), and SHALL dispatch each invocation by tool
id to the matching internal handler. Unknown tool ids SHALL return a
uniform error envelope of shape
`{ isError: true, error, message }` carrying the machine-readable code
`unknown_tool` and a human-readable message that lists the available
tool ids.

@e2e exclude pure-backend PHP IMcpToolProvider unit — getAppId, getTools, invokeTool dispatch, and unknown-tool error envelope verified by PHPUnit; no Playwright-testable UI surface

**ID:** REQ-OBR-MCP-001

#### Scenario: Provider reports the Buildiq app id

- **WHEN** OpenRegister's MCP orchestrator calls `getAppId()` on the
  provider
- **THEN** the provider returns the string `buildiq`

@e2e exclude covered by tests/Unit/Mcp/BuildiqToolProviderTest.php::testGetAppIdReturnsOpenbuild (phpunit)

#### Scenario: Catalogue surfaces all Buildiq tools

- **WHEN** OpenRegister's MCP orchestrator calls `getTools()`
- **THEN** the returned array contains the eight tool descriptors
  (`buildiq.listApps`, `buildiq.getAppManifest`,
  `buildiq.createApp`, `buildiq.promoteVersion`,
  `buildiq.upsertSchema`, `buildiq.upsertPage`,
  `buildiq.addWidget`, `buildiq.upsertMenuItem`), each with an
  `inputSchema` of `type: object`

@e2e exclude covered by tests/Unit/Mcp/BuildiqToolProviderTest.php::testGetToolsCatalogue (phpunit)

#### Scenario: Unknown tool id returns a structured error

@e2e exclude covered by tests/Unit/Mcp/BuildiqToolProviderTest.php::testInvokeUnknownToolReturnsErrorArray (phpunit)

- **WHEN** OpenRegister's MCP orchestrator calls
  `invokeTool('buildiq.nope', [])`
- **THEN** the response is `{ isError: true, error: 'unknown_tool',
  message: ... }` and `message` lists the available tool ids

### Requirement: Auth-gated dispatch with arg validation

Every MCP tool exposed by this provider SHALL require an authenticated
Nextcloud session. The provider SHALL resolve the active user via
`IUserSession`; if no user is signed in (or the user UID is empty), the
handler SHALL short-circuit with an `{ isError: true, error:
'forbidden', message }` envelope before performing any read or write.

@e2e exclude pure-backend PHP MCP arg-validation unit — unauthenticated rejection, limit/statusFilter clamping, and isAdmin helper verified by PHPUnit; no Playwright-testable UI surface
Read-tool argument shape SHALL be validated up-front — `listApps`
SHALL clamp `limit` to the range 1..50 and SHALL reject any
`statusFilter` outside the closed set `{any, draft, published,
archived}` with `{ isError: true, error: 'invalid_arguments' }`. Slug
arguments accepted by the write surface SHALL conform to a shared
pattern (lowercase alphanumeric, hyphen-separated, 2..48 chars,
matching `^[a-z0-9][a-z0-9-]*[a-z0-9]$`). A public `isAdmin($userId)`
helper SHALL delegate to `IGroupManager::isAdmin` so callers can probe
admin posture without re-implementing the check.

**ID:** REQ-OBR-MCP-002

#### Scenario: Unauthenticated caller is rejected

- **WHEN** the MCP orchestrator invokes any Buildiq tool with no
  active `IUserSession` user
- **THEN** the response is `{ isError: true, error: 'forbidden', ... }`
  and no OpenRegister read/write is attempted

@e2e exclude covered by tests/Unit/Mcp/BuildiqToolProviderTest.php::testListAppsForbiddenWhenUnauthenticated, ::testGetAppManifestForbiddenWhenUnauthenticated, ::testCreateAppForbiddenWhenUnauthenticated, ::testUpsertSchemaForbiddenWhenUnauthenticated and ::testPromoteVersionForbiddenWhenUnauthenticated (phpunit)

#### Scenario: listApps rejects an out-of-range limit

@e2e exclude covered by tests/Unit/Mcp/BuildiqToolProviderTest.php::testListAppsNamesTheOutOfRangeLimitItRefuses (phpunit; limits 0 and 51)

- **WHEN** an authenticated caller invokes `buildiq.listApps` with
  `limit: 0` (or `limit: 51`)
- **THEN** the response is `{ isError: true, error:
  'invalid_arguments', message: "Invalid limit 0." }`

#### Scenario: listApps rejects an unknown statusFilter

- **WHEN** an authenticated caller invokes `buildiq.listApps` with
  `statusFilter: 'weird'`
- **THEN** the response is `{ isError: true, error:
  'invalid_arguments', message: "Invalid statusFilter 'weird'." }`

@e2e exclude covered by tests/Unit/Mcp/Handler/ListAppsHandlerTest.php::testInvalidArgumentsAreRefused (phpunit; the message names the refused value)

#### Scenario: isAdmin reports admin membership

- **WHEN** a caller queries `isAdmin('alice')` and Nextcloud's group
  manager reports Alice in the admin group
- **THEN** the helper returns `true`

#### Note

`isValidSlug` (private) duplicates the slug pattern enforced by the
existing `SlugValidator` service. TODO: collapse onto `SlugValidator`
in a follow-up so the pattern lives in exactly one place.

### Requirement: Application resolution and uniform response mapping

Tools that operate on a single virtual app SHALL resolve the supplied
slug to an `Application` object via the `built-app-route` index in the
`buildiq` register: the provider SHALL call
`ObjectService::searchObjectsBySlug` to locate a matching route, then
`ObjectService::find` to load the Application by its `applicationUuid`.

@e2e exclude pure-backend PHP MCP resolution helpers — slug resolution, not_found/inconsistent_state envelopes, deepLink builder, extractUuid fallback verified by PHPUnit; no Playwright-testable UI surface
A missing route SHALL surface as `{ isError: true, error: 'not_found'
}`; a route present without a matching Application (orphaned index
row) SHALL surface as `{ isError: true, error: 'inconsistent_state' }`.
The compact response shape used by `listApps` SHALL include
`{ uuid, slug, name, description, status, version }`. Each MCP
response SHALL carry an Buildiq `source` descriptor of shape
`{ type: 'buildiq.application', uuid, url, label }` where `url` is
a Nextcloud deep link of the form `/apps/buildiq/builder/{slug}`
(or `/apps/buildiq` when no slug is bound). OR entities, arrays, and
`jsonSerialize`-able objects SHALL all be accepted as input to the
mapping pipeline (`toArray`); UUIDs SHALL be extracted from the
`uuid`, `id`, `@self.uuid`, or `@self.id` fields in that fallback
order (`extractUuid`).

**ID:** REQ-OBR-MCP-003

#### Scenario: Slug resolves to its Application

- **GIVEN** a published virtual app with slug `hello-world` and a
  matching `built-app-route` row pointing at its Application UUID
- **WHEN** a tool resolves the slug via `resolveApplicationBySlug`
- **THEN** the helper returns
  `{ application: { ..., slug: 'hello-world', ... } }`

#### Scenario: Missing route returns not_found

- **WHEN** a tool resolves a slug for which no `built-app-route` row
  exists
- **THEN** the helper returns `{ error: 'not_found', message: ... }`

@e2e exclude covered by tests/Unit/Mcp/Handler/GetAppManifestHandlerTest.php::testUnresolvableRoutesAreReported (phpunit)

#### Scenario: Route without Application returns inconsistent_state

- **GIVEN** a `built-app-route` row whose `applicationUuid` points at
  an Application that has been deleted
- **WHEN** a tool resolves the slug
- **THEN** the helper returns `{ error: 'inconsistent_state', message:
  ... }`

@e2e exclude covered by tests/Unit/Mcp/Handler/GetAppManifestHandlerTest.php::testUnresolvableRoutesAreReported (phpunit; a route without applicationUuid and a route whose Application is gone)

#### Scenario: Deep link uses /apps/buildiq/builder/{slug}

@e2e exclude covered by tests/Unit/Mcp/Handler/AbstractToolHandlerGuardsTest.php::testTheDeepLink (phpunit)

- **WHEN** the provider calls `buildDeepLink('hello-world')`
- **THEN** the returned URL is `/apps/buildiq/builder/hello-world`

@e2e exclude covered by tests/Unit/Mcp/Handler/AbstractToolHandlerGuardsTest.php::testTheDeepLink (phpunit)

#### Scenario: UUID extraction falls back through @self

@e2e exclude covered by tests/Unit/Mcp/Handler/AbstractToolHandlerGuardsTest.php::testTheUuidIsReadFromTheFirstFieldThatCarriesIt (phpunit)

- **GIVEN** an OR object array of shape
  `{ '@self': { uuid: 'abc-123' } }` (no top-level `uuid` or `id`)
- **WHEN** `extractUuid` is called
- **THEN** the returned UUID is `'abc-123'`

### Requirement: Draft-version manifest mutation isolation

Authoring tools that mutate a virtual app (`buildiq.upsertSchema`, `buildiq.upsertPage`, `buildiq.addWidget`, `buildiq.upsertMenuItem`) SHALL default the
`versionSlug` argument to `development` so a misfired tool call cannot
mutate a production version. A version row SHALL be located via
`loadVersion(objectService, appSlug, versionSlug)`, which SHALL look
up the row in the `application-version` schema under
`{appSlug}-{versionSlug}` slug composition; missing rows SHALL surface
as `{ error: 'not_found' }` so the orchestrator can return a
structured error envelope. Manifest writes SHALL be performed
exclusively through `saveVersionManifest`, which SHALL deep-merge the
mutated manifest blob back onto the located version row and persist it
via `ObjectService::saveObject`; partial writes that bypass this
helper SHALL be considered a violation of this requirement.

**ID:** REQ-OBR-MCP-004

@e2e exclude pure-backend PHP MCP authoring-tool isolation — versionSlug defaulting, loadVersion/saveVersionManifest contracts verified by PHPUnit; no Playwright-testable UI surface

#### Scenario: Authoring tools default versionSlug to development

- **WHEN** a caller invokes `buildiq.upsertPage` with `appSlug:
  hello-world` and omits `versionSlug`
- **THEN** the mutation targets the `hello-world-development` version
  row, not any production version

@e2e exclude covered by tests/Unit/Mcp/Handler/UpsertPageHandlerTest.php::testOmittingTheVersionSlugTargetsTheDevelopmentVersion (phpunit; upsertPage, the other authoring tools share its argument handling)

#### Scenario: Unknown version returns not_found

- **WHEN** an authoring tool resolves `loadVersion(_, 'hello-world',
  'staging')` and no `application-version` row exists with slug
  `hello-world-staging`
- **THEN** the helper returns `{ error: 'not_found', message: ... }`
  and the calling tool surfaces an MCP error envelope

@e2e exclude covered by tests/Unit/Mcp/Handler/UpsertPageHandlerTest.php::testReportsAMissingVersion (phpunit; upsertPage returns the not_found envelope and saves nothing)

#### Scenario: Manifest persistence routes through saveVersionManifest

- **WHEN** an authoring tool persists a mutated manifest
- **THEN** the persistence path is `saveVersionManifest(...)` and the
  underlying `ObjectService::saveObject` call carries the merged
  manifest on the located version row

### Requirement: The runtime MUST inject the current user's group context

When rendering a virtual app, the Buildiq runtime MUST resolve the current
user's group memberships server-side and supply them to the manifest renderer
as the set of permission strings the user holds (`group:<gid>`). When no
permission context is available the renderer MUST fall back to showing all
items (no regression for apps without permission fields).

@e2e exclude backend permission-context resolution verified by ManifestResolverServicePermissionFilterTest (testResolveCallerPermissionsForDisplayReturnsGroupSetForViewer, testUngatedManifestIsUnchanged); live E2E deferred per task constraints (no deploy to shared dev instance) — see Conduction/buildiq#41 quarantine pattern

**ID:** REQ-OBR-014

#### Scenario: A vet's group context reaches the renderer

- **GIVEN** the current user is a member of the `vets` group
- **WHEN** the virtual app is rendered
- **THEN** the renderer receives a permissions set containing `group:vets`

@e2e exclude partly covered by tests/Unit/Service/ManifestResolverServicePermissionFilterTest.php::testGroupMemberReceivesGatedMenuItemAndPage (phpunit; a member of vets receives the entries gated on group:vets, the permission set handed to the renderer is not asserted)

#### Scenario: Apps without permissions render unchanged

- **GIVEN** a manifest whose menu items and pages declare no `permission`
- **WHEN** any user opens the app
- **THEN** every menu item and page renders regardless of the user's groups

### Requirement: Menu items and pages MUST be filterable by permission

A manifest `menu[]` item or `pages[]` entry MAY declare a `permission`
(string or list). `ApplicationsController::getManifest` MUST, via
`ManifestResolverService::filterManifestForCaller`, strip that item/page from
the response payload SERVER-SIDE when the caller holds none of the declared
permissions — the manifest is filtered before it leaves the server, not
merely hidden client-side. Admins and callers holding an owner or editor role
on the Application MUST receive the manifest unfiltered.

@e2e exclude the server-side deny path is verified by ManifestResolverServicePermissionFilterTest::testOutOfGroupCallerNeverReceivesGatedMenuItemOrPage (the load-bearing proof) plus testGroupMemberReceivesGatedMenuItemAndPage / testAdminBypassesFiltering / testOwnerBypassesFiltering / testEditorBypassesFiltering; live E2E deferred per task constraints (no deploy to shared dev instance) — see Conduction/buildiq#41 quarantine pattern

**ID:** REQ-OBR-015

#### Scenario: Vets-only medical menu and page

- **GIVEN** the medical menu item and its page declare `permission: "group:vets"`
- **WHEN** a user in `vets` requests the manifest
- **THEN** the medical menu item and its page are present in the response
- **AND WHEN** a user not in `vets` (non-admin, non-owner, non-editor) requests the manifest
- **THEN** the medical menu item and its page are ABSENT from the response — not merely hidden client-side

### Requirement: A group-scoped dashboard MAY be the landing page for its group

When more than one dashboard-type page exists in `pages[]`, the filtered
manifest MUST land the caller on the highest-priority dashboard page (index 0)
whose `permission` the caller satisfies, falling back to the default
dashboard when none match.

@e2e exclude backend reorder logic verified by ManifestResolverServicePermissionFilterTest (testGroupScopedDashboardIsPromotedToLandingForMatchingCaller, testNonMatchingCallerKeepsDefaultDashboardAsLanding); live E2E deferred per task constraints (no deploy to shared dev instance) — see Conduction/buildiq#41 quarantine pattern

**ID:** REQ-OBR-016

#### Scenario: Vets land on the vet dashboard

- **GIVEN** a default dashboard and a `MedicalDashboard` page with `permission: "group:vets"`
- **WHEN** a user in `vets` requests the manifest
- **THEN** `pages[0]` is the vet dashboard
- **AND** a non-vet user's `pages[0]` is the default dashboard

### Requirement: Navigation hiding MUST NOT be treated as object security

Permission-based hiding of menus and pages remains a presentation concern;
the authoritative access control for the data a page reads MUST be enforced
by OpenRegister schema RBAC (`schema.authorization`).

@e2e exclude OpenRegister-side object-authorization behaviour, out of Buildiq's own Playwright-testable surface — verified in OpenRegister's own test suite; this requirement documents the boundary, it does not add new Buildiq-side behaviour

**ID:** REQ-OBR-017

#### Scenario: Object access holds even if navigation is bypassed

- **GIVEN** `medicalRecord.authorization.read = ["vets"]` in OpenRegister
- **WHEN** a non-vet user requests medical objects directly
- **THEN** OpenRegister returns no medical objects for that user

### Requirement: Page widgets MUST be filterable by roles

A widget on a page MAY declare `roles`, a list of principals that may see it. `ManifestResolverService::filterManifestForCaller` MUST remove every page widget whose `roles` the caller does not match from the response payload, server-side, wherever the page declares widgets: `widgets[]`, `config.widgets[]`, `config.sidebarTabs[].widgets[]`, and the page shapes in `pageTemplates[]` and `pageInstances[]`. Matching MUST follow the Nextcloud dashboard's check order (`AppVisibilityResolver`): `group:*` matches every signed-in user, `user:<uid>` matches that user, `group:<gid>` or a bare group id matches its members, and a Nextcloud admin matches any roles. A widget without `roles` MUST stay visible to every reader of the page. An unauthenticated caller MUST receive no widget that declares `roles`. A `config.layout[]` row or a tabs widget's `content.tabs[]` entry that names a removed widget MUST be removed with it. Admins and callers holding an owner or editor role on the Application MUST receive the manifest unfiltered.

@e2e exclude server-side manifest filtering verified by ManifestWidgetRoleFilterTest and ManifestResolverServicePermissionFilterTest (testViewerOutsideWidgetRolesNeverReceivesTheWidget, testViewerInWidgetRolesReceivesTheWidget, testOwnerEditorAndAdminKeepEveryWidget); live E2E deferred, no deploy to the shared dev instance

#### Scenario: A finance widget does not reach a vet

- **GIVEN** a dashboard page with an open widget and a widget declaring `roles: ["finance"]`
- **WHEN** a viewer in `vets`, not an owner, editor or admin, requests the manifest
- **THEN** the finance widget is absent from the page in the response
- **AND** its `config.layout[]` row and any tab naming it are absent too
- **AND WHEN** a user in `finance` requests the manifest
- **THEN** both widgets are present

@e2e exclude covered by tests/Unit/Service/ManifestWidgetRoleFilterTest.php::testUniformWidgetsAndTabReferencesAreFiltered, ::testLegacyConfigWidgetsAndLayoutRowsAreFiltered and ::testRolesMatchLikeTheDashboard (phpunit; the widget, its layout row and the tab naming it are removed for a vet, and a matching role keeps it)

#### Scenario: Builders see every widget

- **GIVEN** the same page
- **WHEN** an owner, an editor or a Nextcloud admin requests the manifest
- **THEN** both widgets are present, whatever their groups

@e2e exclude partly covered by tests/Unit/Service/ManifestWidgetRoleFilterTest.php::testAdminMatchesAnyRoles (phpunit; a Nextcloud admin sees a widget whatever its roles; the owner and editor roles are not asserted in this test)

### Requirement: The standalone shell offers builders a way back to the app list

The standalone runtime at `/apps/buildiq/builder/{slug}` SHALL show a link labelled "Back to virtual apps" at the top of the app's navigation. The link SHALL open Buildiq's app list at `/apps/buildiq/applications`.

When the page on screen, or the app's navigation, declares its own `primaryAction`, that action keeps the top of the navigation and the link SHALL NOT show on that page.

The link SHALL show when the page is a version preview (the URL carries `?_version=`) or when the manifest response marks the caller as the app's owner (`runtime.user.isOwner` is true). In every other case the link SHALL NOT show.

The link SHALL be rendered by the runtime host. It SHALL NOT be added to the manifest, so an in-app save never stores it.

#### Scenario: A version preview shows the way back

@e2e exclude covered by tests/components/runtime/BackToVirtualApps.spec.js > 'shows in a version preview' and 'links to Buildiq' (vitest)


- **WHEN** a builder opens `/apps/buildiq/builder/{slug}?_version=development`
- **THEN** the top of the app's navigation shows a "Back to virtual apps" link
- **AND** the link points at `/apps/buildiq/applications`

#### Scenario: Other users of a published app see no link

@e2e exclude covered by tests/components/runtime/BackToVirtualApps.spec.js > 'stays hidden for other users of a published app' (vitest)


- **WHEN** a user who does not own the app opens `/apps/buildiq/builder/{slug}` without `?_version=`
- **THEN** no "Back to virtual apps" link is shown

#### Scenario: The link never lands in the manifest

@e2e tests/e2e/runtime-back-to-virtual-apps.spec.ts
- **WHEN** a version preview shows the link
- **THEN** the manifest the server returns for that version contains no entry for the link
- **AND** an in-app save, which stores that manifest, cannot store the link

### Requirement: An owner publishes and unpublishes an app (REQ-BQCV-002)

The app's detail page SHALL show an owner a Publish action on a draft app and an Unpublish action on a published app. Publish SHALL set the app's status to published, which gives it its navigation entry and opens it to its users. Unpublish SHALL set the status back to draft and remove the navigation entry, without deleting the app, its versions or its data. A user who is not an owner of the app SHALL NOT see either action, and the endpoints SHALL refuse the call with 403.

#### Scenario: An owner publishes an app

- **GIVEN** a draft app the user owns
- **WHEN** the owner chooses Publish on the app's detail page
- **THEN** the app's status is published
- **AND** the app appears in the top navigation for its users

@e2e exclude covered by tests/Unit/Controller/ApplicationPublishControllerTest.php::testPublishSetsStatusPublished (phpunit)

#### Scenario: An owner unpublishes an app

- **GIVEN** a published app the user owns
- **WHEN** the owner chooses Unpublish
- **THEN** the app's status is draft and its navigation entry is gone
- **AND** its versions, pages and records are unchanged

@e2e exclude covered by tests/Unit/Controller/ApplicationPublishScenariosTest.php::testUnpublishWritesOnlyTheStatusAndDeletesNothing (phpunit)

#### Scenario: A viewer cannot publish

- **GIVEN** a user with only the viewer role on a draft app
- **WHEN** they call the publish endpoint
- **THEN** the call is refused with 403 and the status stays draft

@e2e exclude covered by tests/Unit/Controller/ApplicationPublishScenariosTest.php::testAViewerIsRefusedAndTheStatusStaysDraft (phpunit)
