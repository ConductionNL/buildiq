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

#### Scenario: a degraded GitHub search says so above its cards

@e2e exclude covered by tests/vitest/templatesStorePage.spec.js > 'says when GitHub rate-limits or cannot be reached' (vitest; drawing the notes is nextcloud-vue's, tested in CnStoreSectionNotes.spec.js)

- GIVEN the GitHub section of the Templates page
- WHEN its search answers `rateLimited: true` without the reader's own credential (`brokerUsed: false`)
- THEN the section warns that GitHub is rate-limiting anonymous browsing
- AND points to the credentials settings to raise the limit
- AND a search that answers `outcome: "unreachable"` warns that GitHub could not be reached
