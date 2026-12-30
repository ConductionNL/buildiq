---
status: in-progress
---

# app-nav-entries Specification

**OpenSpec changes**: [fix-builder-nav-route-and-identity](../../changes/fix-builder-nav-route-and-identity/)

## Purpose

Makes every published Buildiq virtual app a first-class Nextcloud navigation citizen
by registering a per-app top-bar entry under `INavigationManager` on each request boot,
visibility-gated by the Application's `permissions` RBAC block (with a `group:*` wildcard
for universal visibility), and read live from OR with no writeback or cached nav-entry
table. Closes the gap that previously forced users to enter the Buildiq shell, find
the app, and click through to reach a published virtual app.

## Requirements

### Requirement: Dynamic per-app top-bar entry for each published Application

The system SHALL register one `INavigationManager` entry per published Application in
`Application::boot()` using `INavigationManager::add()` with a closure factory. Each entry
SHALL carry:

- **id**: `buildiq-app-{slug}` (e.g. `buildiq-app-hello-world`).
- **name**: the Application's `name` field value.
- **href**: the path produced by `IURLGenerator::linkToRoute('buildiq.dashboard.builder',
  ['slug' => $slug])` — the virtual-app runtime URL for that slug. The href SHALL NOT be a
  hand-built string; it SHALL always be generated through `IURLGenerator` so it resolves
  correctly whether or not the target instance requires the `/index.php` front-controller
  segment.
- **icon**: the URL produced by `IURLGenerator::linkToRouteAbsolute('buildiq.icon.iconLight',
  ['slug' => $slug])` — pointing at the icon-serving endpoint (REQ-OBICON-002).
- **order**: numeric value placing entries after buildiq's own static entry, sorted
  alpha-ascending by `name` within the virtual-app group.

The entries SHALL be registered by `AppNavigationService`, which is lazily resolved from the
DI container inside the `boot()` method.

**ID:** REQ-OBNAV-001

#### Scenario: Published app appears in the Nextcloud top bar

@e2e tests/e2e/app-nav-entries.spec.ts ('a published app appears in the apps menu with a front-controller-free href'); the id, name and linkToRoute href are pinned by tests/Unit/Service/AppNavigationServiceTest.php::testRegisterNavEntriesRegistersPublishedAppsOnly and ::testRegisteredClosureReturnsExpectedShape (phpunit)

- **WHEN** the Nextcloud request cycle boots after an Application is transitioned to `published`
- **AND** the signed-in user satisfies the visibility predicate for that Application
- **THEN** `INavigationManager::getAll()` includes an entry with
  `id = "buildiq-app-{slug}"`, `href` equal to
  `IURLGenerator::linkToRoute('buildiq.dashboard.builder', ['slug' => slug])`, and the
  app's name

#### Scenario: Draft app does not appear in the top bar

@e2e tests/e2e/app-nav-entries.spec.ts ('a draft app is absent from the apps menu'); also tests/Unit/Service/AppNavigationServiceTest.php::testRegisterNavEntriesRegistersPublishedAppsOnly (phpunit)

- **WHEN** an Application has `status: draft`
- **THEN** no nav entry with `id = "buildiq-app-{slug}"` appears for any user

#### Scenario: Archived app does not appear in the top bar

@e2e tests/e2e/app-nav-entries.spec.ts ('an archived app is absent from the apps menu')

- **WHEN** an Application has `status: archived`
- **THEN** no nav entry with `id = "buildiq-app-{slug}"` appears for any user

#### Scenario: Nav entry href resolves on a front-controller-required instance

@e2e exclude the test stack has URL rewriting on, so a browser test cannot reach an instance that needs the front controller; the href is whatever IURLGenerator::linkToRoute produces for the instance, pinned by tests/Unit/Service/AppNavigationServiceTest.php::testNavEntryHrefIsGeneratedViaLinkToRoute (phpunit)

- **WHEN** the target Nextcloud instance has no URL rewriting available (the front controller
  `index.php` cannot be hidden from generated URLs)
- **AND** a published Application's nav entry is registered
- **THEN** the entry's `href` includes the `/index.php` segment, exactly as
  `IURLGenerator::linkToRoute` would produce for that instance, and clicking the entry does
  not 404

#### Scenario: Nav entry href omits the front controller on a rewrite-enabled instance

@e2e tests/e2e/app-nav-entries.spec.ts ('a published app appears in the apps menu with a front-controller-free href'); the href is linkToRoute's own, pinned by tests/Unit/Service/AppNavigationServiceTest.php::testNavEntryHrefIsGeneratedViaLinkToRoute (phpunit)

- **WHEN** the target Nextcloud instance has URL rewriting enabled (the front controller is
  hidden from generated URLs)
- **AND** a published Application's nav entry is registered
- **THEN** the entry's `href` does NOT include an `/index.php` segment, matching what
  `IURLGenerator::linkToRoute` produces for that instance

### Requirement: Nav entry gated by permissions RBAC

Each nav entry's visibility closure SHALL resolve the signed-in user's UID and group
memberships via `IUserSession` and `IGroupManager` and return `true` only when the user
satisfies at least one of the following:

1. The user's UID matches a `user:<uid>` entry in any of `permissions.owners`,
   `permissions.editors`, or `permissions.viewers`.
2. Any of the user's group GIDs matches a `group:<gid>` entry or a bare group ID in any of
   the three role arrays.
3. The literal `group:*` appears in any of the three role arrays.
4. The user is a Nextcloud admin.

An Application whose `permissions.owners`, `permissions.editors`, and `permissions.viewers`
are all empty (or absent) SHALL NOT be visible to non-admin users, regardless of status.

**ID:** REQ-OBNAV-002

#### Scenario: Owner-role user sees the nav entry

@e2e tests/e2e/app-nav-entries.spec.ts ('an owner sees the entry and a non-member does not'); also tests/Unit/Service/AppNavigationServiceTest.php::testIsVisibleForCurrentUserWithDirectUidMatch (phpunit)

- **WHEN** user `alice` has UID `alice` and the Application has
  `permissions.owners = ["user:alice"]`
- **THEN** alice's request cycle includes the nav entry for that Application

#### Scenario: Group-eligible viewer sees the nav entry

@e2e tests/e2e/app-nav-entries.spec.ts ('a member of a viewer group sees the entry'); also tests/Unit/Service/AppNavigationServiceTest.php::testIsVisibleForCurrentUserWithGroupMatch (phpunit)

- **WHEN** user `bob` is a member of group `viewers-alpha`
- **AND** the Application has `permissions.viewers = ["group:viewers-alpha"]`
- **THEN** bob's request cycle includes the nav entry

#### Scenario: Non-member cannot see the nav entry

@e2e tests/e2e/app-nav-entries.spec.ts ('an owner sees the entry and a non-member does not'); also tests/Unit/Service/AppNavigationServiceTest.php::testIsVisibleForCurrentUserReturnsFalseForNonMember (phpunit)

- **WHEN** user `eve` has no groups matching any role array
- **AND** the Application permissions contain no `group:*` wildcard
- **THEN** eve's request cycle does NOT include the nav entry for that Application

#### Scenario: Nextcloud admin always sees the nav entry

@e2e tests/e2e/app-nav-entries.spec.ts ('an admin sees a published app with empty permissions'); also tests/Unit/Service/AppNavigationServiceTest.php::testIsVisibleForCurrentUserAdminAlwaysSees (phpunit)

- **WHEN** the signed-in user is a Nextcloud admin
- **AND** the Application is published with empty permissions
- **THEN** the admin's request cycle includes the nav entry

### Requirement: group-wildcard nav-entry visibility SHALL apply to all signed-in users

The system SHALL make the nav entry visible to every signed-in Nextcloud user, regardless of
their group memberships, when the literal string `group:*` appears in any of
`permissions.owners`, `permissions.editors`, or `permissions.viewers` on a published
Application. The wildcard SHALL be detected before the group-intersection check runs.

**ID:** REQ-OBNAV-003

#### Scenario: `group:*` in owners makes entry universally visible

@e2e tests/e2e/app-nav-entries.spec.ts ('group:* in owners shows the entry to a user without groups'); also tests/Unit/Service/AppNavigationServiceTest.php::testIsVisibleForCurrentUserWithWildcardOwner (phpunit)

- **WHEN** the Application has `permissions.owners = ["group:*"]`
- **AND** user `charlie` has no other group memberships
- **THEN** charlie's request cycle includes the nav entry

#### Scenario: `group:*` in viewers makes entry universally visible

@e2e tests/e2e/app-nav-entries.spec.ts ('group:* in viewers shows the entry to a user without groups'); also tests/Unit/Service/AppNavigationServiceTest.php::testIsVisibleForCurrentUserWithWildcardViewer (phpunit)

- **WHEN** the Application has `permissions.viewers = ["group:*"]`
- **AND** an arbitrary signed-in user with no matching group memberships requests a page
- **THEN** that user's request cycle includes the nav entry

### Requirement: Nav entry list is re-evaluated per request without writeback

The set of published Applications SHALL be read from OR on each boot-cycle evaluation inside
`AppNavigationService`. No writeback to a separate nav-entry table or a cached register SHALL
occur. The update from draft to published (or published to archived) is detected automatically
because the service re-queries the `status == published` filter on every request boot cycle.

**ID:** REQ-OBNAV-004

#### Scenario: Transitioning an Application to archived removes its nav entry

@e2e tests/e2e/app-nav-entries.spec.ts ('moving an app draft to published to archived adds then removes its entry')

- **WHEN** an Application is transitioned from `published` to `archived`
- **THEN** on the next Nextcloud request boot cycle, the nav entry for that Application is
  absent from `INavigationManager::getAll()`
- **AND** no separate listener or writeback step is required

#### Scenario: Transitioning an Application to published adds its nav entry

@e2e tests/e2e/app-nav-entries.spec.ts ('moving an app draft to published to archived adds then removes its entry')

- **WHEN** an Application is transitioned from `draft` to `published`
- **THEN** on the next Nextcloud request boot cycle, the nav entry for that Application is
  present in `INavigationManager::getAll()` for eligible users
