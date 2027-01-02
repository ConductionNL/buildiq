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
- AND the card is titled with the repository name

#### Scenario: the GitHub search uses the reader's own credential

@e2e exclude covered by tests/Unit/Controller/GitHubShopSearchFlowTest.php::testWithoutACredentialTheCallersOwnIsUsed (a server-side default of the search route; the browser no longer looks the credential up)

- GIVEN a reader with a personal GitHub credential
- WHEN the GitHub section searches without naming a credential
- THEN the search runs with the reader's own credential
- AND a search that names a credential keeps that one

#### Scenario: a degraded GitHub search says so above its cards

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'says when GitHub rate-limits or cannot be reached' (vitest; drawing the notes is nextcloud-vue's, tested in CnStoreSectionNotes.spec.js)

- GIVEN the GitHub section of the Templates page
- WHEN its search answers `rateLimited: true` without the reader's own credential (`brokerUsed: false`)
- THEN the section warns that GitHub is rate-limiting anonymous browsing
- AND points to the credentials settings to raise the limit
- AND a search that answers `outcome: "github_unreachable"` warns that GitHub could not be reached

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

#### Scenario: An organisation template carries its badge

- **WHEN** the register holds a seeded template and an organisation template
- **THEN** the organisation template's card carries the "Organisation template" badge
- **AND** the seeded template's card carries none

#### Scenario: No built-in template is seeded

- **WHEN** the register holds no application template
- **THEN** the built-in section says "No templates yet" instead of drawing an empty grid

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

### Requirement: The app store shows the shared catalogue as a section (REQ-BQRS-001)

The Templates store page SHALL draw a section "Shared catalogue" between "Built-in templates" and "Apps on GitHub" over `GET /api/store/templates` (`itemsPath: cards`), with one card per returned template, and SHALL leave the section out when the answer holds no template, which is what a `not_configured` outcome answers (`hideWhenEmpty`). The catalogue's host name is no longer a lead line: the section has a fixed title, and the host stays visible in the Buildiq setup.

#### Scenario: A configured catalogue shows its templates

@e2e exclude no live remote catalogue in CI; the section is declared in src/manifest.json (npm run check:manifest) and drawn by nextcloud-vue's CnStoreSection, tested in CnStoreSection.spec.js with a mocked answer

- **GIVEN** an admin connected the catalogue `store.example.nl` in the Buildiq setup
- **AND** the catalogue holds the templates "Vergunningen volgen" and "Meldingen openbare ruimte"
- **WHEN** a maker opens the app store
- **THEN** a section "Shared catalogue" shows between "Built-in templates" and "Apps on GitHub"
- **AND** it shows both templates, each with an "Install" action

#### Scenario: A catalogue card shows what a maker needs to choose

@e2e exclude no live remote catalogue in CI; the card fields are CnStoreSection's (category, description, version) plus the section's `fields.meta` in src/manifest.json

- **GIVEN** the catalogue returns a template with a title, category, description, publisher and version
- **WHEN** a maker opens the app store
- **THEN** its card shows the title, the category, the description, the publisher and the version
- **AND** an "Install" action

#### Scenario: No catalogue configured

@e2e exclude the left-out section is CnStoreSection's `hideWhenEmpty`, tested in CnStoreSection.spec.js; buildiq declares it in src/manifest.json

- **GIVEN** no catalogue is configured
- **WHEN** a maker opens the app store
- **THEN** no "Shared catalogue" section renders
- **AND** the built-in templates and GitHub apps show as before

### Requirement: The shared catalogue can be searched and filtered (REQ-BQRS-002)

The store page's one search field SHALL search the catalogue on the server: the catalogue section SHALL call `GET /api/store/templates?q=<term>` after a 300 ms pause in typing (`queryParam: q`). The store page's category filter SHALL narrow the catalogue cards by their `category`, as it narrows the other sections.

#### Scenario: A maker searches the catalogue

@e2e exclude no live remote catalogue in CI; the debounced server search is CnStoreSection's `queryParam`, tested in CnStoreSection.spec.js

- **GIVEN** a configured catalogue with a template "Vergunningen volgen"
- **WHEN** a maker types "vergunning" in the store page's search field
- **THEN** the catalogue section calls the marketplace search with `q=vergunning`
- **AND** the section shows "Vergunningen volgen"

#### Scenario: The category filter narrows the catalogue

@e2e exclude the category narrowing is CnStoreSection's, tested in CnStoreSection.spec.js

- **GIVEN** catalogue templates in the categories "Field work" and "Citizen engagement"
- **WHEN** a maker picks "Field work" in the category filter
- **THEN** the section shows only the field work templates

### Requirement: A maker installs a catalogue template (REQ-BQRS-004)

"Install" on a catalogue card SHALL lead to `/templates/{slug}/use?source=catalogue`, which opens `CloneTemplateDialog` in store mode with that template, so a valid submit calls `POST /api/store/templates/{slug}/install` and redirects to the new app. A `template_not_found` answer SHALL show "This template is no longer in the catalogue." in the dialog; closing the dialog SHALL go back to the Templates page, which reads the catalogue again.

#### Scenario: A maker installs a template from the catalogue

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'installs a catalogue template in store mode' and tests/modals/CloneTemplateDialogStore.spec.js > 'installs through the store endpoint' (vitest)

- **GIVEN** a catalogue card "Vergunningen volgen"
- **WHEN** a maker clicks "Install", names the app "Vergunningen Zuiddrecht" and confirms
- **THEN** the store install endpoint is called for slug `vergunningen-volgen`
- **AND** the maker lands on the new app

#### Scenario: The template was removed from the catalogue

@e2e exclude covered by tests/modals/CloneTemplateDialogStore.spec.js > 'says a template left the catalogue and asks for a reload' (vitest)

- **GIVEN** a catalogue card whose template was removed from the catalogue since the page loaded
- **WHEN** a maker installs it
- **THEN** the dialog shows "This template is no longer in the catalogue."
- **AND** back on the Templates page the section shows the catalogue without that card

### Requirement: Admins without a catalogue are pointed to the setup (REQ-BQRS-005)

When no catalogue is configured and the user is a Nextcloud admin, the Templates page SHALL draw, in place of the left-out catalogue section, one note "Connect a shared template catalogue in the Buildiq setup." with a button that opens the setup wizard at the step `store` (the section's `setupNote`, added by `main.js` for admins only). Non-admin users SHALL NOT see the note.

#### Scenario: An admin sees the setup hint

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'adds the setup note to the catalogue section for an admin only' (vitest; the note's drawing is nextcloud-vue's, tested in CnStoreSection.spec.js)

- **GIVEN** no catalogue is configured
- **WHEN** an admin opens the app store
- **THEN** the note "Connect a shared template catalogue in the Buildiq setup." shows
- **AND** its button opens the setup wizard at "Remote template marketplace"

#### Scenario: A maker does not see the setup hint

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'leaves the manifest as it is for anyone else' (vitest)

- **GIVEN** no catalogue is configured
- **WHEN** a maker who is not an admin opens the app store
- **THEN** no setup note shows

### Requirement: GitHub tab degrades clearly when browsing is unavailable

When the GitHub search is rate-limited or unreachable, the GitHub section SHALL show a clear, non-blocking note above its cards WITHOUT affecting the other sections or the Blocks page: "GitHub is rate-limiting anonymous browsing right now. Try again shortly." when the answer says `rateLimited`, with a pointer to add a GitHub credential to raise the limit unless the search already used the reader's own credential (`brokerUsed`), and "GitHub could not be reached right now. Try again shortly." for the outcome `github_unreachable` (the section's `notes`, nextcloud-vue#3852). The authoritative gate stays the server-side broker: the search runs with the reader's own GitHub credential when they have one, and still works anonymously without.

Because "unavailable" must not look like "no repositories matched", the note SHALL be drawn even when the section has no cards.

#### Scenario: Rate-limited GitHub search shows a hint, the Blocks tab unaffected

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'hints at a rate-limited or unreachable GitHub search' (vitest; drawing the note is nextcloud-vue's, tested in CnStoreSection.spec.js)

- **WHEN** the GitHub search returns a rate-limited outcome
- **THEN** the GitHub section shows the rate-limit note
- **AND** the other sections and the Blocks page work normally

#### Scenario: A credential pointer is shown when it would help

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'hints at a rate-limited or unreachable GitHub search' (vitest)

- **WHEN** the GitHub search is rate-limited
- **THEN** the section shows a pointer to add a GitHub credential to raise the limit
- **AND** the section still allows anonymous browsing

### Requirement: Store errors stay inside the section (REQ-BQRS-003)

When the marketplace search returns `store_unreachable` or `store_invalid_response`, the catalogue section SHALL be drawn with the warning note "The shared catalogue could not be reached. Try again later." instead of being left out, and SHALL NOT show the registry URL, the token or the underlying error. An administrator SHALL NOT be shown the setup note then, because a catalogue is configured. The built-in and GitHub sections SHALL keep working.

#### Scenario: The catalogue is down

@e2e exclude no live remote catalogue in CI; covered by tests/vitest/templatesStorePage.spec.js > 'warns when the catalogue is down, and stays silent without a catalogue' (vitest) and CnStoreSection.spec.js in nextcloud-vue for drawing the note in place of leaving the section out

- **GIVEN** a configured catalogue that does not answer
- **WHEN** a maker opens the app store
- **THEN** the "Shared catalogue" section shows the warning note
- **AND** the built-in templates can still be used

### Requirement: Templates can be filtered and browsed by category (REQ-BQGL-001)

The Templates store page SHALL offer one category filter, drawn by the store page once a section's items carry a category. The filter SHALL narrow every section alike: the built-in templates, the shared catalogue and the GitHub cards by the category their descriptor carries. On the store page the chosen category is not kept in the address; the Forms page keeps its own category in `?category=` (REQ-BQGL-003).

#### Scenario: A maker looks for field work templates

- **GIVEN** a maker on the Templates page with built-in templates in two categories and GitHub apps in three
- **WHEN** they pick "field-work" in the category filter
- **THEN** only field work templates and field work GitHub apps show

## REMOVED Requirements

### Requirement: No-registry fallback shows built-in templates as the primary surface

**Reason:** the built-in templates are now always the first section of the store page, and a missing catalogue only leaves its section out (ADDED "no catalogue configured" scenario above), so there is no separate fallback surface any more.

**Migration:** none; a registry-less instance sees the built-in and GitHub sections.

### Requirement: Templates page offers Templates (GitHub) / Blocks tabs

**Reason:** the tab strip is gone. Templates is a store page with sections, and Blocks and Forms are their own pages (ADDED "Blocks and Forms are their own pages under Marketplace").

**Migration:** the Marketplace menu item has Blocks and Forms as children.
