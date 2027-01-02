# Design

## Where each function of TemplateGallery goes

| Today (TemplateGallery) | After |
|---|---|
| Built-in templates from `application-template` objects, grouped by category | Section `builtin` over `/apps/openregister/api/objects/buildiq/application-template` (`itemsPath: results`) |
| Shared catalogue section (`SharedCatalogueSection`), absent without a catalogue | Section `catalogue`, `hideWhenEmpty: true`, over buildiq's store search route |
| Admin note "Connect a shared template catalogue" | The catalogue section's `setupNote` (nextcloud-vue#3849), drawn in place of the left-out section; `main.js` writes it into the section for an admin only (`withCatalogueSetupNote`) |
| Apps on GitHub, server search on `topic:openbuild-app` | Section `github` over `/apps/buildiq/api/shop/github/search` |
| "Use this template" / Install / GitHub install, all via `CloneTemplateDialog` | `actionRoute` per section to `/templates/{key}/use?source=<section>`, a buildiq page that opens `CloneTemplateDialog` |
| Category filter kept in `?category=` | The store page's `categoryLenses`, fed by each section's categories |
| Per-card manage menu (`TemplateCardManage`: rename, recategorise, delete) | Next to Cancel in the clone dialog on `/templates/{key}/use` for a built-in card: the page reads the template record by slug and mounts `TemplateCardManage`, which still renders only for an organisation template and only for its owner or an admin |
| GitHub credential probe (the browser read `/apps/openregister/api/credentials` and passed the first `github` credential as `credentialId`) | The search route asks OpenRegister's broker for the caller's own `github` credential when the request names none (`CredentialBrokerClient::personalCredentialFor`, needs ConductionNL/openregister#22484); a request that names one keeps it |
| Rate-limit hint ("GitHub is rate-limiting anonymous browsing", with the add-a-credential pointer) and the unreachable hint | Section `notes` on the GitHub section (nextcloud-vue#3852): a warning on `rateLimited`, the credential pointer on `rateLimited` unless `brokerUsed` (the search used the reader's own credential), and a warning on `outcome` equal to `github_unreachable` |
| Blocks tab | Page `TemplateBlocks` on `/templates/blocks`: a browse-only index over `component-block`, a Marketplace menu child |
| Forms tab (`FormLibraryView`) | Page `TemplateForms` on `/templates/forms` (`TemplateFormsPage`), the category kept in `?category=`, a Marketplace menu child |
| GitHub card chips (owner/repo, type, version, stars, needed credentials) | `fields.meta` on the GitHub section; a repository without a readable descriptor (`installable: false`) keeps its card without Install and shows "Unreadable app descriptor" through `fields.available` and `unavailableLabel` (nextcloud-vue#3849) |

## Decisions

- **Install stays buildiq's.** The section emits and routes; it never posts an install itself. This keeps ADR-080 Decision 3 and the rights check in buildiq's routes.
- **One store page, not three pages.** The three sources share one search and one category filter, which is what the users of the gallery use today.
