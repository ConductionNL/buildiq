# Delta: nc-dashboard-widgets

## ADDED Requirements

### Requirement: The Dashboard loads buildiq widgets only when one is drawn

The ncDashboard entry SHALL register every promoted descriptor the user may see with `OCA.Dashboard`, and SHALL load nothing of the shared library, Vue or a stylesheet until the Dashboard draws a buildiq widget. The widgets module SHALL load once per page, on the first drawn buildiq widget, and SHALL boot the library's icons, widget catalog and translations once.

#### Scenario: A Dashboard without a buildiq widget on the layout

- GIVEN a user who may see a promoted buildiq widget
- AND the widget is not on that user's Dashboard layout
- WHEN the user opens the Nextcloud Dashboard
- THEN the page loads the ncDashboard entry and registers the widget id
- AND it loads neither the widgets module, the nextcloud-vue chunk nor the library stylesheet

#### Scenario: The first buildiq widget is drawn

- GIVEN two promoted buildiq widgets on the user's Dashboard layout
- WHEN the Dashboard draws them
- THEN the widgets module loads once
- AND each widget mounts in the Nextcloud panel chrome

#### Scenario: The widgets module fails to load

- GIVEN the widgets chunk cannot be fetched
- WHEN the Dashboard draws a buildiq widget
- THEN the failure is logged with the widget id
