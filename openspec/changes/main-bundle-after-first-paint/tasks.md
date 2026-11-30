# Tasks: main-bundle-after-first-paint

- [x] **T01**: `src/registry.js` registers designers, custom pages (not the Dashboard) and detail-sidebar tabs as async components (tests/vitest/registryLazy.spec.js).
- [x] **T02**: `VirtualAppsActions` and `DashboardIndex` load `CreateApplicationWizard` on open.
- [x] **T03**: `src/mainEntry.js` + `src/utils/afterFirstPaint.js`: the app loads as an async chunk after the first paint; the webpack `main` entry points at it (tests/vitest/afterFirstPaint.spec.js).
- [x] **T04**: Live on the sandbox reference stack: Dashboard and Apps against the floor, 3 interleaved rounds x 7 warm, and a smoke pass (Dashboard, Apps, Add app wizard, page designer, schema designer, templates, app detail; no new console error). Numbers in proposal.md.
- [x] **T05**: Playwright `tests/e2e/main-bundle-after-first-paint.spec.ts` (scenarios 1-3; scenario 4 is the vitest's): 3/3 on the sandbox stack with this change; on development's build the designer and wizard tests fail, as they should.
- [x] **T06**: `src/utils/iconCatalogues.js` reads the icon set from `@mdi/js/commonjs/mdi.js` (the library's lazy icon chunk) so the ESM `@mdi/js` stays tree-shaken; iconCatalogues vitest green, wizard icon search live on the stack.
