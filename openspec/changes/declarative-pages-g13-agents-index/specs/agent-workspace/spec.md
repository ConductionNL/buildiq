## MODIFIED Requirements

### Requirement: Agents page provides CRUD and a per-agent chat panel

The system SHALL declare the Agents page at `/agents` as a manifest `index` page over the `buildAgent` schema, filtered by the application (`applicationSlug`), and SHALL NOT route it as a `type: "custom"` page. Creating and editing an agent SHALL use the shared form dialog, with the tool whitelist (`enabledTools`) as a field of that form. Opening an agent SHALL show a manifest `detail` page at `/agents/:id` with the per-agent chat (`CopilotPanel`, given that agent's `agentId`, `instructions` and `enabledTools`) and the agent's run history (`AgentRunHistory`) as registered widgets. Sending a message in an agent's chat SHALL call `POST /api/copilot/plan` with that agent's `agentId`; approving a proposal SHALL call `POST /api/copilot/execute` with the same `agentId`.

#### Scenario: The Agents page is a declared index

- **GIVEN** the page `Agents` on `/agents`
- **WHEN** it loads
- **THEN** the manifest declares it as a `type: "index"` page over the agent schema with the application as a filter
- **AND** `AgentsPageView` is no longer a routed `type: "custom"` page

#### Scenario: An agent is created and edited through the shared form

- **GIVEN** a user who may manage agents
- **WHEN** they create or edit an agent from the index
- **THEN** the shared form dialog saves it, with the tool whitelist as a field or as the registered widget the form mounts

#### Scenario: An agent's detail page carries its chat and run history

- **GIVEN** an agent in the list
- **WHEN** the user opens it
- **THEN** a `type: "detail"` page shows it, with the per-agent chat and the run history as registered widgets

#### Scenario: Agent chat plans and executes scoped to that agent

@e2e exclude covered by tests/components/CopilotPanel.spec.js > 'sending a message with an agentId includes it in the plan request' and 'approving a proposal with an agentId includes it in the execute request' (vitest)

- **WHEN** a developer opens an agent's chat panel and asks it to add a page
- **THEN** the plan request carries that agent's `agentId`
- **AND** approving the resulting proposal executes with the same `agentId`

#### Scenario: An unknown agent shows the shared not-found state

- **GIVEN** an agent id that does not exist or that the reader may not see
- **WHEN** the detail page loads
- **THEN** the shared not-found state renders
