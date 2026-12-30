# Design

## Where each function of TemplateGallery goes

| Today (TemplateGallery) | After |
|---|---|
| Built-in templates from `application-template` objects, grouped by category | Section `builtin` over `/apps/openregister/api/objects/buildiq/application-template` (`itemsPath: results`) |
| Shared catalogue section (`SharedCatalogueSection`), absent without a catalogue | Section `catalogue`, `hideWhenEmpty: true`, over buildiq's store search route |
| Admin note "Connect a shared template catalogue" | The store page's register `banner` with `settingsUrl` to the setup step |
| Apps on GitHub, server search on `topic:openbuild-app` | Section `github` over `/apps/buildiq/api/shop/github/search` |
| "Use this template" / Install / GitHub install, all via `CloneTemplateDialog` | `actionRoute` per section to `/templates/{key}/use?source=<section>`, a buildiq page that opens `CloneTemplateDialog` |
| Category filter kept in `?category=` | The store page's `categoryLenses`, fed by each section's categories |
| Per-card manage menu (`TemplateCardManage`: rename, recategorise, delete) | Still to place: a registered card action or the template detail page |
| Blocks tab and Forms tab (`FormLibraryView`) | Still to place: their own manifest pages next to Templates in the menu |
| GitHub card chips (owner/repo, type, version, stars, needed credentials, unreadable descriptor) | Still to place: needs a `meta` field list on section cards in nextcloud-vue |

## Decisions

- **Install stays buildiq's.** The section emits and routes; it never posts an install itself. This keeps ADR-080 Decision 3 and the rights check in buildiq's routes.
- **One store page, not three pages.** The three sources share one search and one category filter, which is what the users of the gallery use today.
