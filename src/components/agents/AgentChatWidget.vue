<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - AgentChatWidget: the per-agent chat on the agent detail page. It reads the
  - agent named by the route and mounts CopilotPanel scoped to its id,
  - instructions and enabled tools.
  -
  - @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
  -->
<template>
	<div class="agent-chat-widget" data-testid="agent-chat-widget">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcNoteCard v-else-if="errorMessage" type="error">
			{{ errorMessage }}
		</NcNoteCard>
		<CopilotPanel
			v-else-if="agent"
			:key="agent.id"
			:appSlug="agent.applicationSlug"
			:agentId="agent.id"
			:name="agent.name"
			:instructions="agent.instructions"
			:enabledTools="agent.enabledTools || []" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import CopilotPanel from '../copilot/CopilotPanel.vue'

export default {
	name: 'AgentChatWidget',

	components: { NcLoadingIcon, NcNoteCard, CopilotPanel },

	data() {
		return { loading: true, agent: null, errorMessage: '' }
	},

	computed: {
		/** The agent id the detail route names. */
		agentId() {
			return String(
				(this.$route && this.$route.params && this.$route.params.objectId)
					|| '',
			)
		},
	},

	watch: {
		agentId: 'load',
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * Read the agent through OpenRegister, which applies the reader's rights.
		 *
		 * @return {Promise<void>}
		 */
		async load() {
			this.loading = true
			this.errorMessage = ''
			this.agent = null
			try {
				const url = generateUrl(
					`/apps/openregister/api/objects/buildiq/buildAgent/${this.agentId}`,
				)
				const { data } = await axios.get(url)
				this.agent = {
					...data,
					id: data.id || data['@self']?.id || this.agentId,
				}
			} catch {
				this.errorMessage = t('buildiq', 'The agent could not be loaded.')
			} finally {
				this.loading = false
			}
		},
	},
}
</script>
