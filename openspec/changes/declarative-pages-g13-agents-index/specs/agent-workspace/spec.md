## MODIFIED Requirements

### Requirement: Agents page provides CRUD and a per-agent chat panel

The Agents list SHALL be a manifest `type: "index"` page over the `buildAgent` schema and SHALL NOT be a routed `type: "custom"` page. Create and edit SHALL open `AgentEditDialog` through the index's `form-dialog` slot. An agent's detail page SHALL be a manifest `type: "detail"` page whose body mounts the per-agent chat (CopilotPanel with that agent's `agentId`, instructions and enabled tools) and the run history read from `GET /api/agents/{uuid}/runs`.

#### Scenario: The Agents list is a declared index page
- **GIVEN** the app manifest
- **WHEN** the `Agents` page is read
- **THEN** it is a `type: "index"` page over the `buildAgent` schema and `AgentsPageView` is not a routed custom page
- @e2e exclude declared in the manifest; covered by tests/manifest/agentPages.spec.js

#### Scenario: Create and edit use the agent dialog
- **GIVEN** the Agents index opened with `?applicationSlug=tool-library`
- **WHEN** a user creates or edits an agent
- **THEN** `AgentEditDialog` opens for that application and the list refreshes after it saves
- @e2e exclude covered by tests/components/agentWidgets.spec.js

#### Scenario: The detail page shows the chat and the run history
- **GIVEN** an agent that the reader may see
- **WHEN** its detail page opens
- **THEN** the chat is scoped to that agent and the run history is read from the app's own endpoint
- @e2e exclude covered by tests/components/agentWidgets.spec.js

#### Scenario: An unknown or hidden agent shows the shared not-found state
- **GIVEN** an agent id that does not exist or that the reader may not see
- **WHEN** the detail page loads
- **THEN** the shared not-found state renders
- @e2e exclude rendered by the shared detail page

#### Scenario: Agent chat plans and executes scoped to that agent

@e2e exclude covered by tests/components/CopilotPanel.spec.js > 'sending a message with an agentId includes it in the plan request' and 'approving a proposal with an agentId includes it in the execute request' (vitest)

- **WHEN** a developer opens an agent's chat panel and asks it to add a page
- **THEN** the plan request carries that agent's `agentId`
- **AND** approving the resulting proposal executes with the same `agentId`

### Requirement: The app detail page leads to its agents (REQ-BQAG-003)

The actions menu of the app detail page SHALL offer "Agents" to the same roles that see "Automations". Choosing it SHALL open the Agents list filtered to that app through the `applicationSlug` query parameter, which the index merges into its fetch as a filter. Without `applicationSlug` the list shows the agents of every app the caller can read, and adding an agent shows a notice that asks the user to open an app's agents first.

#### Scenario: A maker opens the agents of an app

@e2e exclude covered by tests/components/ApplicationDetailActionsAutomations.spec.js > 'offers Agents next to Business rules and opens the Agents page on this app (REQ-BQAG-003)' (vitest)

- **GIVEN** a maker on the detail page of app `permits`
- **WHEN** they open the actions menu and choose "Agents"
- **THEN** the Agents list opens filtered to `permits`
