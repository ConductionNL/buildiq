## ADDED Requirements

### Requirement: The Add widget register picker lists the app's own register first

The page designer SHALL give its register pickers the register of the version being edited, so it is listed first and preselected.

#### Scenario: The app's own register is listed
- **GIVEN** a builder editing the app `cowboy`, version `production`
- **WHEN** the maker opens Add widget, picks Statistic and opens the Register dropdown
- **THEN** `openbuild-cowboy-production` is in the list

#### Scenario: It comes first and is preselected
- **GIVEN** the same app and an empty widget
- **WHEN** the Register dropdown opens
- **THEN** the app's own register stands first and is selected, and the other registers follow as before

#### Scenario: Outside a built app
- **GIVEN** a widget form outside the builder, with no own register
- **WHEN** the Register dropdown opens
- **THEN** it lists the registers as before
