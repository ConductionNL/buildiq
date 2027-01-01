# Tasks

- [x] Declare `Agents` as an index page and `AgentDetail` as a detail page in `src/manifest.d/70-agent-workspace.json`.
- [x] Create and edit through `AgentEditDialog` in the index's `form-dialog` slot (`AgentFormDialogSlot`).
- [x] Mount the chat and the run history as registered widgets (`AgentChatWidget`, `AgentRunsWidget`).
- [x] Delete `AgentsPage.vue` and its specs; update the registry and the list golden spec.
- [x] Spec delta and tests (tests/manifest/agentPages.spec.js, tests/components/agentWidgets.spec.js).
- [ ] Bump `@conduction/nextcloud-vue` when a release carries the chat page work (ConductionNL/nextcloud-vue#3778); the widgets here do not need it.
- [ ] Run it on a stack: the index merges `?applicationSlug=` as a filter, the detail page lists the widgets, screenshot at 1440 px.
