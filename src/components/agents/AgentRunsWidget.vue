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

export default {
	name: 'AgentRunsWidget',

	components: { AgentRunHistory },

	props: {
		/** The agent's object id, bound by the detail page from the route. */
		objectId: { type: String, default: '' },
	},

	computed: {
		/**
		 * The agent id: the bound prop, else the route param.
		 *
		 * @return {string}
		 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
		 */
		agentId() {
			const params = (this.$route && this.$route.params) || {}
			return String(this.objectId || params.objectId || '')
		},
	},
}
</script>
