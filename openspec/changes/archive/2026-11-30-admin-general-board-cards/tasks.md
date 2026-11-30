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
      and Language model show). The spec is written and runs in the nightly.
      30 Nov 2026: 4 passed on a sandbox Nextcloud 34 (sqlite, php -S) with OpenRegister and buildiq development,
      after the heading check moved to the accessible name (the section heading renders a trailing space).
- [x] 2.2 Pixel pass of the General tab against BqBeheerInstellingen once design-system#1257 is merged and on
      identity.conduction.nl/screens.
      30 Nov 2026, own sandbox (Nextcloud 34, sqlite, php -S; OpenRegister main, buildiq development 9827c04),
      1440 px, nl, against the board as merged in design-system#1257 (main 561bccf; the served page still had the
      cached pre-#1257 board when checked). Fixed to the board: the cards stack full width, one under the other
      (they sat two-up in the shell's grid; the wrapper now lays out its own cards with `cn-settings-cards`); Register
      is a select of OpenRegister's registers shown as "slug (title)" (was a text field); the registry card reads
      Sjabloonregistry, Registry-URL, Registersegment and Leestoken (alleen schrijven), and points to the setup step;
      the Functies texts follow the board and sit under their switch's label; Taalmodel says Task Processing.
      Unit tests in `SettingsViews.spec.js`. Not taken from the board, on purpose: its registry note ("only https
      addresses on the allowed list") and "stap 5" describe behaviour buildiq does not have (OpenRegister's guard
      allows any public http(s) host; the store is step 3 of the setup), so the board should drop or correct them;
      the GitHub-credential Health row stays out (see 1.3); "nu llm2 (lokaal)" needs the provider's name, which
      the copilot health probe does not return. Outside this app (nextcloud-vue version card): the title
      "Version information" has no nl translation, the card lists "Ingestelde versie" and puts Support under a
      rule instead of a third row, and the header shows "Buildiq-instellingen" with a description where the board
      draws "Buildiq" with crumbs and a Documentatie button.
