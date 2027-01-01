# buildiq-exporter Specification

## Purpose

Ships the graduation path that turns a published Buildiq virtual app into a
standalone Nextcloud app — its own `appinfo/info.xml`, its own namespace, its own
GitHub repo, its own CI / release pipeline — with zero runtime dependency on
Buildiq. Given an `Application` record + its companion schemas + sample data, the
exporter generates a complete nextcloud-app-template-shaped tree on disk and either
streams it as a ZIP or pushes it to a new GitHub repo. The exported app boots
Tier-4 (per ADR-024): one bundled `src/manifest.json`, one `<app>_register.json`
schema bundle, no per-slug endpoint workaround, no nested mount — the exported app
**is** the top-level app. Closes the loop on the hybrid model committed to in
`bootstrap-buildiq`.

**OpenSpec changes**: [data-registers-runtime](../../changes/data-registers-runtime/), [harden-rules-authz-and-audit-parity](../../changes/harden-rules-authz-and-audit-parity/)

**Status**: in-progress

## Requirements

### Requirement: ExportJob schema declaration

The system SHALL declare an `ExportJob` schema in
`lib/Settings/openbuild_register.json` (OpenAPI 3.0.0) carrying the
properties `uuid`, `applicationUuid` (UUID-format, required),
`applicationVersion` (semver-pattern, required), `target`
(enum `zip|github`, required), `status` (enum
`queued|running|succeeded|failed`, default `queued`, required),
`githubOrg` (string, optional), `githubRepo` (string, optional),
`githubVisibility` (enum `public|private`, optional),
`includeSeedData` (boolean, default `false`), `downloadUrl` (string,
optional), `downloadExpiresAt` (date-time, optional),
`errorMessage` (string, optional), `log` (array of strings,
optional, append-only progress notes). The schema SHALL declare
`x-openregister-lifecycle` with the
`queued → running → succeeded|failed` state machine (no terminal
re-entry; `failed → queued` permitted only via explicit retry).

#### Scenario: Schema validates a well-formed ExportJob object
@e2e exclude data rule on the exportJob schema, enforced by OpenRegister validation on write; no page shows it.

- **WHEN** an integrator POSTs an ExportJob with
  `applicationUuid`, `applicationVersion: "1.0.0"`, `target: "zip"`
  to OR REST
- **THEN** OR creates the object with `status: "queued"` and a
  fresh `uuid`, and the OR audit trail records the creation event.

#### Scenario: Schema rejects an invalid target
@e2e exclude data rule on the exportJob schema, enforced by OpenRegister validation on write; no page shows it.

- **WHEN** an integrator POSTs an ExportJob with
  `target: "ftp"`
- **THEN** OR returns a 4xx validation error referencing the enum
  constraint on `target` and the ExportJob is NOT created.

#### Scenario: Disallowed lifecycle transition rejected
@e2e exclude data rule on the exportJob schema, enforced by OpenRegister validation on write; no page shows it.

- **WHEN** the system attempts to transition an ExportJob from
  `succeeded` back to `running`
- **THEN** the OR lifecycle engine rejects the transition with a
  4xx error and the audit trail records the attempt.

---

### Requirement: Export targets a specific Application version

The export pipeline SHALL operate on a **specific published version**
of an Application — never on the in-flight draft. The frontend dialog
SHALL default the version field to the Application's current
`published` version (per `buildiq-versioning`). The system SHALL
reject an export request whose `applicationVersion` does not match any
known published version of the referenced Application.

#### Scenario: Default version is the current published version
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.

- **WHEN** the user opens the Export dialog for an Application whose
  current published version is `1.2.0`
- **THEN** the dialog's version field is pre-filled with `1.2.0`.

#### Scenario: Reject export of an unknown version
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.

- **WHEN** the user submits an export with
  `applicationVersion: "9.9.9"` and no such published version exists
- **THEN** the controller returns 422 with an error message naming
  the unknown version and no ExportJob is created.

#### Scenario: Reject export of a draft
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.

- **WHEN** the user submits an export with an `applicationVersion`
  that resolves to a `draft` (not `published`) snapshot
- **THEN** the controller returns 422 with an error message
  indicating drafts cannot be exported.

---

### Requirement: Exported tree shape conforms to the nextcloud-app-template baseline

The exported archive SHALL contain a directory tree matching the
snapshot of `nextcloud-app-template` embedded under
`lib/Resources/template/`, with every placeholder
(`{{appId}}`, `{{appNamespace}}`, `{{appName}}`,
`{{appDescription}}`, `{{appVersion}}`, `{{authorName}}`,
`{{authorEmail}}`, `{{license}}`) replaced by values derived from
the source Application's manifest + ExportJob inputs. The tree
SHALL include at minimum:

- `appinfo/info.xml` carrying the new id, namespace, version,
  navigation entry, and dependencies declared by the source
  manifest.
- `lib/AppInfo/Application.php` with the new namespace.
- `lib/Settings/<newapp>_register.json` carrying the companion
  schemas referenced by the manifest, slug-prefixed where the
  source uses the shared `buildiq` namespace.
- `lib/Repair/InitializeSettings.php` invoking
  `ConfigurationService::importFromApp()` against the new
  register.
- `src/manifest.json` — the source Application's manifest blob,
  with its `version` field set to the exported `applicationVersion`.
- `src/main.js` mounting `<CnAppRoot>` via
  `useAppManifest('<newapp>', bundledManifest)` (Tier-4 pattern).
- `src/App.vue` shell.
- `package.json` with deps (Vue 2.7, `@conduction/nextcloud-vue`,
  `@nextcloud/vue`, build tooling) carried over from the snapshot.
- `composer.json` with PHP deps + the Conduction PHPCS / PHPMD /
  Psalm / PHPStan / PHPUnit toolchain carried over.
- `.github/workflows/code-quality.yml`,
  `.github/workflows/release-stable.yml`,
  `.github/workflows/release-beta.yml` — Conduction-standard
  pipelines from the snapshot, with `{{appId}}` placeholders
  resolved.
- `README.md`, `LICENSE` (defaulting to EUPL-1.2; user-overridable
  per Decision 6 of `design.md`), `phpcs.xml`, `phpmd.xml`,
  `psalm.xml`, `phpstan.neon`, `phpunit.xml`.

#### Scenario: Tree shape matches the snapshot
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** an export against a minimal manifest completes
- **THEN** unzipping the archive yields every path listed in the
  embedded template's path manifest, with no unresolved
  `{{placeholder}}` tokens remaining in any text file.

#### Scenario: info.xml carries the manifest's navigation entry
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the source manifest declares a menu entry
  `{ id: "Things", label: "...", route: "Things" }`
- **THEN** the exported `appinfo/info.xml` contains a corresponding
  `<navigations><navigation>` declaration whose `id` matches the
  exported appId and whose `name` matches the manifest entry's
  label.

---

### Requirement: Companion schemas migrate into the exported app's own namespace

The exporter SHALL emit a `lib/Settings/<newapp>_register.json`
declaring a fresh OR register namespace named after the exported
appId, and SHALL relocate every companion schema referenced by the
source manifest from Buildiq's `buildiq` namespace into that
new namespace. The exporter SHALL rewrite every
`config.register` / `config.schema` reference inside the embedded
`src/manifest.json` so the exported app reads from its own
register, not from `buildiq`. The exporter SHALL NOT copy the
`Application`, `BuiltAppRoute`, or `ExportJob` schemas into the
new register (those are Buildiq's internal machinery).

#### Scenario: Manifest references rewritten to the new namespace
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the source manifest references
  `{ register: "buildiq", schema: "hello-message" }` on a page
  config
- **THEN** the exported `src/manifest.json` references
  `{ register: "hello-world", schema: "hello-message" }` (assuming
  exported appId `hello-world`).

#### Scenario: Buildiq internals excluded from the exported register
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the exporter writes
  `lib/Settings/<newapp>_register.json`
- **THEN** the file contains the companion schemas referenced by
  the manifest but contains NO `Application`, `BuiltAppRoute`, or
  `ExportJob` schema entries.

---

### Requirement: Exported manifest is bundled and Tier-4

The exported `src/manifest.json` SHALL be the **sole** manifest
source for the exported app — there SHALL NOT be a per-slug manifest
endpoint, an `options.fetcher` redirect, or any other runtime
indirection (the workaround documented in bootstrap-buildiq
Decision 4 collapses for the exported app because it owns exactly
one manifest). The generated `src/main.js` SHALL call
`useAppManifest('<newapp>', bundledManifest)` with the bundled blob
directly. The exported app SHALL NOT mount a nested `CnAppRoot` —
its `CnAppRoot` is the top-level mount (the nested-mount
arrangement of bootstrap-buildiq Decision 5 collapses for the
same reason).

#### Scenario: Generated main.js mounts CnAppRoot at top level
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** an export completes and `src/main.js` is inspected
- **THEN** the file contains `useAppManifest('<newapp>',
  bundledManifest)` and the `<CnAppRoot>` mount is on
  `#content`, with no parent `<CnAppRoot>` wrapper.

#### Scenario: No manifest endpoint exists in the exported app
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the exported `appinfo/routes.php` is inspected
- **THEN** the file contains NO route mapping to a
  `getManifest` controller method.

---

### Requirement: Export target — ZIP archive

When the user selects target `zip`, the system SHALL produce a
single `.zip` file containing the full exported tree, store it in
Nextcloud's app-data area under
`appdata_<instance>/buildiq/exports/<jobUuid>/`, set the
ExportJob's `downloadUrl` to
`/index.php/apps/buildiq/api/exports/{uuid}/download`, set
`downloadExpiresAt` to 24 hours after job completion, and transition
the job to `succeeded`. After expiry, the download endpoint SHALL
return 410 Gone and the archive SHALL be purged by a daily
cleanup background job.

#### Scenario: ZIP download succeeds within 24h
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.

- **WHEN** the user requests an export with target `zip` and the
  job completes 5 minutes ago
- **THEN** GETting `downloadUrl` returns a 200 with
  `Content-Type: application/zip` and a body whose unzip is
  byte-equivalent to the produced archive.

#### Scenario: ZIP download expires after 24h
@e2e exclude timing property: needs the clock 25 hours past job completion and the daily cleanup job; not reachable in a browser run.

- **WHEN** the user requests the same `downloadUrl` 25 hours after
  job completion
- **THEN** the endpoint returns 410 Gone and the archive has been
  removed from app-data.

---

### Requirement: Export target — GitHub repository

When the user selects target `github`, the system SHALL:

1. Create a new GitHub repository under the user-supplied org with
   the user-supplied name and visibility (`public` or `private`).
2. Push the exported tree as an initial commit on a `bootstrap`
   branch.
3. Open a pull request from `bootstrap` to the repo's default
   branch (`development` if the org's standard ruleset prescribes
   it, otherwise `main`) with a placeholder title
   `"chore: bootstrap from Buildiq"` and a body linking back to
   the source Buildiq Application.
4. Populate the ExportJob's `downloadUrl` field with the resulting
   PR URL.

The GitHub PAT SHALL be provided once by the user in the export
dialog and SHALL be stored exclusively via Nextcloud's
`ICredentialsManager`. The PAT SHALL NOT be persisted on the
ExportJob object, in plaintext logs, or in any
`x-openregister-lifecycle` audit field. Token usage SHALL be
scoped to the single export run; the credential record SHALL be
deleted on job terminal state (succeeded or failed).

Every GitHub call made on this path SHALL be relayed through
OpenRegister's credential broker (`CredentialBrokerService::request()`).
On any broker-relayed call failure — a non-2xx upstream response or a
broker-level exception — the resulting `errorMessage` SHALL include the
real upstream HTTP status code and a truncated, scrubbed excerpt of the
response body or failure reason, so the cause is diagnosable without a
blind retry. Any GitHub PAT-shaped token SHALL be redacted from that
detail before it reaches `errorMessage` or a log line.

#### Scenario: GitHub export creates repo + PR
@e2e exclude pushes to GitHub (an external system) with a real broker credential; the test stack has no GitHub account.

- **WHEN** the user submits an export with `target: github`, org
  `acme-co`, repo `hello-world`, visibility `public`, and a valid
  PAT
- **THEN** the job completes with `status: succeeded`,
  `downloadUrl` set to the PR URL, the repo exists at
  `github.com/acme-co/hello-world`, the `bootstrap` branch
  contains the exported tree, and a PR is open against the
  default branch.

#### Scenario: PAT is wiped on job terminal state
@e2e exclude pushes to GitHub (an external system) with a real broker credential; the test stack has no GitHub account.

- **WHEN** an ExportJob reaches `succeeded` or `failed`
- **THEN** no record of the PAT exists in
  `ICredentialsManager` for that job's key.

#### Scenario: Auth failure surfaces in errorMessage
@e2e exclude pushes to GitHub (an external system) with a real broker credential; the test stack has no GitHub account.

- **WHEN** the user submits an export with an invalid PAT
- **THEN** the job transitions to `failed`, `errorMessage`
  contains a human-readable auth-failure summary (without echoing
  the PAT), and no repo is created.

#### Scenario: Upstream failure detail surfaces in errorMessage
@e2e exclude pushes to GitHub (an external system) with a real broker credential; the test stack has no GitHub account.

- **WHEN** any broker-relayed GitHub call in the push flow (create-repo,
  blob/tree/commit/ref creation, pull-request creation) fails — whether
  GitHub returns a non-2xx status (e.g. `403` missing the `workflow`
  scope, `404` for a typo'd org, `422` for a malformed payload, a `429`/
  secondary-rate-limit response) or the broker call itself throws
- **THEN** the job transitions to `failed` and `errorMessage` includes
  the upstream HTTP status code and a truncated, scrubbed excerpt of the
  response body (or the scrubbed failure reason for a broker-level
  exception), instead of a bare, content-free failure string
- **AND** no GitHub PAT-shaped token appears anywhere in `errorMessage`
  or in the corresponding log line

### Requirement: Export is asynchronous via Nextcloud's IJob

The exporter SHALL run as a Nextcloud background job
(`lib/BackgroundJob/RunExportJob.php` implementing
`OCP\BackgroundJob\IJob`) registered in `appinfo/info.xml`. The
`POST /api/applications/{slug}/exports` endpoint SHALL return 202
Accepted immediately with the ExportJob's UUID, and the background
job SHALL pick up the queued job on its next tick (or sooner if
Nextcloud's job scheduler is configured for immediate dispatch).
The frontend SHALL poll the ExportJob via OR REST every 2 seconds
until terminal state.

#### Scenario: POST returns 202 immediately
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.

- **WHEN** the user submits an export
- **THEN** the controller returns 202 in under 500ms with the
  ExportJob UUID in the response body.

#### Scenario: Background job advances the ExportJob
@e2e exclude background job (RunExportJob, cron-driven, no HTTP session); no page in the flow.

- **WHEN** the background job runs against a `queued` ExportJob
- **THEN** the job transitions through `running` to
  `succeeded` (or `failed`) and the `log` array gains entries
  describing the major phases (`template-copy`,
  `placeholder-replacement`, `manifest-bundling`,
  `schema-emission`, `archive-or-push`, `complete`).

---

### Requirement: Re-exports are idempotent

The system SHALL ensure that re-exporting the same Application version with the same
`includeSeedData` flag produces a byte-equivalent ZIP archive.
The exporter SHALL NOT embed creation timestamps, random UUIDs, or
the running Buildiq instance's identity into any text file
committed to the exported tree. The PHP `composer.json` and JS
`package.json` SHALL pin dependency versions identically across
runs.

#### Scenario: Two ZIPs of the same version match byte-for-byte
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the user exports `applicationVersion: 1.0.0` twice in
  a row with the same `includeSeedData` value
- **THEN** the two resulting ZIPs are byte-equivalent (or, if a
  modern ZIP tool's timestamp encoding precludes byte equality,
  their unzipped trees produce identical SHA-256 file digests).

#### Scenario: GitHub re-export against an existing repo fails fast
@e2e exclude pushes to GitHub (an external system) with a real broker credential; the test stack has no GitHub account.

- **WHEN** the user re-exports to GitHub with the same
  `githubOrg` + `githubRepo` that already exist
- **THEN** the job transitions to `failed` with
  `errorMessage: "Repository <org>/<repo> already exists"` and no
  destructive push is attempted.

---

### Requirement: Optional seed-data inclusion

When `includeSeedData: true`, the exporter SHALL include a
`lib/Repair/SeedSampleData.php` step in the exported tree that
seeds the sample objects currently held in the source
Application's namespace into the exported app's namespace on
first install. The repair step SHALL guard on existing-object
identity to remain idempotent across re-installs.

#### Scenario: Seed data appears in the exported tree when toggled on
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the user exports an Application whose namespace
  contains three sample `hello-message` objects with
  `includeSeedData: true`
- **THEN** the exported tree contains
  `lib/Repair/SeedSampleData.php` carrying those three objects'
  payloads, registered as a `<post-migration>` step in
  `appinfo/info.xml`.

#### Scenario: Seed data omitted when toggled off
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the user exports the same Application with
  `includeSeedData: false`
- **THEN** the exported tree contains NO `SeedSampleData.php`
  file and no `<post-migration>` reference to it in
  `appinfo/info.xml`.

---

### Requirement: Exported app boots standalone with zero Buildiq dependency

The system SHALL ensure that the exported app, when installed in a Nextcloud
instance that does NOT have Buildiq installed, boots to a working
`CnAppRoot`-rendered surface using only its bundled
`src/manifest.json` + companion register + standard Conduction
runtime dependencies. The exported `composer.json`,
`package.json`, and `appinfo/info.xml` SHALL NOT reference
`buildiq` as a dependency, peer dependency, or required app.

#### Scenario: Exported app installs without Buildiq
@e2e exclude installs the exported app on a second Nextcloud without buildiq; the test stack has one instance with buildiq enabled.

- **WHEN** the exported app is enabled on a Nextcloud instance
  that has OpenRegister installed but NOT Buildiq
- **THEN** the app's top-bar entry appears, navigating to it
  renders the manifest-driven index page, and no error logs
  reference a missing `buildiq` dependency.

#### Scenario: No buildiq string in exported dependency files
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **WHEN** the exported `composer.json`, `package.json`, and
  `appinfo/info.xml` are inspected
- **THEN** none of them contains the substring `buildiq`
  (case-insensitive) as a dependency reference.

### Requirement: An app's agents are resolved WITHOUT a binding

The exporter MUST resolve an application's agents by querying `agent`
objects whose `applicationSlug` matches the application's slug, filtered to
the `buildiq` register and `agent` schema BY SLUG, never by numeric
register/schema id.

Numeric register/schema ids in OpenRegister are auto-increment columns
assigned per instance at creation time. They are NOT stable across a fresh
install — the `buildiq` register and `agent` schema get whatever ids
happen to be next on a given instance. A resolver pinned to one instance's
numeric ids matches nothing on any other instance: the underlying
`findAll()` call returns an empty result rather than an error, so the
export completes successfully having silently bundled zero agents.

@e2e exclude pure-backend register/schema-id-vs-slug resolution contract — verified by `FlowAndAgentExportBundlerTest::testAgentsAreResolvedByApplicationSlugRatherThanABinding`, which asserts the `findAll()` filter carries the slugs, and by a live docker-compose round trip on a fresh instance (see tasks.md #4); no Playwright-testable UI surface distinguishes a numeric-id lookup from a slug lookup — both produce the same UI when they happen to agree, which is exactly the defect this requirement guards against

#### Scenario: Agent resolution is portable across instances
- **WHEN** an application's agents are resolved for export
- **THEN** the register/schema filter MUST identify the `buildiq`
  register and `agent` schema by their SLUGS
- **AND** the resolution MUST succeed identically regardless of what
  numeric ids those register and schema rows happen to have on the running
  instance

### Requirement: Bound data registers' schema definitions are bundled into every export

`ExportService::generateAppZip()` SHALL, for every `dataRegisters` binding the source Application declares, resolve the named register and write its schema definitions into the exported tree at `lib/Settings/data-registers/<register-slug>.schema.json` — one file per
binding, containing JSON Schema definitions only. This file SHALL NOT be
merged into the exported app's own `<app>_register.json` and SHALL NOT be
referenced by any `<repair-step>` in the exported `appinfo/info.xml` — it is
reference documentation of a register the exported app does not own,
consuming the same non-ownership contract `Application.dataRegisters`
already establishes for the running virtual app. An Application with no
`dataRegisters` SHALL produce an export tree with no
`lib/Settings/data-registers/` directory at all — this requirement is fully
additive and has no effect on an export that predates it.

#### Scenario: Export bundles schema defs for every declared binding
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **GIVEN** a published Application whose `dataRegisters` is
  `[{ "register": "spectr", "label": "Spectr market intelligence data" }]`
- **WHEN** the Application is exported (either target: `zip` or `github`)
- **THEN** the exported tree contains
  `lib/Settings/data-registers/spectr.schema.json` holding the `spectr`
  register's current schema definitions
- **AND** `lib/Settings/spectr_register.json` (an app-owned-looking filename)
  is NOT created — the file lives only under the dedicated
  `data-registers/` subdirectory

#### Scenario: Export with no bindings produces no data-registers directory
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **GIVEN** a published Application whose `dataRegisters` is absent or `[]`
- **WHEN** the Application is exported
- **THEN** the exported tree contains no `lib/Settings/data-registers/`
  directory

### Requirement: Per-binding includeData toggle controls data-register row-data inclusion

The `exportJob` schema SHALL gain an optional `dataRegisters` array property
(items shaped `{ register: string, includeData: boolean }`, default `[]`),
populated by `ExportJobService::queue()` from the submit request body —
mirroring the existing `includeSeedData` field's role as export-flow state
persisted on the async job record, not Application configuration. For each
binding whose `includeData` is `true`, `ExportService::generateAppZip()`
SHALL additionally write
`lib/Settings/data-registers/<register-slug>.seed-data.json` containing that
register's current row data as a reference fixture, alongside (never instead
of) that binding's schema-definitions file. A binding omitted from the
export request's `dataRegisters`, or present with `includeData: false`,
SHALL produce its schema-definitions file only — no row data SHALL be
written for it under any circumstance where `includeData` is not explicitly
`true`.

#### Scenario: includeData true bundles row data alongside the schema
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **GIVEN** a published Application bound to `spectr`, exported with request
  body `dataRegisters: [{ "register": "spectr", "includeData": true }]`
- **WHEN** the export completes
- **THEN** the exported tree contains both
  `lib/Settings/data-registers/spectr.schema.json` and
  `lib/Settings/data-registers/spectr.seed-data.json`
- **AND** neither file is referenced by any `<repair-step>` in the exported
  `appinfo/info.xml`

#### Scenario: includeData omitted defaults to schema-defs-only
@e2e exclude content of the generated app tree (a file-generation rule checked by reading the produced files); no page shows it.

- **GIVEN** the same Application, exported with a request body that omits
  `dataRegisters` entirely
- **WHEN** the export completes
- **THEN** the exported tree contains
  `lib/Settings/data-registers/spectr.schema.json`
- **AND** it does NOT contain `lib/Settings/data-registers/spectr.seed-data.json`

### Requirement: Export download authorization MUST read the persisted requester identity

`ExportsController::isAuthorisedForJob` SHALL authorize a download against the
requester identity actually persisted on the export-job record (`requestedBy`,
falling back to `@self.owner`), not against a `submittedBy` key that is never
written. The check MUST NOT rely on the accidental `@self.owner` fallback as its
only path.

#### Scenario: The persisted requester may download their export
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.
- **WHEN** the user recorded as the job's `requestedBy` requests the download
- **THEN** the download is authorized

#### Scenario: A stranger is denied
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.
- **WHEN** a different, non-admin user requests the same job's download
- **THEN** the request is denied (404-masked), not silently allowed via a fallback

#### Scenario: An admin is authorized only for a job that exists
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.
- **GIVEN** an NC admin
- **WHEN** they run (`POST /api/exports/{uuid}/run`) or download a job UUID that has no export-job record, or whose record was deleted
- **THEN** the answer is 404 `Unknown export job.`, as for any unknown UUID
- **AND** no archive kept for that UUID is handed out

#### Scenario: A job without its archive yet is not ready, not unknown
@e2e exclude HTTP contract of the exports API (status and body of a direct request); belongs in the Newman collection, no page involved.
- **GIVEN** an authorized caller and a job whose status is `queued` or `running`
- **WHEN** they request the download before the archive exists
- **THEN** the answer is 409 `{error: "Export is not ready yet.", status}`

### Requirement: Export submission enforces CSRF protection

The export submission endpoint (`POST /apps/buildiq/api/applications/{slug}/exports`) SHALL enforce Nextcloud's CSRF protection: the controller method SHALL NOT carry `#[NoCSRFRequired]`, so a request without a valid `requesttoken` is rejected by the AppFramework middleware before the controller body runs. The download endpoint (`GET /api/exports/{uuid}/download`) SHALL remain CSRF-exempt (`#[NoCSRFRequired]`) because it must be reachable via plain browser navigation for the ZIP stream; it SHALL remain an idempotent GET guarded by per-job authorization with 404-masking.

#### Scenario: Cross-site POST without a request token is rejected
@e2e exclude security property of the AppFramework CSRF middleware on a forged cross-site request; not observable in the page.

- **GIVEN** a user with a valid Nextcloud session and export rights on application `hello-world`
- **WHEN** a POST to `/apps/buildiq/api/applications/hello-world/exports` arrives without a valid `requesttoken` header (e.g. a cross-site form/fetch riding the session cookie)
- **THEN** the middleware SHALL reject the request before `ExportsController::submit` executes
- **AND** no ExportJob SHALL be queued and no GitHub push SHALL occur

#### Scenario: SPA submission with the request token succeeds unchanged

@e2e exclude covered by tests/Unit/Controller/ExportsControllerTest.php::testSubmitDoesNotCarryNoCsrfRequiredWhileDownloadDoes and tests/Unit/Controller/ExportsControllerTest.php::testSubmitQueuesJobAndReturns202 (phpunit)

- **WHEN** `ExportDialog.vue` submits the same POST through `@nextcloud/axios` (which sends the `requesttoken`)
- **THEN** the request SHALL pass the CSRF check and behave exactly as before this change (202 Accepted with `{ uuid }`)

#### Scenario: Download stays reachable by navigation

@e2e exclude covered by tests/Unit/Controller/ExportsControllerTest.php::testSubmitDoesNotCarryNoCsrfRequiredWhileDownloadDoes, testDownloadReturnsZipForOwner and testDownloadReturns404ForUnauthorizedCaller (phpunit)

- **WHEN** an authorised user opens `/apps/buildiq/api/exports/{uuid}/download` as a plain browser navigation (no `requesttoken`)
- **THEN** the ZIP SHALL stream successfully for an authorised, unexpired job
- **AND** an unauthorised caller SHALL still receive 404 (masked), regardless of CSRF exemption

### Requirement: The GitHub export holds no token

Buildiq SHALL NOT accept, store, or transmit a GitHub Personal Access Token on the
export path. `GitHubPushService` SHALL make every GitHub call — repo-existence check,
create-repo, create-blob/tree/commit/ref, open-pull-request — through OpenRegister's
`CredentialBrokerService`, passing `{method, path, body}` plus a credential UUID and the
credential owner's UID. The service SHALL NOT construct the GitHub base URL itself: the
host is the broker's host-lock, and a service that can name the host can name a different
one.

When the broker is unavailable, or when a `target=github` job carries no
`githubCredentialId`, the push SHALL fail closed with an explanatory error. There SHALL
be no token-bearing fallback path.

The `githubPat` request field, `ExportJobService::fetchPat()`, `clearPat()`,
`credentialKey()`, and the `ICredentialsManager` dependency SHALL NOT exist.

#### Scenario: A GitHub export without a credential is refused
@e2e exclude runs a target=github ExportJob server-side and asserts no outbound GitHub call; the job runner and the outbound call are not observable in the page.

- **WHEN** a `target=github` ExportJob is run with an empty `githubCredentialId`
- **THEN** the job fails with an error naming the missing broker credential
- **AND** no outbound call to GitHub is made

#### Scenario: The push fails closed when the broker is absent
@e2e exclude needs an instance without OpenRegister's credential broker; the throw is server-side.

- **WHEN** `GitHubPushService::push()` runs on an instance without OpenRegister's
  credential broker
- **THEN** it throws, rather than falling back to any token-bearing path

#### Scenario: The export dialog offers credentials, never a token field

@e2e tests/e2e/export-github-credential.spec.ts
- **WHEN** a user selects the GitHub target in the export dialog
- **THEN** the dialog offers a picker over the user's `github` broker credentials
- **AND** no password/token input is rendered
- **AND** submitting without a selected credential is refused client-side

### Requirement: The ExportJob record carries a credential reference, not a secret

The `exportJob` schema SHALL carry `githubCredentialId` (the UUID of a `github`
credential in OpenRegister's broker) and `requestedBy` (the Nextcloud UID of the queueing
user). Both are non-secret by construction: the token behind `githubCredentialId` lives in
the vault and is injected server-side, and `requestedBy` is a plain UID.

`requestedBy` SHALL be carried on the record because `RunExportJob` is a cron-driven job
with no HTTP session, and the broker's owner/IDOR guard needs an identity to check the
credential against.

Neither property SHALL be required: ExportJobs created before this change, and every
`target=zip` job, simply do not have them.

@e2e exclude Schema-shape contract on an OR-backed record, verified by
`ExportJobServiceTest` (the queued job carries `githubCredentialId` + `requestedBy` and no
secret) — there is no user-visible surface to drive.

#### Scenario: Queueing a GitHub export records the credential reference

- **WHEN** a user queues a `target=github` export with a selected credential
- **THEN** the ExportJob record carries that credential's UUID in `githubCredentialId`
- **AND** carries the queueing user's UID in `requestedBy`
- **AND** carries no secret in any field

### Requirement: The remote-registry token is stored sensitive

`registry_token` SHALL be written to app config with `sensitive: true`, so Nextcloud
encrypts it at rest and redacts it from `occ config:app:get`, `occ config:list`, and the
support/status dumps those feed. A repair step SHALL re-flag a token stored before this
release, so an existing install is migrated without the admin retyping it.

The token SHALL remain write-only: `getSettings()` returns only a `registry_token_set`
boolean, never the value.

@e2e exclude Storage-flag and CLI-redaction behaviour, with no user-visible surface —
covered by `SettingsServiceTest`.

#### Scenario: A stored registry token is redacted from CLI output

- **WHEN** an admin saves a remote-registry token and an operator runs
  `occ config:app:get buildiq registry_token`
- **THEN** the value is not printed in cleartext
