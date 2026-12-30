## ADDED Requirements

### Requirement: The Templates page is a store page with sections

The `/templates` page MUST be declared in the manifest as a `type: "store"` page, not as a routed `type: "custom"` page. It MUST draw three sections: the built-in templates, the shared catalogue (left out when no catalogue is configured) and apps on GitHub. A card action MUST lead to buildiq's own route for that item, which opens the clone dialog with the same rights check as today.

#### Scenario: the page loads as a store page

- GIVEN the page `Templates` on `/templates`
- WHEN it loads
- THEN the manifest declares it as a store page with the sections built-in, shared catalogue and GitHub
- AND `TemplateGallery` is no longer a routed `type: "custom"` page

#### Scenario: a function of the old page is still reachable

- GIVEN a maker who used "Use this template" on a built-in template
- WHEN they click the action of that template on the new page
- THEN the clone dialog opens for that template

#### Scenario: no catalogue configured

- GIVEN no administrator configured a shared catalogue
- WHEN the page loads
- THEN no shared catalogue section is drawn

#### Scenario: an organisation template is still manageable

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'offers the manage actions for the record of a built-in template' (vitest; the rights gate itself stays in TemplateCardManage and its own tests)

- GIVEN an organisation template owned by the reader, or a reader who is an admin
- WHEN they open the action of that template on the new page
- THEN Edit details and Delete show next to Cancel in the clone dialog
- AND deleting it goes back to the Templates page

#### Scenario: an admin without a catalogue is pointed to the setup

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'adds the setup note to the catalogue section for an admin only' (vitest; the note's drawing is nextcloud-vue's, tested in CnStoreSection.spec.js)

- GIVEN no administrator configured a shared catalogue
- WHEN an administrator opens the page
- THEN a note says to connect a shared template catalogue in the Buildiq setup, with a button that opens that setup step
- AND a reader who is not an administrator sees no note

#### Scenario: a GitHub repository without a readable descriptor cannot be installed

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'hides Install for a GitHub repository without a readable descriptor' (vitest; the badge and the missing action are nextcloud-vue's, tested in CnStoreSection.spec.js)

- GIVEN a GitHub search result with `installable: false`
- WHEN the page lists it
- THEN its card shows "Unreadable app descriptor" and offers no Install

#### Scenario: the GitHub search uses the reader's own credential

@e2e exclude covered by tests/Unit/Controller/GitHubShopSearchFlowTest.php::testWithoutACredentialTheCallersOwnIsUsed (a server-side default of the search route; the browser no longer looks the credential up)

- GIVEN a reader with a personal GitHub credential
- WHEN the GitHub section searches without naming a credential
- THEN the search runs with the reader's own credential
- AND a search that names a credential keeps that one

### Requirement: Blocks and Forms are their own pages under Marketplace

The Blocks and Forms tabs of the old gallery MUST each be a page of their own, children of the Marketplace menu item. `/templates/blocks` MUST be a browse-only index page over `component-block`, with no clone action, because a block is inserted from the page designer's block library. `/templates/forms` MUST show the form library with the template categories, the chosen category kept in `?category=` (REQ-BQGL-003).

#### Scenario: Blocks is browse-only

@e2e exclude manifest assertion: the `TemplateBlocks` page in src/manifest.json is a `type: "index"` page over `component-block` with no row action (checked by npm run check:manifest)

- GIVEN a maker on the Marketplace menu
- WHEN they open Blocks
- THEN the component blocks are listed with their category
- AND no block offers a clone action

#### Scenario: Forms keeps the chosen category in the address

@e2e exclude covered by tests/views/TemplateFormsPage.spec.js (vitest)

- GIVEN a maker on the Forms page
- WHEN they pick a category
- THEN the address carries `?category=<that category>`

## MODIFIED Requirements

### Requirement: Gallery lists the built-in templates, filters them and opens the clone dialog

The Templates store page SHALL draw a **Built-in templates** section over the `ApplicationTemplate` records of the `buildiq` register (`/apps/openregister/api/objects/buildiq/application-template`, `itemsPath: results`), above the shared catalogue and GitHub sections. Each card SHALL show the template's title, its category, its use case and its description. Organisation templates SHALL carry an "Organisation template" badge (REQ-SAT-005). The store page's one category filter SHALL narrow every section alike.

The card action SHALL lead to `/templates/{slug}/use?source=builtin`, which opens `CloneTemplateDialog` in local mode seeded with that template. On submit the page SHALL call `POST /api/applications/from-template/{templateSlug}` with the user-supplied `name`, `slug` and optional `description`, and SHALL open the new application on success. The new application SHALL be created with status `draft`. When the description is left empty, the new application SHALL take the template's description. A failed request, a slug collision included, SHALL be shown inside the dialog. Closing the dialog SHALL go back to the Templates page.

#### Scenario: Filter by category

- **WHEN** the user selects a category on the Templates page
- **THEN** the built-in section narrows its cards to that category

#### Scenario: Open clone

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'opens the dialog for a built-in template and clones it by slug' (vitest)

- **WHEN** the user clicks the action of a built-in template
- **THEN** `/templates/{slug}/use` opens the clone dialog seeded with that template

#### Scenario: Use this template creates a draft application

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'opens the dialog for a built-in template and clones it by slug' and 'names a slug collision in the dialog' (vitest)

- **WHEN** the user opens Permit Tracker, enters the name "My permits" and an optional description, and clicks Create
- **THEN** the page posts `{ name: "My permits", slug: "my-permits", description }` to `POST /api/applications/from-template/permit-tracker`
- **AND** on success the dialog closes and the new application opens, with status `draft`

### Requirement: GitHub tab searches and renders GitHub app cards

The Templates store page SHALL draw an **Apps on GitHub** section over `GET /api/shop/github/search?q=…`, searched on the server through the section's `queryParam`. Its cards SHALL show `name`, `description`, `category`, and as meta chips the repository owner/name, `appType`, `version`, optional stars and the declared credentials. An installable card's action SHALL lead to `/templates/{key}/use?source=github`, which opens `CloneTemplateDialog` seeded with that GitHub app. A card whose repository descriptor cannot be read (`installable: false`) SHALL keep its card, show "Unreadable app descriptor" and offer no Install.

#### Scenario: GitHub search renders result cards

@e2e exclude the section's search and cards are nextcloud-vue's CnStoreSection, tested in its CnStoreSection.spec.js; buildiq declares the section in src/manifest.json (checked by npm run check:manifest)

- **WHEN** the user types a query on the Templates page
- **THEN** the GitHub section renders the returned GitHub app cards

#### Scenario: Install opens the clone dialog seeded with the GitHub app

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'installs a GitHub app with its repository' (vitest)

- **WHEN** the user clicks Install on an installable GitHub card
- **THEN** `/templates/{key}/use?source=github` opens `CloneTemplateDialog` seeded with that GitHub app

## REMOVED Requirements

### Requirement: No-registry fallback shows built-in templates as the primary surface

**Reason:** the built-in templates are now always the first section of the store page, and a missing catalogue only leaves its section out (ADDED "no catalogue configured" scenario above), so there is no separate fallback surface any more.

**Migration:** none; a registry-less instance sees the built-in and GitHub sections.

### Requirement: Templates page offers Templates (GitHub) / Blocks tabs

**Reason:** the tab strip is gone. Templates is a store page with sections, and Blocks and Forms are their own pages (ADDED "Blocks and Forms are their own pages under Marketplace").

**Migration:** the Marketplace menu item has Blocks and Forms as children.
