<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- @visual exclude thin wrapper that mounts a library component (the form library; the clone dialog), covered by the template-catalogue-ui e2e scenarios; no baseline of its own yet -->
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
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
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
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
		 * @return {?string}
		 */
		category() {
			const value = this.$route?.query?.category
			return typeof value === 'string' && Object.hasOwn(CATEGORY_LABELS, value)
				? value
				: null
		},
	},

	methods: {
		/**
		 * Keep the chosen category in the address. The library's select emits
		 * the picked option object, so read its id; anything unknown clears it.
		 *
		 * @param {{id: string}|string|null} category The picked option or id, or null to clear it.
		 *
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
		 * @return {void}
		 */
		onCategory(category) {
			const id = category && (category.id ?? category)
			const query = { ...(this.$route?.query || {}) }
			if (typeof id === 'string' && Object.hasOwn(CATEGORY_LABELS, id)) {
				query.category = id
			} else {
				delete query.category
			}
			this.$router?.replace({ query })
		},
	},
}
</script>
