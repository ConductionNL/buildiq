---
kind: code
---

# Proposal: nc-dashboard-widgets-on-demand

## Why

Nextcloud's Dashboard runs every enabled widget's `load()` on every Dashboard
page, whether the user shows that widget or not. buildiq's
`VirtualAppWidget::load()` adds `buildiq-ncDashboard.js`, and that entry
imported the whole of `@conduction/nextcloud-vue`, Vue, the library
stylesheet, the toast stylesheet and gridstack's stylesheet at top level. So
every Dashboard load of a user who may see one promoted buildiq widget paid for
the full library, even with no buildiq widget on the layout.

The same lever was measured on the sandbox reference stack for dossiq
(dossiq#7480), pipelinq (pipelinq#4408) and opencatalogi (opencatalogi#3437):
core Dashboard ~474 -> ~431 ms and ~591 -> ~452 ms, megabytes of JavaScript and
the library CSS dropped from each Dashboard load (PERF-HANDOFF, 30 Nov 2026).
The speed rule (FINISH-ORDER item 5, ADR-124) counts the Dashboard floor every
page is measured against.

## What changes

- `src/ncDashboard.js` only registers each promoted descriptor's id with
  `OCA.Dashboard`; it imports nothing but `@nextcloud/initial-state`.
- The widgets (`src/ncDashboardWidgets.js`: library boot, `CnWidgetWrapper`
  chrome, stylesheets) load as an async chunk when the Dashboard draws the
  first buildiq widget, once for all widgets on the page.
- A chunk that fails to load is logged with the widget id.

Nothing changes server side: `VirtualAppWidget::load()` still provides the
descriptors and adds the same entry.

## Out of scope

The live before/after on the reference stack (a perf or live lane measures it;
see tasks.md).
