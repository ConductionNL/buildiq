## ADDED Requirements

### Requirement: The Dashboard is a manifest dashboard page

The Dashboard page at `/` SHALL be declared as a `type: "dashboard"` manifest page over shared widgets, and SHALL NOT be a `type: "custom"` page.

#### Scenario: The Dashboard declares its widgets
- **GIVEN** the app manifest
- **WHEN** the `Dashboard` page is read
- **THEN** it is a dashboard page with the apps, hybrid apps, published versions and draft apps counts, a quick-start panel and a recent-apps table, each placed once in the layout
- **AND** `DashboardIndex` is not a routed custom page

#### Scenario: The Dashboard offers a quick start
- **GIVEN** the Dashboard page
- **WHEN** it loads
- **THEN** the manifest declares a quick-start panel of action tiles, each opening a page of the app, and a fourth stat widget counting draft apps next to the other three

#### Scenario: Create app stays reachable from the Dashboard
- **GIVEN** the Dashboard page
- **WHEN** a user presses "Create app"
- **THEN** the creation wizard opens, and on completion the new app's detail page opens
