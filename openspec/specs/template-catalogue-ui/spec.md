---
retrofit: true
---

# template-catalogue-ui Specification

## Purpose

The template-catalogue UI is Buildiq's starter-template gallery.
`TemplateGallery` fetches `ApplicationTemplate` records, filters by category,
resolves per-template screenshots, and opens the clone dialog;
`CloneTemplateDialog` validates the clone target, submits, and redirects to the
new application.

This capability is observed behaviour of those components. It is the frontend
half of the `buildiq-template-catalogue` backend capability.

**OpenSpec changes**: [buildiq-remote-template-store](../../changes/archive/2026-06-20-buildiq-remote-template-store/) _(archived 2026-06-20)_, [github-shop-catalogue](../../changes/github-shop-catalogue/), [github-shop-catalogue](../../changes/archive/2026-11-20-github-shop-catalogue/) _(archived 2026-11-20)_

**Status**: in-progress

## Requirements

### Requirement: Gallery lists the built-in templates, filters them and opens the clone dialog

`TemplateGallery` SHALL fetch the `ApplicationTemplate` records of the `buildiq` register on mount (`fetchTemplates`) and SHALL render them in a **Built-in templates** section of the Templates tab, above the GitHub search section. Each card SHALL show the template's title, a category badge, its use case and its description, plus a **Use this template** action. Seeded templates (`isSeeded: true`) SHALL be listed before organisation templates (`sortedTemplates`), and organisation templates SHALL carry an "Organisation template" badge (REQ-SAT-005). The cards SHALL be grouped by category (`templateGroups`, `categoryLabel`), and one category filter (`templateCategoryOptions`, `onTemplateCategory`) SHALL narrow the built-in and GitHub cards alike. When no template exists the section SHALL say so and point admins at the Buildiq admin settings rather than render an empty grid. When loading fails the section SHALL show a warning note and the GitHub search SHALL keep working.

**Use this template** SHALL open `CloneTemplateDialog` in local mode, seeded with that template (`openClone`). On submit the gallery SHALL call `POST /api/applications/from-template/{templateSlug}` with the user-supplied `name`, `slug` and optional `description` (`onCloneSubmit`), and SHALL open the new application on success (`redirectAfterClone`). The new application SHALL be created with status `draft`. When the description is left empty, the new application SHALL take the template's description. A failed request SHALL be shown inside the dialog.


#### Scenario: Filter by category

@e2e exclude covered by tests/views/TemplateGallery.categories.spec.js > 'narrows templates and GitHub apps to the picked category and keeps it in ?category=' (vitest)


- **WHEN** the user selects a category
- **THEN** the gallery narrows the visible templates to that category

#### Scenario: Open clone

@e2e tests/e2e/spec-coverage/template-catalogue-ui.spec.ts
- **WHEN** the user clicks "Use this template"
- **THEN** the gallery opens the clone dialog seeded with that template

#### Scenario: The Templates tab lists the built-in templates above the GitHub search

@e2e exclude covered by tests/views/TemplateGalleryBuiltin.spec.js > 'lists the seeded templates first within their category, each with its category badge and a Use this template action' and 'keeps the GitHub cards below the built-in section' (vitest)


- **WHEN** the Templates tab loads on an instance with the four seeded templates
- **THEN** the Built-in templates section lists Permit Tracker, Stakeholder Consultation, Employee Onboarding and Incident Reporter, each with its category badge and a "Use this template" action
- **AND** the GitHub search field and card grid render below the built-in section

#### Scenario: Seeded templates come before organisation templates

@e2e exclude covered in part by tests/views/TemplateGalleryBuiltin.spec.js > 'lists the seeded templates first within their category, each with its category badge and a Use this template action' and 'badges organisation templates, and only those' (vitest); the order is asserted within a category, not across the whole list


- **WHEN** the register holds seeded templates and organisation templates
- **THEN** every seeded template is listed before every organisation template
- **AND** each organisation template carries the "Organisation template" badge

#### Scenario: No built-in template is seeded

@e2e exclude covered in part by tests/views/TemplateGalleryBuiltin.spec.js > 'says so when no template is seeded' (vitest); the pointer to the Buildiq admin settings is not asserted


- **WHEN** the register holds no application template
- **THEN** the section shows "No built-in templates yet" with a pointer to the Buildiq admin settings instead of an empty grid

#### Scenario: Use this template creates a draft application

@e2e exclude covered by tests/views/TemplateGalleryBuiltin.spec.js > 'creates the app from the template and opens it' (vitest)


- **WHEN** the user clicks "Use this template" on Permit Tracker, enters the name "My permits" and an optional description, and clicks Create
- **THEN** the gallery posts `{ name: "My permits", slug: "my-permits", description }` to `POST /api/applications/from-template/permit-tracker`
- **AND** on success the dialog closes and the gallery opens the new application, whose status is `draft`

### Requirement: Clone dialog validates, submits and redirects

`CloneTemplateDialog` SHALL open seeded from a template (`open`, `resolvedTitle`), gate submission on a valid target (`canSubmit`), submit the clone (`submit`), surface errors (`setError`), and close (`onClose`). On success the gallery SHALL redirect to the new application.

In local mode (neither `remote` nor `github`) the dialog SHALL also show an optional **Description** field, and SHALL include `description` in the submitted payload. In every mode the slug field SHALL follow the name, derived as a kebab-case slug of at most 32 characters, until the user edits the slug field directly. From then on the slug SHALL stay as the user typed it.


#### Scenario: Reject an empty target

@e2e exclude covered by tests/modals/CloneTemplateDialogFlows.spec.js > 'refuses an incomplete form with the validation message' (vitest)


- **WHEN** the clone target is incomplete
- **THEN** `canSubmit` is false and submission is blocked

#### Scenario: Redirect after clone

@e2e tests/e2e/spec-coverage/template-catalogue-ui.spec.ts
- **WHEN** the clone succeeds
- **THEN** the dialog closes and the gallery redirects to the new application

#### Scenario: The slug follows the name until edited

@e2e exclude covered by tests/modals/CloneTemplateDialogLocal.spec.js > 'lets the slug follow the name' and 'keeps a slug the user typed when the name changes again' (vitest)


- **WHEN** the user types "Bouwvergunningen Noord" in the name field
- **THEN** the slug field reads `bouwvergunningen-noord`
- **WHEN** the user then types `permits-north` in the slug field and changes the name again
- **THEN** the slug field still reads `permits-north`

#### Scenario: Description is offered for a built-in template only

@e2e exclude covered by tests/modals/CloneTemplateDialogLocal.spec.js > 'offers a description and submits it with the name and slug' and 'offers no description for a GitHub app' (vitest)


- **WHEN** the dialog opens for a built-in template
- **THEN** it shows an optional Description field
- **WHEN** the dialog opens for a GitHub app
- **THEN** it shows no Description field

### Requirement: Install through CloneTemplateDialog calls the store endpoint

`CloneTemplateDialog` SHALL route installs of a remote marketplace card to the store
endpoint. When the dialog is opened from a remote marketplace card, a successful
submit SHALL call `POST /api/store/templates/{slug}/install` (instead of the
local from-template endpoint) with the user-supplied name + slug, and on success
SHALL close the dialog and redirect to the new application's editor exactly like
a local clone. Submission SHALL remain gated on a valid target (`canSubmit`) and
errors SHALL be surfaced in the dialog.

and redirect-after-install behaviours are dialog-component contracts verified by
Vitest; the integration is covered by the buildiq-template-catalogue Playwright
tests.

#### Scenario: Successful remote install redirects

@e2e tests/e2e/spec-coverage/template-catalogue-ui-github.spec.ts
- **WHEN** the user submits a valid name + slug for a remote template install
- **THEN** the dialog calls the store install endpoint
- **AND** on success the dialog closes and the gallery redirects to the new
  application

### Requirement: No-registry fallback shows built-in templates as the primary surface

`TemplateGallery` SHALL fall back to rendering the locally-seeded **built-in
templates as the primary content** when no registry is configured
(the shared catalogue answers `not_configured`) — exactly as today's local Templates page — and
SHALL NOT render the marketplace search box or remote cards. The section learns this from
its single `GET /api/store/templates` request and issues no further store request. Admin
users SHALL additionally see a "configure a registry" hint linking to the
Buildiq admin settings; non-admins SHALL simply see the local templates. This
guarantees a registry-less instance is non-regressed.

#### Scenario: Falls back to local templates when unconfigured

- **WHEN** the Templates page loads and no catalogue is configured
- **THEN** the shared catalogue section asks `GET /api/store/templates` exactly once and learns `not_configured` from the answer
- **AND** the marketplace search box and remote cards are not rendered, and the section reports `configured` as false to the page
- **AND** the local built-in templates are listed as the primary content

@e2e exclude covered by tests/components/store/SharedCatalogueSection.spec.js > 'renders nothing when no catalogue is configured, after one request' (vitest): the section renders nothing, asks the catalogue once and reports `configured` false; the built-in templates are the page's own list, which the section does not touch

### Requirement: Templates can be filtered and browsed by category (REQ-BQGL-001)

The "Templates" view of the app store SHALL offer a category filter and SHALL
group built-in and organisation templates under a heading per category, with
templates without a category under "Other". The filter SHALL also narrow the
GitHub cards by the category their descriptor carries. The chosen category SHALL
be kept in the `category` query parameter.

#### Scenario: A maker looks for field work templates

- **GIVEN** a maker on the app store with built-in templates in two categories and GitHub apps in three
- **WHEN** they pick "Field work" in the category filter
- **THEN** only field work templates and field work GitHub apps show, and the address ends in `?category=field-work`

#### Scenario: A shared link opens the same view

@e2e exclude covered by tests/views/TemplateGallery.categories.spec.js > 'opens a shared link on the category it names' (vitest)


- **GIVEN** a colleague who receives a link to the app store ending in `?category=citizen-engagement`
- **WHEN** they open it
- **THEN** the filter shows "Citizen engagement" and the list is narrowed to it

### Requirement: Templates page offers Templates (GitHub) / Blocks tabs

> **Amended 2026-07-30 to match what shipped.** This requirement was written as
> "Local / Registry / GitHub source tabs … the Local and Registry surfaces SHALL
> be unchanged … the GitHub tab is additive, so the page never regresses on the
> existing two sources". The code contradicts every clause: the shipped
> `TemplateGallery.vue` has a two-tab strip ("Templates" / "Blocks"), no Local
> tab, no Registry tab, no `storeConfigured` reference, and no reference to
> `application-template` anywhere — the Local source was REPLACED, not kept
> alongside. Verified live and against `origin/development`. Restating the
> requirement as shipped; re-adding a Local (and/or Registry) source is a
> product decision, not a description of the current build.

`TemplateGallery` SHALL present a top-level tablist with **Templates** — the
GitHub source described below — **Blocks** (`component-blocks`) and **Forms**
(the form library, REQ-BQGL-003). "Templates" SHALL be the default selected tab.

Seeded and user-authored `ApplicationTemplate`s are no longer surfaced by this
page. They remain seeded by `Repair\SeedApplicationTemplates`, authored from an
Application's detail page (Save as template / Edit template metadata), and
cloneable via `POST /api/applications/from-template/{templateSlug}`.

`TemplateGallery` component-state contract verified by Vitest; the end-to-end
per-source install flows are covered by the buildiq-template-catalogue Playwright
tests.

#### Scenario: The source tabs are rendered

@e2e exclude covered by tests/views/TemplateGalleryGithub.spec.js > 'renders the Templates, Blocks and Forms tabs with Templates selected and the GitHub grid shown' (vitest)

- **WHEN** the Templates page loads
- **THEN** the page renders exactly three tabs, "Templates", "Blocks" and "Forms" (REQ-BQGL-003)
- **AND** "Templates" is selected, showing the GitHub search field and card grid

#### Scenario: No local or registry template source is offered

@e2e exclude covered by tests/views/TemplateGalleryGithub.spec.js > 'renders no legacy Local/Registry source tabs (component-blocks adds its own Templates/Blocks toggle)' (vitest)

- **WHEN** the Templates page loads
- **THEN** no Local tab and no Registry tab are rendered
- **AND** no locally-seeded `ApplicationTemplate` is listed on the page

### Requirement: GitHub tab searches and renders GitHub app cards

The "Templates" tab SHALL render a server-backed search box that calls
`GET /api/shop/github/search?q=…` (debounced) and a grid of the returned GitHub
result cards (`name`, `description`, `category`, `appType`, `version`, declared
credentials, repo owner/name, optional stars). Each installable card SHALL expose
an **Install** action that opens the existing `CloneTemplateDialog` seeded with
that GitHub app. A card whose repo descriptor is unparseable SHALL be shown as a
non-installable candidate (no Install action) rather than omitted. Any new
dialog/modal introduced by this tab SHALL live in its own file under `src/modals/`
(modal-isolation).

@e2e exclude retrofit component-contract spec — the GitHub search-renders-cards and
install-opens-dialog behaviours are `TemplateGallery` component-state contracts
verified by Vitest; the integration is covered by the buildiq-template-catalogue
Playwright tests.

#### Scenario: GitHub search renders result cards

@e2e exclude covered by tests/views/TemplateGalleryGithub.spec.js > 'searches GitHub on mount and renders the returned cards' (vitest)

- **WHEN** the user types a query in the GitHub tab search box that matches
  `topic:buildiq-app` repos
- **THEN** the tab renders the returned GitHub app cards

#### Scenario: Install opens the clone dialog seeded with the GitHub app

@e2e exclude covered by tests/views/TemplateGalleryGithub.spec.js > 'Install seeds CloneTemplateDialog with the GitHub repo identity' (vitest)

- **WHEN** the user clicks "Install" on an installable GitHub card
- **THEN** the page opens `CloneTemplateDialog` seeded with that GitHub app

### Requirement: GitHub install routes through CloneTemplateDialog to the shop endpoint

`CloneTemplateDialog` SHALL route the install of a GitHub card to the GitHub shop
endpoint. When opened from a GitHub card, a successful submit SHALL call
`POST /api/shop/github/install` with the repo identity plus the user-supplied
`name` + `slug`, and on success SHALL close the dialog and redirect to the new
application's editor exactly like a local or registry clone. Submission SHALL
remain gated on a valid target (`canSubmit`), and a strict-parse failure returned
by the endpoint SHALL be surfaced in the dialog as an actionable error (naming the
offending file) without creating anything.

@e2e exclude retrofit component-contract spec — the dialog submit-routes-to-GitHub
and redirect/error behaviours are dialog-component contracts verified by Vitest;
the integration is covered by the buildiq-template-catalogue Playwright tests.

#### Scenario: Successful GitHub install redirects

@e2e exclude covered by tests/views/TemplateGallery.spec.js > 'on install success, redirects to the page editor surface' (vitest)

- **WHEN** the user submits a valid `name` + `slug` for a GitHub app install
- **THEN** the dialog calls `POST /api/shop/github/install`
- **AND** on success the dialog closes and the page redirects to the new
  application

#### Scenario: A malformed-repo install error is surfaced in the dialog

@e2e exclude covered by tests/modals/CloneTemplateDialogGithub.spec.js > 'surfaces a strict-parse failure naming the offending file, creating nothing' (vitest)

- **WHEN** the endpoint returns a strict-parse failure for the chosen repo
- **THEN** the dialog shows an actionable error naming the offending file
- **AND** nothing is created

### Requirement: GitHub tab degrades clearly when browsing is unavailable

When the GitHub search is rate-limited or unreachable, the "Templates" tab SHALL
show a clear, non-blocking hint (and, when an allowed broker `github` credential
would raise the rate limit, a pointer to add one) WITHOUT breaking the "Blocks"
tab. The feature-detection of a broker credential SHALL be advisory only — the
authoritative gate is the server-side broker; the tab SHALL still function
anonymously when no credential is available.

Because this tab is the page's only template source, "unavailable" is a state the
page MUST state explicitly rather than render as an empty grid — an empty grid is
indistinguishable from "no repositories matched".

#### Scenario: Rate-limited GitHub search shows a hint, the Blocks tab unaffected

@e2e tests/e2e/spec-coverage/template-catalogue-ui-github.spec.ts
- **WHEN** the GitHub search returns a rate-limited outcome
- **THEN** the "Templates" tab shows a clear rate-limit hint
- **AND** the "Blocks" tab continues to work normally

#### Scenario: A credential pointer is shown when it would help

@e2e exclude covered in part by tests/views/TemplateGalleryGithub.spec.js > 'shows a rate-limit hint with a credential pointer when none is present' (vitest); that anonymous browsing stays possible is not asserted


- **WHEN** the GitHub tab is rate-limited and the user has no allowed github
  credential
- **THEN** the tab shows a pointer to add a github credential to raise the limit
- **AND** the tab still allows anonymous browsing

### Requirement: The app store shows the shared catalogue as a section (REQ-BQRS-001)

The "Templates" view of the app store SHALL render a section "Shared catalogue"
between "Built-in templates" and "Apps on GitHub" when `GET
/api/store/templates` returns an outcome other than `not_configured`, with the
catalogue's host name as its lead line and one card per returned template, and
SHALL NOT render when the outcome is `not_configured`.

@e2e exclude no live remote catalogue in CI; covered by Vitest on SharedCatalogueSection with a mocked store response

#### Scenario: A configured catalogue shows its templates

@e2e exclude covered by tests/components/store/SharedCatalogueSection.spec.js > 'shows the catalogue host and one card per template' and tests/views/TemplateGallery.categories.spec.js > 'sits between the built-in templates and the apps on GitHub' (vitest)

- **GIVEN** an admin connected the catalogue `store.example.nl` in the Buildiq setup
- **AND** the catalogue holds the templates "Vergunningen volgen" and "Meldingen openbare ruimte"
- **WHEN** a maker opens the app store
- **THEN** a section "Shared catalogue" shows between "Built-in templates" and "Apps on GitHub"
- **AND** its lead line reads "From store.example.nl"
- **AND** it shows both templates, each with an "Install" button

#### Scenario: A catalogue card shows what a maker needs to choose

@e2e exclude covered by tests/components/store/SharedCatalogueSection.spec.js > 'shows the catalogue host and one card per template' (title, category, use case, description, version and the Install button) (vitest)

- **GIVEN** the catalogue returns a template with a title, category, use case, description and version
- **WHEN** a maker opens the app store
- **THEN** its card shows the title, the category, the use case, the description and the version
- **AND** a primary "Install" button

#### Scenario: No catalogue configured

@e2e exclude covered by tests/views/TemplateGallery.categories.spec.js > 'is absent when no catalogue is configured' (vitest)

- **GIVEN** no catalogue is configured
- **WHEN** a maker opens the app store
- **THEN** no "Shared catalogue" section renders
- **AND** the page sends no further store request
- **AND** the built-in templates and GitHub apps show as before

### Requirement: The shared catalogue can be searched and filtered (REQ-BQRS-002)

The section SHALL offer a labelled search field "Search the catalogue" that
calls `GET /api/store/templates?q=<term>` after a 300 ms pause in typing. The
category filter of the "Templates" view SHALL narrow the catalogue cards by
their `category`, as it narrows the GitHub cards. An empty result SHALL show
"No templates in the catalogue match your search".

@e2e exclude no live remote catalogue in CI; covered by Vitest on SharedCatalogueSection with a mocked store response

#### Scenario: A maker searches the catalogue

@e2e exclude covered by tests/components/store/SharedCatalogueSection.spec.js > 'searches 300 ms after typing stops, with q' and 'shows the matching template after a search' (vitest)

- **GIVEN** a configured catalogue with a template "Vergunningen volgen"
- **WHEN** a maker types "vergunning" in "Search the catalogue"
- **THEN** the page calls the marketplace search with `q=vergunning`
- **AND** the section shows "Vergunningen volgen"

#### Scenario: The category filter narrows the catalogue

@e2e exclude covered by tests/views/TemplateGallery.categories.spec.js > 'narrows the catalogue cards by the picked category' (vitest)

- **GIVEN** catalogue templates in the categories "Field work" and "Citizen engagement"
- **WHEN** a maker picks "Field work" in the category filter
- **THEN** the section shows only the field work templates

### Requirement: Store errors stay inside the section (REQ-BQRS-003)

When the marketplace search returns `store_unreachable` or `store_invalid_response`,
the section SHALL show a warning note "The shared catalogue could not be
reached. Try again later." and SHALL NOT show the registry URL, the token or
the underlying error. The built-in and GitHub sections SHALL keep working.

@e2e exclude no live remote catalogue in CI; covered by Vitest on SharedCatalogueSection with a mocked store response

#### Scenario: The catalogue is down

@e2e exclude covered in part by tests/components/store/SharedCatalogueSection.spec.js > 'treats a failed request as unreachable' (vitest); that the built-in templates stay usable is asserted for a failing template list only, not for an unreachable catalogue

- **GIVEN** a configured catalogue that does not answer
- **WHEN** a maker opens the app store
- **THEN** the "Shared catalogue" section shows the warning note
- **AND** the built-in templates can still be used

### Requirement: A maker installs a catalogue template (REQ-BQRS-004)

"Install" on a catalogue card SHALL open `CloneTemplateDialog` in store mode
with that template, so a valid submit calls `POST
/api/store/templates/{slug}/install` and redirects to the new app. A
`template_not_found` answer SHALL show "This template is no longer in the
catalogue." in the dialog and SHALL refresh the section.

@e2e exclude no live remote catalogue in CI; covered by Vitest on CloneTemplateDialog store mode and PHPUnit on StoreController::install

#### Scenario: A maker installs a template from the catalogue

@e2e exclude covered by tests/modals/CloneTemplateDialogStore.spec.js > 'installs through the store endpoint' (vitest)

- **GIVEN** a catalogue card "Vergunningen volgen"
- **WHEN** a maker clicks "Install", names the app "Vergunningen Zuiddrecht" and confirms
- **THEN** the store install endpoint is called for slug `vergunningen-volgen`
- **AND** the maker lands on the new app

#### Scenario: The template was removed from the catalogue

@e2e exclude covered by tests/modals/CloneTemplateDialogStore.spec.js > 'says a template left the catalogue and asks for a reload' (vitest)

- **GIVEN** a catalogue card whose template was removed from the catalogue since the page loaded
- **WHEN** a maker installs it
- **THEN** the dialog shows "This template is no longer in the catalogue."
- **AND** the section reloads without that card

### Requirement: Admins without a catalogue are pointed to the setup (REQ-BQRS-005)

When the marketplace search returns `not_configured` and the user is a Nextcloud
admin, the built-in section SHALL show one note "Connect a shared template
catalogue in the Buildiq setup." with a button that opens the setup wizard at
the step `store`. Non-admin users SHALL NOT see the note.


#### Scenario: An admin sees the setup hint

@e2e exclude covered by tests/views/TemplateGallery.categories.spec.js > 'shows an admin the note, and its button opens the setup at the store step' (vitest)


- **GIVEN** no catalogue is configured
- **WHEN** an admin opens the app store
- **THEN** the note "Connect a shared template catalogue in the Buildiq setup." shows
- **AND** its button opens the setup wizard at "Remote template marketplace"

#### Scenario: A maker does not see the setup hint

@e2e exclude covered by tests/views/TemplateGallery.categories.spec.js > 'shows a non-admin no note' (vitest)


- **GIVEN** no catalogue is configured
- **WHEN** a maker who is not an admin opens the app store
- **THEN** no setup note shows
