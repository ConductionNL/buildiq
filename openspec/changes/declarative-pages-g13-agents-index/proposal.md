# The Agents page is a declared index and detail page

## Why

The Agents page at `/agents` is a hand-written view (`AgentsPage.vue`): an application picker, a hand-rolled agent list, its own create and edit dialog, and the per-agent chat and run history stacked below. It does not share the fleet's header, actions, empty states or cards. Ruben decided on 29 Dec 2026 that every page becomes manifest config over the shared widgets (story ConductionNL/buildiq#2974, split from #2877 following rc-2's plan: two PRs for one page).

## What changes

- `Agents` becomes a manifest `index` page over the `buildAgent` schema, with the application (`applicationSlug`) as a filter, and create and edit through the shared form dialog. The tool whitelist (`enabledTools`) is a field of that form.
- A new `AgentDetail` page (`/agents/:id`) of type `detail` shows one agent, with the per-agent chat (`CopilotPanel`, scoped to the agent's `agentId`, `instructions` and `enabledTools`) and its run history (`AgentRunHistory`, from the app's own endpoint) as registered widgets.
- The `type: "custom"` entry for `Agents` is removed, and `AgentsPage.vue` is deleted or reduced to the widgets the detail page mounts.

## Impact

- Deep links `/agents?app=<slug>` keep working: the index reads the application filter from the query.
- The rights checks stay where they are: OpenRegister's schema authorization for the agent objects, and the copilot endpoints for plan and execute.
- Tests: the component tests of `AgentsPage` move to the registered widgets, and a manifest assertion shows where every function (application scope, create, edit, chat, run history) is reachable.
