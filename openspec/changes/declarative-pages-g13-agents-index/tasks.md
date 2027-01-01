# Tasks

- [ ] Check that `@conduction/nextcloud-vue` carries ConductionNL/nextcloud-vue#3778 (buildiq pins 2.313.0-dev.82 on `main`); bump it if not.
- [ ] Declare `Agents` as an index page with the application filter, and an agent detail page.
- [ ] Create and edit through the shared form dialog; the tool whitelist as a field type if the library has one, otherwise a registered widget.
- [ ] Mount the chat and the run history as registered widgets on the detail page.
- [ ] Delete what `AgentsPage.vue` no longer needs, and update `tests/components/AgentsPage*.spec.js`.
- [x] Write this OpenSpec change (proposal, tasks, spec delta) with the story's Given/When/Then as its scenarios.
- [ ] The tests: manifest assertions for every function, the widgets' component tests, and the Playwright scenarios.
