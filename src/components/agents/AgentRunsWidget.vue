<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - AgentRunsWidget: the run history of the agent the detail route names. The
  - history stays on the app's own endpoint (AgentRunHistory), never on the
  - generic OpenRegister read, for the rights reason in the controller docblock.
  -
  - @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
  -->
<template>
	<AgentRunHistory
		v-if="agentId"
		:key="`history-${agentId}`"
		data-testid="agent-runs-widget"
		:agentId="agentId" />
</template>

<script>
import AgentRunHistory from './AgentRunHistory.vue'
import agentRouteMixin from '../../mixins/agentRouteMixin.js'

export default {
	name: 'AgentRunsWidget',

	components: { AgentRunHistory },

	mixins: [agentRouteMixin],
}
</script>
