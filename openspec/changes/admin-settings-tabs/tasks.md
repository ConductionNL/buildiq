# Tasks: admin-settings-tabs

## 1. The tab list

- [x] 1.1 `AdminRoot.vue`: the shell gets `tabs` (general, templates), `look="board"`, `tabsVariant="underline"`,
      `tabInFragment` and `lazyTabs`; Configuration in the default slot (General), the `seed-templates` action card
      in `tab-templates`.
- [x] 1.2 `@conduction/nextcloud-vue` raised to `^2.259.1` (first release line with `tabInFragment`), lock and sbom
      follow; the `Starter templates` tab label in en and nl.

## 2. Tests

- [x] 2.1 vitest on the shell props, the tab list and which panel holds what (`tests/vitest/adminSettingsTabs.spec.js`).

## 3. Follow-ups

- [ ] 3.1 Live, own sandbox: the written Playwright `tests/e2e/admin-settings-tabs.spec.ts` (General first,
      `#templates` opens Starter templates, a click puts the tab in the address and a reload keeps it,
      `#section-store` lands on General) green, axe (WCAG 2.1 A/AA) clean on both tabs, the
      settings-floor speed check.
- [ ] 3.2 Board BqBeheerInstellingen draws the strip (design-system), then the pixel pass against it.
