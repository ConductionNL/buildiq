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
