<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  The Forms tab of the old Templates gallery as its own page under Marketplace
  (ConductionNL/buildiq#2876): the form library with the template categories
  as its filter, the chosen category kept in ?category= so a link opens the
  same view.
-->
<template>
	<FormLibraryView
		data-testid="template-forms-page"
		:categoryOptions="categoryOptions"
		:category="category"
		@update:category="onCategory" />
</template>

<script>
import FormLibraryView from '../components/store/FormLibraryView.vue'

/** The template categories and their English labels, as the gallery had them. */
export const CATEGORY_LABELS = {
	'government-services': 'Government services',
	'internal-operations': 'Internal operations',
	'citizen-engagement': 'Citizen engagement',
	'field-work': 'Field work',
}

export default {
	name: 'TemplateFormsPage',

	components: { FormLibraryView },

	computed: {
		/**
		 * The category filter options.
		 *
		 * @return {Array<{id: string, label: string}>}
		 */
		categoryOptions() {
			return Object.keys(CATEGORY_LABELS).map((id) => ({
				id,
				label: t('buildiq', CATEGORY_LABELS[id]),
			}))
		},

		/**
		 * The category in the address, or null when none or an unknown one.
		 *
		 * @return {?string}
		 */
		category() {
			const value = this.$route?.query?.category
			return typeof value === 'string' && value in CATEGORY_LABELS
				? value
				: null
		},
	},

	methods: {
		/**
		 * Keep the chosen category in the address.
		 *
		 * @param {?string} category The category id, or null to clear it.
		 * @return {void}
		 */
		onCategory(category) {
			const query = { ...(this.$route?.query || {}) }
			if (category) {
				query.category = category
			} else {
				delete query.category
			}
			this.$router?.replace({ query })
		},
	},
}
</script>
