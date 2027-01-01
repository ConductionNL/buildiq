// SPDX-License-Identifier: EUPL-1.2

/**
 * The agent a detail-page widget belongs to: the bound `objectId` prop, else the
 * route's `objectId` param.
 *
 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
 */
export default {
	props: {
		/** The agent's object id, bound by the detail page from the route. */
		objectId: { type: String, default: '' },
	},

	computed: {
		/**
		 * The agent id the widget works on.
		 *
		 * @return {string}
		 */
		agentId() {
			const params = (this.$route && this.$route.params) || {}
			return String(this.objectId || params.objectId || '')
		},
	},
}
