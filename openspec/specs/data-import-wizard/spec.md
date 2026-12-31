# data-import-wizard Specification

## Purpose
TBD - created by archiving change buildiq-data-import-wizard. Update Purpose after archive.
## Requirements
### Requirement: A maker can seed a virtual app's data from an uploaded file

Buildiq MUST offer a guided "Import data" wizard that lets a maker upload an
`xlsx`/`xls`/`csv`/`json` file and, from it, either populate an existing schema or create a
new schema from the file's header row plus its rows. The wizard MUST delegate ALL file
parsing, schema inference, and object creation to OpenRegister's existing register-import
capability (`POST /api/registers/{id}/import`, with the type auto-detected and objects
included) — Buildiq MUST NOT parse files, infer schemas, or write objects itself (ADR-022,
one write path). The wizard MUST present a column-mapping / inferred-field preview with a
sample of the first rows before commit, and a result summary (created / updated / skipped
counts, per-row errors) with an Undo action backed by OpenRegister's import rollback.

#### Scenario: Uploading a spreadsheet creates a schema and rows via OpenRegister

@e2e exclude covered by tests/dialogs/ImportDataWizard.spec.js > 'create-schema path imports via OpenRegister with NO schema param' and 'Undo triggers OpenRegister rollback with the importJobId' (vitest)

- **GIVEN** a maker with a build/manage role on an Application
- **WHEN** they upload a CSV/XLSX in the Import-data wizard and choose "create schema from file"
- **THEN** Buildiq MUST POST the file to OpenRegister's register import for the target register (no Buildiq-side parsing)
- **AND** show the created/updated/skipped summary returned by OpenRegister, with an Undo (rollback) action

#### Scenario: Import into an existing schema offers a matching template

- **GIVEN** the maker chooses an existing schema as the import target
- **THEN** the wizard MUST offer a "download template" that calls OpenRegister's schema import-template endpoint so the columns match exactly

@e2e exclude the delegation + wizard steps are unit-tested against a stubbed OR import endpoint; a Playwright upload smoke follows once a live OR import fixture exists.

### Requirement: Imports are version-scoped and promotion-safe

The wizard MUST target only the **active `ApplicationVersion`'s own register**
(`buildiq-{slug}-{versionSlug}`), never a shared/bound data register (those are read-only
shared data and MUST be excluded from the import-target list). Imported rows MUST be
ordinary objects in that per-version register so they are captured by version snapshots and
carried/isolated by promotion exactly like hand-entered data — the wizard MUST NOT introduce
any new versioning or promotion surface.

#### Scenario: Import targets the active version's register only

@e2e exclude covered by tests/dialogs/ImportDataWizard.spec.js > 'target list = only the passed register schemas (shared dataRegisters excluded)' (vitest)

- **WHEN** the maker opens the import-target picker
- **THEN** only schemas in the active version's own register MUST be selectable
- **AND** shared bound `dataRegisters` MUST NOT appear as import targets


### Requirement: The import is authorised on both sides

The wizard MUST only be offered when the caller holds a build/manage role on the Application
(Buildiq's existing permission gate), and the import itself MUST be independently
re-checked server-side by OpenRegister's own manage-permission gate on the target register,
so Buildiq never becomes a permission-bypass path into OpenRegister data.

#### Scenario: A non-builder cannot import

- **GIVEN** a user without a build/manage role on the Application
- **THEN** the Import-data affordance MUST NOT be offered
- **AND** even if the underlying OR import endpoint is called directly, OpenRegister's manage-permission gate MUST independently reject it

@e2e exclude double-authorisation covered by the Buildiq permission-gate unit test + OpenRegister's own import-auth test.

### Requirement: A maker creates a new app from an uploaded spreadsheet (REQ-BQCV-001)

The create-app wizard SHALL offer to start from an uploaded spreadsheet (CSV, XLS, XLSX). The system SHALL create the app with its first version, create one schema from the file's header row through OpenRegister's register import, load the rows as records, and add a list page and a detail page bound to that schema, so the new app opens with its data.

#### Scenario: A maker starts an app from a spreadsheet

- **GIVEN** an administrator in the create-app wizard with a CSV file of 40 rows and the columns name, address and status
- **WHEN** they choose "Start from a spreadsheet", upload the file and create the app
- **THEN** the new app has a schema with the fields name, address and status and 40 records
- **AND** the app opens on a list page that shows the 40 records, and each row opens a detail page

@e2e exclude covered by tests/Unit/Service/ApplicationCreationFromFileTest.php::aMakerStartsAnAppFromASpreadsheet (phpunit)

#### Scenario: A file that cannot be read creates nothing

- **GIVEN** the same wizard
- **WHEN** the maker uploads a file that OpenRegister cannot import
- **THEN** the wizard shows the import error and no app, schema or record is created

@e2e exclude covered by tests/Unit/Service/ApplicationCreationFromFileTest.php::unusableFilesAreRefusedBeforeAnythingIsSaved and ::aFileOpenRegisterCannotImportCreatesNothing (phpunit)

### Requirement: A maker undoes an import from its summary (REQ-BQCV-022)

The import wizard's result summary SHALL offer an Undo action. Undo SHALL roll the import back through OpenRegister's import rollback, using the import job the summary reports, so the records that import created are removed and records that existed before it are left as they were.

#### Scenario: A maker undoes an import that went wrong

@e2e exclude covered by tests/dialogs/ImportDataWizard.undoScenarios.spec.js > 'Undo rolls the import back by its job, and the summary says it was undone' and "the rollback goes to OpenRegister's import rollback with only the job id" (vitest); which records the rollback removes is OpenRegister's import rollback

- **GIVEN** a maker who imported 200 rows into the schema `request` and sees the summary
- **WHEN** they choose Undo
- **THEN** the 200 records that import created are removed from the register
- **AND** the records that were in `request` before the import are unchanged
- **AND** the summary says the import was undone

#### Scenario: A failed undo is shown

@e2e exclude covered by tests/dialogs/ImportDataWizard.edges.spec.js > 'a failed Undo shows the server error and keeps the import' (vitest)

- **GIVEN** the same summary
- **WHEN** the rollback call fails
- **THEN** the wizard shows the error and the imported records stay
