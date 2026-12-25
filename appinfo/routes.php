<?php
// SPDX-License-Identifier: EUPL-1.2

declare(strict_types=1);

// ADR-040 AppHost adoption: the canonical route set (dashboard#page,
// dashboard#catchAll, settings#index/create/load, preferences#getPreference/
// setPreference, metrics#index, health#index) is owned by the engine via
// \OCA\OpenRegister\AppHost\Routes::standard(). Buildiq's domain routes are
// passed as $extra; Routes::standard() inserts them BEFORE the SPA catch-all so
// they keep priority over the `/{path}` fallback, and keeps the canonical
// specific-first ordering. The catch-all (dashboard#catchAll) is always emitted
// LAST so it never shadows an `/api/...` route.
//
// This file references no OpenRegister symbol at top level — Routes::standard()
// is a pure array builder — so requiring it is safe even when OR is disabled.
// Every unversioned API route is also served under /api/v1/; see ApiPathAliases.
return \OCA\Buildiq\Middleware\Support\ApiPathAliases::withVersionedAliases(\OCA\OpenRegister\AppHost\Routes::standard(
    [
        // The OpenAPI document of buildiq's own API, public, served under /api/v1/ too.
        ['name' => 'openApi#show', 'url' => '/api/openapi.json', 'verb' => 'GET'],
        // App-creation wizard endpoint (buildiq-app-creation-wizard REQ-OBWIZ-001).
        // POST /api/applications/wizard — atomic creation of Application + N versions + N registers.
        // ADMIN-ONLY (issue #157): #[AuthorizedAdminSetting(AdminSettings::class)] on the controller
        // method so NC's middleware refuses before dispatch, plus an in-body isAdmin() gate as
        // defence in depth. The caller becomes the sole owner of the new Application.
        // Must precede the {slug} + collection routes so it does not shadow them.
        ['name' => 'applicationCreation#wizard', 'url' => '/api/applications/wizard', 'verb' => 'POST'],
        // lifecycle-import-app-and-cli: an exported archive imported as a new app (REQ-BQIC-001).
        ['name' => 'applicationImport#import', 'url' => '/api/applications/import', 'verb' => 'POST'],
        ['name' => 'applicationImport#preview', 'url' => '/api/applications/import/preview', 'verb' => 'POST'],

        // First-time-setup contract (buildiq-first-time-setup, ADR-042) — the
        // fleet-wide CnSetupWizard endpoints. Admin-only via
        // #[AuthorizedAdminSetting] on each controller method (CSRF enforced).
        // The run-action step seeds the bundled ApplicationTemplate records
        // idempotently. Specific-first, before the SPA catch-all (ADR-016/029).
        ['name' => 'setup#status', 'url' => '/api/setup/status', 'verb' => 'GET'],
        ['name' => 'setup#saveConfig', 'url' => '/api/setup/config', 'verb' => 'POST'],
        ['name' => 'setup#runAction', 'url' => '/api/setup/action/{actionId}', 'verb' => 'POST'],

        // RBAC-filtered Application list (buildiq-rbac REQ-OBRBAC-002 / REQ-OBR-007).
        // OR's schema-level read rule is a coarse group ACL — not a row-level filter on the
        // Application's `permissions` block — so the editor list MUST go through this
        // endpoint, NOT directly through `/apps/openregister/api/objects/buildiq/application`,
        // which would leak every Application + permissions to every authed user (IDOR).
        // Listed BEFORE the {slug} route so the wildcard does not shadow it (Symfony router
        // is order-sensitive when prefix overlaps).
        ['name' => 'applications#listMine', 'url' => '/api/applications', 'verb' => 'GET'],

        // Clone-from-template action (buildiq-templates-marketplace REQ-OBTC-004 / REQ-OBTC-005).
        // POST so it does not collide with the GET {slug} routes; #[NoAdminRequired] on the
        // controller method. Creates a per-app `buildiq-{newSlug}` register, deep-copies the
        // template's companion schemas into it, rewrites manifest schema refs, and persists a new
        // Application in the shared `buildiq` register tagged with the caller's UID.
        ['name' => 'applications#createFromTemplate', 'url' => '/api/applications/from-template/{templateSlug}', 'verb' => 'POST'],
        // Copy an app (apps-copy-app-and-page REQ-BQCP-001/002): same gates as from-template.
        [
            'name' => 'applications#copy', 'url' => '/api/applications/{sourceSlug}/copy', 'verb' => 'POST',
            'requirements' => ['sourceSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]'],
        ],

        // Manifest endpoint — returns the stored manifest JSON blob for a given virtual-app slug.
        // Per ADR-016 routes.php is the only registration path; #[NoAdminRequired] is set on the
        // controller method so auth-required-but-non-admin users can hit it (per design.md Decision 6).
        // Slug matches the kebab-case pattern declared in openbuild_register.json on the Application
        // and BuiltAppRoute schemas (^[a-z0-9][a-z0-9-]*[a-z0-9]$, min 2 max 48 chars).
        // built-app-connections-page REQ-BIQ-CONN-005: an app's sources and integrations with their health.
        ['name' => 'applicationConnections#index', 'url' => '/api/applications/{id}/connections', 'verb' => 'GET', 'requirements' => ['id' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applications#getManifest', 'url' => '/api/applications/{slug}/manifest', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // The base a version extends, for the designer of an owner or editor
        // (app-delta-override D6): it saves an edit as the delta against it.
        [
            'name' => 'manifestBase#base',
            'url' => '/api/applications/{slug}/manifest-base',
            'verb' => 'GET',
            'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]'],
        ],

        // Symmetric write counterpart — the standalone runtime's in-app edit shell
        // (ADR-041) PUTs the full edited manifest here on Save. Owner/editor RBAC +
        // audited admin bypass live in the controller. Without this, in-app edits
        // (pages/menu/settings/sidebar/actions) were computed but never persisted.
        ['name' => 'applications#saveManifest', 'url' => '/api/applications/{slug}/manifest', 'verb' => 'PUT', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Sandbox documents for maker code (pages-custom-code D2, REQ-BQCC-003):
        // loaded into an iframe with sandbox="allow-scripts" and no
        // allow-same-origin, answered with a policy that allows no requests.
        ['name' => 'sandbox#evaluator', 'url' => '/sandbox/evaluator', 'verb' => 'GET'],
        ['name' => 'sandbox#preview', 'url' => '/sandbox/preview', 'verb' => 'GET'],
        ['name' => 'sandbox#code', 'url' => '/sandbox/{slug}/{version}/{codeId}', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Versioning — diff endpoint (chain spec #6 buildiq-versioning, REQ-OBV-005). Returns
        // two ApplicationVersion manifest blobs in one round-trip so the client diff component
        // does not double-fetch. `from`/`to` are ApplicationVersion UUIDs OR the literal `draft`.
        // Specific route MUST precede the SPA catch-all (memory rule: Symfony specific-first).
        ['name' => 'applications#diffVersions', 'url' => '/api/applications/{slug}/versions/diff', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // ApplicationVersion CRUD + strategy-aware delete (spec
        // `application-versions` REQ-OBV-107 / REQ-OBV-108 of
        // buildiq-versioning-model). Specific routes MUST precede the
        // SPA catch-all to win Symfony's order-sensitive router (memory
        // rule: specific-first). The `/diff` route above stays first
        // because its URL is more specific than `{versionSlug}`.
        // NOTE: the parent-application placeholder is `{appSlug}`, NOT `{slug}`.
        // The POST/PUT bodies carry a `slug` field (the *version* slug), and
        // Nextcloud merges JSON body params into the same bag it resolves
        // controller arguments from — a `{slug}` route placeholder would be
        // shadowed by the body's `slug`, so `create()` would look up the
        // application by the version slug (e.g. "production") and 404. Using a
        // distinct placeholder name avoids that body/route collision (NC32).
        ['name' => 'applicationVersions#index',   'url' => '/api/applications/{appSlug}/versions',                'verb' => 'GET',    'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // Change history (capability-requirements-backfill REQ-BQCV-014): the saves of the app and its versions from the audit trail, read roles only.
        ['name' => 'applicationHistory#index',   'url' => '/api/applications/{appSlug}/history',                 'verb' => 'GET',    'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // Settings page values (capability-requirements-backfill REQ-BQCV-011): what users saved on an app's settings page;
        // any role reads, owners and editors save.
        [
            'name' => 'appPageSettings#show',
            'url' => '/api/applications/{appSlug}/page-settings/{pageId}',
            'verb' => 'GET',
            'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'pageId' => '[A-Za-z0-9][A-Za-z0-9_-]{0,63}'],
        ],
        [
            'name' => 'appPageSettings#update',
            'url' => '/api/applications/{appSlug}/page-settings/{pageId}',
            'verb' => 'PUT',
            'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'pageId' => '[A-Za-z0-9][A-Za-z0-9_-]{0,63}'],
        ],
        ['name' => 'applicationVersions#create',  'url' => '/api/applications/{appSlug}/versions',                'verb' => 'POST',   'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationVersions#show',    'url' => '/api/applications/{appSlug}/versions/{versionSlug}',  'verb' => 'GET',    'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationVersions#update',  'url' => '/api/applications/{appSlug}/versions/{versionSlug}',  'verb' => 'PUT',    'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationVersions#destroy', 'url' => '/api/applications/{appSlug}/versions/{versionSlug}',  'verb' => 'DELETE', 'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // Saves of a version (capability-requirements-backfill REQ-BQCV-015): the version history rolls a version back to one.
        [
            'name' => 'versionSaves#index',
            'url' => '/api/applications/{appSlug}/versions/{versionSlug}/saves',
            'verb' => 'GET',
            'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]'],
        ],
        [
            'name' => 'versionSaves#show',
            'url' => '/api/applications/{appSlug}/versions/{versionSlug}/saves/{saveId}',
            'verb' => 'GET',
            'requirements' => [
                'appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]',
                'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]',
                'saveId' => '[A-Za-z0-9-]{1,64}',
            ],
        ],
        // Owner-only release: set-as-production + publish + demote previous production
        // (`application-versions` REQ-OBV-110). Single-production invariant; NO admin bypass.
        // lifecycle-git-branches: start a branch from a version, and preview / apply a merge into a draft version.
        ['name' => 'applicationVersions#branch',   'url' => '/api/applications/{appSlug}/versions/{versionSlug}/branch', 'verb' => 'POST', 'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationVersions#merge',    'url' => '/api/applications/{appSlug}/versions/{source}/merge/{target}', 'verb' => 'POST', 'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'source' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'target' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationVersions#release',  'url' => '/api/applications/{appSlug}/versions/{versionSlug}/release', 'verb' => 'POST', 'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // App test suite and the Tests tab (lifecycle-release-test-gate D4).
        ['name' => 'applicationTests#index',             'url' => '/api/applications/{appSlug}/tests',                        'verb' => 'GET',    'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationTests#run',               'url' => '/api/applications/{appSlug}/versions/{versionSlug}/tests', 'verb' => 'POST',   'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'versionSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationTests#createRecordTest',  'url' => '/api/applications/{appSlug}/record-tests',                 'verb' => 'POST',   'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applicationTests#updateRecordTest',  'url' => '/api/applications/{appSlug}/record-tests/{id}',            'verb' => 'PUT',    'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'id' => '[a-f0-9-]{8,}']],
        ['name' => 'applicationTests#destroyRecordTest', 'url' => '/api/applications/{appSlug}/record-tests/{id}',            'verb' => 'DELETE', 'requirements' => ['appSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'id' => '[a-f0-9-]{8,}']],

        // Insights endpoint (buildiq-app-detail-overview REQ-OBAI-001 / REQ-OBAI-007).
        // GET /api/applications/{appUuid}/versions/{versionUuid}/insights?window=7d|30d|90d
        // Returns `{kpis, activity}` for a single ApplicationVersion. #[NoAdminRequired] on
        // the controller method; RBAC happens inside ApplicationInsightsService (viewer-or-
        // better for production, editor-or-better for non-production, NC admins NOT
        // auto-granted — mirrors buildiq-version-routing). UUID path params + the
        // trailing `/insights` literal disambiguate from the slug-based CRUD routes.
        ['name' => 'applicationInsights#getInsights', 'url' => '/api/applications/{appUuid}/versions/{versionUuid}/insights', 'verb' => 'GET', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}', 'versionUuid' => '[a-f0-9-]{8,}']],
        // operate-debug-log-and-monitoring: a version's health for the app detail page (insights' own
        // RBAC), and the counts a running app posts (the manifest endpoint's rule, rate-limited).
        ['name' => 'appHealth#show', 'url' => '/api/applications/{appUuid}/versions/{versionUuid}/health', 'verb' => 'GET', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}', 'versionUuid' => '[a-f0-9-]{8,}']],
        ['name' => 'appHealth#record', 'url' => '/api/applications/{slug}/health-samples', 'verb' => 'POST', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Manual promotion endpoint (buildiq-version-promotion REQ-OBVP-001).
        // Spec mandates UUID path params (`{appUuid}/versions/{versionUuid}/promote`)
        // to distinguish this surface from the slug-based CRUD above. The trailing
        // `/promote` literal is sufficient to disambiguate from the `{versionSlug}`
        // routes — Symfony tries the more-specific URL first and the requirements
        // enforce the UUID shape so a kebab-case version slug cannot accidentally
        // match. #[NoAdminRequired] is set on the controller method; RBAC happens
        // inside (owners + editors only — admins NOT auto-granted, REQ-OBVP-007).
        ['name' => 'versionPromotion#promote', 'url' => '/api/applications/{appUuid}/versions/{versionUuid}/promote', 'verb' => 'POST', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}', 'versionUuid' => '[a-f0-9-]{8,}']],

        // Explicit publish / unpublish — flips Application.status draft<->published.
        // Only a `published` Application is listed in the app menu (AppNavigationService).
        // #[NoAdminRequired] on the controller; RBAC inside (owners only + admin bypass).
        // UUID path param + trailing literal disambiguate from the slug-based CRUD above.
        ['name' => 'applicationPublish#publish', 'url' => '/api/applications/{appUuid}/publish', 'verb' => 'POST', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}']],
        ['name' => 'applicationPublish#unpublish', 'url' => '/api/applications/{appUuid}/unpublish', 'verb' => 'POST', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}']],
        // Owner-only full delete (Application + versions + per-version registers + routes).
        ['name' => 'applicationPublish#destroy', 'url' => '/api/applications/{appUuid}', 'verb' => 'DELETE', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}']],

        // Wrapper flows for the app's flow bindings (logic-shared-flows-and-automations REQ-BQSF-002):
        // saves, publishes and binds one wrapper per `runOn` entry and removes stale ones. Owners only.
        ['name' => 'flowBindings#sync', 'url' => '/api/applications/{appUuid}/flow-wrappers', 'verb' => 'POST', 'requirements' => ['appUuid' => '[a-f0-9-]{8,}']],

        // Demo records generated from the app's own schemas (capability-requirements-backfill
        // REQ-BQCV-030): fill on request, remove exactly those again. Owners and editors.
        [
            'name' => 'appDemoRecords#fill',
            'url' => '/api/applications/{appUuid}/demo-records',
            'verb' => 'POST',
            'requirements' => ['appUuid' => '[a-f0-9-]{8,}'],
        ],
        [
            'name' => 'appDemoRecords#remove',
            'url' => '/api/applications/{appUuid}/demo-records',
            'verb' => 'DELETE',
            'requirements' => ['appUuid' => '[a-f0-9-]{8,}'],
        ],

        // Standalone runtime page for a published virtual app — the bare
        // /builder/{slug} (no sub-path). Placed before the catch-all
        // (Routes::standard appends it) so this specific page wins.
        ['name' => 'dashboard#builder', 'url' => '/builder/{slug}', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Same page with a trailing slash — browsers and pasted links often add one.
        // A BARE trailing slash must still serve the standalone runtime, NOT fall to
        // the SPA catch-all the way the real designer sub-routes (/builder/{slug}/pages)
        // do. MUST use a DISTINCT route name (dashboard#builderSlash, a thin alias of
        // builder()) — the AppHost Routes::standard() guard throws on duplicate names.
        ['name' => 'dashboard#builderSlash', 'url' => '/builder/{slug}/', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // pages-installable-offline-and-mobile D1/D2: the installable runtime has a
        // path of its own, so a service worker scoped to it controls one app's
        // runtime and nothing else; its web app manifest is signed-in only.
        ['name' => 'dashboard#run', 'url' => '/run/{slug}/', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'applications#webManifest', 'url' => '/run/{slug}/manifest.webmanifest', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        // Its offline worker, scoped to the run path; 404 unless the instance allows offline and the app declares it.
        ['name' => 'applications#offlineWorker', 'url' => '/run/{slug}/offline-worker.js', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Reserved Buildiq designer sub-paths (buildiq-deep-links #100 fix).
        // `pages`, `schemas`, `schemas/{schemaId}` and `walkthrough` are
        // Buildiq's OWN designer surfaces (src/manifest.json: PageDesigner,
        // SchemaDesignerList, SchemaDesigner, WalkthroughDesigner) — matched by
        // the SPA's OWN vue-router (main.js) before its BuilderHost wildcard.
        // They must keep serving the Buildiq SPA shell (dashboard#builderDesigner
        // renders the same page as catchAll()), NOT the standalone virtual-app
        // runtime that dashboard#builderPath now serves below. MUST precede
        // builderPath so this more-specific literal alternation wins
        // (NC/Symfony route matching is order-sensitive, first-match-wins).
        //
        // MAINTENANCE: this alternation duplicates the /builder/:slug/* designer
        // pages declared in src/manifest.json. When you add a designer surface
        // there, extend this `designerPath` requirement too, or the new URL
        // silently falls through to the runtime (builderPath). RoutesTest
        // (testManifestDesignerRoutesAllResolveToTheDesigner) derives the list
        // from src/manifest.json and FAILS if the two drift, so the omission is
        // caught in CI rather than by a user report.
        ['name' => 'dashboard#builderDesigner', 'url' => '/builder/{slug}/{designerPath}', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'designerPath' => 'pages|schemas|schemas/[^/]+|walkthrough']],

        // ANY OTHER /builder/{slug}/... sub-path is a page defined by the
        // DEPLOYED virtual app's OWN manifest (buildiq-deep-links #100).
        // Direct navigation (fresh load / refresh / bookmark) previously fell
        // through to the SPA catch-all — the wrong shell, nesting the app
        // inside Buildiq's own chrome/router instead of letting the app's
        // own client-side router (builder.js, history mode) resolve it, the
        // way clicking within the app already does. `path` allows slashes
        // (requirement '.*', same trick as the SPA catch-all's `.+`) so
        // nested app pages (e.g. /tenders/{id}) deep-link correctly too.
        ['name' => 'dashboard#builderPath', 'url' => '/builder/{slug}/{path}', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]', 'path' => '.*']],

        // Icon-serving endpoints (buildiq-nextcloud-nav REQ-OBICON-002 / REQ-OBICON-003).
        // Both are #[NoAdminRequired] on the controller. ORDER MATTERS: iconDark's
        // pattern ("{slug}-dark.svg") is a SUBSET of iconLight's ("{slug}.svg") because
        // {slug} matches hyphens — so "foo-dark.svg" matches BOTH (iconDark with
        // slug="foo", OR iconLight with slug="foo-dark"). Routes match in registration
        // order (first wins), so iconDark MUST come first; otherwise every dark-icon
        // request is captured by the light route (slug="foo-dark" → no such app → light
        // default) and dark icons never resolve. Light requests ("foo.svg") lack the
        // "-dark.svg" suffix so they never match iconDark — dark-first is safe (assumes
        // no app slug itself ends in "-dark"). Placed before the SPA catch-all; after
        // exports so slug patterns don't collide.
        ['name' => 'icon#iconDark',  'url' => '/icons/{slug}-dark.svg', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'icon#iconLight', 'url' => '/icons/{slug}.svg',      'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'icon#touchIcon', 'url' => '/icons/{slug}-touch.png', 'verb' => 'GET', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Export pipeline (Phase-2 graduation).
        ['name' => 'exports#submit',   'url' => '/api/applications/{slug}/exports', 'verb' => 'POST', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'exports#download', 'url' => '/api/exports/{uuid}/download',     'verb' => 'GET'],
        // What a server needs to run an exported app (the export dialog's Own server target).
        ['name' => 'exports#serverRequirements', 'url' => '/api/exports/server-requirements', 'verb' => 'GET'],
        // Runs a queued export in the request instead of waiting for cron (the dialog fires it and moves on).
        ['name' => 'exports#run',      'url' => '/api/exports/{uuid}/run',          'verb' => 'POST'],

        // Business-rules engine (spec business-rules-engine REQ-BRE-006 / REQ-BRE-004).
        // All three carry #[NoAdminRequired] on the controller; resolution goes
        // through RuleObjectReader (schema RBAC and the caller's organisation
        // applied, REQ-BRE-007): another organisation's rule set is a 404. This is
        // organisation scope, not per-owner isolation (writes stay admin-gated at
        // the schema). evaluate/test-all are POST so they cannot collide
        // with the GET SPA catch-all; the GET schema route's `/schema` suffix makes it
        // strictly more specific than `/{path}`. Slugs are kebab-case.
        // The rule sets another app may call (rules-evaluation-for-other-apps REQ-BQRX-001): `?callableBy={app}`.
        ['name' => 'rules#index',    'url' => '/api/rules',                        'verb' => 'GET'],
        // The editor's preview of an UNSAVED decision table (business-rules-engine REQ-BRE-012):
        // nothing is read from OpenRegister, the table travels in the body. A literal
        // segment, so it is declared before the {ruleSetSlug} routes.
        ['name' => 'rulePreview#preview', 'url' => '/api/rules/preview',                'verb' => 'POST'],
        ['name' => 'rules#evaluate', 'url' => '/api/rules/{ruleSetSlug}/evaluate', 'verb' => 'POST', 'requirements' => ['ruleSetSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'rules#schema',   'url' => '/api/rules/{ruleSetSlug}/schema',   'verb' => 'GET',  'requirements' => ['ruleSetSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'rules#testAll',  'url' => '/api/rules/{ruleSetSlug}/test-all', 'verb' => 'POST', 'requirements' => ['ruleSetSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        [
            'name' => 'rules#export',
            'url' => '/api/rules/{ruleSetSlug}/export',
            'verb' => 'GET',
            'requirements' => ['ruleSetSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]'],
        ],
        ['name' => 'rules#saveDecisionTable', 'url' => '/api/rules/{ruleSetSlug}/decision-table', 'verb' => 'PUT', 'requirements' => ['ruleSetSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Automation designer (spec automation-designer REQ-AUTD-005/006/007/008).
        //
        // ⚠️ CRUD ON `automation` LIVES HERE, NOT ON OR REST — and that is a
        // deliberate departure from the ADR-022 "consume OR abstractions"
        // default, scoped to this one schema. Conduction/buildiq#173.
        //
        // ADR-022 holds wherever OR's own authorization can express the
        // requirement. For `automation` it cannot. OR gates writes with a
        // COARSE, schema-level group ACL — `lib/Settings/register.d/40-automations.json`
        // declares `authorization.create/update/delete: ["admin"]` — while
        // REQ-AUTD-008 needs a FINE-GRAINED, per-object rule: "an editor of
        // THIS Application, or an owner when the version is production".
        // Those are not the same shape, and the two ways of reconciling them
        // are not equivalent:
        //
        //   (a) widen the schema to `create/update: ["authenticated"]` — then
        //       ANY authenticated user could rewrite ANY automation on ANY
        //       application straight over OR REST, with no per-application
        //       filter anywhere. That is a real regression.
        //   (b) route the writes through this controller, which authorises per
        //       application and then writes in system context, leaving the OR
        //       schema gate SHUT for direct callers.
        //
        // (b) is what these routes are. The schema stays admin-only on
        // purpose: it is the backstop that makes the check below the only way
        // in for a non-admin, so the authorization boundary is one place
        // instead of two.
        //
        // Every route is `#[NoAdminRequired]` and every one runs
        // PermissionResolver::matchesCaller() with `allowAdminBypass: false`
        // BEFORE any write or compile side effect. The uuid requirement guards
        // against a kebab-case slug accidentally matching another route.
        ['name' => 'automations#create',   'url' => '/api/automations',                'verb' => 'POST'],
        ['name' => 'automations#update',   'url' => '/api/automations/{uuid}',         'verb' => 'PUT',    'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#destroy',  'url' => '/api/automations/{uuid}',         'verb' => 'DELETE', 'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#compile',  'url' => '/api/automations/{uuid}/compile',  'verb' => 'POST', 'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#enable',   'url' => '/api/automations/{uuid}/enable',   'verb' => 'POST', 'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#disable',  'url' => '/api/automations/{uuid}/disable',  'verb' => 'POST', 'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#dryRun',   'url' => '/api/automations/{uuid}/dry-run',  'verb' => 'POST', 'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        // The run log (logic-automation-run-log D3): the summary route comes first so `runs` is never read as a uuid.
        ['name' => 'automations#runsSummary', 'url' => '/api/automations/runs/summary', 'verb' => 'GET'],
        ['name' => 'automations#manual',   'url' => '/api/automations/manual',          'verb' => 'GET'],
        ['name' => 'automations#run',      'url' => '/api/automations/{uuid}/run',      'verb' => 'POST', 'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#status',   'url' => '/api/automations/{uuid}/status',   'verb' => 'GET',  'requirements' => ['uuid' => '[a-f0-9-]{8,}']],
        ['name' => 'automations#runs',     'url' => '/api/automations/{uuid}/runs',     'verb' => 'GET',  'requirements' => ['uuid' => '[a-f0-9-]{8,}']],

        // App-override store-and-serve (buildiq-inline-edit-persistence,
        // spec app-override-persistence). Per-instance shared manifest delta for
        // an EXISTING fleet app, keyed by `appId`. GET returns the raw stored
        // delta for client-side merge (mergeStrategy:'delta'); PUT upserts it
        // (CSRF-enforced, Buildiq-access guard, validate-shape + non-blank);
        // DELETE clears it (idempotent). Specific-first so the `{appId}` routes
        // are not shadowed by the engine-appended SPA `/{path}` catch-all;
        // `appId` carries the kebab-case NC-app-id requirement.
        // Per-user delta layer (layered-versioned-app-deltas): GET reads the
        // caller's OWN user delta for editing; PUT upserts it (gated on the app's
        // allowUserOverrides flag); DELETE clears it. Owner = the session UID
        // always (no-admin-idor). Declared specific-first so the extra `/user`
        // segment is matched before the generic `{appId}` routes below.
        // Maintainer view: list ALL users' overrides for an app (owner/editor or
        // admin only). Declared before the {appId}/user routes (extra segment).
        ['name' => 'appOverride#listUserOverrides', 'url' => '/api/app-overrides/{appId}/user-deltas', 'verb' => 'GET', 'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        ['name' => 'appOverride#getUser',   'url' => '/api/app-overrides/{appId}/user', 'verb' => 'GET',    'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'appOverride#saveUser',  'url' => '/api/app-overrides/{appId}/user', 'verb' => 'PUT',    'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'appOverride#clearUser', 'url' => '/api/app-overrides/{appId}/user', 'verb' => 'DELETE', 'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        ['name' => 'appOverride#get',   'url' => '/api/app-overrides/{appId}', 'verb' => 'GET',    'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'appOverride#save',  'url' => '/api/app-overrides/{appId}', 'verb' => 'PUT',    'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'appOverride#clear', 'url' => '/api/app-overrides/{appId}', 'verb' => 'DELETE', 'requirements' => ['appId' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // Detail-page layouts and the screen overrides that patch them
        // (case-page-layout-per-case-type, screen-overrides-as-a-patch-with-fall-through).
        // The leaf provider reads and refuses every write, because the rules
        // that validate a layout live here: the uniqueness of a published
        // tuple, the audience a resolver knows, and the base fingerprint an
        // override is pinned to, which is stamped server-side and never taken
        // from the payload. Admin-only via #[AuthorizedAdminSetting] plus an
        // isAdmin() check in the body. Specific-first: the `/recut` segment is
        // declared before nothing else claims it, and both precede the SPA
        // catch-all the engine appends.
        ['name' => 'pageLayout#recut', 'url' => '/api/page-layouts/{layoutId}/recut', 'verb' => 'POST'],
        ['name' => 'pageLayout#index', 'url' => '/api/page-layouts', 'verb' => 'GET'],
        ['name' => 'pageLayout#save',  'url' => '/api/page-layouts', 'verb' => 'PUT'],

        // The registration forms a case type carries (forms-per-case-type).
        // Same reason as the page layouts above: the leaf reads and refuses
        // every edit because the rules that validate a form live in buildiq,
        // and until now nothing called them. Admin-only.
        ['name' => 'registrationForm#index', 'url' => '/api/registration-forms', 'verb' => 'GET'],
        ['name' => 'registrationForm#save',  'url' => '/api/registration-forms', 'verb' => 'PUT'],
        // What the consuming schema declares, so the builder's field, preset and
        // channel pickers offer real values instead of free text.
        ['name' => 'registrationForm#target', 'url' => '/api/registration-forms/target', 'verb' => 'GET'],
        // Decision 179/189: the page designer checks its form pages against their destinations on save.
        ['name' => 'formDestination#check', 'url' => '/api/forms/destination-check', 'verb' => 'POST'],
        // journey-designer: a journey's writes judged by OpenRegister's form destination validator; administrators only.
        ['name' => 'journeyDesigner#check', 'url' => '/api/journeys/check', 'verb' => 'POST'],
        ['name' => 'journeyDesigner#save', 'url' => '/api/journeys', 'verb' => 'POST'],
        // Form-journey-for-a-bound-form: the one-step journey of a registration form, for a portal binding's journeyRef; administrators only.
        ['name' => 'formJourney#author', 'url' => '/api/registration-forms/{id}/journey', 'verb' => 'POST'],

        // Remote template store (buildiq-remote-template-store). Consume-only:
        // search proxies the configured remote OpenRegister catalogue server-side;
        // install resolves a remote template by slug and clones it locally via the
        // shared ApplicationsController install seam.
        ['name' => 'store#search',  'url' => '/api/store/templates',                  'verb' => 'GET'],
        [
            'name' => 'store#install', 'url' => '/api/store/templates/{templateSlug}/install', 'verb' => 'POST',
            'requirements' => ['templateSlug' => '[a-z0-9][a-z0-9-]*[a-z0-9]'],
        ],
        // Also in OpenRegister's canonical table; declared here so it is
        // visible where this app's routes are read, and it overrides by name.
        ['name' => 'store#publish', 'url' => '/api/store/publish',                    'verb' => 'POST'],

        // GitHub shop source (github-shop-catalogue REQ-GHSC-005 / REQ-GHSC-006).
        // Both #[NoAdminRequired] with an in-body 401 guard; search is an
        // instance-shared read, install parses the repo via AppRepoParser then
        // reuses ApplicationsController::installFromTemplateArray. Specific-first,
        // before the engine-appended SPA catch-all.
        ['name' => 'shop#githubSearch',  'url' => '/api/shop/github/search',  'verb' => 'GET'],
        ['name' => 'shop#githubInstall', 'url' => '/api/shop/github/install', 'verb' => 'POST'],
        // Shared forms on GitHub (reuse-gallery-categories-and-form-library REQ-BQGL-005).
        ['name' => 'formLibrary#githubSearch', 'url' => '/api/shop/github/forms', 'verb' => 'GET'],

        // GitHub owner round-trip (github-app-sync REQ-GHAS-001..004). All four
        // #[NoAdminRequired] with a per-object owner guard (status viewer-readable).
        // The trailing `/github/{action}` literal disambiguates from the slug-based
        // CRUD + versions routes above; `{slug}` carries the kebab-case constraint.
        // Registered specific-first before the SPA catch-all.
        ['name' => 'gitHubSync#link',   'url' => '/api/applications/{slug}/github/link',   'verb' => 'POST', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'gitHubSync#push',   'url' => '/api/applications/{slug}/github/push',   'verb' => 'POST', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'gitHubSync#pull',   'url' => '/api/applications/{slug}/github/pull',   'verb' => 'POST', 'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],
        ['name' => 'gitHubSync#status', 'url' => '/api/applications/{slug}/github/status', 'verb' => 'GET',  'requirements' => ['slug' => '[a-z0-9][a-z0-9-]*[a-z0-9]']],

        // AI copilot / prompt-to-app (spec `ai-copilot` REQ-OBAIC-001/002/004),
        // extended with optional agent-scoping (spec `agent-workspace`). All
        // four #[NoAdminRequired]; per-object RBAC (existing-app owners/
        // editors, hybrid-app rejection, agent resolution) is enforced inside
        // CopilotService, not via a route attribute. `plan` performs zero
        // builder writes; `execute` re-validates and dispatches through
        // BuildiqToolProvider::invokeTool(); `discard` only ever runs for
        // the agent-scoped chat surface (logs a discarded AgentRun).
        // Specific-first, before the engine-appended SPA catch-all.
        ['name' => 'copilot#health',  'url' => '/api/copilot/health',  'verb' => 'GET'],
        ['name' => 'copilot#plan',    'url' => '/api/copilot/plan',    'verb' => 'POST'],
        ['name' => 'copilot#execute', 'url' => '/api/copilot/execute', 'verb' => 'POST'],
        ['name' => 'copilot#discard', 'url' => '/api/copilot/discard', 'verb' => 'POST'],
        // Builder assist (ai-copilot-documents-and-code-help REQ-BQCH-002/004):
        // #[NoAdminRequired], owners/editors of the body's appSlug only, enforced
        // inside CopilotAssistService. Zero writes.
        ['name' => 'copilot#assist',  'url' => '/api/copilot/assist',  'verb' => 'POST'],

        // Outside-agent builder plans (openbuild-mcp-adoption). An MCP write
        // without an approved plan is stored as a pending plan; an owner or
        // editor of the app reads and decides it here. The role check lives in
        // AgentPlanService (per object), CSRF stays required.
        ['name' => 'agentPlan#show',    'url' => '/api/agent-plans/{id}',         'verb' => 'GET',  'requirements' => ['id' => '[0-9a-fA-F-]{36}']],
        ['name' => 'agentPlan#approve', 'url' => '/api/agent-plans/{id}/approve', 'verb' => 'POST', 'requirements' => ['id' => '[0-9a-fA-F-]{36}']],
        ['name' => 'agentPlan#reject',  'url' => '/api/agent-plans/{id}/reject',  'verb' => 'POST', 'requirements' => ['id' => '[0-9a-fA-F-]{36}']],

        // Agent run-history (spec `agent-workspace`). #[NoAdminRequired] with a
        // per-object owners/editors guard enforced inside AgentsController —
        // AgentRun rows are NEVER served through the generic OpenRegister REST
        // surface (no row-level RBAC there; see AgentsController docblock).
        // Agent CRUD itself rides OR's generic REST surface (ADR-022), mirroring
        // AutomationsController's posture for the `automation` object.
        ['name' => 'agents#runs', 'url' => '/api/agents/{uuid}/runs', 'verb' => 'GET'],

        // Anonymous download-link resolver for the `generateDocument`
        // automation action's `download-link` output mode
        // (automation-document-action, `GeneratedDocumentController`).
        // `#[PublicPage]` — the random token IS the authorization.
        // `/api/generated-documents/` is disjoint from every other route in
        // this file so ordering relative to them is immaterial; declared
        // before the SPA catch-all.
        ['name' => 'generatedDocument#download', 'url' => '/api/generated-documents/{token}', 'verb' => 'GET'],

        // NB: the SPA catch-all (dashboard#catchAll) is appended by
        // \OCA\OpenRegister\AppHost\Routes::standard() — do NOT add it here.
    ]
));
