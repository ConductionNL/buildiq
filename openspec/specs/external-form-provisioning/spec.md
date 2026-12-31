---
status: done
---

# external-form-provisioning Specification

**OpenSpec changes**: [external-form-provisioning](../../changes/external-form-provisioning/), [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

## Purpose

Lets an Buildiq page-designer builder mark a page/schema "externally fillable" by
**provisioning existing primitives** — OpenRegister's anonymous object-create surface
(schema `authorization.create` gated) and Portaliq's `portalPage` object provisioning —
rather than implementing citizen-facing intake inside Buildiq. Replaces the reverted
`public-forms-runtime` feature (PR #8, reverted PR #20) with a thin configuration leaf:
Buildiq writes an OR schema's authorization and a Portaliq `portalPage` object, then
surfaces the resulting public URLs. Buildiq hosts no public controller, no render path,
and no anonymous-write logic of its own.

## Requirements

### Requirement: REQ-EFP-001 Manifest declaration: `runtime.externalForms[]`

The system SHALL support an optional `externalForms` array in the manifest v2 `runtime`
block. Each entry SHALL carry: `id` (string, Buildiq-generated bookkeeping key),
`pageId` (string, the owning page), `register` / `schema` (string slugs, the OR target),
`status` (`enabled` | `disabled`), `publicRead` (boolean, default `false`),
`organisationScope` (string organisation id, or `null`), `portalPage` (object
`{objectId, portalPath}` or `null` when the Portaliq leg has not yet provisioned), and
`trackLinkAction` (object `{enabled: boolean}`). At most one entry exists per `id`;
multiple entries MAY target the same `(register, schema)` pair. Buildiq's manifest
validation layer SHALL reject: an entry missing `register` or `schema`, an unknown
`status` value, a non-boolean `publicRead`/`trackLinkAction.enabled`, and unknown
top-level or nested keys. An app with no `externalForms` entries SHALL serialize
byte-identical manifests to before this feature (purely additive).

#### Scenario: Valid externalForms entry passes validation

<!-- @e2e exclude pure app-side manifest validation, covered by vitest. -->

- **GIVEN** a virtual app manifest
- **WHEN** it declares `runtime.externalForms: [{ id: "ef-1", pageId: "page-1", register: "intake", schema: "report", status: "enabled", publicRead: false, organisationScope: null, portalPage: null, trackLinkAction: { enabled: false } }]`
- **THEN** the validator pass reports no errors
- **AND** the saved manifest round-trips the block losslessly

#### Scenario: Missing register/schema is rejected

<!-- @e2e exclude pure app-side manifest validation, covered by vitest. -->

- **WHEN** the manifest declares an `externalForms` entry with no `schema` key
- **THEN** the validator reports `buildiq.externalForm.error.schema-required`
- **AND** the Save button is disabled

#### Scenario: An app without externalForms serializes byte-identically

<!-- @e2e exclude serialization-regression assertion, covered by vitest. -->

- **GIVEN** a virtual app that has never used this feature
- **WHEN** the app is saved through a build containing this feature
- **THEN** the persisted manifest is byte-identical to the pre-feature baseline

### Requirement: REQ-EFP-002 Builder UI: External access toggle on the Form page editor

`src/components/page-editor/FormPageEditor.vue` SHALL gain an "External access" section,
enabled only when `submitShape === 'endpoint'` and `config.submitEndpoint` resolves to an
OR `/api/objects/{register}/{schema}` shape (otherwise the section renders disabled with
the hint `buildiq.externalForm.hint.requires-or-endpoint`). The section SHALL open
`src/dialogs/ExternalFormAccessDialog.vue` (standalone dialog per the modal-isolation
rule). The dialog SHALL let the builder: enable/disable public create, optionally enable
public read, optionally set an organisation scope, optionally enable the track-link
action, and see the resulting public URLs (raw OR public-create endpoint; Portaliq
`/portal` page when provisioned) before confirming. All `NcSelect`s carry `inputLabel`;
every user-visible string uses English-source i18n keys under `buildiq.externalForm.*`
with nl translations.

#### Scenario: Builder enables external access from the Form page editor

@e2e exclude covered by tests/components/page-editor/FormPageEditor.externalAccess.spec.js > 'resolves register/schema from an OR-shaped submitEndpoint', 'opens the dialog on Configure click' and 'onExternalFormSave appends a new entry when none exists for this page', and tests/dialogs/ExternalFormAccessDialog.spec.js > 'enabling provisions OR authorization + a portalPage and emits the resolved entry' (vitest)

- **GIVEN** a Form page whose `submitEndpoint` is `/api/objects/intake/report`
- **WHEN** the builder opens the "External access" section and clicks "Configure"
- **THEN** `ExternalFormAccessDialog` opens showing the resolved `register: "intake"`, `schema: "report"`
- **WHEN** the builder enables public create and saves
- **THEN** the in-flight manifest gains a `runtime.externalForms` entry with `status: "enabled"`

#### Scenario: Section is disabled for handler-shaped forms

@e2e exclude covered by tests/components/page-editor/FormPageEditor.externalAccess.spec.js > 'is null (disabled) for a handler-shaped form' (vitest)

- **GIVEN** a Form page with `submitShape === 'handler'`
- **WHEN** the builder views the page editor
- **THEN** the "External access" section renders disabled with `buildiq.externalForm.hint.requires-or-endpoint`

### Requirement: REQ-EFP-003 Provisioning: merge-safe schema authorization

`src/services/externalFormProvisioningService.js` SHALL, on enabling public create for a
`(register, schema)` target: `GET /api/schemas/{id}` (resolving `{id}` from the schema
slug), deep-copy the returned `authorization` object, append `"public"` to the `create`
array (and to `read` when `publicRead` is true) without removing or altering any other
group already present in `create`, `read`, `update`, or `delete`, then
`PATCH /api/schemas/{id}` with the full merged `authorization` object as the only changed
top-level key. The service SHALL NEVER send a partial `authorization` fragment (e.g.
`{authorization: {create: [...]}}` alone) — the field replaces wholesale server-side, so
omitting existing groups would silently delete them.

#### Scenario: Enabling public create preserves existing authorization

<!-- @e2e exclude pure request-shape assertion, covered by vitest. -->

- **GIVEN** a schema with `authorization: { read: ["public"], update: ["editors"] }`
- **WHEN** the builder enables public create via the dialog
- **THEN** the PATCH payload's `authorization` is `{ read: ["public"], update: ["editors"], create: ["public"] }`
- **AND** no existing group is removed

#### Scenario: Enabling public read adds to the read array without removing entries

<!-- @e2e exclude pure request-shape assertion, covered by vitest. -->

- **GIVEN** a schema with `authorization: { read: ["members"] }`
- **WHEN** the builder enables public create AND public read
- **THEN** the PATCH payload's `authorization.read` is `["members", "public"]`

### Requirement: REQ-EFP-004 Provisioning: Portaliq `portalPage` object create/update

The provisioning service SHALL create or update a Portaliq `portalPage` object when the
`portaliq`/`portalPage` schema exists on the instance: create (first save) or update
(subsequent saves, matched by the stored `portalPage.objectId`) an OpenRegister object of
register `portaliq`, schema `portalPage`, via `POST`/`PUT /api/objects/portaliq/portalPage`,
with a `type: "create"` action entry
carrying `anonymous: true` bound to the same `(register, schema)` the toggle targets, and
`status: "active"`. When the `portaliq`/`portalPage` schema does not exist on the instance
(OR responds schema-not-found for that register/schema pair), the service SHALL skip this
write, leave `portalPage: null` in the manifest entry, and surface
`buildiq.externalForm.hint.portaliq-unavailable` in the dialog — the OR-only leg (raw
public POST URL) remains fully functional. Disabling the toggle SHALL PUT the linked
`portalPage` object's `status` to `"draft"` (never delete it).

#### Scenario: First save creates a portalPage object

<!-- @e2e exclude live E2E against a running instance deferred (no shared-dev deploy per workflow; also depends on Portaliq's portal-page-provisioning schema being present in the target env); the create-vs-update payload shape is covered by externalFormProvisioningService.spec.js (Vitest). -->

- **GIVEN** the `portaliq`/`portalPage` schema exists and no `portalPage.objectId` is stored yet
- **WHEN** the builder saves the dialog with public create enabled
- **THEN** a new `portalPage` object is created with an `anonymous: true` create action targeting the toggle's `(register, schema)`
- **AND** the returned object uuid is stored as `runtime.externalForms[].portalPage.objectId`

#### Scenario: Portaliq schema not yet available degrades gracefully

<!-- @e2e exclude live E2E against a running instance deferred (no shared-dev deploy per workflow); the 404-degrade branch is covered by externalFormProvisioningService.spec.js's "degrades gracefully" test (Vitest) plus ExternalFormAccessDialog.spec.js's Portaliq-unavailable test. -->

- **GIVEN** the `portaliq`/`portalPage` schema does not exist on the instance
- **WHEN** the builder saves the dialog with public create enabled
- **THEN** the OR schema-authorization PATCH still completes
- **AND** `portalPage` remains `null` in the manifest entry
- **AND** the dialog shows the "Portaliq rendering not available on this instance yet" hint alongside the working raw public-create URL

#### Scenario: Disabling sets the portalPage to draft, not deleted

<!-- @e2e exclude live E2E against a running instance deferred (no shared-dev deploy per workflow); the GET-merge-PUT status-only-change behaviour is covered by externalFormProvisioningService.spec.js's draftPortalPage tests (Vitest). -->

- **GIVEN** an enabled toggle with a linked `portalPage` object
- **WHEN** the builder disables external access
- **THEN** the `portalPage` object's `status` becomes `"draft"`
- **AND** the object is not deleted

### Requirement: REQ-EFP-005 Revoke removes public authorization without touching other groups

Disabling the toggle SHALL reverse REQ-EFP-003's merge: `GET` the current schema, remove
`"public"` from `create` (and from `read` if it was added by this toggle) when present,
leave every other group untouched, and `PATCH` the result. The manifest entry's `status`
SHALL become `"disabled"`.

#### Scenario: Disabling removes only the public entry this toggle added

<!-- @e2e exclude pure request-shape assertion, covered by vitest. -->

- **GIVEN** a schema with `authorization: { create: ["public"], read: ["public"], update: ["editors"] }` where this toggle added `public` to `create` only (`publicRead` was never enabled by this toggle)
- **WHEN** the builder disables the toggle
- **THEN** the PATCH payload's `authorization` is `{ create: [], read: ["public"], update: ["editors"] }`

### Requirement: REQ-EFP-006 Owner-context track-link minting

`src/composables/useTrackLinkAction.js` SHALL expose a `mintTrackLink(register, schema,
objectId, {label, ttlSeconds})` function calling
`POST /api/objects/{register}/{schema}/{id}/integrations/shares` with
`{type: "public-token", label, ttlSeconds}`, returning the minted token's public URL. It
SHALL only be callable from an authenticated Buildiq session viewing an object the
builder/staff member already has access to (a data-register object list/detail view) —
never from an anonymous context, and never invoked automatically as a side effect of an
object being created. It SHALL be offered on a schema's object views only when that
schema's `runtime.externalForms` entry has `trackLinkAction.enabled: true`.

#### Scenario: Staff member mints a track-link for a submitted object

@e2e exclude covered by tests/composables/useTrackLinkAction.spec.js > 'POSTs the shares integration route with type: public-token' and 'builds the public case-token URL from the token when no url is returned', and tests/components/runtime/TrackLinkAction.spec.js > 'mints a track-link and shows the resulting URL' (vitest)

- **GIVEN** an authenticated Buildiq session viewing an object of a schema whose external-form entry has `trackLinkAction.enabled: true`
- **WHEN** the staff member clicks "Mint track-link"
- **THEN** `POST /api/objects/{register}/{schema}/{id}/integrations/shares` is called with `{type: "public-token"}`
- **AND** the returned public `GET /api/public/case-tokens/{token}` URL is shown for the staff member to copy/relay

#### Scenario: Track-link action absent when not enabled

@e2e exclude covered by tests/components/runtime/TrackLinkAction.spec.js > 'renders nothing for this schema when its entry has trackLinkAction.enabled false' (vitest)

- **GIVEN** an external-form entry with `trackLinkAction.enabled: false`
- **WHEN** the staff member views a submitted object of that schema
- **THEN** no "Mint track-link" action is rendered

### Requirement: REQ-EFP-007 Closed integration contract — no Buildiq anonymous surface

Buildiq's external-form-provisioning integration SHALL call exactly:
`GET`/`PATCH /api/schemas/{id}`, `POST`/`PUT /api/objects/portaliq/portalPage`, and
`POST /api/objects/{register}/{schema}/{id}/integrations/shares` — all authenticated,
owner-context calls riding the builder's own NC session. Buildiq SHALL NOT declare any
`#[PublicPage]` route, SHALL NOT import OpenRegister or Portaliq PHP classes, SHALL NOT
read their database tables directly, and SHALL NOT implement a `ShareToken` model or any
anonymous-write/anonymous-render code path of its own.

#### Scenario: Contract surface is closed

<!-- @e2e exclude static source-tree scan, covered by a hydra gate / grep check, not a UI flow. -->

- **WHEN** the Buildiq source tree is scanned for `#[PublicPage]` attributes and for `OCA\OpenRegister`/`OCA\Portaliq` PHP namespace imports
- **THEN** no `#[PublicPage]` route exists anywhere in `lib/Controller/`
- **AND** no OpenRegister or Portaliq PHP namespace is imported anywhere in Buildiq
- **AND** no `ShareToken` class/file exists in the repository

### Requirement: A form can require sign-in at a trust level (REQ-BQCV-019)

A maker SHALL be able to set a sign-in level of low, substantial or high on a registration form and on an externally provisioned form page, or leave it empty for an anonymous form. A form with a level SHALL only be filled in and submitted by someone signed in at that level or higher, for example through DigiD for citizens or eHerkenning for businesses, and SHALL grant no anonymous create. An unknown level, or a level on a form that is also marked public, SHALL be refused on save.

#### Scenario: A form that needs a substantial sign-in

@e2e exclude covered by tests/services/externalFormSignInScenarios.spec.js > 'a substantial form reaches the portal page as substantial, never anonymous, and touches no schema grant' (vitest)

- **GIVEN** a registration form with sign-in level substantial served on a portal
- **WHEN** a visitor who is not signed in opens the form
- **THEN** the portal asks them to sign in at substantial level before the form shows
- **AND** no anonymous create is granted on the form's schema

#### Scenario: A public form cannot carry a level

@e2e exclude covered by tests/Unit/Service/RegistrationFormSignInScenariosTest.php::testAPublicFormCannotCarryALevel (phpunit)

- **GIVEN** a registration form marked public
- **WHEN** the maker sets the sign-in level to high and saves
- **THEN** the save is refused with a message that a public form cannot require sign-in

### Requirement: A form's use is reported where it is served (REQ-BQCV-020)

For each registration form served on a portal, the portal's traffic view SHALL show how many people started the form, how many submitted it, how many abandoned it, the completion rate, and the field most people left on. The counts SHALL be numbers only and SHALL hold no answers.

#### Scenario: An owner sees where people give up

- **GIVEN** a registration form started 200 times and submitted 150 times on a portal, where most of the 50 who left stopped at the field `iban`
- **WHEN** the form's owner opens the portal's forms traffic view
- **THEN** the form's row shows 200 started, 150 submitted, 50 abandoned and a 75 percent completion rate
- **AND** the row names `iban` as the field most people left on
