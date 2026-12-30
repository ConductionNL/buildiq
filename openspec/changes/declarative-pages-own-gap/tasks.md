# Tasks

- [ ] Build the missing nc-vue piece (store sections) in ConductionNL/nextcloud-vue, PR into `development`
- [ ] `Templates`: declare as store/gallery page with sections (built-in, shared catalogue, GitHub)
- [ ] Delete the components and CSS that are no longer used, and update or remove their specs
- [ ] Spec delta and tests

## Still open (30 December)

- [x] Spec delta: MODIFIED and REMOVED requirements of `template-catalogue-ui` for the built-in section, the GitHub section and the old tab strip
- [x] Spec delta: the shared catalogue requirements REQ-BQRS-001, 002, 004 and 005
- [ ] REQ-BQRS-003 (catalogue down) is not met by the store section yet: `/api/store/templates` answers 200 with an empty list and an `outcome` for both `not_configured` and `store_unreachable`, so `hideWhenEmpty` leaves the section out and an admin sees the setup note even when a catalogue is configured but down. The section needs to read the answer's outcome (a nextcloud-vue story), then the requirement stays as it is
- [ ] Place the rate-limit hint of the GitHub section, then its spec delta
- [x] Spec delta: `openbuild-template-catalogue` (gallery view, read-only seeded cards) and `save-as-template` REQ-SAT-005
- [ ] Place the "Organisation template" badge on built-in cards: a store section has no badge field yet (a nextcloud-vue story, like the rate-limit hint)
- [ ] Delete `TemplateGallery`, `SharedCatalogueSection` and their tests; drop the gallery case from `tests/components/blockCatalogue.golden.spec.js`
- [ ] Rewrite the e2e spec-coverage tests for the store page after nextcloud-vue#3846 and #3849 are released
