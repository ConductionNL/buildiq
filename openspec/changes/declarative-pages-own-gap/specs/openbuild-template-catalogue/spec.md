## MODIFIED Requirements

### Requirement: Gallery view lists templates with filter and detail

The Buildiq manifest SHALL declare `/templates` as a `type: "store"` page (the app store) with three sections: **Built-in templates** over the `ApplicationTemplate` records, **Shared catalogue** (left out when no catalogue is configured) and **Apps on GitHub** over `GET /api/shop/github/search?q=…`, which lists repositories tagged with the `buildiq-app` topic. The page SHALL:

- Show on each built-in card the template's title, category, use case and description, and on each GitHub card `name`, `category`, `description`, `owner/repo` and, when present, `appType`, `version`, star count and the credentials the app declares
- Lead each card's action to `/templates/{key}/use?source=<section>`, a buildiq page that opens `CloneTemplateDialog` for that item; the store page itself never installs anything (ADR-080 Decision 3)
- Show a GitHub card whose repository descriptor cannot be read with an "Unreadable app descriptor" badge and no Install action, rather than omitting it
- Offer one category filter that narrows every section
- Be reachable from the Marketplace entry of the Buildiq left nav and from a "Create from template" CTA on the empty state of the Application list

The component blocks SHALL be listed on their own page `/templates/blocks`, a child of the Marketplace menu item: each `ComponentBlock` with its `name`, `description` and `category`, with a `category` filter and NO clone action, because blocks are inserted from the page designer's block library (see `component-blocks`).

The pages SHALL render inside `@conduction/nextcloud-vue`'s `CnAppRoot` chrome and SHALL use Nextcloud CSS variables only (ADR-010).

**ID:** REQ-OBTC-003

#### Scenario: Filtering by category narrows the gallery

@e2e exclude manifest assertion: the `TemplateBlocks` page in src/manifest.json is an index page over `component-block` with a category column filter (npm run check:manifest); the filtering itself is nextcloud-vue's CnIndexPage

- **WHEN** a user opens `/apps/buildiq/templates/blocks` and selects a `category` in its filter
- **THEN** the page shows only the `ComponentBlock`s in that category

#### Scenario: Empty Application list surfaces the gallery CTA

@e2e exclude covered by tests/components/AppsEmptyState.spec.js > 'shows a Create from template action that opens the template gallery' (vitest)

- **WHEN** a user with no Applications navigates to the Buildiq shell home
- **THEN** the empty state of the Application list shows a "Create from template" CTA
- **AND** clicking the CTA navigates to `/templates`

#### Scenario: Blocks filter shows blocks without the clone action

- **WHEN** a user opens `/templates/blocks`
- **THEN** the page lists `ComponentBlock` entries with name, description and category
- **AND** no row offers a clone or install action

### Requirement: Conduction-curated templates are read-only via UI

The system SHALL present Conduction-shipped templates (records with `isSeeded: true`) as read-only on the Templates page and on their use page, and SHALL NOT expose UI controls to edit or delete `isSeeded: true` records via the Buildiq frontend. Backend deletion via OR REST remains governed by OR's standard RBAC; this requirement only constrains the UI surface to prevent accidental damage to the curated catalogue.

Organisation templates (`isSeeded: false`) are manageable as REQ-SAT-005 describes.

**ID:** REQ-OBTC-008

#### Scenario: Gallery hides edit controls on a seeded template

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'offers the manage actions for the record of a built-in template' (vitest; TemplateCardManage renders nothing for a seeded record, tested in its own spec)

- **WHEN** a user opens the use page of a seeded template
- **THEN** no "Edit template" or "Delete template" control is rendered
- **AND** the only actions are Create and Cancel of the clone dialog
