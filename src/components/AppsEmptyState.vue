<!--
  - SPDX-License-Identifier: EUPL-1.2
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  -
  - AppsEmptyState — fills CnIndexPage's `#empty` slot on the applications
  - index (manifest page.slots.empty). One empty state answers both readers:
  - someone without a role on any app is told to ask an owner for access
  - (openbuild-runtime 'Empty list when user has no roles'), and someone who
  - may build one gets the "Create from template" route to the gallery
  - (openbuild-template-catalogue 'Empty Application list surfaces the
  - gallery CTA').
  -->
<template>
	<NcEmptyContent
		class="bq-apps-empty"
		:name="
			t(
				'buildiq',
				'No applications available. Ask an owner to grant you access.',
			)
		"
		:description="t('buildiq', 'Or start your own app from a template.')">
		<template #icon>
			<ApplicationOutline :size="64" />
		</template>
		<template #action>
			<NcButton variant="primary" @click="openTemplates">
				{{ t('buildiq', 'Create from template') }}
			</NcButton>
		</template>
	</NcEmptyContent>
</template>

<script>
import { NcButton, NcEmptyContent } from '@nextcloud/vue'
import ApplicationOutline from 'vue-material-design-icons/ApplicationOutline.vue'

/**
 * The empty applications list: the access hint plus the template gallery CTA.
 */
export default {
	name: 'AppsEmptyState',
	components: { ApplicationOutline, NcButton, NcEmptyContent },
	methods: {
		/**
		 * Open the template gallery.
		 *
		 * @spec openspec/specs/openbuild-template-catalogue/spec.md#empty-application-list-surfaces-the-gallery-cta
		 */
		openTemplates() {
			this.$router.push({ name: 'Templates' })
		},
	},
}
</script>
