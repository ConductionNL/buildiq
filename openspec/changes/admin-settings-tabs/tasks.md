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

- [x] 3.1 Live, own sandbox: the written Playwright `tests/e2e/admin-settings-tabs.spec.ts` (General first,
      `#templates` opens Starter templates, a click puts the tab in the address and a reload keeps it,
      `#section-store` lands on General) green, axe (WCAG 2.1 A/AA) clean on both tabs, the
      settings-floor speed check.
      Live 29 Nov 2026 (own sandbox, NC 34.0.6, OpenRegister main ac28fe08, buildiq development b2bddc21):
      `admin-settings-tabs.spec.ts` 4/4 green; axe (wcag2a/aa, wcag21a/aa) 0 violations on General and on
      Starter templates. Speed on php -S + sqlite (not the reference stack): first content 324 ms vs the
      Sharing floor's 400 ms, total 1133 vs 1329 ms (median of 7, warm). Sandbox reference stack (nginx,
      php-fpm, MariaDB, Redis; opcache, APCu): first content 192 ms vs the Sharing floor's 188 ms (+4 ms,
      budget +150 ms), total 519 vs 559 ms, TTFB 68 vs 68 ms (median of 7, warm); axe 0 on both tabs there too.
- [ ] 3.2 Board BqBeheerInstellingen draws the strip (design-system), then the pixel pass against it.
