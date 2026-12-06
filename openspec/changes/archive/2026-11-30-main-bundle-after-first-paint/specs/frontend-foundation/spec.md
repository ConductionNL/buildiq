# Delta: frontend-foundation

## ADDED Requirements

### Requirement: The app loads only what the page draws, after the first paint

The `main` entry SHALL load the app as an async chunk after the browser has
painted once, so Nextcloud's header draws before the app's first script run. The
designers, the custom pages other than the Dashboard, the detail-sidebar tabs and
the create-app wizard SHALL load the first time they render, not with the entry.

#### Scenario: Opening the Apps index

- GIVEN an administrator opens the Apps index
- WHEN the page loads
- THEN no designer, sidebar tab or create-app wizard code is loaded
- AND Nextcloud's header paints before the app mounts

#### Scenario: Opening a designer

- GIVEN an administrator on the Apps index
- WHEN they open an app's page designer
- THEN the designer's chunk loads and the designer renders

#### Scenario: Adding an app

- GIVEN an administrator on the Apps index
- WHEN they choose Add app
- THEN the create-app wizard loads and opens

#### Scenario: A hidden tab

- GIVEN the page loads in a background tab that gets no animation frames
- WHEN the entry runs
- THEN the app still loads, on the next task
