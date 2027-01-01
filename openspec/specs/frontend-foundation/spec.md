---
retrofit: true
---

# frontend-foundation Specification

## Purpose

Buildiq's shared frontend foundation: cross-view composables (insights, live
preview, manifest validation, register picking, RBAC role resolution), the
object/settings Vuex stores, the slug utilities, the `PermissionsModal`, the
settings views, and the backend per-user `PreferencesController`. These pieces
underpin the higher-level designer, detail, wizard, and version-routing UIs.

This capability is observed behaviour of those composables, stores, utilities,
modal, settings views, and the preferences endpoint.

## Requirements

### Requirement: Composables encapsulate insights, preview, validation and register-pick

`useApplicationInsights` SHALL return reactive insights state for a version.
`useLivePreview` SHALL return the live-preview mount/state contract.
`useManifestValidator` SHALL return a manifest validation function and its
reactive error state. `useRegisterPicker(opts)` SHALL return the register
option list and selection contract. `useApplicationVersion` SHALL expose a
default editable version helper (`defaultEditableVersion`) alongside the active
version resolution. `useManifestHistory` SHALL load the version's manifest
history.

@e2e exclude retrofit composable-contract spec — `useApplicationInsights`, `useLivePreview`, `useManifestValidator`, `useRegisterPicker`, `useApplicationVersion`, `useManifestHistory` return values and reactive-state contracts are verified by Vitest unit tests; no independent Playwright-testable UI surface for composable internals

#### Scenario: Validate a manifest

@e2e exclude covered by tests/composables/useManifestValidator.spec.js > 'invalid manifest surfaces the returned errors array' (vitest)

- **WHEN** a caller invokes the validator composable's validate function
- **THEN** it returns the validation result and updates the reactive error state

### Requirement: Role composable resolves per-app RBAC

`useRole(application, userGroups)` SHALL resolve the caller's effective role
for an application; `getCurrentUserGroups()` SHALL read the current user's
groups; `hasAnyRole(application, userGroups)` SHALL return whether the caller
holds any of the application's roles.

@e2e exclude retrofit composable-contract spec — `useRole`, `getCurrentUserGroups`, `hasAnyRole` return-value contracts are verified by Vitest unit tests; role-gated UI surface is covered by the buildiq-rbac Playwright tests

#### Scenario: Resolve no role

@e2e exclude covered by tests/vitest/composables/useRole.spec.js > 'returns 'none' when the user has no intersecting group' (vitest)

- **WHEN** the caller belongs to no group mapped on the application
- **THEN** `hasAnyRole` returns false and `useRole` resolves the lowest role

### Requirement: Object and settings stores hold OR base config

The object store SHALL configure the OR base URLs (`configure`), register an
object type to its schema/register (`registerObjectType`), and fetch objects of
a type (`fetchObjects`). The settings store SHALL fetch and save app settings
(`fetchSettings`, `saveSettings`). The store root SHALL initialise the modules
(`initializeStores`).

@e2e exclude retrofit store-contract spec — `configure`, `registerObjectType`, `fetchObjects`, `fetchSettings`, `saveSettings`, `initializeStores` are Vuex/Pinia store contracts verified by Vitest unit tests; store behaviour in context is exercised by the settings-and-observability Playwright tests

#### Scenario: Fetch objects of a registered type

@e2e exclude covered by tests/vitest/store/objectStore.spec.js > 'fetchObjects unwraps the results envelope and caches it' (vitest)

- **WHEN** a view fetches objects for a registered type
- **THEN** the store resolves the type's register/schema and returns the objects

### Requirement: Slug utilities, permissions modal and settings views

`utils/slugPattern` SHALL kebab-case an input (`toKebabCase`) and validate a
slug against the shared pattern (`validateSlug`). `PermissionsModal` SHALL sync
the editable permissions from the application (`syncFromApplication`), expose
the group options (`groupOptions`, `handler`), save them (`save`), and close
(`onClose`). The settings views (`settings/AdminRoot`, `settings/Settings`)
SHALL load on `created` and `Settings` SHALL persist on `save`.

@e2e exclude retrofit component/utility-contract spec — `toKebabCase`, `validateSlug`, `syncFromApplication`, `groupOptions`, `save`, `onClose` on `PermissionsModal`, and settings-view `created`/`save` lifecycle hooks are component/utility contracts verified by Vitest unit tests; slug validation is covered by the application-creation-wizard Playwright tests

#### Scenario: Validate a slug

@e2e exclude covered by tests/utils/slugPattern.spec.js > 'returns valid:false for invalid characters' (vitest)

- **WHEN** `validateSlug` receives a non-kebab string
- **THEN** it returns an invalid result

#### Scenario: Save permissions

@e2e exclude covered by tests/vitest/modals/PermissionsModal.spec.js > 'emits 'save' with the three permission arrays when owners is non-empty' (vitest)

- **WHEN** the user edits group roles and saves in the permissions modal
- **THEN** the modal emits the updated permissions and closes

### Requirement: Per-user preferences endpoint reads and writes sanitised keys

`PreferencesController` SHALL read a per-user preference (`getPreference`) and
write/clear one (`setPreference`), requiring an authenticated user (401
otherwise), sanitising the key to a safe charset under the `pref_` namespace
(rejecting an empty sanitised key with 400), and clearing the value when an
empty string is written. Both endpoints SHALL return `{value: string|null}`.

@e2e exclude pure-backend preferences endpoint — key-sanitisation, namespace scoping, empty-value clear, and 401/400 error responses are verified by Newman REST tests; no Playwright-testable UI surface for the preferences controller directly

#### Scenario: Reject an unsafe key

@e2e exclude covered by tests/Unit/Controller/PreferencesControllerTest.php::testGetPreferenceReturns400OnUnsafeKey (phpunit)

- **WHEN** a request supplies a key that sanitises to empty
- **THEN** the controller returns 400 without touching IConfig

#### Scenario: Clear a preference

- **WHEN** `setPreference` is called with an empty value
- **THEN** the controller deletes the stored user value and returns `{value: null}`

#### Scenario: The page carries the stored preferences

- **GIVEN** a signed-in user with stored preferences (the saved-view menu, a list's columns)
- **WHEN** buildiq's own page (`index` template) renders
- **THEN** the initial state `user_preferences` holds `{values: {<stored key>: <value>}}`, each key as the endpoint stores it without `pref_`, with `values` always a JSON object
- **AND** nextcloud-vue answers those reads from it, so the page's first request wave has no `GET /api/preferences/{key}`

### Requirement: Shell manifest build uses the shared buildManifest pipeline

Buildiq's own app-shell bootstrap (`src/main.js`) SHALL build its
effective runtime manifest via `@conduction/nextcloud-vue`'s shared
`buildManifest(base, fragments, menuLayout)` utility rather than a
locally re-implemented merge function. The app-local step SHALL be
limited to collecting `src/manifest.d/*.json` fragments (via
`require.context`, per ADR-037) and declaring `src/menu-layout.json`
(`relocations`, `removals`, `settingsSection`); no app code SHALL
re-implement `mergeMenuItems`, `applyMenuRelocations`,
`applyMenuRemovals`, or `applySettingsSection`.

#### Scenario: Manifest build delegates to the shared util

@e2e exclude covered by tests/scripts/manifestBuildDelegation.spec.js > 'main.js merges base, fragments and menu layout with the shared buildManifest' (vitest)

- **WHEN** the Buildiq shell boots and resolves its effective manifest
- **THEN** the merge of the bundled base manifest with every
  `src/manifest.d/*.json` fragment is performed by
  `@conduction/nextcloud-vue`'s `buildManifest()`
- **AND** no locally-defined function duplicates its relocation, removal,
  or settings-foldout-placement logic

#### Scenario: Existing pages and menu entries remain reachable

@e2e exclude covered by tests/views/manifestBuild.regression.spec.js > 'every base + fragment page id survives the shared pipeline' (vitest)

- **WHEN** `buildManifest()` runs with an empty (no-op) `menu-layout.json`
- **THEN** the resolved `pages[]` and `menu[]` arrays are equivalent to the
  arrays produced by the prior local `mergeManifestFragments()` function
- **AND** every previously-reachable route stays reachable through its
  existing menu entry or the settings foldout

### Requirement: Production build ships without full source maps and without unused dependencies

The production webpack build (`NODE_ENV=production`) SHALL set `devtool: false` for all entries (`main`, `adminSettings`, `builder`) — no `.map` file SHALL be emitted alongside the minified `js/` output. Development builds SHALL continue to use `cheap-source-map` for fast, line-level debugging. `package.json` SHALL NOT declare a runtime dependency that no file under `src/` imports.

#### Scenario: Production build emits no source maps

@e2e exclude covered by tests/scripts/webpackSourceMaps.spec.js > 'emits no source maps in a production build' (vitest)

- **WHEN** `npm run build` runs with `NODE_ENV=production`
- **THEN** the `js/` output directory SHALL contain no `.map` files for `buildiq-main.js`, `buildiq-settings.js`, or `buildiq-builder.js`

#### Scenario: Development build keeps fast source maps

@e2e exclude covered by tests/scripts/webpackSourceMaps.spec.js > 'keeps cheap-source-map in a development build' (vitest)

- **WHEN** the dev build runs (`NODE_ENV=development`)
- **THEN** `webpackConfig.devtool` SHALL be `cheap-source-map`

#### Scenario: No unused runtime dependency ships in package.json

@e2e exclude covered by tests/scripts/runtimeDependencies.spec.js > 'lists no dependency that nothing imports and nothing explains' (vitest)

- **WHEN** auditing `package.json` `dependencies` against actual imports under `src/`
- **THEN** every listed dependency SHALL have at least one importing file, OR be justified in a code comment (e.g. a peer dependency required transitively by a declared dependency)

### Requirement: Dutch locale has full translation key parity, enforced in CI

`l10n/nl.json` (and `l10n/nl.js` if it carries a separate key set) SHALL contain a non-empty translation for every key present in `l10n/en.json`/`l10n/en.js`. CI SHALL run `tests/l10n/check-l10n-parity.js` scoped to at least the `nl` locale (`L10N_REQUIRED_LOCALES=nl` or wider) as a required check, so a PR that adds an English string without its Dutch translation fails CI rather than silently falling back to English at runtime.

#### Scenario: New English string ships without its Dutch translation

@e2e exclude covered by tests/l10n/nlParityRefusal.spec.js > 'fails naming the new English key that nl.json lacks' (vitest); the script is the test:l10n:parity step in ci.yml frontend-checks

- **GIVEN** a PR that adds a new `t('buildiq', '...')` call with a new English source key
- **WHEN** the PR does not add the corresponding key to `l10n/nl.json`
- **THEN** the `check-l10n-parity` CI step SHALL fail, blocking merge

#### Scenario: nl.json is at full parity today

@e2e exclude covered by tests/l10n/nlParity.spec.js > 'reports no missing keys and no empty values for nl' (vitest)

- **WHEN** `node tests/l10n/check-l10n-parity.js` (or its CI-scoped invocation) runs against `l10n/nl.json`
- **THEN** it SHALL report 0 missing keys and 0 empty values for the `nl` locale

### Requirement: Component styling consumes Nextcloud CSS color variables

All color declarations in Buildiq component CSS (`color`, `background`, `background-color`, `border-color`) SHALL use Nextcloud CSS variables (`var(--color-*)`) — optionally with a literal fallback inside the `var()` — so the UI renders correctly under dark mode and `nldesign` government theming. Semantic states SHALL map to the semantic variable families: success → `--color-success*`, warning → `--color-warning*`, brand/primary → `--color-primary-element*`, muted text → `--color-text-maxcontrast`, neutral chip backgrounds → `--color-background-dark`. A literal color outside a `var()` fallback SHALL only appear where the surface intentionally does NOT track the theme (the icon-preview light/dark simulation canvases), and every such exemption SHALL carry an inline `/* intentional: ... */` comment naming the reason.

#### Scenario: Badges are readable in dark mode

@e2e exclude covered by tests/scripts/pairedTextVariable.spec.js > 'every badge and role chip colour resolves through a Nextcloud variable' (vitest)

- **GIVEN** the application-detail header status/role/semver/type badges and the groups-widget role chips
- **WHEN** the instance switches to the dark theme
- **THEN** badge text and background SHALL both resolve through NC variables to theme-correct values
- **AND** no badge SHALL render dark hardcoded text (e.g. `#555`) on a dark background

#### Scenario: Text on brand-colored surfaces uses the paired text variable

@e2e exclude covered by tests/scripts/pairedTextVariable.spec.js > 'every style block in src/ pairs its text with its background' (vitest)

- **WHEN** a label sits on `var(--color-primary-element)` or `var(--color-success)` background
- **THEN** its text color SHALL be the paired `-text` variable (`--color-primary-element-text`, `--color-success-text`), not a literal `#fff`

#### Scenario: Theme-simulation canvases are exempt and documented

@e2e exclude covered by tests/scripts/pairedTextVariable.spec.js > 'every literal colour in an icon preview carries an intentional comment' (vitest)

- **WHEN** the icon upload/review previews render their fixed light and dark canvases
- **THEN** those canvases MAY use literal colors that do not track the active theme
- **AND** each such declaration SHALL carry an inline comment marking it intentional

### Requirement: Built apps follow the user's dark mode

A published built app SHALL style its pages only with Nextcloud CSS color variables (through the shared renderer components), so that when a user has chosen the dark theme in their Nextcloud settings the built app SHALL render with dark backgrounds and light text, without a per-app setting.

#### Scenario: A built app opens in dark mode

- **GIVEN** a user whose Nextcloud theme is set to dark
- **WHEN** they open a published built app with an index page and a detail page
- **THEN** both pages render on the dark main background with readable text
- **AND** no page area keeps a fixed light background

### Requirement: The app loads only what the page draws, after the first paint

The `main` entry SHALL load the app as an async chunk after the browser has
painted once, so Nextcloud's header draws before the app's first script run. The
designers, the custom pages other than the Dashboard, the detail-sidebar tabs and
the create-app wizard SHALL load the first time they render, not with the entry.

#### Scenario: Opening the Apps index

@e2e tests/e2e/main-bundle-after-first-paint.spec.ts
- **GIVEN** an administrator opens the Apps index
- **WHEN** the page loads
- **THEN** no designer, sidebar tab or create-app wizard code is loaded
- **AND** Nextcloud's header paints before the app mounts

#### Scenario: Opening a designer

@e2e tests/e2e/main-bundle-after-first-paint.spec.ts
- **GIVEN** an administrator on the Apps index
- **WHEN** they open an app's page designer
- **THEN** the designer's chunk loads and the designer renders

#### Scenario: Adding an app

@e2e tests/e2e/main-bundle-after-first-paint.spec.ts
- **GIVEN** an administrator on the Apps index
- **WHEN** they choose Add app
- **THEN** the create-app wizard loads and opens

#### Scenario: A hidden tab

@e2e exclude covered by tests/vitest/afterFirstPaint.spec.js > 'runs on the next task in a hidden document, which gets no frames' (vitest)

- **GIVEN** the page loads in a background tab that gets no animation frames
- **WHEN** the entry runs
- **THEN** the app still loads, on the next task
