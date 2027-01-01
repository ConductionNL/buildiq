<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - AgentFormDialogSlot: fills CnIndexPage's `#form-dialog` slot on the Agents
  - index (manifest `page.slots["form-dialog"]`). The shared form cannot hold
  - the tool whitelist's rules or the knowledge files, so the index opens
  - AgentEditDialog for create and edit and refreshes the list when it saves.
  -
  - @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
  -->
<template>
	<AgentEditDialog
		:open="show && applicationSlug !== ''"
		:agent="item"
		:applicationSlug="applicationSlug"
		@update:open="onOpenChange"
		@saved="onSaved" />
</template>

<script>
import { showInfo } from '@nextcloud/dialogs'
import AgentEditDialog from '../../dialogs/AgentEditDialog.vue'

export default {
	name: 'AgentFormDialogSlot',

	components: { AgentEditDialog },

	props: {
		/** Whether the index page wants the dialog open. */
		show: { type: Boolean, default: false },
		/** The agent being edited, or null when creating. */
		item: { type: Object, default: null },
		/** Closes the dialog on the index page. */
		close: { type: Function, default: () => {} },
		/** Re-reads the index list. */
		refresh: { type: Function, default: () => {} },
	},

	computed: {
		/**
		 * The application the agent belongs to: the edited agent's, else the list's filter.
		 *
		 * @return {string}
		 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
		 */
		applicationSlug() {
			if (this.item && this.item.applicationSlug) {
				return String(this.item.applicationSlug)
			}
			const query = (this.$route && this.$route.query) || {}
			return String(query.applicationSlug || '')
		},
	},

	watch: {
		/**
		 * Close the index dialog at once when a new agent has no application.
		 *
		 * @param {boolean} open Whether the index wants the dialog open.
		 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
		 */
		show(open) {
			if (open && this.applicationSlug === '') {
				showInfo(
					t(
						'buildiq',
						'Open the agents of an application to add an agent.',
					),
				)
				this.close()
			}
		},
	},

	methods: {
		/**
		 * Close the index dialog when the dialog closes itself.
		 *
		 * @param {boolean} open The dialog's new open state.
		 * @return {void}
		 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
		 */
		onOpenChange(open) {
			if (!open) {
				this.close()
			}
		},

		/**
		 * Re-read the list after a save, then close.
		 *
		 * @return {void}
		 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
		 */
		onSaved() {
			this.refresh()
			this.close()
		},
	},
}
</script>
