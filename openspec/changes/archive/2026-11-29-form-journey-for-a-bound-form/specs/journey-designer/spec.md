# journey-designer Specification (delta)

## ADDED Requirements

### Requirement: A registration form can be authored as a runnable journey (REQ-BQFJ-001)

buildiq SHALL author, for one registration form, a journey OpenRegister's journey run service can drive: one `form` step whose write maps every field of the form onto the property of the same name (or the property the caller renames it to) in the form's destination, with the form's type value on its type property and its presets as fixed values. The journey SHALL declare `access` from the form: `anonymous` for a public form, `minTrust` with the level for a form with a sign-in level, `authenticated` otherwise. It SHALL be `published` exactly when the form is. Only an administrator MAY author it.

**ID:** REQ-BQFJ-001

#### Scenario: A public form becomes an anonymous journey
- **GIVEN** a published public registration form `melding-openbare-ruimte` on `dossiq`/`case` with fields `omschrijving` and `locatie`, type property `caseType` and type value `melding`
- **WHEN** an administrator authors its journey
- **THEN** the journey is `published` with `access: anonymous`
- **AND** its one step writes onto `dossiq`/`case` with fields `omschrijving` and `locatie` and the fixed value `caseType: melding`

#### Scenario: A form with a sign-in level
- **GIVEN** a registration form with `minTrust: substantial`
- **WHEN** its journey is authored
- **THEN** the journey declares `access: minTrust` and `minTrust: substantial`

#### Scenario: A refused write is not stored
- **GIVEN** a form whose destination refuses one of its fields
- **WHEN** its journey is authored
- **THEN** nothing is stored and the answer is 422 with the destination's findings

#### Scenario: A non-administrator
- **GIVEN** a signed-in user who is not an administrator
- **WHEN** they author a form's journey
- **THEN** the answer is 403 and nothing is stored

### Requirement: Authoring a form's journey again updates the same journey (REQ-BQFJ-002)

A form's journey SHALL be keyed by the form and the destination it writes to. Authoring it again for the same form and destination SHALL update that journey under the same id, so a reference a consumer stored keeps naming the current form. A caller MAY name its own destination (register, schema, field renames and fixed values); a different destination SHALL give a different journey.

**ID:** REQ-BQFJ-002

#### Scenario: The form changed
- **GIVEN** a form whose journey was authored as `j-1`
- **WHEN** a field is added to the form and its journey is authored again
- **THEN** the answer names `j-1` and the journey asks the new field

#### Scenario: A binding with its own destination
- **GIVEN** a form on `dossiq`/`case`
- **WHEN** its journey is authored with destination `dossiq`/`request` and the rename `locatie` to `adres`
- **THEN** the journey writes `locatie` into `adres` on `dossiq`/`request`
- **AND** its id differs from the form's own journey
