---
status: in-progress
---

# application-insights Specification

**OpenSpec changes**: [harden-rules-authz-and-audit-parity](../../changes/harden-rules-authz-and-audit-parity/)

## Purpose

@e2e exclude pure-backend API/aggregation spec — all scenarios are REST endpoint contracts and service-layer aggregation logic verified by Newman/PHPUnit; no UI surface in this spec

Exposes the version-scoped insights endpoint that powers the KPI grid and the
activity-graph card on the Application detail page. Returns four KPI scalars
(active users, object count, files count, audit-event count) plus an event-bucketed
activity timeline, sourced from OR aggregation calls over the version's per-version
register schema-set. Schema-set is derived server-side by walking
`manifest.pages[].config.{register,schema}` and unique-ing to the version's own
register; cross-register references are ignored. Auth gate mirrors
`buildiq-version-routing` REQ-OBVR-003 exactly (production: viewers OK;
non-production: editors-or-better; no admin auto-grant; failure → 404 not 403);
responses carry `Cache-Control: public, max-age=60`.

## Requirements

### Requirement: Insights endpoint returns KPIs and activity timeline for a version

The system SHALL expose
`GET /index.php/apps/buildiq/api/applications/{appUuid}/versions/{versionUuid}/insights?window=7d|30d|90d`,
returning a single JSON payload containing four KPI scalars and an activity
timeline scoped to the named ApplicationVersion's per-version register.

**ID:** REQ-OBAI-001

Path parameters:

- `appUuid` — Application UUID. Unknown UUID → `404`.
- `versionUuid` — ApplicationVersion UUID. Unknown UUID, or a version whose
  `application` relation does not match `appUuid` → `404`.

Query parameter:

- `window` — REQUIRED. One of `7d`, `30d`, `90d`. Missing or invalid → `400` with
  body `{"status": 400, "message": "Invalid window parameter; expected one of: 7d, 30d, 90d"}`.

Response on success (`200 application/json`):

```json
{
  "kpis": {
    "activeUsers": <int>,
    "objectCount": <int>,
    "filesCount": <int>,
    "auditEventCount": <int>
  },
  "activity": [
    { "timestamp": "<iso8601>", "eventCount": <int> }
  ]
}
```

The response SHALL carry the header `Cache-Control: public, max-age=60`.

#### Scenario: Valid call returns kpis + activity payload

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testInsightsPayloadGolden and tests/Unit/Controller/ApplicationInsightsControllerTest.php::testSuccessfulResponseCarriesCacheHeader (phpunit)

- **GIVEN** an Application `<nil>` with an ApplicationVersion `<nil>` whose register
  is `buildiq-hello-world-production`
- **AND** the caller is in `permissions.viewers` on the Application
- **WHEN** the caller GETs
  `/api/applications/<nil>/versions/<nil>/insights?window=7d`
- **THEN** the response is `200 application/json`
- **AND** the response body has the shape `{"kpis":{"activeUsers":<int>,
  "objectCount":<int>,"filesCount":<int>,"auditEventCount":<int>},"activity":[...]}`
- **AND** the response carries `Cache-Control: public, max-age=60`

#### Scenario: Missing window parameter returns 400

@e2e exclude covered by tests/Unit/Controller/ApplicationInsightsControllerTest.php::testMissingWindowReturns400 (phpunit)

- **WHEN** any caller GETs `/api/applications/<nil>/versions/<nil>/insights`
  (no `window`)
- **THEN** the response is `400 Bad Request`
- **AND** the body is
  `{"status":400,"message":"Invalid window parameter; expected one of: 7d, 30d, 90d"}`

#### Scenario: Invalid window value returns 400

@e2e exclude covered by tests/Unit/Controller/ApplicationInsightsControllerTest.php::testInvalidWindowReturns400 (phpunit)

- **WHEN** any caller GETs
  `/api/applications/<nil>/versions/<nil>/insights?window=24h`
- **THEN** the response is `400 Bad Request`

#### Scenario: Unknown appUuid returns 404

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testUnknownAppReturnsNull and tests/Unit/Controller/ApplicationInsightsControllerTest.php::testServiceNullMapsToNotFoundWithoutCacheHeader (phpunit)

- **WHEN** any caller GETs `/api/applications/<nil>/versions/<nil>/insights?window=7d`
  where the appUuid does not resolve to an Application
- **THEN** the response is `404 Not Found`

#### Scenario: versionUuid that belongs to a different appUuid returns 404

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testVersionFromDifferentAppReturnsNull and tests/Unit/Controller/ApplicationInsightsControllerTest.php::testServiceNullMapsToNotFoundWithoutCacheHeader (phpunit)

- **GIVEN** an ApplicationVersion `<nil>` whose `application` relation points at a
  different Application than the path's `appUuid`
- **WHEN** the caller GETs
  `/api/applications/<nil>/versions/<nil>/insights?window=7d`
- **THEN** the response is `404 Not Found`

### Requirement: Auth gate mirrors buildiq-version-routing

The endpoint SHALL apply the same RBAC gate as
`buildiq-version-routing` REQ-OBVR-003:

- If the resolved version's UUID equals `Application.productionVersion.uuid`, the
  caller MUST be in `permissions.viewers` ∪ `permissions.editors` ∪
  `permissions.owners` on the Application. Failure → `404` (not `403`; no
  existence leak).
- Otherwise (non-production version), the caller MUST be in `permissions.editors` ∪
  `permissions.owners`. Failure → `404`.
- Nextcloud admins are NOT auto-granted (same policy as
  `buildiq-version-routing`).

The controller SHALL carry `#[NoAdminRequired]`. The RBAC check SHALL live inside
the service layer (`ApplicationInsightsService`), not the controller, so the gate is
testable in isolation and mirrors the shape of `ManifestResolverService`.

**ID:** REQ-OBAI-002

#### Scenario: Viewer can read production insights

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testViewerCanReadProductionVersion (phpunit)

- **GIVEN** the caller is in `permissions.viewers` on the Application
- **AND** the requested version is the production version
- **WHEN** the caller GETs the insights endpoint with `window=7d`
- **THEN** the response is `200`

#### Scenario: Viewer cannot read non-production insights (404)

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testViewerCannotReadNonProductionVersion and tests/Unit/Controller/ApplicationInsightsControllerTest.php::testServiceNullMapsToNotFoundWithoutCacheHeader (phpunit)

- **GIVEN** the caller is in `permissions.viewers` on the Application
- **AND** the requested version is `staging` (non-production)
- **WHEN** the caller GETs the insights endpoint with `window=7d`
- **THEN** the response is `404 Not Found` (not `403`)

#### Scenario: Editor can read non-production insights

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testEditorCanReadNonProductionVersion (phpunit)

- **GIVEN** the caller is in `permissions.editors` on the Application
- **AND** the requested version is `staging`
- **WHEN** the caller GETs the insights endpoint with `window=7d`
- **THEN** the response is `200`

#### Scenario: Nextcloud admin without listed permission cannot read non-production (404)

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testAdminWithoutRoleCannotReadNonProduction and tests/Unit/Controller/ApplicationInsightsControllerTest.php::testServiceNullMapsToNotFoundWithoutCacheHeader (phpunit)

- **GIVEN** the caller is a Nextcloud admin
- **AND** the caller is NOT in `permissions.editors` or `permissions.owners`
- **AND** the requested version is `staging`
- **WHEN** the caller GETs the insights endpoint with `window=7d`
- **THEN** the response is `404 Not Found`
  _(admins are not auto-granted — same policy as buildiq-version-routing)_

### Requirement: Schema-set walk over the version's manifest.pages[].config

The system SHALL derive the data sources for a version's insights aggregation as
`(register, schema)` pairs, server-side:

1. Resolve the ApplicationVersion record, its `manifest` payload and its
   `register`.
2. When the version's register exists, the pairs SHALL be every schema that
   register lists, plus every `manifest.pages[].config.schema` whose
   `config.register` equals the version's register. Pages naming other
   registers SHALL be ignored.
3. When the version's register does not exist, the pairs SHALL be every page's
   `(config.register, config.schema)`, skipping entries with a missing value.
4. Pairs SHALL be unique by register and schema ID. Schemas that do not resolve
   SHALL be skipped.

The object count SHALL be the sum over the pairs, each counted in its own
register. The schema IDs of the pairs drive the other KPIs and the activity
chart. The payload SHALL carry `schemaCounts`, the object count per schema, keyed
by schema ID and by schema slug. No pairs is a valid input: all four KPIs return
`0` and `activity` is `[]`.

@e2e exclude pure-backend aggregation, covered by ApplicationInsightsServiceTest; the KPI tiles have no scenario of their own

**ID:** REQ-OBAI-003

#### Scenario: Walk derives unique schema IDs from manifest.pages

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testSchemaSetWalkDedupesAndFilters (phpunit)

- **GIVEN** a manifest whose pages name the same schema twice and a second one,
  all in the version's register
- **WHEN** the service walks the manifest
- **THEN** the resulting schema-set contains two unique schema IDs

#### Scenario: Tuples referencing other registers are ignored

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testSchemaSetWalkDedupesAndFilters (phpunit)

- **GIVEN** the version's register exists
- **AND** a manifest page entry with
  `config:{register:"some-other-register", schema:"<nil>"}`
- **WHEN** the service walks the manifest
- **THEN** the resulting schema-set does NOT include that schema

#### Scenario: A schema without a page still counts

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testVersionRegisterSchemasCountEvenWithoutAPage (phpunit)

- **GIVEN** the version's register lists a schema that no page names
- **AND** that schema holds 2 objects in the version's register
- **WHEN** the caller GETs the insights endpoint
- **THEN** `objectCount` is `2`

#### Scenario: A version without a register counts where its pages point

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testVersionWithoutOwnRegisterCountsWherePagesPoint (phpunit)

- **GIVEN** the version's register does not exist
- **AND** its pages read schema `hello-message` in register `buildiq`, which
  holds 3 objects
- **WHEN** the caller GETs the insights endpoint
- **THEN** `objectCount` is `3`
- **AND** `schemaCounts["hello-message"]` is `3`

#### Scenario: Empty manifest pages yields zero KPIs and empty activity

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testEmptyManifestPagesYieldsZeros (phpunit)

- **GIVEN** a manifest with `pages: []` and a version register without schemas
- **WHEN** the caller GETs the insights endpoint
- **THEN** all four KPIs are `0` and `activity` is `[]`

### Requirement: KPI aggregations source

The four KPI scalars SHALL be computed from these OR-facing sources:

| KPI                | Source                                                                                                |
| ------------------ | ----------------------------------------------------------------------------------------------------- |
| `activeUsers`      | `AuditTrailMapper::getDistinctActorCount(schemaIds, hours)` — delivered by `openregister-distinct-actor-aggregation` |
| `objectCount`      | Sum of `ObjectService::countObjects` (or the analogous OR call) over each schema in the schema-set    |
| `filesCount`       | `FileService::countAttachedFilesForRegister(registerSlug)` — counts OR-attached files across all objects in the version's register |
| `auditEventCount`  | `AuditTrailMapper::countByRegisterAndWindow(schemaIds, hours)` — total audit-trail rows in the window |

`hours` SHALL be derived from the `window` query parameter:
`7d → 168`, `30d → 720`, `90d → 2160`.

The Active-users KPI and the Audit-events KPI scope to the time window; the
Object-count KPI and the Files-count KPI are point-in-time totals and do NOT scope
to the window.

The Files-count KPI is a v1 proxy for "storage" — it counts files, not bytes. The
canonical storage-bytes aggregation is deferred (separate spec).

**ID:** REQ-OBAI-004

#### Scenario: 7d window translates to 168 hours

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testSevenDayWindowReadsTheLast168Hours (phpunit)

- **WHEN** the caller GETs the insights endpoint with `window=7d`
- **THEN** `getDistinctActorCount` is called with `hours=168`
- **AND** `countByRegisterAndWindow` is called with `hours=168`

#### Scenario: Object count and Files count ignore the window

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testObjectAndFilesCountIgnoreTheWindow (phpunit)

- **WHEN** the caller GETs the insights endpoint with `window=30d`
- **THEN** `objectCount` is the current sum of `countObjects` across the schema-set
  (no window filter)
- **AND** `filesCount` is the current count of OR-attached files for the
  register (no window filter)

### Requirement: Activity payload sourced from getActionChartData

The `activity` array SHALL be sourced from
`AuditTrailMapper::getActionChartData(schemaIds, hours)` called once per request
with the same schema-set and window-derived hours used by the KPI aggregations.

Each element of `activity` SHALL have the shape
`{ "timestamp": "<iso8601>", "eventCount": <int> }`. The bucket granularity SHALL
match `getActionChartData`'s native granularity (no resampling in this spec).

**ID:** REQ-OBAI-005

#### Scenario: Activity payload reflects getActionChartData buckets

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testActivityListsTheChartBucketsAsTimestampsAndCounts (phpunit)

- **GIVEN** `getActionChartData` returns three daily buckets for the 7d window
- **WHEN** the caller GETs the insights endpoint with `window=7d`
- **THEN** the response's `activity` array contains exactly those three buckets
  with `timestamp` (ISO 8601) and `eventCount` (int) fields

### Requirement: Cache-Control: public, max-age=60 on successful responses

Successful (`200`) responses SHALL carry the header
`Cache-Control: public, max-age=60`. Error responses (`400`, `404`) SHALL NOT carry
this header. The 60-second window is a fixed compile-time value in this spec; future
tuning is out of scope.

**ID:** REQ-OBAI-006

#### Scenario: 200 carries the cache header

@e2e exclude covered by tests/Unit/Controller/ApplicationInsightsControllerTest.php::testSuccessfulResponseCarriesCacheHeader (phpunit)

- **GIVEN** a valid authorised request
- **WHEN** the endpoint responds `200`
- **THEN** the response carries `Cache-Control: public, max-age=60`

#### Scenario: 404 does not carry the cache header

@e2e exclude covered by tests/Unit/Controller/ApplicationInsightsControllerTest.php::testServiceNullMapsToNotFoundWithoutCacheHeader (phpunit)

- **WHEN** the endpoint responds `404` (unknown appUuid)
- **THEN** the response does NOT carry the `Cache-Control` header from this spec

### Requirement: Route registration in appinfo/routes.php

The system SHALL register exactly one new route entry in
`appinfo/routes.php` pointing at `ApplicationInsightsController::getInsights`,
matching the path
`/api/applications/{appUuid}/versions/{versionUuid}/insights` with verb `GET`.

The route entry SHALL carry the auth posture attribute on the controller method
(per hydra-gate-route-auth): `#[NoAdminRequired]` (the RBAC gate lives inside the
service; the controller itself is authenticated-only).

**ID:** REQ-OBAI-007

#### Scenario: routes.php declares the insights route

@e2e exclude covered by tests/Unit/Controller/ApplicationInsightsControllerTest.php::testTheRoutesFileDeclaresTheInsightsRoute (phpunit)

- **GIVEN** the change is applied
- **WHEN** `appinfo/routes.php` is loaded
- **THEN** an entry exists with verb `GET`, URL
  `/api/applications/{appUuid}/versions/{versionUuid}/insights`, mapping to the
  `getInsights` method on the insights controller

#### Scenario: Controller method carries #[NoAdminRequired]

@e2e exclude covered by tests/Unit/Controller/ApplicationInsightsControllerTest.php::testGetInsightsCarriesNoAdminRequired (phpunit)

- **WHEN** static-analysis reads `ApplicationInsightsController`
- **THEN** the `getInsights` method is annotated with `#[NoAdminRequired]`

### Requirement: The insights role check MUST honour group principals

`ApplicationInsightsService::callerInAnyRole` SHALL authorize a caller who matches
via a `group:` principal, not only `user:`/bare-uid — reusing
`PermissionResolver::matchesCaller` so insights authorization is consistent with
every other Buildiq guard. A caller authorized solely through group membership
MUST NOT be wrongly denied.

#### Scenario: A group-only-authorized caller gets insights

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testCallerInAnyRoleHonoursGroupPrincipal (phpunit)
- **WHEN** a caller is authorized for a version only via a `group:` principal
- **THEN** the insights endpoint grants access

#### Scenario: An unauthorized caller is still denied

@e2e exclude covered by tests/Unit/Service/ApplicationInsightsServiceTest.php::testCallerInAnyRoleDeniesUnmatchedCaller (phpunit)
- **WHEN** a caller matches neither a user nor a group principal (and is not an
  admin)
- **THEN** the insights endpoint denies access (fail-closed)
