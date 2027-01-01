# The Templates page is manifest config

## Why

`/templates` is a routed `type: "custom"` page over `TemplateGallery`, about 1,270 lines of hand-rolled cards, tabs and sections. It does not share the fleet's page header, actions or cards. Ruben decided on 29 December 2026 that every page becomes manifest config over shared nc-vue widgets (story ConductionNL/buildiq#2876, gap G-gallery-sections).

## What changes

- nextcloud-vue: `CnStorePage` draws a page's other sources as sections (`sections`, with an `actionRoute` per section). Built in ConductionNL/nextcloud-vue branch `feature/2876/store-sections`.
- buildiq: `/templates` becomes a `type: "store"` page with three sections: built-in templates, the shared catalogue (left out when no administrator configured one) and apps on GitHub.
- A card's action leads to a route of buildiq's own that opens `CloneTemplateDialog` for that item, so install stays buildiq's (ADR-080 Decision 3).
- `TemplateGallery` is deleted, or reduced to the widgets the store page mounts.

## Impact

Every function of today's page stays reachable; `design.md` maps each to its new place. The page needs the nextcloud-vue release that carries `sections`.
