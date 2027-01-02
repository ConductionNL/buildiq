## ADDED Requirements

### Requirement: Links to built apps and Buildiq pages show reference cards

Buildiq SHALL declare, and not implement, what gives its links a card: a Smart Picker entry for the built app schema, the pages that give no page card, and a card on the Application schema.

#### Scenario: A built app link shows its card
- **GIVEN** a built app the user may read
- **WHEN** the user pastes its Buildiq link in Talk
- **THEN** Talk shows the card with Buildiq's icon, the app's name and a line of detail

#### Scenario: An outsider sees "No access"
- **GIVEN** a built app the user may not read
- **WHEN** the user resolves its link
- **THEN** the reference is the `conduction-no-access` card and carries no field of it

#### Scenario: Picking from the Buildiq entry
- **GIVEN** Buildiq declares `references.picker` for `built-app`
- **WHEN** a user opens the Smart Picker and searches under "Buildiq"
- **THEN** the results are the built apps the user may read

#### Scenario: A list page shows a page card
- **GIVEN** the page at `/applications`
- **WHEN** a user who may open it resolves its link
- **THEN** the card shows the page title and "Buildiq"
