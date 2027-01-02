# Tasks

- [ ] Build the missing nc-vue piece (store sections) in ConductionNL/nextcloud-vue, PR into `development`
- [ ] `Templates`: declare as store/gallery page with sections (built-in, shared catalogue, GitHub)
- [ ] Delete the components and CSS that are no longer used, and update or remove their specs
- [ ] Spec delta and tests

## Still open (30 December)

- [x] Spec delta: MODIFIED and REMOVED requirements of `template-catalogue-ui` for the built-in section, the GitHub section and the old tab strip
- [x] Spec delta: the shared catalogue requirements REQ-BQRS-001, 002, 004 and 005
- [x] REQ-BQRS-003 (catalogue down): the catalogue section's `notes` draw the warning and keep the section, so the setup note shows only without a catalogue (nextcloud-vue#3854)
- [x] Place the rate-limit hint of the GitHub section, then its spec delta (section `notes`, nextcloud-vue#3852)
- [x] Spec delta: `openbuild-template-catalogue` (gallery view, read-only seeded cards) and `save-as-template` REQ-SAT-005
- [x] Place the "Organisation template" badge on built-in cards: the section's `badges` (nextcloud-vue#3854)
- [ ] Delete `TemplateGallery`, `SharedCatalogueSection` and their tests; drop the gallery case from `tests/components/blockCatalogue.golden.spec.js`
- [x] Rewrite the e2e spec-coverage tests for the store page after nextcloud-vue#3846, #3849, #3852 and #3854 are released
