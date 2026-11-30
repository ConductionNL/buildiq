# Tasks: nc-dashboard-widgets-on-demand

- [x] **T01**: `src/ncDashboard.js` registers the promoted ids only and imports nothing but `@nextcloud/initial-state`; the widgets, library boot and stylesheets move to `src/ncDashboardWidgets.js`, loaded with `import()` on the first drawn widget (tests/vitest/ncDashboardBoot.spec.js, ncDashboardWidget.spec.js).
- [x] **T02**: Production build check: `buildiq-ncDashboard.js` holds no nextcloud-vue code; the widgets chunk carries it.
- [ ] **T03**: Live before/after on the sandbox reference stack: core Nextcloud Dashboard with a promoted buildiq widget visible but not on the layout, 3 interleaved rounds x 7 warm (perf or live lane; PERF-HANDOFF line).
