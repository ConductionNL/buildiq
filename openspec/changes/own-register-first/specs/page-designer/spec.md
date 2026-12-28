## ADDED Requirements

### Requirement: The Add widget register picker lists the app's own register first

The page designer SHALL give its register pickers the register of the version being edited, so it is listed first and preselected.

#### Scenario: The app's own register is listed
- **GIVEN** a builder editing the app `cowboy`, version `production`
- **WHEN** the maker opens Add widget, picks Statistic and opens the Register dropdown
- **THEN** `openbuild-cowboy-production` is in the list
- @e2e exclude covered in part by tests/views/PageDesigner.methods.spec.js 'provides a getter that returns the register of the version being edited' (buildiq); the list itself is drawn by nextcloud-vue's CnRegisterSchemaSelect, tested in nextcloud-vue#3724, and whether OpenRegister returns the per-version register is still the story's first task

#### Scenario: It comes first and is preselected
- **GIVEN** the same app and an empty widget
- **WHEN** the Register dropdown opens
- **THEN** the app's own register stands first and is selected, and the other registers follow as before
- @e2e exclude covered in part by tests/views/PageDesigner.methods.spec.js (the provide) and nextcloud-vue's tests/components/CnRegisterSchemaSelect.spec.js (first and preselected); it shows in buildiq after the library release is bumped

#### Scenario: Outside a built app
- **GIVEN** a widget form outside the builder, with no own register
- **WHEN** the Register dropdown opens
- **THEN** it lists the registers as before
- @e2e exclude covered by nextcloud-vue's tests/components/CnRegisterSchemaSelect.spec.js: with no provided or given register the list is unchanged
