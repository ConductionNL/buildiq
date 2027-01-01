# Declarative pages

## Why

Every page of every Conduction app becomes manifest config over the shared page types and widgets (decision of 29 Dec 2026, buildiq#2875). Buildiq's Dashboard was a routed `type: "custom"` page that mounted one `CnDashboardPage` from its own view.

## What changes

- The `Dashboard` page at `/` is a `type: "dashboard"` page: three stat widgets (apps, hybrid apps, published versions) and a recent-apps table widget, laid out as the old view was.
- The Create app button is the registered actions component `CreateAppAction`, which opens the creation wizard and then the new app.
- The `DashboardIndex` view and its `KpiLinkTile` are deleted, with the specs that mounted them.

## Impact

`src/manifest.json`, `src/registry.js`, `src/components/dashboard/CreateAppAction.vue`; removed `src/views/DashboardIndex.vue`, `src/components/dashboard/KpiLinkTile.vue`.
