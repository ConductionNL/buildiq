# form-destination-authoring Specification

## Purpose

Every form buildiq authors (form pages, registration forms, external forms) names
its destination register and schema, and is checked against that destination with
OpenRegister's form destination validator: a draft saves with its findings, a form
with findings is not published, and a schema change that breaks a published form
puts it back in draft.

**OpenSpec changes**: [forms-are-valid-against-their-destination](../../changes/archive/2026-11-25-forms-are-valid-against-their-destination/) _(archived 2026-11-25)_

## Requirements

### Requirement: Every buildiq form MUST be valid against its destination before it is published

Saving a form page, a registration form, an external form or a journey SHALL call OpenRegister's form destination validator with the form's fields, presets and fixed values, and the designer SHALL show each finding on its field. Publishing a registration form, publishing the app that carries a form page, and provisioning an external form SHALL each require zero findings, with no report-only mode (decision 181). A check that did not run SHALL count as a finding.

#### Scenario: A registration form missing a required property cannot be published
@e2e tests/e2e/form-destination.spec.ts
- **GIVEN** a registration form into dossiq `case` that sets no `caseType`
- **WHEN** its author publishes it
- **THEN** the publish is refused and the designer marks the missing `caseType` with `required-unmapped`

#### Scenario: A preset fills a required property
- **GIVEN** the same form with a hidden preset `caseType = omgevingsvergunning`
- **WHEN** it is saved
- **THEN** the validator reports no finding on `caseType`
- @e2e exclude needs a destination with a free-text required property and a preset; covered by PHPUnit against the real validator (`RegistrationFormTargetWarningsTest::testTheSpecScenariosAgainstTheRealValidator`)

#### Scenario: A check that did not run is a finding
- **GIVEN** a form that names no destination, or whose destination cannot be read, or an OpenRegister without the form destination validator
- **WHEN** it is saved
- **THEN** the answer carries `destination-missing` or `destination-unchecked`
- **AND** publishing it is refused
- @e2e exclude covered by tests/Unit/Service/FormDestinationCheckTest.php::testAFormWithoutADestinationIsRefused, ::testAnUnreadableSchemaRefuses, ::testAnOpenRegisterWithoutTheValidatorRefuses and tests/Unit/Service/RegistrationFormAuthoringServiceTest.php::testASchemaThatCannotBeReadRefusesPublishing (phpunit)

#### Scenario: Every finding is shown when the publish is refused
@e2e tests/e2e/form-destination.spec.ts
- **GIVEN** a form with two findings on different fields
- **WHEN** the author publishes
- **THEN** the publish is refused and both findings are shown, each on its own field

#### Scenario: An app whose form page has findings is not published
- **GIVEN** an app whose form page writes a text field into an integer property
- **WHEN** its owner publishes the app
- **THEN** the publish is refused with the `type-mismatch` finding on that page's field
- @e2e exclude publishing an app writes its route index and onboards credentials on a shared CI stack; covered by PHPUnit (`ApplicationPublishControllerTest::testPublishIsRefusedWhileAFormPageHasFindings`, `ManifestFormDestinationsTest::testARealTextFieldIntoAnIntegerIsATypeMismatch`), live pass owed (decision 139)

### Requirement: A draft form saves with its findings

A form in draft SHALL save while it has findings, and the save SHALL return every finding so the designer marks each on its field (decision 189). A registration form is a draft while its own `status` is `draft`; form pages are a draft while the app's concept version is unpublished. Buildiq SHALL NOT use OpenRegister's `@self.status` draft (openregister#4566) for its forms (see the proposal).

#### Scenario: A half-built registration form is saved as a draft
@e2e tests/e2e/form-destination.spec.ts
- **GIVEN** a registration form in status `draft` into dossiq `case` that sets no `caseType`
- **WHEN** its author saves it
- **THEN** the form is stored, and the answer carries the `required-unmapped` finding on `caseType`

#### Scenario: A page designer save keeps its findings visible
@e2e tests/e2e/form-destination.spec.ts
- **GIVEN** a form page whose field writes into a property the schema does not have
- **WHEN** the author saves the pages
- **THEN** the pages are saved and the field shows its `property-unknown` finding

### Requirement: An external form MUST have a public destination and spam protection

Publishing a form for an anonymous audience SHALL require the destination schema to grant public create and SHALL add a honeypot field. The portaliq page SHALL be created only after the form validates with zero findings.

#### Scenario: A clean external form gets its portal page

@e2e exclude covered by tests/dialogs/ExternalFormAccessDialog.spec.js > 'a clean anonymous form is provisioned with a honeypot' and 'enabling provisions OR authorization + a portalPage and emits the resolved entry' (vitest)
- **GIVEN** a form with zero findings and External access switched on
- **WHEN** it is provisioned
- **THEN** the schema grants public create, the form carries a honeypot, and the portaliq page exists

### Requirement: A registration form's presets are checked against its destination

Presets SHALL count as fixed values for OpenRegister's form destination validator. A preset whose value the target property refuses SHALL be a finding, and SHALL refuse publishing. This replaces the "Saving SHALL warn" clause of REQ-OBRF-005 in the open change `forms-per-case-type`. A form's `typeValue` SHALL count as a fixed value on its `typeProperty` in the same way, because the consumer writes the type onto every object the form creates; a preset on that property SHALL win (29 Nov 2026, found live: a form onto dossiq/case was refused with `caseType` `required-unmapped`).

#### Scenario: A preset outside the target enum is refused
- **GIVEN** a preset `intakeChannel = fax` where the target enum is `portal, phone, desk`
- **WHEN** the form is published
- **THEN** the publish is refused with `fixed-value-invalid` on `intakeChannel`
- @e2e exclude needs a destination with an `intakeChannel` enum; covered by PHPUnit against the real validator (`RegistrationFormTargetWarningsTest::testTheSpecScenariosAgainstTheRealValidator`)

#### Scenario: The form's type fills its type property
- **GIVEN** a form for dossiq/case with `typeProperty` `caseType` and a `typeValue`, and no `caseType` field or preset
- **WHEN** the form is published
- **THEN** `caseType` is a fixed value with the `typeValue`, and the publish is not refused with `required-unmapped` on `caseType`
- @e2e exclude mapping contract; PHPUnit `RegistrationFormTargetWarningsTest::testTheFormsTypeIsAFixedValueOnItsTypeProperty`
