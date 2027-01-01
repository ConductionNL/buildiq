---
status: in-progress
---

# buildiq-template-catalogue Specification

**OpenSpec changes**: [component-blocks](../../changes/archive/2026-07-24-component-blocks/) _(archived 2026-07-24)_, [harden-xss-dos-csrf](../../changes/archive/2026-10-07-harden-xss-dos-csrf/) _(archived 2026-10-07)_

**Status**: in-progress

## Purpose

Ships the starter-template gallery that turns Buildiq's competitor-parity
"day-one templates" promise into a working surface. Declares an `ApplicationTemplate`
schema, seeds four Conduction-curated templates (permit-tracker,
stakeholder-consultation, employee-onboarding, incident-reporter) via an idempotent
repair step, renders a filterable gallery view, and one-click clones a chosen
template into a new draft Application — namespacing every cloned companion schema
under the new Application's slug to avoid collisions, recording the source
template + version on `templateOrigin` for traceability, and redirecting straight
into the page editor for customisation. Clones are one-shot snapshots (no
back-propagation); curated templates are read-only via UI; gallery and seed
content are fully i18n'd (nl/en minimum).

## Requirements

### Requirement: ApplicationTemplate schema declares the template record contract

The system SHALL declare an `ApplicationTemplate` schema in
`lib/Settings/openbuild_register.json` under the existing `buildiq`
register namespace established by chain spec #1. The schema SHALL
declare the following properties:

- `uuid` (string, UUID-format, required)
- `slug` (string, kebab-case pattern, required, unique per
  organisation)
- `title` (string, required) — human-readable title shown in the
  gallery
- `description` (string, required) — one-paragraph plain-text summary
- `useCase` (string, required) — short one-line "what it solves"
  label (e.g. "Municipal building-permit workflow")
- `category` (string enum, required) — initial values
  `government-services`, `internal-operations`, `citizen-engagement`,
  `field-work`. Additional values added in follow-up specs.
- `screenshotUrl` (string, URI, optional) — relative path under the
  app's `img/templates/` or an OR Files URL
- `manifest` (object, required) — full app-manifest JSON blob,
  validates against the canonical schema referenced from the same
  register
- `companionSchemas` (array of objects, optional) — JSON-schema
  blobs to be cloned alongside the manifest into the user's namespace
- `isSeeded` (boolean, required, default `false`) — `true` for the
  four Conduction-shipped templates, `false` for org-local templates
  added in a follow-up spec
- `sourceUrl` (string, URI, optional) — link back to the originating
  user-story / RFP / blog post for traceability
- `version` (string, semver pattern, required) — template version
  recorded on clone for one-shot snapshot semantics (see REQ-OBTC-007)

The schema SHALL validate against OpenAPI 3.0.0 and SHALL be scoped
per organisation via OR's standard `organisation` field. No bespoke
`x-openregister-lifecycle` block beyond OR's defaults — templates do
not have a draft/published/archived state machine of their own; they
are either present or removed.

@e2e exclude pure-backend schema-validation contract — OR schema-validation rejection of missing `manifest` field and slug-uniqueness enforcement are OR REST + Newman contracts; no Playwright-testable UI surface for schema-level validation responses

**ID:** REQ-OBTC-001

#### Scenario: Schema validation rejects a template with no manifest

- **WHEN** an API client posts an `ApplicationTemplate` with `title`
  and `description` but no `manifest` field
- **THEN** OR returns a 4xx schema-validation error citing the
  missing `manifest` field
- **AND** no template is created

#### Scenario: Slug uniqueness is enforced per organisation

- **WHEN** two `ApplicationTemplate` records are submitted with the
  same `slug` in the same organisation
- **THEN** the second request is rejected with a 4xx error
- **AND** the first template remains intact

### Requirement: Four Conduction-curated templates seeded via repair step

The system SHALL seed at minimum four Conduction-curated
`ApplicationTemplate` records on install via
`lib/Repair/SeedApplicationTemplates.php`, following the canonical
ADR-001 seed pattern established by `SeedHelloWorld.php` in chain spec
#1. The four seeded templates SHALL be:

1. **`permit-tracker`** (category `government-services`, derived from
   user-story US-1 in `concurrentie-analyse/app-builder/README.md`) —
   municipal building-permit workflow with index, detail, form, and
   kanban pages over a `permit-application` companion schema.
2. **`stakeholder-consultation`** (category `citizen-engagement`,
   US-2) — policy-advisor consultation with index, detail, form, and
   comment-thread pages over `consultation` and `consultation-comment`
   companion schemas.
3. **`employee-onboarding`** (category `internal-operations`, US-4) —
   HR checklist with index, detail, form, and checklist pages over
   `onboarding-task` and `onboarding-document` companion schemas.
4. **`incident-reporter`** (category `field-work`, US-3) — safety-
   region field incident intake with index, detail, and form pages
   over an `incident` companion schema.

Each seeded template SHALL have `isSeeded: true` and a `sourceUrl`
pointing to the relevant user-story section of
`concurrentie-analyse/app-builder/README.md`.

The seed repair step SHALL be idempotent: re-running on an
already-seeded install SHALL produce no duplicates and SHALL be
guarded by per-template `slug` existence checks (matching the
`SeedHelloWorld.php` guard pattern).

@e2e exclude pure-backend repair-step contract — `SeedApplicationTemplates.php` idempotency and four-template seeding are PHPUnit repair-step tests; asserting `isSeeded: true` on OR objects requires OR REST queries covered by Newman; no Playwright-testable UI surface for repair-step internals

**ID:** REQ-OBTC-002

#### Scenario: Fresh install seeds four templates

@e2e exclude covered by tests/Unit/Repair/SeedApplicationTemplatesTest.php::testSeedsFourTemplatesOnFreshInstall and ::testTheShippedFixturesAreTheFourSeededTemplates (phpunit; the repair writes each fixture, the fixtures are the four slugs and marked seeded)

- **WHEN** the Buildiq app is installed on a fresh Nextcloud
- **THEN** four `ApplicationTemplate` records exist in the
  `buildiq` register with `isSeeded: true`
- **AND** their slugs are `permit-tracker`, `stakeholder-consultation`,
  `employee-onboarding`, and `incident-reporter`

#### Scenario: Repair step re-run is idempotent

@e2e exclude covered by tests/Unit/Repair/SeedApplicationTemplatesTest.php::testIdempotentReRunDoesNotDuplicate (phpunit): a second run on a seeded install never saves an object

- **WHEN** the `SeedApplicationTemplates` repair step runs a second
  time on an already-seeded install
- **THEN** no duplicate templates are created
- **AND** no existing template data is overwritten

### Requirement: Gallery view lists templates with filter and detail

> **Amended 2026-07-30 to match shipped behaviour.** This requirement used to
> describe `/templates` as a listing of local `ApplicationTemplate` objects with
> a `category` filter and a free-text search, each card carrying a "Use this
> template" action. None of that has shipped since `github-shop-catalogue`:
> `src/views/TemplateGallery.vue` contains no reference to
> `application-template` at all, its heading reads "App store", and its card
> action reads "Install". Verified live on `/apps/buildiq/templates` and
> against `origin/development` — the old wording described a surface that exists
> on neither branch, which is why an e2e test asserting on it failed as though
> the app had regressed. Seeded `ApplicationTemplate`s themselves are NOT gone:
> `Repair\SeedApplicationTemplates` still seeds them, they are still authored via
> Save-as-template / Edit-template-metadata from an Application's detail page,
> and `POST /api/applications/from-template/{templateSlug}` (REQ-OBTC-006) still
> clones them. They are simply no longer surfaced by this gallery. Whether the
> gallery should list them again is a product question, tracked separately — the
> spec's job here is to say what ships.

The Buildiq frontend SHALL register a Vue route `/templates` whose view
(`src/views/TemplateGallery.vue`) presents an **App store** with a top-level
tablist toggle between "Templates" and "Blocks". The gallery SHALL:

- Under "Templates", render a server-backed GitHub source: a debounced search
  field calling `GET /api/shop/github/search?q=…` (which lists repositories
  tagged with the `buildiq-app` topic) and a grid of the returned cards,
  each showing `name`, `category`, `description`, `owner/repo`, and — when
  present — `appType`, `version`, star count, and the credentials the app
  declares
- Surface an **"Install"** action on each installable card, opening
  `CloneTemplateDialog` seeded with that GitHub app
- Render a card whose repository descriptor is unparseable as a
  non-installable candidate — an "Unreadable app descriptor" badge and an
  explanatory hint in place of the Install action — rather than omitting it
- Render a warning note, not an empty grid, when GitHub browsing is
  unavailable, distinguishing the rate-limited case and pointing at the
  credential that would raise the limit
- Under "Blocks", show each `ComponentBlock`'s `name`, `description`,
  `category` and a fragment preview, with a `category` filter and NO clone
  action — blocks insert via the page designer's block library, not the
  gallery (see `component-blocks`)
- Be reachable from a top-level Buildiq left-nav entry and from a
  "Create from template" CTA on the empty-state of the Application
  list

The gallery SHALL render using `@conduction/nextcloud-vue`'s standard
`CnAppRoot` chrome (no bespoke layout system) and SHALL use Nextcloud
CSS variables only (per ADR-010 — no hardcoded colours).

**ID:** REQ-OBTC-003

#### Scenario: Filtering by category narrows the gallery

@e2e exclude covered by tests/components/blockCatalogue.golden.spec.js > 'switching to Blocks and picking a category shows only that category's blocks' (vitest)

- **WHEN** a user opens `/apps/buildiq/templates` and switches to the "Blocks"
  tab, then selects a `category` in its filter
- **THEN** the gallery shows only the `ComponentBlock`s in that category
- **AND** the route renders without a white screen (the "Templates" tab carries a
  GitHub search field, not a category filter — the category filter is the
  Blocks-tab control)

#### Scenario: Empty Application list surfaces the gallery CTA

- **WHEN** a user with no Applications navigates to the Buildiq
  shell home
- **THEN** the empty-state of the Application list shows a "Create
  from template" CTA
- **AND** clicking the CTA navigates to `/templates`

@e2e exclude covered by tests/components/AppsEmptyState.spec.js > 'shows a Create from template action that opens the template gallery' (vitest)

#### Scenario: Blocks filter shows blocks without the clone action

- **WHEN** a user opens `/templates` and switches to the "Blocks" tab
- **THEN** the gallery lists `ComponentBlock` entries with name, description,
  category and a preview
- **AND** no card in the "Blocks" tab offers a clone/install action

### Requirement: "Use this template" clones into a new Application

The system SHALL expose `POST
/index.php/apps/buildiq/api/applications/from-template/{templateSlug}`
backed by `ApplicationsController::createFromTemplate`. The endpoint
SHALL accept a JSON body with at least `{ name: string, slug: string
}` for the new Application. On success, it SHALL:

1. Read the `ApplicationTemplate` identified by `{templateSlug}` from
   OR via the standard ObjectService.
2. Deep-copy the template's `manifest` blob into a new `Application`
   record with the user-supplied `name` and `slug`, `status: draft`,
   `version: 0.1.0`, owned by the calling user, scoped to the
   calling user's organisation.
3. For each entry in the template's `companionSchemas` array, clone
   the JSON-schema blob into the user's namespace with its schema
   slug prefixed by the new Application's slug (see REQ-OBTC-005).
4. Record the template's `slug` + `version` on the new Application
   under a `templateOrigin` metadata field for traceability.
5. Return a 201 response with the new Application's UUID and slug.

The route SHALL be registered in `appinfo/routes.php` (ADR-016) with
`#[NoAdminRequired]`. The controller method is the only new
PHP code surface in this spec beyond the seed step (≤30 LOC). No
state-machine or "template service" class is introduced (ADR-031).

@e2e exclude mixed spec — `POST /api/applications/from-template/{templateSlug}` response 201 with UUID, `templateOrigin.slug/version` fields, slug-collision 4xx, and companion schema namespace are backend OR REST + controller contracts verified by Newman; UI clone flow is covered by the template-catalogue-ui Vitest tests + the template-catalogue Playwright tests

**ID:** REQ-OBTC-004

#### Scenario: Clone produces a draft Application with the template manifest

- **WHEN** an authenticated user POSTs `{ name: "My permits", slug:
  "my-permits" }` to
  `/index.php/apps/buildiq/api/applications/from-template/permit-tracker`
- **THEN** the response is 201 with the new Application's UUID
- **AND** a new `Application` record exists in OR with `slug:
  my-permits`, `status: draft`, and a `manifest` equal to the
  `permit-tracker` template's manifest
- **AND** the new Application's `templateOrigin.slug` is
  `permit-tracker` and `templateOrigin.version` matches the
  template's recorded version

#### Scenario: Clone with an existing slug is rejected

- **WHEN** an authenticated user POSTs a clone with a `slug` that
  matches an existing Application in their organisation
- **THEN** the response is 4xx with a JSON error body citing the slug
  collision
- **AND** no Application is created
- **AND** no companion schemas are cloned

### Requirement: Cloned companion schemas are namespaced by Application slug

When a template clone runs, the system SHALL prefix every cloned
companion-schema `slug` with the new Application's slug joined by a
hyphen. For example, cloning `permit-tracker` (which carries a
`permit-application` companion schema) into a new Application with
`slug: my-permits` SHALL produce a cloned schema with `slug:
my-permits-permit-application`. The cloned manifest's page `config`
references to that schema SHALL be rewritten to the prefixed slug so
that the new Application loads correctly without manual edits.

This avoids slug collisions when multiple Applications are cloned from
the same template into the same organisation, and keeps the original
template's companion schemas untouched.

@e2e exclude pure-backend namespace contract — `my-permits-permit-application` and `vggm-permits-permit-application` slug prefixing and manifest page-config reference rewrite are backend clone-controller contracts verified by Newman; no Playwright-testable UI surface for companion schema slug values

**ID:** REQ-OBTC-005

#### Scenario: Two clones of the same template coexist

- **WHEN** an authenticated user clones `permit-tracker` into
  `slug: my-permits` and then again into `slug: vggm-permits`
- **THEN** OR contains two distinct schemas with slugs
  `my-permits-permit-application` and
  `vggm-permits-permit-application`
- **AND** each Application's manifest references its own prefixed
  schema slug

### Requirement: Clone redirects to the page editor for customisation

After a successful template clone, the frontend SHALL redirect the
user to the page editor view (from chain spec #5,
`buildiq-page-editor`) for the new Application, opened on the
manifest's first page. The redirect SHALL preserve the new
Application's slug in the URL so the editor loads against the right
record.

If the page editor view from chain #5 is not yet present in the
running build (because chain #5 has not yet landed in the same
deployment), the frontend SHALL fall back to the textarea editor
shipped in chain spec #1 (REQ-OBR-005) without breaking the clone
flow.

**ID:** REQ-OBTC-006

#### Scenario: Clone redirects into the page editor

@e2e tests/e2e/spec-coverage/buildiq-template-catalogue.spec.ts
- **WHEN** a user successfully clones `permit-tracker` from the
  gallery
- **THEN** the browser navigates to the page editor route for the new
  Application
- **AND** the editor surface shows the cloned manifest's first page

### Requirement: Template clones are one-shot snapshots

A cloned Application SHALL be a fully independent record from the
source template. The system SHALL NOT propagate later changes to a
template back into Applications previously cloned from it. The
template's `version` SHALL be recorded on the new Application under
`templateOrigin.version` for traceability, but no auto-update or
"upgrade-from-template" flow is supported in this spec.

This decision is documented in `design.md` (Decision 5 — Versioning)
and is explicitly deferred to a future versioning spec.

@e2e exclude pure-backend immutability contract — verifying that a subsequent template manifest update does NOT propagate into previously cloned Applications requires two-step OR REST mutation + assertion; covered by Newman; no Playwright-testable UI surface for snapshot immutability

**ID:** REQ-OBTC-007

#### Scenario: Updating a template does not change existing clones

- **GIVEN** a user has cloned the `permit-tracker` template (version
  1.0.0) into a new Application
- **WHEN** an admin updates the `permit-tracker` template's manifest
  in place (or the seed step re-runs against a new repo version)
- **THEN** the user's previously cloned Application's manifest is
  unchanged
- **AND** the user's `templateOrigin.version` still reads `1.0.0`

### Requirement: Conduction-curated templates are read-only via UI

The system SHALL present Conduction-shipped templates (records with
`isSeeded: true`) as read-only in the gallery and SHALL NOT expose UI
controls to edit or delete `isSeeded: true` records via the Buildiq
frontend in this spec. Backend deletion via OR REST remains
governed by OR's standard RBAC; this requirement only constrains the
UI surface to prevent accidental damage to the curated catalogue
during the integrator workflow.

Org-local user-submitted templates (an explicit non-goal of this spec;
deferred to a follow-up) will be `isSeeded: false` and editable; that
flow lives in a separate change.

**ID:** REQ-OBTC-008

#### Scenario: Gallery hides edit controls on a seeded template

@e2e tests/e2e/spec-coverage/buildiq-template-catalogue.spec.ts

- **WHEN** a user views a card in the gallery
- **THEN** no "Edit template" or "Delete template" control is
  rendered
- **AND** the only card-level action is the clone/install action
  (see REQ-OBTC-003 — the App-store card action reads "Install"; editing and
  deleting a seeded `ApplicationTemplate` is not offered from the gallery on
  any path)

### Requirement: Template manifests validate against the canonical app-manifest schema

Every seeded template's `manifest` blob SHALL validate against the
canonical `app-manifest.schema.json` pinned in `package.json`
(ADR-024). The repair step SHALL run `validateManifest` against each
seeded manifest before persisting it; a validation failure SHALL fail
the repair step loudly (rather than seeding a broken template).
Cloned manifests (REQ-OBTC-004) inherit this guarantee transitively
because they are byte-for-byte copies modulo the schema-slug rewrite
in REQ-OBTC-005.

@e2e exclude pure-backend repair-step validation contract — `validateManifest` failure causing `occ maintenance:repair` to exit non-zero is a PHP CLI contract verified by PHPUnit; no Playwright-testable UI surface for repair-step validation failure

**ID:** REQ-OBTC-009

#### Scenario: A broken seeded manifest fails install

@e2e exclude covered by tests/Unit/Repair/SeedApplicationTemplatesOutcomesTest.php::testErrorsAreSurfacedThenTheStepFails (phpunit): errors from the seed are warned one by one and the step then fails with them in its message. The check that names an unknown page type belongs to the seed service and has no test of its own here.

- **WHEN** a developer modifies the `permit-tracker` seed manifest to
  reference an unknown `type: xyz` page type
- **AND** the repair step runs on `occ maintenance:repair`
- **THEN** the repair step exits non-zero with a validation error
  citing the offending page type
- **AND** no `permit-tracker` template is seeded

### Requirement: i18n keys for gallery and seeded templates

The system SHALL ensure every user-visible string in the gallery view
(gallery section title, filter labels, category labels, "Use this
template" button label, empty-state copy) uses i18n keys under the
`buildiq.templates.*` namespace. Every seeded template's `title`,
`description`, `useCase`, and `category` SHALL be stored either as
i18n keys (preferred) or as English strings with Dutch translations
shipped in `l10n/nl.json` so the gallery is bilingual on install
(per the project-wide nl/en minimum).


**ID:** REQ-OBTC-010

#### Scenario: Dutch user sees Dutch gallery copy

- **WHEN** an authenticated Dutch-locale user opens
  `/index.php/apps/buildiq/templates`
- **THEN** the page title, filter labels, and the four seeded
  template descriptions render in Dutch

### Requirement: Instantiating an app from a template MUST match the creation wizard's throttle and gate

`ApplicationsController::createFromTemplate` SHALL carry an equivalent
`#[UserRateLimit]` and MUST apply the same authorization gate as
`ApplicationCreationController::wizard`. It provisions a per-app OpenRegister
register and clones companion schemas — the same fan-out the wizard performs —
which is admin-gated and rate-limited there; the two paths MUST NOT diverge into
an unthrottled register/schema-sprawl amplification vector.

#### Scenario: Repeated template instantiation is throttled
- **WHEN** a caller invokes `createFromTemplate` more times than the rate limit
  permits within the window
- **THEN** the excess requests are rejected by the rate-limit middleware

@e2e exclude covered by tests/Unit/Controller/CreateFromTemplateTest.php::testCreateFromTemplateHasRateLimit (phpunit)

#### Scenario: An unauthorized caller cannot instantiate a template
- **WHEN** a caller who does not meet the wizard's authorization gate invokes
  `createFromTemplate`
- **THEN** the request is rejected with 403, consistent with the wizard

@e2e exclude covered by tests/Unit/Controller/CreateFromTemplateTest.php::testNonAdminIsForbidden (phpunit)
