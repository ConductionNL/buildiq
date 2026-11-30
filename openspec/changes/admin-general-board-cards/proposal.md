# The General tab in the board's cards

## Why

The board BqBeheerInstellingen (design-system#1244, amended in design-system#1257) draws the General tab of the
admin page as separate cards: Register, Template registry, Features, Health and Language model. Each card that
holds settings saves on its own. The page ships one Configuration section with one Save button. That section
also holds the three admin switches (Offline, Script steps, Code on pages), which the board did not draw. The
coordinator decided on 29 Nov 2026 to go with option (a), delegated by Ruben (FINISH-ORDER DECISIONS,
COORDINATOR-QUEUE 23:10Z). That decision amends the board with one Features card for the three switches. The
app then splits Configuration into the board's cards and adds Health and Language model.

## What changes

- `Settings.vue` draws five `CnSettingsSection` cards in the board's order: Register, Template registry,
  Features, Health and Language model.
  - Register, Template registry and Features each have their own Save, which sends only that card's keys. The
    server already writes only the keys it is sent (`SettingsService::updateSettings`).
  - The `#register`, `#section-store` and `#section-page-code` anchors stay.
- Health shows two rows: whether OpenRegister is installed, and when Nextcloud's background jobs last ran. Each
  row has a badge: OK, Late (more than an hour ago) or Missing. `SettingsService::getSettings()` gains
  `last_cron`, read from `core/lastcron`. It is given to admins only and is 0 for anyone else.
- Language model explains that every AI feature uses Nextcloud Task Processing. It says whether a text model
  answers, using the existing copilot health probe.

## Out of scope

- The board's third Health row (GitHub credential). GitHub credentials belong to each user in OpenRegister's
  broker, so there is no instance-wide credential to check yet.
- The board's header path (Beheerinstellingen / Buildiq / Algemeen in place of the title). That belongs to the
  shared `CnAdminSettingsShell`.
- The live pixel pass against the amended board.
