# buildiq-rbac Specification

**OpenSpec changes**: [layered-versioned-app-deltas](../../changes/layered-versioned-app-deltas/), [harden-rules-authz-and-audit-parity](../../changes/harden-rules-authz-and-audit-parity/), [capability-requirements-backfill](../../changes/archive/2026-11-28-capability-requirements-backfill/) _(archived 2026-11-28)_

**Status**: in-progress

## Purpose

Closes the per-built-app RBAC gap left open by `bootstrap-buildiq`'s "auth-only"
posture. Introduces a per-virtual-app role model (`owner | editor | viewer`)
declaratively stored on the Application schema's `permissions` block keyed by
Nextcloud group IDs, layered on top of OR's existing organisation scoping
(ADR-022). Enforcement spans the manifest endpoint (403 before any payload leak),
the Application list (declarative OR filter preferred, frontend fallback via
`loadState`), the editor UIs (role → action mapping consumed via a single
`useRole(application)` composable), a no-orphan transfer-ownership flow (direct
declarative `permissions` PUT — no transfer service), the audited admin bypass,
and the global `buildiq.use` nav-entry permission grantable through Nextcloud's
standard admin UI. Every permission change writes through OR's native
object-change audit trail.

## Requirements

### Requirement: Permissions field shape and default on creation

The system SHALL extend the `Application` schema with an optional
`permissions` property of shape
`{ owners: string[], editors: string[], viewers: string[] }` where
each array element is a Nextcloud group ID (`gid`). The arrays MAY be
empty. When a new `Application` is created without an explicit
`permissions` value, the system SHALL default `permissions.owners` to
an array containing the **creator's primary Nextcloud group**
(`IUserSession::getUser()->getUID()`'s first group from
`IGroupManager::getUserGroups()`); `editors` and `viewers` SHALL
default to empty arrays. If the creator has no group membership, the
system SHALL fall back to the `admin` group as the sole owner so the
Application is never created in an unreachable "no owner" state.

@e2e exclude pure-backend OR-REST default-permissions contract — verified by Newman REST tests; no Playwright-testable UI surface for schema-field defaults on creation

**ID:** REQ-OBRBAC-001

#### Scenario: New Application gets creator's primary group as owner

- **WHEN** a user whose primary group is `team-alpha` creates a new
  `Application` via OR REST without sending a `permissions` field
- **THEN** the persisted Application has
  `permissions.owners = ["team-alpha"]`, `permissions.editors = []`,
  and `permissions.viewers = []`

#### Scenario: Groupless creator falls back to admin

- **WHEN** a user with no Nextcloud group memberships creates a new
  `Application` without sending a `permissions` field
- **THEN** the persisted Application has
  `permissions.owners = ["admin"]`
- **AND** the user is recorded as the actor in the OR audit trail

### Requirement: Manifest endpoint enforces role membership

The system SHALL augment
`GET /index.php/apps/buildiq/api/applications/{slug}/manifest` so
that, after the existing organisation-scope check passes and the
Application is resolved, the controller SHALL verify the caller is a
member of at least one group present in
`permissions.owners ∪ permissions.editors ∪ permissions.viewers`. If
the caller has no group intersection with the Application's
`permissions` (and is not a Nextcloud admin who has explicitly
elevated via the admin-bypass declared in REQ-OBRBAC-006), the
controller SHALL respond `403 Forbidden` with a JSON error body. The
check SHALL run before any other branch that would return the
manifest payload — deny-by-default per ADR-005.

@e2e exclude backend manifest-403 contract — already covered by rbac-403.spec.ts (REQ-OBR-006c equivalent); this requirement's three scenarios duplicate that coverage

**ID:** REQ-OBRBAC-002

#### Scenario: Member of viewer group reads the manifest

- **WHEN** user `bob` whose groups include `viewers-alpha` requests
  the manifest for an Application whose
  `permissions.viewers = ["viewers-alpha"]`
- **THEN** the response is `200 application/json` carrying the
  manifest blob

#### Scenario: Non-member cannot read the manifest

@e2e exclude covered by tests/Unit/Controller/ApplicationsControllerManifestLookupCoverageTest.php::testAUserTheApplicationDoesNotAdmitGetsNoManifest (phpunit): the answer is 403 and carries no part of the manifest

- **WHEN** user `eve` whose groups do not intersect with any of the
  Application's `permissions.owners`, `permissions.editors`, or
  `permissions.viewers` requests its manifest
- **THEN** the response is `403 Forbidden`
- **AND** no part of the manifest payload appears in the response
  body

#### Scenario: 403 is returned before 404 disambiguation

- **WHEN** an unauthorised caller probes the manifest endpoint with a
  slug that does exist in their organisation but to which they have
  no role
- **THEN** the response is `403`, not `404`
- **AND** the response body does not leak the Application's
  `name`, `description`, or any manifest content

### Requirement: Application list filters out unauthorised entries

The Buildiq shell's Application list view SHALL display only
Applications on which the caller has at least one role
(`owner | editor | viewer`). The filter SHALL be applied in this
order of preference:

@e2e exclude backend list-filter: already covered by rbac-403.spec.ts (verifies non-member sees empty list); this requirement's single scenario duplicates that coverage

1. **Preferred** — declarative, via OR's authorization extension. If
   OR's schema vocabulary supports an
   `x-openregister-authorization` rule that expresses "caller's
   group ∈ object's `permissions.owners ∪ editors ∪ viewers`", the
   Application schema SHALL declare it and the OR REST list endpoint
   SHALL return only matching rows; the frontend filters nothing.
2. **Fallback** — thin app-local filter. If the declarative path is
   not yet supported, the frontend SHALL filter the list returned by
   OR REST using the caller's group set echoed via `loadState`
   (per ADR-004; no `document.getElementById().dataset` reads).

In both paths, the user-visible behaviour is identical: unauthorised
Applications do not appear in the list.

**ID:** REQ-OBRBAC-003

#### Scenario: List omits Applications without any role

@e2e exclude covered by tests/Unit/Controller/ApplicationsControllerListMineTest.php::testListsOnlyTheCallersApplicationsAndStripsViewerRosters (phpunit): of three Applications only the two the caller holds a role on are listed

- **WHEN** user `bob` opens the Buildiq Application list
- **AND** the organisation contains 10 Applications, of which 3 grant
  `bob`'s group at least one role
- **THEN** the rendered list shows exactly 3 entries
- **AND** the omitted 7 do not appear in the response payload
  consumed by the frontend

### Requirement: Role-to-action mapping in editor UIs

The system SHALL gate destructive and write actions in the Buildiq
editor UIs according to the following role → action mapping. Buttons
or controls that would trigger a forbidden action SHALL be hidden
(`v-if`) for `viewer` and rendered disabled (`:disabled="true"`) for
`editor` where the action requires `owner`. The mapping is the
single source of truth — all current and future editor UIs (textarea
editor today; visual editors from chain spec #5/#6 when they land)
SHALL consume the same `useRole(application)` composable.

| Action | viewer | editor | owner |
|---|:---:|:---:|:---:|
| Read manifest / browse Application | yes | yes | yes |
| Save manifest draft | no | yes | yes |
| Publish (`draft → published`) | no | no | yes |
| Archive (`published → archived`) | no | no | yes |
| Re-open (`archived → draft`) | no | no | yes |
| Edit `permissions` | no | no | yes |
| Transfer ownership | no | no | yes |
| Delete Application | no | no | yes |

**ID:** REQ-OBRBAC-004

#### Scenario: Viewer cannot save manifest edits

@e2e exclude covered by tests/components/tabs/ApplicationManifestTab.save.spec.js > 'makes the textarea read-only and hides Save for a viewer' (vitest) and tests/Unit/Controller/ApplicationsControllerSaveManifestTest.php::testSaveManifestForbidsViewer (phpunit)

- **WHEN** a user with only `viewer` role on an Application opens it
  in the textarea editor
- **THEN** the textarea SHALL be rendered read-only (or the Save
  button SHALL be hidden)
- **AND** any attempted PUT to the OR REST Application endpoint
  SHALL be rejected (covered by REQ-OBRBAC-002 on the manifest
  endpoint; OR's existing write authorization covers the OR REST
  PUT)

#### Scenario: Editor cannot publish

@e2e exclude covered by tests/modals/AppSettingsModal.switches.spec.js > 'lets an owner publish, and shows an editor a disabled switch that says why' (vitest)

- **WHEN** a user with only `editor` role on an Application opens it
- **THEN** the Save button SHALL be enabled
- **AND** the Publish button SHALL be hidden (or disabled with a
  tooltip explaining "owner role required")

### Requirement: Transfer-ownership flow

The system SHALL support an owner replacing the `permissions.owners`
list of an Application. The transfer SHALL be a single declarative
update to the Application's `permissions` property via OR REST — no
dedicated `TransferOwnershipService` or `transfer` endpoint. The
frontend SHALL surface a "Transfer ownership" affordance in the
permissions panel of the editor (`owner`-gated per REQ-OBRBAC-004)
that opens a group picker and PUTs the updated `permissions` block.
The system SHALL reject (`4xx`) any transfer that would result in an
empty `permissions.owners` array, preventing accidental orphaning.

@e2e exclude backend permissions-PUT + orphan-guard contract — verified by Newman REST tests; transfer-ownership UI dialog is a future spec feature not yet exercisable in isolation via Playwright

**ID:** REQ-OBRBAC-005

#### Scenario: Owner transfers ownership to a different group

- **WHEN** a user with `owner` role transfers ownership from
  `team-alpha` to `team-beta` via the permissions panel
- **THEN** the persisted Application has
  `permissions.owners = ["team-beta"]`
- **AND** the OR audit trail records the permissions change with
  before / after values and the actor identity
- **AND** the actor (who is no longer in `owners`, `editors`, or
  `viewers` of the Application) loses access on the next page load

#### Scenario: Empty owners array is rejected

- **WHEN** a user with `owner` role attempts to PUT a `permissions`
  block with `owners: []`
- **THEN** the system returns a `4xx` error citing the orphan-check
- **AND** the Application's `permissions` is unchanged

### Requirement: Global `buildiq.use` navigation-entry permission

The system SHALL extend `appinfo/info.xml` to declare an
`buildiq.use` group-permission on the `<navigations>` entry. The
permission SHALL be:

- **Default** — no group restriction (the entry is visible to every
  authenticated user, preserving spec #1's auth-only posture
  documented in its OQ-2).
- **Admin-grantable** — through Nextcloud's standard
  `<navigations>/<permission>` mechanism, an administrator MAY
  restrict the Buildiq top-bar entry to one or more Nextcloud
  groups via the Nextcloud admin UI.
- **Independent** — the permission gates only the **navigation
  entry**. It does not replace the per-Application `permissions`
  enforced by REQ-OBRBAC-002 / REQ-OBRBAC-003 / REQ-OBRBAC-004; a
  user with `buildiq.use` who has no role on any Application sees
  an empty list, not an error.

**ID:** REQ-OBRBAC-006

A Nextcloud administrator MAY also bypass per-Application
`permissions` checks for incident response, but ONLY when explicitly
acting in admin mode (`IUserSession::isLoggedIn()` and the user is in
the `admin` group). The bypass SHALL record a
`rbac.admin_bypass` event in the OR audit trail every time it is
exercised so the action is reviewable.

#### Scenario: Admin restricts the navigation entry to one group

- **WHEN** an administrator restricts the Buildiq navigation entry
  to the group `digital-team` via Nextcloud's admin UI
- **AND** a user outside `digital-team` logs in
- **THEN** the Buildiq top-bar entry is not visible to that user
- **AND** the user cannot reach the Buildiq shell via direct URL
  (Nextcloud's existing navigation-permission middleware blocks it)

#### Scenario: Admin bypass is audited

@e2e exclude covered by tests/Unit/Controller/ApplicationsControllerSaveManifestWritesTest.php::testAnAdminReadingTheManifestIsServedAndAudited (phpunit)

- **WHEN** a Nextcloud administrator accesses an Application's
  manifest endpoint without being in any of the Application's
  `permissions` groups
- **THEN** the controller serves the manifest (200)
- **AND** the OR audit trail contains a `rbac.admin_bypass` event
  naming the actor, the slug, and the timestamp

### Requirement: Permission changes are recorded in the OR audit trail

The system SHALL record every change to an Application's `permissions` property in OpenRegister's standard per-object audit trail, regardless of whether the change is made through the Buildiq frontend permissions panel, the textarea editor, OR REST directly, or the transfer-ownership flow. The audit
entry SHALL be the OR-native object-change event (no app-local
audit duplication); it SHALL carry the before / after `permissions`
values, the actor's UID, and the timestamp, leveraging OR's existing
change-tracking per ADR-022. The Buildiq editor SHALL expose this
audit trail in a "Permission history" panel visible to `owner` role
holders only.

@e2e exclude pure-backend audit-trail contract — OR native object-change events are verified by Newman; audit trail panel UI is owner-gated and tested by the application-detail-ui spec Playwright tests

**ID:** REQ-OBRBAC-007

#### Scenario: Permission change appears in the audit trail

- **WHEN** an owner adds the group `qa-alpha` to
  `permissions.editors` and saves
- **THEN** the OR audit trail for that Application contains an entry
  showing `permissions.editors` changed from `[]` to `["qa-alpha"]`
- **AND** the entry names the acting user and the timestamp

#### Scenario: Permission history is owner-only

@e2e exclude partly covered by tests/components/ApplicationDetailActionsDescriptors.spec.js against tests/components/__golden__/actionDescriptors.ids.txt (vitest): the Permission history entry appears only in the rows where the caller is an owner; that the API behind the panel is owner-only is not tested here

- **WHEN** a user with only `viewer` or `editor` role opens an
  Application
- **THEN** the "Permission history" panel SHALL NOT be visible
- **AND** any direct API call the panel would make SHALL be gated by
  the same owner-only check

### Requirement: MCP admin-bypass MUST be recorded to the OpenRegister audit trail

An MCP tool handler that grants an admin bypass SHALL write the bypass to the
OpenRegister per-object audit trail (via `recordAdminBypass` / `AuditTrailMapper`),
at parity with the HTTP path (REQ-OBRBAC-007), rather than logging only to PSR.
`AbstractToolHandler` MUST receive `AuditTrailMapper` and record the bypass in its
admin-bypass branch; a write failure MUST fail soft (logged, non-aborting), never
suppressing the operation.

#### Scenario: An MCP admin bypass appears in the audit trail
- **WHEN** an administrator invokes an MCP write tool that takes the admin-bypass
  branch
- **THEN** an audit-trail entry is created for the bypass, visible in the
  permission-history panel — not only a PSR log line

@e2e exclude covered by tests/Unit/Mcp/Handler/AbstractToolHandlerGuardsTest.php::testABypassIsWrittenToTheAuditTrail (phpunit)

#### Scenario: An audit-write failure does not abort the operation
- **WHEN** the audit-trail write fails
- **THEN** the operation still completes and the failure is logged at critical

@e2e exclude covered by tests/Unit/Mcp/Handler/AbstractToolHandlerGuardsTest.php::testAFailedAuditWriteIsCritical and tests/Unit/Controller/ApplicationsControllerSaveManifestWritesTest.php::testAFailedAuditWriteIsCriticalAndStillLogged (phpunit)

### Requirement: User-scope delta ownership is enforced fail-closed

The system SHALL enforce that a `scope: user` `ApplicationVersion` (a per-user
manifest delta) is created, read, edited, and rolled back ONLY by its `owner` UID
or an audited Nextcloud administrator, and ONLY when the parent
`Application.allowUserOverrides` is `true`. The rule SHALL extend the existing
`ApplicationVersionOwnerGuard` (`lib/Lifecycle/`) and `PermissionResolver`
(`lib/Service/`) — NOT a new service — using OCP `IUserSession` / `IGroupManager`
for principal resolution. Enforcement SHALL be default-secure: an unresolvable
owner, a foreign owner, or a missing/false flag SHALL deny. The admin bypass SHALL
reuse the existing audited `PermissionResolver::isAdmin()` path and be recorded in
OR's per-object change trail. A user SHALL NEVER read or write another user's
delta: list/read of `scope: user` rows SHALL be filtered to `owner == caller.uid`,
and a `scope: user` write whose `owner` is not the caller SHALL be rejected.

@e2e exclude backend RBAC contract — the user-scope guard, owner filter, and flag gate are verified by PHPUnit (ApplicationVersionOwnerGuard + PermissionResolver) and a no-admin-idor cross-user test; no standalone Playwright surface

**ID:** REQ-OBRBAC-008

#### Scenario: Owner is authorised on their own user delta

@e2e exclude covered by tests/Unit/Lifecycle/ApplicationVersionUserScopeGuardTest.php::testOwnerAllowedWhenFlagOn and tests/Unit/Service/PermissionResolverUserScopeTest.php::testOwnerIsMatched (phpunit)

- **GIVEN** an Application with `allowUserOverrides: true` and a `scope: user`
  delta owned by user A
- **WHEN** user A reads, edits, or rolls back that delta
- **THEN** the guard allows the operation

#### Scenario: Foreign user is denied on another's user delta

@e2e exclude covered by tests/Unit/Lifecycle/ApplicationVersionUserScopeGuardTest.php::testForeignUserDenied and tests/Unit/Service/PermissionResolverUserScopeTest.php::testForeignUserDenied and tests/Unit/Service/AppOverrideServiceUserDeltaTest.php::testGetUserDeltaReturnsOnlyTheCallersRow (phpunit)

- **WHEN** user B requests a `scope: user` delta owned by user A
- **THEN** the guard denies the operation (403) or the row is filtered out of B's
  list
- **AND** none of user A's delta content is leaked

#### Scenario: User-scope write is denied when the flag is false

@e2e exclude covered by tests/Unit/Lifecycle/ApplicationVersionUserScopeGuardTest.php::testOwnerDeniedWhenFlagOff and tests/Unit/Service/AppOverrideServiceUserDeltaTest.php::testUpsertUserDeltaRefusesWhenTheAppDisallowsIt (phpunit)

- **GIVEN** an Application with `allowUserOverrides: false`
- **WHEN** any user attempts to write a `scope: user` delta for it
- **THEN** the guard denies the write fail-closed

#### Scenario: Admin bypass on a user delta is audited

- **WHEN** a Nextcloud administrator accesses a `scope: user` delta they do not
  own
- **THEN** the operation is allowed
- **AND** the OR audit trail records the admin action with actor and timestamp

### Requirement: An owner sees who changed an app's design and when (REQ-BQCV-014)

The app detail page SHALL offer a change history that lists, newest first, every save of the app record and of its versions' manifests, read from the OpenRegister audit trail, with the user, the time and the version changed. Only users with a role on the app SHALL see it.

#### Scenario: An owner reads the design history

- **GIVEN** an app whose editor `sanne` saved the development version's manifest at 10:15
- **WHEN** an owner opens the change history on the app's detail page
- **THEN** the list shows an entry for the development version by `sanne` at 10:15

@e2e exclude covered by tests/Unit/Controller/ApplicationHistoryControllerTest.php::testAnOwnerReadsTheDesignHistory and tests/Unit/Service/AppChangeHistoryTest.php::testTheSavesOfTheAppAndItsVersionsAreListedNewestFirst (phpunit)

#### Scenario: A user without a role sees nothing

- **GIVEN** a user with no role on the app
- **WHEN** they request the app's change history
- **THEN** the request is refused

@e2e exclude covered by tests/Unit/Controller/ApplicationHistoryControllerTest.php::testAUserWithoutARoleIsRefused (phpunit)
