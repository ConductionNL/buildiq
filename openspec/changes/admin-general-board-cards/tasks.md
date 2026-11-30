# Tasks

## 1. Build

- [x] 1.1 `Settings.vue`: Register, Template registry and Features are cards of their own, each with its own Save
      that sends only that card's keys (a blank token is left out). The `#register`, `#section-store` and
      `#section-page-code` anchors stay. Unit test `tests/views/settings/SettingsViews.spec.js`.
- [x] 1.2 `SettingsService::getSettings()` gains `last_cron` (`core/lastcron`; admins only, 0 for anyone else or
      for a value of another type). Unit test `tests/Unit/Service/SettingsServiceLastCronTest.php`.
- [x] 1.3 Health card: OpenRegister (installed and reachable / Missing) and Background jobs (last run; Late after
      an hour, Missing when never). Unit test in `SettingsViews.spec.js`.
- [x] 1.4 Language model card: Task Processing text, with the status from `fetchCopilotHealth()` (answers / no
      text model / no Task Processing). Unit test in `SettingsViews.spec.js`.
- [x] 1.5 l10n: en + nl for every new string (plural forms included), `l10n/*.js` rebuilt.

## 2. Verify

- [x] 2.1 Live, own sandbox: `tests/e2e/admin-general-cards.spec.ts` green (each card saves only its keys, Health
      and Language model show). The spec is written and runs in the nightly. Run 30 Nov 2026 on a disposable
      Nextcloud 34.0 (sqlite, php -S), OpenRegister main 12774b4c, buildiq development 69cc800e: 4/4 passed.
      The heading check now matches the exact accessible name (the anchored hasText regex missed the
      template's whitespace).
- [ ] 2.2 Pixel pass of the General tab against BqBeheerInstellingen once design-system#1257 is merged and on
      identity.conduction.nl/screens.
