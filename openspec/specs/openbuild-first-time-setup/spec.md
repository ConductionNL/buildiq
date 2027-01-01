---
status: done
---

# openbuild-first-time-setup Specification

**OpenSpec changes**: [openbuild-first-time-setup](../../changes/archive/2026-11-28-openbuild-first-time-setup/) _(archived 2026-11-28)_

**Status**: done

## Purpose

Buildiq's own first-time setup (ADR-042): a manifest `setup` block that seeds the starter templates through an admin-only, idempotent action, offers the remote template marketplace, records completion, and holds the getting-started walkthrough until setup is done, so a new maker is never sent into an empty Store.

## Requirements

### Requirement: Manifest declares a first-time setup block

Buildiq's `src/manifest.json` SHALL declare an ADR-042 `setup` block (`enabled`, `version`, `completionConfigKey: "setup_completed_version"`, `steps[]`) validating against the canonical app-manifest v2 schema. The steps SHALL include, in order: an `info` introduction, a required `run-action` step that seeds the bundled application templates, an optional (skippable) `config-fields` step for the remote template marketplace (`registry_url`, `registry_register`, `registry_token` — token write-only, never echoed), and a `summary` step reflecting the manifest health checks.

#### Scenario: Setup block is present and schema-valid

@e2e exclude covered in part by tests/manifest/firstTimeSetup.spec.js (vitest): the setup block is enabled and versioned, records completion under `setup_completed_version`, declares its steps in order and marks the example data and the marketplace skippable. Spec drift in the wording: the shipped steps are an introduction, the example data, the marketplace and a summary, because the starter templates seed on their own instead of through a required `run-action` step; schema validation itself is `npm run check:manifest`

- **WHEN** the manifest is validated against `app-manifest-v2.schema.json`
- **THEN** validation SHALL pass
- **AND** the `setup` block SHALL declare the four steps with the seed action marked `required` and the store configuration marked optional

### Requirement: Admin-only idempotent seed-templates action

The system SHALL expose `POST /apps/buildiq/api/setup/seed-templates`, restricted to Nextcloud administrators via an explicit server-side admin check, with CSRF enforced. The action SHALL seed the bundled ApplicationTemplate fixtures idempotently — creating templates that are missing (by slug) and never overwriting an existing template — and SHALL return `{ seeded, skipped, errors }`. The install-time repair step SHALL reuse the same seeding service so the two paths cannot drift.

#### Scenario: First run seeds, second run skips

- **GIVEN** an instance whose ApplicationTemplate set is empty
- **WHEN** an admin POSTs to `/api/setup/seed-templates`
- **THEN** the response SHALL be 200 with `seeded` equal to the bundled fixture count
- **AND** a second identical POST SHALL return 200 with `seeded: 0` and `skipped` equal to that count

@e2e exclude covered by tests/Unit/Service/TemplateSeedServiceTest.php::testSeedOnEmptyCreatesAll and ::testReRunSkipsAll, with tests/Unit/Controller/SetupControllerSeedActionTest.php::testACleanSeedReportsItsCounts for the 200 and the counts (phpunit)

#### Scenario: Non-admin is rejected

- **WHEN** an authenticated non-admin user POSTs to `/api/setup/seed-templates`
- **THEN** the request SHALL be rejected with 403
- **AND** no template SHALL be created

@e2e exclude covered by tests/Unit/Controller/SetupControllerSeedActionTest.php::testNonAdminsAre403 (phpunit)

#### Scenario: Existing templates are never overwritten

@e2e exclude covered by tests/Unit/Service/TemplateSeedServiceTest.php::testSameVersionSkipsUpdate (phpunit)

- **GIVEN** an admin has edited a seeded template's metadata
- **WHEN** the seed action runs again
- **THEN** the edited template SHALL be left byte-identical and counted in `skipped`

### Requirement: Setup completion gates re-display and the getting-started tour

The wizard SHALL stamp `completionConfigKey` with the manifest `setup.version` when the summary step completes, and SHALL NOT re-display while the stored version is greater than or equal to the manifest version. On an instance that is already healthy at upgrade time (templates present, store configured or consciously not required), the first boot SHALL stamp completion without displaying the wizard. The `buildiq:getting-started` walkthrough SHALL only start for an admin after setup completion, so the tour's Store and create-from-template steps cannot dead-end on an unseeded instance.

#### Scenario: Completed setup does not reappear

- **GIVEN** `setup_completed_version` >= the manifest `setup.version`
- **WHEN** an admin loads Buildiq
- **THEN** the setup wizard SHALL NOT be shown

#### Scenario: Healthy instance is pre-satisfied on upgrade

@e2e exclude covered by tests/Unit/Controller/SetupControllerReportTest.php::testTheFirstReadStampsCompletion (phpunit)

- **GIVEN** an instance upgraded to a setup-aware version whose templates are already seeded
- **WHEN** Buildiq first boots after the upgrade
- **THEN** completion SHALL be stamped silently and no wizard SHALL appear

#### Scenario: Tour waits for setup

@e2e tests/e2e/first-time-setup.spec.ts
- **GIVEN** a fresh instance where setup has not been completed
- **WHEN** an admin first visits Buildiq
- **THEN** the setup wizard SHALL take precedence over the `first-visit` walkthrough trigger
- **AND** after completion the walkthrough MAY start with the Marketplace populated

### Requirement: The builder guides a first-time maker through its own walkthrough

The builder SHALL declare its own walkthrough in its manifest and SHALL start it on a maker's first visit once setup is complete. The walkthrough SHALL highlight, one step at a time, where to define a schema and where to add a page, and SHALL not start again for that maker after they finish or skip it, until the walkthrough version changes.

#### Scenario: A new maker is shown around

- **GIVEN** an instance where setup is complete and a maker who has never finished the walkthrough
- **WHEN** the maker opens the builder
- **THEN** the walkthrough starts and its first step highlights where to define a schema
- **AND** a later step highlights where to add a page

#### Scenario: A finished walkthrough stays closed

@e2e tests/e2e/first-time-setup.spec.ts
- **GIVEN** a maker who finished the walkthrough of the current version
- **WHEN** they open the builder again
- **THEN** the walkthrough does not start
