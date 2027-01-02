# Agents list and detail as manifest config

## Why
The Agents page (`AgentsPage.vue`, 394 lines) was a routed `type: "custom"` page with its own header, list, tabs and delete. Every other list in the app is a declared index page, so the Agents page did not share the fleet's header, actions or cards.

## What changes
- `Agents` on `/agents` is a `type: "index"` page over the `buildAgent` schema. An app's detail page links to it with `?applicationSlug=<slug>`, which the index merges into the fetch as a filter.
- `AgentDetail` on `/agents/:objectId` is a `type: "detail"` page. Its body holds two registered widgets: `AgentChatWidget` (CopilotPanel scoped to the agent) and `AgentRunsWidget` (the run history from the app's own endpoint).
- Create and edit keep `AgentEditDialog` (tool whitelist, knowledge files) through the registered `AgentFormDialogSlot` in the index's `form-dialog` slot.
- `AgentsPage.vue` and its two specs are deleted.

## Out of scope
- Replacing `AgentEditDialog` with the shared form: the knowledge file upload has no shared field yet.
