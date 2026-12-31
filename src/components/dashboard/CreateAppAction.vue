<!--
  - SPDX-License-Identifier: EUPL-1.2
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  -
  - CreateAppAction — the "Create app" action of the Dashboard page
  - (`actionsComponent: "CreateAppAction"`). Opens the creation wizard and, when
  - it finishes, opens the new app's detail page (or stays on the dashboard when
  - the wizard made a hybrid app, which has no application uuid).
  -
  - spec: openspec/specs/unified-app-model/spec.md
  -->
<template>
	<div class="ob-create-app-action">
		<NcButton variant="primary" @click="showWizard = true">
			{{ t('buildiq', 'Create app') }}
		</NcButton>

		<CreateApplicationWizard
			v-if="showWizard"
			v-model:show="showWizard"
			@created="onCreated" />
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { defineAsyncComponent } from 'vue'

// The wizard (and the icon catalogues it builds) loads the first time it opens.
const CreateApplicationWizard = defineAsyncComponent(
	() => import('../../dialogs/CreateApplicationWizard.vue'),
)

export default {
	name: 'CreateAppAction',

	components: { NcButton, CreateApplicationWizard },

	data() {
		return { showWizard: false }
	},

	methods: {
		/**
		 * After the wizard creates an app, open it.
		 *
		 * @spec openspec/specs/unified-app-model/spec.md
		 *
		 * @param {string} applicationUuid The new application UUID (empty for hybrid).
		 *
		 * @return {void}
		 */
		onCreated(applicationUuid) {
			this.showWizard = false
			if (this.$router && applicationUuid) {
				this.$router
					.push({
						name: 'VirtualAppDetail',
						params: { objectId: applicationUuid },
					})
					.catch(() => {})
			}
		},
	},
}
</script>
