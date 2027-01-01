---
retrofit: true
---

# settings-and-observability Specification

**OpenSpec changes**: [harden-xss-dos-csrf](../../changes/archive/2026-10-07-harden-xss-dos-csrf/) _(archived 2026-10-07)_, [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

## Purpose

Buildiq exposes a small administrative surface that lets the frontend
read and write app-level configuration (the OpenRegister register key),
discover whether OpenRegister is installed, and learn whether the
current user is an admin. The same surface re-imports the bundled
`openbuild_register.json` configuration into OpenRegister — both
lazily (idempotent first-boot import) and forcibly (admin "Reload"
action / repair step). Two lightweight probe endpoints expose liveness
and a placeholder metrics payload for container orchestrators and
load balancers.

This capability is observed behaviour of the `SettingsService`,
`SettingsController`, `InitializeSettings` repair step, and the
`HealthController` / `MetricsController` probe endpoints.

## Requirements

### REQ-OBS-001: Settings read returns config plus environment metadata

`SettingsService::getSettings()` SHALL return a flat array containing
every key in `CONFIG_KEYS` (currently `register`), read from
`IAppConfig` for the `buildiq` app with an empty-string default,
merged with two computed metadata fields: `openregisters` (true when
the `openregister` app is installed, via
`isOpenRegisterAvailable()`) and `isAdmin` (true when a user is signed
in and is a member of the admin group). `SettingsController::index()`
SHALL return this array as a `JSONResponse`, rejecting unauthenticated
callers with HTTP 401.

#### Scenario: Authenticated read
@e2e exclude covered by tests/Unit/Controller/SettingsControllerWriteTest.php::testIndexReturnsTheSettingsToASignedInUser (phpunit; a signed-in user gets status 200 and the settings the service read)


- **WHEN** a signed-in user calls the settings index endpoint
- **THEN** the response contains the `register` config value plus
  `openregisters` and `isAdmin` booleans
- **AND** the HTTP status is 200

#### Scenario: Unauthenticated read
@e2e exclude covered by tests/Unit/Controller/SettingsControllerWriteTest.php::testIndexRefusesAnUnauthenticatedCaller (phpunit; status 401 with `Unauthenticated.`, and the service is not asked)


- **WHEN** an unauthenticated request hits the settings index endpoint
- **THEN** the response is `{"error":"Unauthenticated."}` with HTTP 401

### REQ-OBS-002: Settings update persists only whitelisted keys

`SettingsService::updateSettings(array $data)` SHALL iterate over
`CONFIG_KEYS` and persist via `IAppConfig::setValueString` only those
keys present in the supplied data — any other input keys are ignored.
It SHALL return the freshly re-read settings array (REQ-OBS-001 shape).
`SettingsController::create()` SHALL read the request params, call
`updateSettings`, and return `{"success":true,"config":<settings>}`,
rejecting unauthenticated callers with HTTP 401.

#### Scenario: Persist a known key
@e2e exclude covered by tests/Unit/Controller/SettingsControllerWriteTest.php::testUpdatePersistsTheRequestParametersAndReturnsTheStoredConfig (phpunit; the write reaches the service with the submitted keys and the response is success:true with the stored config)


- **WHEN** an authenticated caller POSTs `{"register":"buildiq"}`
- **THEN** the `register` app-config value is set to `buildiq`
- **AND** the response echoes `success:true` and the updated config

#### Scenario: Unknown key ignored

@e2e tests/e2e/spec-coverage/settings-and-observability.spec.ts

- **WHEN** the payload contains a key not in `CONFIG_KEYS`
- **THEN** that key is not written to app config

### REQ-OBS-003: Configuration import is idempotent and force-reloadable

`SettingsService::loadConfiguration()` SHALL import the bundled
`lib/Settings/openbuild_register.json` into OpenRegister via
`ConfigurationService::importFromApp` with `force: false`, relying on
OR to short-circuit an already-imported configuration.
`reloadConfiguration()` SHALL perform the same import with
`force: true`. The shared private `doLoadConfiguration(bool $force)`
SHALL return `{success:false,message}` when OpenRegister is absent, the
config file is missing, unreadable, or unparseable, and
`{success:true,message,version}` on a non-empty import result — the
version being taken from the import result or falling back to the
config file's `info.version`. Any thrown error SHALL be logged and
returned as `{success:false,message:<error>}`.
`SettingsController::load()` SHALL invoke `reloadConfiguration()` and
return its result, rejecting unauthenticated callers with HTTP 401.

#### Scenario: First import succeeds

@e2e tests/e2e/spec-coverage/settings-and-observability.spec.ts

- **WHEN** `loadConfiguration()` runs with OpenRegister installed and a
  valid config file
- **THEN** `importFromApp` is called with `force:false`
- **AND** a `{success:true, version}` result is returned

#### Scenario: OpenRegister absent

@e2e tests/e2e/spec-coverage/settings-and-observability.spec.ts

- **WHEN** the import runs and OpenRegister is not installed
- **THEN** the result is `{success:false}` with an explanatory message
- **AND** no import is attempted

#### Scenario: Forced reload

@e2e tests/e2e/spec-coverage/settings-and-observability.spec.ts

- **WHEN** an admin triggers the reload endpoint
- **THEN** `importFromApp` is called with `force:true`

### REQ-OBS-004: Repair step bootstraps configuration on install/upgrade

The `InitializeSettings` repair step SHALL run during app
install/upgrade, calling `SettingsService::reloadConfiguration()` to
force-import the bundled register configuration so a freshly installed
Buildiq has its registers and schemas provisioned without a manual
admin action. `getName()` SHALL return a human-readable step name and
`run(IOutput $output)` SHALL execute the import and surface its outcome
through the repair output / logger.

@e2e exclude pure-backend repair-step: PHPUnit tests verify IRepairStep invokes reloadConfiguration(); no Playwright-testable UI surface for OCC install/upgrade hooks

#### Scenario: Install triggers import

@e2e exclude covered by tests/Unit/Repair/InitializeSettingsTest.php::testRunCallsReloadConfigurationOnSuccess (phpunit)

- **WHEN** the Buildiq app is installed or upgraded
- **THEN** the `InitializeSettings` repair step runs
  `reloadConfiguration()` to provision registers

### REQ-OBS-005: Liveness and metrics probe endpoints

Both probe endpoints are served by OpenRegister's AppHost observability
engine (ADR-040 adoption, ADR-006 contract), driven by the declarative
`observability` block of `src/manifest.json`. Buildiq no longer owns a
concrete `HealthController` / `MetricsController`; `AppInfo\Application`
binds the leaf controller names to `GenericHealthController` /
`GenericMetricsController` via lazy service factories. Those factories are
themselves registered by `Bootstrap::register()`, which only runs once
OpenRegister's PSR-4 prefix is on the autoloader — see REQ-OBS-006.

`health#index` SHALL return JSON `{status, app, version, checks}` where
`status` is `ok` when every manifest health check passes, with the HTTP
code chosen by the manifest's `statusCodePolicy` (`adr006`).

`metrics#index` SHALL return a Prometheus text exposition (format 0.0.4,
`Content-Type: text/plain; version=0.0.4`) rendering each gauge declared
in `observability.metrics`, with HTTP 200 for an authorised caller. The
engine namespaces every series with the app id, so the manifest's
`applications_total` is exposed as `buildiq_applications_total`, and it
adds the implicit `buildiq_info` and `buildiq_up` series.

#### Scenario: Health probe

@e2e tests/e2e/spec-coverage/settings-and-observability.spec.ts
- **WHEN** an authenticated caller hits the health endpoint
- **THEN** the response is JSON with `status: "ok"` and HTTP 200

#### Scenario: Metrics probe

@e2e tests/e2e/spec-coverage/settings-and-observability.spec.ts
- **WHEN** an authenticated caller hits the metrics endpoint
- **THEN** the response is a `text/plain` Prometheus exposition with HTTP
  200, containing `# HELP` / `# TYPE` lines for `buildiq_export_jobs_total`,
  `buildiq_applications_total` and `buildiq_application_versions_total`,
  plus the implicit `buildiq_up` series

**Notes:** This requirement previously described Buildiq's own probe
controllers returning a placeholder `{"metrics":[]}` JSON payload. That
implementation was removed by the ADR-040 AppHost adoption but the
requirement text was not updated with it, leaving the spec — and the e2e
tests written against it — asserting a contract the code had stopped
serving. The text above now tracks the AppHost engine's actual behaviour.

### REQ-OBS-006: The AppHost adoption registers OpenRegister's autoloader first

`AppInfo\Application::register()` SHALL put OpenRegister's PSR-4 prefix on
the composer autoloader — via `OpenRegisterAutoloader::register()`, which
calls `OC_App::registerAutoloading('openregister', …)` — BEFORE it
references any `OCA\OpenRegister\AppHost\…` name, including the
`class_exists()` guard around `Bootstrap::register()`.

Nextcloud registers apps in sorted order: `OC_App::getEnabledApps()` does
`sort($apps)` and `Coordinator::registerApps()` walks that list calling
`OC_App::registerAutoloading($appId, $path)` and then `$app->register()`
for one app at a time. `buildiq` sorts before `openregister`, so every
`OCA\OpenRegister\…` name is unresolvable inside Buildiq's `register()`
on a perfectly healthy instance with OpenRegister enabled.

`OC_App::registerAutoloading()` is idempotent and touches only the
autoloader. `IAppManager::loadApp('openregister')` MUST NOT be used
instead: it marks OpenRegister loaded and calls `Coordinator::bootApp()`,
booting OpenRegister before its own `register()` has run.

The prelude MUST NOT throw under any instance state — an exception escaping
it would abort the whole of `register()`, which is a strictly worse failure
than the one it exists to prevent.

#### Scenario: The AppHost-bound observability routes actually dispatch

- **GIVEN** an instance with OpenRegister enabled, and Buildiq's
  `register()` running at its sorted position ahead of `openregister`
- **WHEN** `GET /apps/buildiq/api/health` is called
- **THEN** the response MUST be HTTP 200 with the engine's canonical
  `{status, app, version, checks}` shape and `app = "buildiq"` — which is
  only possible if `class_exists(Bootstrap::class)` answered `true` and
  `Bootstrap::register()` ran, because Buildiq ships no concrete
  `HealthController` and `health#index` exists ONLY as a Bootstrap DI alias
- **AND** `GET /apps/buildiq/api/metrics` MUST NOT return a 5xx: an
  anonymous caller must be turned away by the auth middleware, which only
  runs once the route resolves to a bound controller
- **AND** the log line `OpenRegister AppHost\Bootstrap is not autoloadable`
  MUST NOT be emitted

The absent-OpenRegister path has no scenario of its own on purpose: it is not
reachable from a browser or an HTTP client, because an instance without
OpenRegister cannot serve Buildiq's OpenRegister-backed surface at all. It is
asserted directly at the unit level, in
`tests/Unit/AppInfo/OpenRegisterAutoloaderTest.php`, which runs the prelude in
an environment where `\OCP\Server::get()` resolves nothing and requires that
control still returns to the caller.

**Notes:** Measured 2026-08-06 against the E2E workflow, and the measurement
is narrower than the load-order argument alone predicts — both halves are
recorded here because the difference is not yet explained.

Before the prelude (run 31081906401, job 92555103075): `Buildiq:
OpenRegister AppHost\Bootstrap is not autoloadable` was logged **3 times**,
once for each `occ` invocation in `tests/e2e/ci-seed.sh`, while
`lib/AppHost/Bootstrap.php` existed on OpenRegister the whole time. So under
the CLI SAPI the guard was answering `false` on a healthy instance and the
generic plumbing was silently skipped — for every `occ` command, background
job and repair step.

In the *same* run, `GET /api/health` returned 200 with `status: ok` and
`GET /api/metrics` rendered the manifest's gauges. Buildiq ships no
concrete `HealthController`/`MetricsController`, and `health#index` exists
only as a `Bootstrap::register()` DI alias — so under the **web** SAPI the
guard was answering `true` and the plumbing *was* registered. The mechanism
behind the CLI/web divergence has not been established, so no claim is made
here about web requests being degraded; what is claimed, and measured, is
that the CLI path was.

After the prelude (run 31085597692): the log line appears **0 times**, and
both observability routes still answer 200.

### Requirement: State-changing settings endpoints MUST enforce CSRF protection

The Buildiq settings write endpoints SHALL NOT carry `#[NoCSRFRequired]`.
`SettingsController::create` (POST `/api/settings`, writes instance-wide config
including `registry_url`/`registry_token`) and `SettingsController::load` (POST
`/api/settings/load`, re-provisions registers/schemas) MUST require a valid
Nextcloud request token. An admin group check in the body does NOT substitute for
CSRF protection, because a forged cross-site request rides the admin's own
session. The SPA already sends the request token (`requesttoken` header on its fetch calls), so
enforcing CSRF breaks no legitimate caller.

#### Scenario: Settings write without a valid token is rejected

@e2e exclude covered by tests/Unit/Controller/SettingsControllerCsrfTest.php::testWriteRouteDoesNotSkipCsrf (phpunit)
- **WHEN** a POST to `/api/settings` or `/api/settings/load` arrives without a
  valid Nextcloud request token
- **THEN** the request is rejected by CSRF middleware before the controller runs

#### Scenario: Settings write from the SPA succeeds

@e2e exclude covered by tests/vitest/store/settingsStore.spec.js > 'saveSettings POSTs the settings as JSON and caches what the server echoes' (vitest)

- **WHEN** the Buildiq SPA posts settings with the request token attached
- **THEN** the request is accepted and processed as before

### Requirement: The per-user preference write endpoint MUST enforce CSRF protection

`PreferencesController::setPreference` (PUT `/api/preferences/{key}`) SHALL NOT
carry `@NoCSRFRequired`; it MUST require a valid request token so a forged request
cannot flip a victim's per-user preference flags. The read-only
`getPreference` GET may retain its no-CSRF stance.

#### Scenario: Preference write without a valid token is rejected

@e2e exclude covered by tests/Unit/Controller/SettingsControllerCsrfTest.php::testWriteRouteDoesNotSkipCsrf (phpunit)
- **WHEN** a PUT to `/api/preferences/{key}` arrives without a valid request token
- **THEN** the request is rejected before the preference is written

### Requirement: An administrator configures the builder on the admin settings page (REQ-BQCV-026)

Buildiq SHALL register a section in the Nextcloud admin settings. On it an administrator SHALL see the builder's current settings and change them, and a change SHALL be saved to the app configuration and used by the builder from then on. Users who are not administrators SHALL NOT be able to change these settings.

#### Scenario: An administrator changes a builder setting

@e2e exclude covered by tests/Unit/Controller/AdminSettingsScenariosTest.php::testAnAdministratorChangesABuilderSetting (phpunit)

- **GIVEN** an administrator on the Buildiq section of the admin settings
- **WHEN** they change the register the builder uses and save
- **THEN** the new value is stored in the app configuration and the page shows it after a reload

#### Scenario: A user who is not an administrator cannot change them

@e2e exclude covered by tests/Unit/Controller/AdminSettingsScenariosTest.php::testAUserWhoIsNotAnAdministratorCannotChangeThem (phpunit)

- **GIVEN** a signed-in user who is not an administrator
- **WHEN** they send a settings update to the builder
- **THEN** the update is refused and no setting changes

### Requirement: The admin page is drawn in tabs
The admin settings page MUST be one `CnAdminSettingsShell` in the board look with the tab strip General and
Starter templates, drawn as underline tabs, with only the open tab's panel mounted. The open tab MUST be the URL
fragment (`#<id>`), so a link opens it, a reload keeps it and a change of the fragment opens the tab it names.

#### Scenario: The page opens on General
- GIVEN a Nextcloud admin opens Administration → Buildiq without naming a tab
- THEN the General tab MUST be open
- AND the version card MUST be its first card, followed by the Register, Template registry, Features, Health and
  Language model cards
- AND the Install starter templates action MUST NOT be mounted

#### Scenario: A link opens the Starter templates tab
@e2e tests/e2e/admin-settings-tabs.spec.ts
- GIVEN a Nextcloud admin opens the admin page with `#templates` in the address
- THEN the Starter templates tab MUST be open and show the Install starter templates action
- AND the General tab's cards MUST NOT be mounted

#### Scenario: An anchor that names no tab opens General
@e2e tests/e2e/admin-settings-tabs.spec.ts
- GIVEN a link to the admin page with `#section-store` (the Template store row of the Integrations page)
- THEN the General tab MUST be open and the Template registry heading MUST be on the page

### Requirement: The General tab draws the board's cards (REQ-BQCV-027)
The General tab of the admin page MUST show the cards that the board BqAdminSettings draws, in this order:
Register, Template registry, Features, Health and Language model. Register, Template registry and Features MUST
each save on their own and send only their own keys. Features MUST hold the three admin switches: Let apps work
offline, Allow script steps in automations and Allow code on pages. Health and Language model MUST only read.

#### Scenario: A card saves only its own settings

@e2e tests/e2e/admin-general-cards.spec.ts
- GIVEN an administrator on the General tab
- WHEN they switch on Let apps work offline and press Save on the Features card
- THEN the update MUST carry the three switches and no register or registry key
- AND only the Features card MUST say the settings were saved

#### Scenario: Health shows what buildiq needs

@e2e tests/e2e/admin-general-cards.spec.ts
- GIVEN an administrator on the General tab, OpenRegister enabled and the background jobs run two minutes ago
- THEN the Health card MUST show OpenRegister as OK and Background jobs as OK, with when they last ran
- AND when the background jobs last ran more than an hour ago, that row MUST show Late

#### Scenario: Language model says whether a text model answers

@e2e tests/e2e/admin-general-cards.spec.ts
- GIVEN an administrator on the General tab of an instance whose Task Processing has no text provider
- THEN the Language model card MUST say that no text model is set up and the AI features stay off

#### Scenario: Only an administrator learns when the background jobs ran

@e2e tests/e2e/admin-general-cards.spec.ts
- GIVEN a signed-in user who is not an administrator
- WHEN they read the builder settings
- THEN `last_cron` MUST be 0
