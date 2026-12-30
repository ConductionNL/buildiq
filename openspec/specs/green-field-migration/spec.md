---
status: done
---

# green-field-migration Specification

## Purpose

@e2e exclude pure-backend migration spec — destructive repair step, idempotency guard, logging, and OR API calls verified by PHPUnit; no UI surface in this spec

Ships the one-shot destructive repair step that retires the pre-versioning
`Application` schema in favour of the two-object `Application` + `ApplicationVersion`
model introduced by `buildiq-versioning-model` (ADR-002). Per ADR-002 existing
installs hold only test data; this step drops every pre-migration `Application` row
and its per-app register entirely, leaving the install in a clean state for the
creation-wizard to re-seed Hello World. Idempotent via a versioned-shape short-circuit,
observable via per-deletion log lines, and uses OR's register-delete API rather than
touching tables directly (ADR-022).

## Requirements

### Requirement: Destructive migration repair step

The system SHALL ship a Nextcloud `\\OCP\\Migration\\IRepairStep` implementation at
`lib/Repair/MigrateToVersionedModel.php`. The repair step SHALL be registered in
`appinfo/info.xml` under `<repair-steps><post-migration>` so that it runs on every
install and every upgrade. The step SHALL perform a destructive green-field
migration: for every pre-migration `Application` row in the `buildiq` register, it
SHALL drop the corresponding per-app register (named `buildiq-{slug}`) entirely
(removing every object inside it) and then delete the `Application` row itself.

**ID:** REQ-OBGFM-001

The destructive behaviour is intentional. ADR-002 records that existing Buildiq
installs hold only test data and that the new versioning model re-seeds Hello World
at install time via the creation-wizard capability (out of scope for this spec).

#### Scenario: Migration drops a single pre-migration Application

@e2e exclude covered by tests/Unit/Repair/MigrateToVersionedModelEdgeCasesTest.php::testThePerAppRegisterUsesTheVersionPrefix and tests/Unit/Repair/MigrateToVersionedModelTest.php::testPersistsDoneStateAfterFullSuccess (phpunit): one legacy row, its per-app register and the row are deleted, and the run ends done

- **GIVEN** a pre-migration install with one Application row (`slug: <slug>`,
  `currentVersion: 00000000-0000-0000-0000-000000000000`) and its per-app register
  `buildiq-<slug>`
- **WHEN** the Buildiq app's post-migration repair step runs
- **THEN** the Application row no longer exists in the `buildiq` register
- **AND** the per-app register `buildiq-<slug>` no longer exists
- **AND** every object that lived in that register is gone

#### Scenario: Migration drops multiple pre-migration Applications

@e2e exclude covered by tests/Unit/Repair/MigrateToVersionedModelTest.php::testDeletesEveryPreMigrationApplication (phpunit): three legacy rows give three register deletes and three row deletes

- **GIVEN** a pre-migration install with three Application rows and their three
  per-app registers
- **WHEN** the Buildiq app's post-migration repair step runs
- **THEN** all three Application rows are gone
- **AND** all three per-app registers are gone

### Requirement: Migration is idempotent via versioned-shape short-circuit

The repair step SHALL be safe to re-run. On every invocation, it SHALL first detect
whether the Buildiq schema is already in versioned shape and SHALL short-circuit
to a no-op when it is. The detection SHALL fire on either of:

- The `applicationVersion` schema exists in the `buildiq` register, OR
- No pre-migration `Application` row in the `buildiq` register carries a
  `currentVersion` field (i.e. all surviving rows already match the new shape).

A short-circuit run SHALL produce no log output beyond a single info line indicating
the no-op (e.g. `Migrated-to-versioned-model: schema already in versioned shape,
skipping`).

**ID:** REQ-OBGFM-002

#### Scenario: Already-versioned install is a no-op

@e2e exclude covered by tests/Unit/Repair/MigrateToVersionedModelTest.php::testShortCircuitsWhenVersionedSchemaPresent (phpunit): no register or row is deleted and one short-circuit info line is written

- **GIVEN** an install whose `buildiq` register exposes the `applicationVersion`
  schema and contains zero pre-migration Application rows
- **WHEN** the repair step runs
- **THEN** no register is dropped
- **AND** no Application row is deleted
- **AND** the step logs a single short-circuit info line

#### Scenario: Repair step is re-runnable

@e2e exclude covered by tests/Unit/Repair/MigrateToVersionedModelTest.php::testSkipsWhenPreviouslyCompleted (phpunit): a stored done state skips the run without reading the register or deleting anything

- **GIVEN** the repair step has already run once successfully on a pre-migration
  install and dropped two Applications + registers
- **WHEN** the repair step runs again (e.g. on the next OCC upgrade)
- **THEN** the run is a no-op via the short-circuit guard
- **AND** the surviving data is unchanged

### Requirement: One log line per deleted Application

The repair step SHALL emit exactly one `$output->info()` log line per deleted
Application, with the literal format:

```
Migrated-to-versioned-model: dropped Application '<slug>' and register 'buildiq-<slug>'
```

where `<slug>` is the deleted Application's `slug` value. The line SHALL surface in
standard OCC upgrade output so the migration is observable during deployment.

**ID:** REQ-OBGFM-003

#### Scenario: Each deletion is logged individually

@e2e exclude covered by tests/Unit/Repair/MigrateToVersionedModelTest.php::testDeletesEveryPreMigrationApplication (phpunit): exactly one "dropped Application" line per slug

- **GIVEN** a pre-migration install with three Applications whose slugs are
  `<slug-a>`, `<slug-b>`, `<slug-c>`
- **WHEN** the repair step runs
- **THEN** the output contains exactly one line
  `Migrated-to-versioned-model: dropped Application '<slug-a>' and register
  'buildiq-<slug-a>'`
- **AND** one line for `<slug-b>`
- **AND** one line for `<slug-c>`

### Requirement: Per-app register deletion uses OR's register-delete API

The repair step SHALL drop each per-app register via OpenRegister's
register-delete API (consume the existing OR abstraction per ADR-022 — do not
delete OR-backed tables directly). The deletion SHALL be transactional from the
caller's perspective: if OR's API returns failure for a given register, the
repair step SHALL log the failure, SHALL NOT delete the corresponding Application
row, and SHALL continue with the next Application in the enumeration. The
operator is expected to inspect the OCC log and retry on the next upgrade.

**ID:** REQ-OBGFM-004

#### Scenario: Register-delete failure is logged and the Application row is preserved

@e2e exclude covered by tests/Unit/Repair/MigrateToVersionedModelTest.php::testPartialFailurePreservesRowOnFailedRegisterDelete (phpunit): the failed register keeps its row, the others are deleted and a warning is written

- **GIVEN** a pre-migration install where dropping the register `buildiq-<slug>`
  fails (e.g. OR returns 500)
- **WHEN** the repair step runs
- **THEN** the failure is logged with the slug and an error message
- **AND** the Application row for `<slug>` is NOT deleted
- **AND** the repair step continues with the next pre-migration Application
