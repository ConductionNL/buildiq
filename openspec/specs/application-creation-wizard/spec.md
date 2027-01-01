---
status: done
---

# application-creation-wizard Specification

## Purpose

Replaces the legacy single-form "Add Application" dialog with a four-step wizard
that provisions the full ADR-002 chain in one atomic backend call: an `Application`
row + N `ApplicationVersion` rows + N per-version registers (named
`buildiq-{appSlug}-{versionSlug}`), each pre-seeded with the default `hello-message`
schema and the default manifest. Supports `single | dev-prod | dev-staging-prod |
custom` presets, enforces unique slugs per chain (leading-`_` reserved for buildiq
system use), provides full rollback on any provisioning failure, sets the caller as
sole owner, and retires install-time auto-seed (`SeedHelloWorld` does not return) —
fresh installs are empty until the admin runs the wizard.

## Requirements

### Requirement: Wizard replaces the legacy Add-Application entry point

The Virtual apps index SHALL open the four-step `CreateApplicationWizard` dialog when the
admin clicks the "Add Application" button. The legacy single-form Add-Application dialog
SHALL be removed in the same change. No fallback / feature-flagged escape hatch SHALL
exist.

**ID:** REQ-OBWIZ-001

#### Scenario: Clicking Add Application opens the wizard

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts
- **WHEN** the admin clicks the "Add Application" button on the Virtual apps index
- **THEN** the `CreateApplicationWizard` `NcModal` opens at step 1 (Basics)
- **AND** no other dialog opens; the legacy single-form Add dialog is absent from the bundle

### Requirement: Four-step wizard shape

The wizard SHALL consist of four steps in fixed order: (1) **Basics** — name, slug, description, optional light + dark icon upload; (2) **Preset** — radio cards for `single`, `dev-prod`, `dev-staging-prod`, `custom`; (3) **Custom chain** — admin-defined version list, shown ONLY when preset is `custom`; (4) **Review** — read-only summary + Create button.

Selecting any preset other than `custom` SHALL skip step 3 and jump straight to step 4.

**ID:** REQ-OBWIZ-002

#### Scenario: Selecting a canned preset skips the custom step

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts

- **WHEN** the admin selects the `dev-prod` preset in step 2 and clicks Next
- **THEN** the wizard advances directly to step 4 (Review)
- **AND** step 3 (Custom chain) is not visible at any point

#### Scenario: Selecting Custom shows the custom-chain composer

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts

- **WHEN** the admin selects the `custom` preset in step 2 and clicks Next
- **THEN** the wizard advances to step 3 (Custom chain)
- **AND** step 3 is pre-populated with one row named `Production` (slug `production`)

#### Scenario: Back navigation preserves state

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts
- **WHEN** the admin is on step 4 and clicks Back twice (to land on step 2)
- **THEN** the previously-entered name, slug, and description from step 1 are still in place
- **AND** the previously-selected preset is still highlighted

### Requirement: Preset shapes

Each preset SHALL produce a deterministic version chain when reviewed and submitted:

| Preset | Chain (upstream → downstream) | Production pointer |
|--------|-------------------------------|--------------------|
| `single` | `production` | `production` |
| `dev-prod` | `development → production` | `production` |
| `dev-staging-prod` | `development → staging → production` | `production` |
| `custom` | Admin-defined in step 3 | Terminal (bottom) row |

@e2e exclude pure-backend OR-object-chain contract — version chain wiring (`promotesTo`, `productionVersion`), ApplicationVersion slug existence, and register provisioning are all OR REST + PHPUnit contracts; no independent Playwright-testable UI surface beyond the wizard step coverage in REQ-OBWIZ-002

**ID:** REQ-OBWIZ-003

#### Scenario: dev-staging-prod preset produces a three-version chain

@e2e exclude covered by tests/Unit/Service/ApplicationCreationServiceTest.php::resolveVersionChainReturnsDevStagingProdPreset (phpunit): the chain is development, staging, production. The promotesTo and productionVersion wiring is asserted on the two-version chain in tests/Unit/Service/ApplicationCreationRollbackCoverageTest.php::testSuccessfulCreationWiresChainAndReleasesLock, through the same loop.

- **WHEN** the admin completes the wizard with preset `dev-staging-prod`, app name `My App`,
  app slug `my-app`
- **THEN** three `ApplicationVersion` records exist with slugs `development`, `staging`,
  `production`
- **AND** `development.promotesTo` points at the staging record's UUID
- **AND** `staging.promotesTo` points at the production record's UUID
- **AND** `production.promotesTo` is null (terminal)
- **AND** the Application's `productionVersion` points at the production record's UUID

#### Scenario: Single preset produces one-version chain with terminal production

@e2e exclude covered by tests/Unit/Service/ApplicationCreationServiceTest.php::resolveVersionChainReturnsSinglePreset (phpunit): one version with the slug production

- **WHEN** the admin completes the wizard with preset `single`, app slug `<slug>`
- **THEN** one `ApplicationVersion` record exists with slug `production`
- **AND** the Application's `productionVersion` points at it
- **AND** the version's `promotesTo` is null

### Requirement: Custom-chain composer

When the admin selects the `custom` preset, step 3 SHALL present an add-row list where each
row carries a `name` text input and an auto-derived `slug` chip. The composer SHALL support
adding rows (`+ Add version` button), removing rows (`×` per row), and reordering rows
(both via drag handles and via `↑`/`↓` keyboard-accessible buttons). Row order top-to-bottom
SHALL be interpreted as upstream-to-downstream. The composer SHALL enforce a minimum of one
row.

**ID:** REQ-OBWIZ-004

#### Scenario: Admin composes a 3-version chain by adding rows

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts
- **WHEN** the admin starts on step 3 (one default row `Production`)
- **AND** clicks `+ Add version` to append a second row, types `Staging` as the name
- **AND** clicks `+ Add version` again to append a third row, types `Development` as the name
- **AND** uses the `↑` button on the `Development` row twice to move it to the top
- **AND** uses the `↓` button on the `Production` row once to move it below `Staging`
- **THEN** the row order top-to-bottom is `Development`, `Staging`, `Production`
- **AND** advancing to step 4 shows the chain as `development → staging → production`

#### Scenario: Composer cannot have zero rows

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts

- **WHEN** the admin starts on step 3 with the default `Production` row
- **AND** clicks `×` on the `Production` row
- **THEN** the row is NOT removed; an inline error appears: "At least one version is required"

### Requirement: Slug derivation + leading-underscore rejection

The wizard SHALL auto-derive slugs from names client-side via a `toKebabCase` function: lowercase the input, replace spaces with `-`, strip characters outside `[a-z0-9-]`, collapse double `--`, trim leading/trailing `-`. The derived slug SHALL be displayed as an editable chip with an `Advanced` toggle that reveals the slug input.

The slug pattern (enforced both client-side and server-side) SHALL be `^(?!_)[a-z0-9][a-z0-9-]*[a-z0-9]$`. Leading underscores SHALL be rejected with the user-facing message: "Version slugs cannot start with `_` (reserved for buildiq system use)."

While a step is invalid the wizard SHALL refuse to advance past it and SHALL
render the reason. `CnWizardDialog` (the shared `@conduction/nextcloud-vue`
shell) is a **validate-on-advance** wizard: its `validate(stepId, stepData)` prop
runs when the primary action is pressed, and a `string` outcome both blocks the
step transition and is rendered as the step-level explanation alongside the
offending row's own inline error.

The primary action itself is NOT disabled. It binds `:disabled="loading"` only
and the component exposes no validity input, so no consumer can disable it —
this has never been true on any branch. Disabling the primary action until the
current step is valid is recorded as a **future `CnWizardDialog` enhancement**;
it is a presentational improvement over the refusal-plus-explanation guarantee
above, not a gap in it, and nothing depends on it.

**ID:** REQ-OBWIZ-005

#### Scenario: Slug auto-derives from app name

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts

- **WHEN** the admin types `My Cool App` in step 1's name field
- **THEN** the slug chip displays `my-cool-app`

#### Scenario: Leading-underscore slug is rejected

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts
- **WHEN** the admin opens the Advanced toggle and types `_internal` as a version slug
- **THEN** an inline error appears: "Version slugs cannot start with `_` (reserved for
  buildiq system use)"
- **AND** the row's slug chip is marked as errored
- **AND** pressing Next does NOT leave the step, and the wizard renders "Complete the
  custom version chain."

#### Scenario: Slug with invalid characters is rejected

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts

- **WHEN** the admin types `My App!` as a version name and opens the Advanced toggle
- **AND** types `my app!` (with space and `!`) in the slug input
- **THEN** an inline error appears: "Slug must match `^(?!_)[a-z0-9][a-z0-9-]*[a-z0-9]$` —
  lowercase letters, digits, and hyphens only"

### Requirement: No duplicate version slugs within a chain

Within a single app's chain, two `ApplicationVersion` rows SHALL NOT share a slug. The
wizard SHALL enforce this client-side as the admin types (inline error on the duplicating
row) and server-side at the `/api/applications/wizard` endpoint (the endpoint rejects the
whole payload with `422 Unprocessable Entity` and a JSON body identifying both colliding
rows).


**ID:** REQ-OBWIZ-006

#### Scenario: Client-side duplicate-slug error

@e2e tests/e2e/spec-coverage/application-creation-wizard.spec.ts

- **WHEN** the admin's chain in step 3 contains two rows both named `Staging` (auto-derived
  slug `staging`)
- **THEN** BOTH colliding rows display an inline error: "Slug `staging` is already used in
  this chain"
- **AND** pressing Next does NOT leave the step, and the wizard renders "Complete the
  custom version chain." (validate-on-advance — see REQ-OBWIZ-005 on why the primary
  action is not itself disabled)

#### Scenario: Server-side duplicate-slug rejection
<!-- @e2e exclude server-side 422 response shape of the create endpoint (OpenRegister REST, Newman) -->

- **WHEN** a client POSTs a wizard payload to `/api/applications/wizard` with two version
  entries both carrying slug `staging`
- **THEN** the response is `422` with body
  `{ "code": "duplicate_version_slug", "slug": "staging", "rows": [<row-index-1>, <row-index-2>] }`
- **AND** no Application or ApplicationVersion records have been created

#### Scenario: Different apps can each have a `production` version
<!-- @e2e exclude server-side uniqueness scope across apps (OpenRegister REST, Newman) -->

- **WHEN** Application `app-a` already exists with a version `production`
- **AND** the admin creates Application `app-b` with a version also named `production`
- **THEN** the wizard accepts the payload and creates `app-b`'s `production` version without error
- **AND** `buildiq-app-a-production` and `buildiq-app-b-production` registers coexist

### Requirement: Atomic creation with full rollback on failure

The wizard's backend endpoint SHALL provision the full chain atomically by sequencing:
(1) validate payload, (2) create `Application`, (3) for each version create
`ApplicationVersion` + provision per-version register `buildiq-{appSlug}-{versionSlug}`,
(4) wire each non-terminal version's `promotesTo` to the next downstream UUID, (5) set
`Application.productionVersion` to the terminal version's UUID.

@e2e exclude pure-backend atomicity + rollback contract — validation-failure 422, register-provisioning rollback, and partial-rollback orphan-report are backend sequencing contracts verified by Newman/PHPUnit; no Playwright-testable UI surface for backend rollback internals

**ID:** REQ-OBWIZ-007

On ANY failure at any step, the endpoint SHALL roll back every successfully-created object
in reverse creation order (registers first, then ApplicationVersion rows, then Application
row), then return `500` with body
`{ "code": "wizard_rollback", "failedAtStep": "<step-name>", "message": "<original-error>", "rollbackStatus": "complete" | "partial" }`.

If the rollback itself encounters a failure (e.g. OR refuses a register-delete), the response
status SHALL still be `500`, the `rollbackStatus` SHALL be `partial`, and the body SHALL
include `"orphanedResources": [<list of register names + record UUIDs that could not be cleaned>]`
so the admin can resolve manually.

#### Scenario: Validation failure returns 422 without creating anything

@e2e exclude covered by tests/Unit/Controller/ApplicationCreationControllerTest.php::wizardReturns422OnValidationFailure (the 422 body with failedAtStep validate) and tests/Unit/Service/ApplicationCreationServiceTest.php::createApplicationThrowsWhenAppNameEmpty (validation stops before any save) (phpunit)

- **WHEN** a client POSTs a wizard payload with an invalid app slug (`!nope`)
- **THEN** the response is `422` with body identifying the validation failure
- **AND** no Application, ApplicationVersion, or register has been created

#### Scenario: Register-provisioning failure triggers full rollback

@e2e exclude covered by tests/Unit/Service/ApplicationCreationRollbackCoverageTest.php::testRegisterProvisionFailureRollsBack (a single-preset run: failedAtStep register-provision-production, the version and the Application deleted, an unfindable register reported as orphaned and the rollback status partial) and ::testSecondVersionCreateFailureRollsBackEverythingBefore (phpunit). A dev-prod run whose second register fails has no test of its own yet.

- **WHEN** a client POSTs a valid `dev-prod` wizard payload
- **AND** OR's register-create API rejects the second register-provision call (e.g.
  storage quota exceeded)
- **THEN** the endpoint deletes the first version's already-provisioned register
- **AND** deletes both ApplicationVersion records (regardless of which step they were
  created in)
- **AND** deletes the Application record
- **AND** returns `500` with `failedAtStep: "register-provision-staging"`,
  `rollbackStatus: "complete"`

#### Scenario: Rollback-partial reports orphaned resources

- **WHEN** the same register-provisioning failure occurs as in the previous scenario
- **AND** the rollback's first-register-delete call also fails (e.g. OR is unreachable)
- **THEN** the endpoint returns `500` with `rollbackStatus: "partial"`,
  `orphanedResources: ["buildiq-<slug>-development"]`
- **AND** the message body advises the admin to remove the orphaned register manually

### Requirement: Per-version registers + seed schema set

For each `ApplicationVersion` row created by the wizard, a corresponding OR register SHALL
be provisioned with the name `buildiq-{appSlug}-{versionSlug}`. Each freshly-provisioned
register SHALL have the default schema set (the single `hello-message` schema from
`lib/Resources/wizard/default-schemas.json`) installed and zero objects in it.

@e2e exclude pure-backend OR register-provisioning contract — register naming, seed-schema installation, and zero-object initial state are verified by Newman REST tests against the OR register API; no Playwright-testable UI surface

**ID:** REQ-OBWIZ-008

#### Scenario: Each version gets its own register with the seed schema

- **WHEN** the wizard successfully creates an app `helloworld` with preset `dev-prod`
- **THEN** OR has two new registers: `buildiq-helloworld-development` and
  `buildiq-helloworld-production`
- **AND** each register has exactly one schema named `hello-message`
- **AND** each register has zero objects

### Requirement: Initial manifest, semver, status per version

Each freshly-created `ApplicationVersion` row SHALL carry:
- `manifest` — copy of `lib/Resources/wizard/default-manifest.json` with the per-version
  register name (`buildiq-{appSlug}-{versionSlug}`) substituted into the `pages[*].config.register`
  fields.
- `semver` — `0.1.0`.
- `status` — `draft`.
- `application` relation — the new Application's UUID.

@e2e exclude pure-backend OR object-field contract — `manifest`, `semver: 0.1.0`, `status: draft`, and register-name substitution in manifest pages are ApplicationVersion field defaults verified by Newman REST tests; no Playwright-testable UI surface

**ID:** REQ-OBWIZ-009

#### Scenario: Versions start with the default Hello-World manifest

- **WHEN** the wizard creates an app with preset `single` and slug `hello-world`
- **THEN** the resulting `ApplicationVersion` has `manifest.pages[1].config.register` set to
  `buildiq-hello-world-production`
- **AND** the version's `semver` is `0.1.0`
- **AND** the version's `status` is `draft`

### Requirement: Caller becomes sole owner

The wizard endpoint SHALL set the new Application's `permissions.owners` to a single-element
array containing the calling user's UID (in `user:<uid>` form). `permissions.editors` and
`permissions.viewers` SHALL be empty arrays. The admin grants further roles via the
permissions editor post-creation.

@e2e exclude pure-backend permissions-default contract — `permissions.owners = ["user:<uid>"]` and empty `editors`/`viewers` on creation are OR REST field defaults verified by Newman; no Playwright-testable UI surface for permission field values set during creation

**ID:** REQ-OBWIZ-010

#### Scenario: Caller becomes owner; no other principals

- **WHEN** user `admin` POSTs a valid wizard payload
- **THEN** the new Application's `permissions.owners` is `["user:admin"]`
- **AND** `permissions.editors` is `[]`
- **AND** `permissions.viewers` is `[]`

### Requirement: No install-time auto-seed

The buildiq app SHALL NOT create any virtual app at install / upgrade time. After
`occ maintenance:repair`, the Virtual apps index SHALL be empty for a fresh install.

@e2e exclude pure-backend repair-step contract — `SeedHelloWorld` returning without creating records and the empty Applications index on fresh install are repair-step + PHPUnit contracts; testing "no records exist" requires a clean install state not reproducible in the shared admin-authenticated dev env

**ID:** REQ-OBWIZ-011

#### Scenario: Fresh install has no virtual apps until admin creates one

- **WHEN** buildiq is installed on a fresh Nextcloud (no prior virtual apps)
- **AND** `occ maintenance:repair` has run
- **THEN** the Virtual apps index page shows the empty state
- **AND** the Add Application button (opening the wizard) is the only call-to-action

### Requirement: A maker fills a new app with demo records (REQ-BQCV-030)

The create-app wizard and the app's detail page SHALL offer to fill the app with demo records. Demo records SHALL be generated from the app's own schemas, so each one validates against its schema, and SHALL be marked as demo data so the maker can remove them in one action. Demo records SHALL only be created when the maker asks for them.

#### Scenario: A maker tries a new app with demo records

@e2e exclude covered by tests/dialogs/CreateApplicationWizard.demoRecords.spec.js > 'fills the new app with demo records when the maker asked, before it closes' (vitest)

- **GIVEN** a maker who created the app `meldingen` with the schema `report`
- **WHEN** they choose "Fill with demo records"
- **THEN** the app's register holds report records that validate against the schema, marked as demo data
- **AND** the app's list page shows them

#### Scenario: The maker removes the demo records

@e2e exclude covered by tests/vitest/ApplicationDetailActionsDemoRecords.spec.js > 'removes the demo records' (vitest)

- **WHEN** the maker chooses "Remove demo records"
- **THEN** the demo records are deleted and records the maker created are kept
