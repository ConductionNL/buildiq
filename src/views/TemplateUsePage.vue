<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  The page a Templates store-section card leads to (ConductionNL/buildiq#2876):
  it opens the clone dialog for one template, from the section the card came
  from. Built-in templates clone locally, shared-catalogue templates install
  through the store endpoint and GitHub apps through the shop endpoint, all
  with the rights checks of those routes. Closing the dialog goes back to the
  Templates page.

  Route: /templates/:key/use?source=builtin|catalogue|github&title=&description=
  (GitHub also passes owner and repo).
-->
<template>
	<div class="template-use" data-testid="template-use-page">
		<CloneTemplateDialog
			ref="cloneDialog"
			:open="cloneOpen"
			:template="cloneTarget"
			:github="source === 'github'"
			:githubRepo="githubRepo"
			:remote="source === 'catalogue'"
			:remoteSlug="source === 'catalogue' ? cloneTarget.slug : ''"
			@close="backToTemplates"
			@submit="onCloneSubmit"
			@installed="onInstalled"
			@stale="backToTemplates" />
	</div>
</template>

<script>
import CloneTemplateDialog from '../modals/CloneTemplateDialog.vue'
import cloneTemplateFlow from '../mixins/cloneTemplateFlow.js'

const SOURCES = ['builtin', 'catalogue', 'github']

/**
 * One query value as a string.
 *
 * @param {string|string[]|undefined} value The query value.
 * @return {string} The first value, or ''.
 */
function queryValue(value) {
	if (Array.isArray(value)) {
		return value.length > 0 ? String(value[0] ?? '') : ''
	}
	return value === undefined || value === null ? '' : String(value)
}

export default {
	name: 'TemplateUsePage',

	components: { CloneTemplateDialog },

	mixins: [cloneTemplateFlow],

	data() {
		return { cloneOpen: true }
	},

	computed: {
		/**
		 * The section the card came from; an unknown one is treated as built-in.
		 *
		 * @return {string}
		 */
		source() {
			const source = queryValue(this.$route?.query?.source)
			return SOURCES.includes(source) ? source : 'builtin'
		},

		/**
		 * The template the dialog is for, from the route.
		 *
		 * @return {{slug: string, title: string, description: string}}
		 */
		cloneTarget() {
			const slug = queryValue(this.$route?.params?.key)
			const query = this.$route?.query || {}
			return {
				slug,
				title: queryValue(query.title) || slug,
				description: queryValue(query.description),
			}
		},

		/**
		 * The GitHub repository of a GitHub card, or null.
		 *
		 * @return {{owner: string, repo: string}|null}
		 */
		githubRepo() {
			if (this.source !== 'github') {
				return null
			}
			const query = this.$route?.query || {}
			return {
				owner: queryValue(query.owner),
				repo: queryValue(query.repo) || this.cloneTarget.slug,
			}
		},
	},

	methods: {
		/**
		 * Close the dialog and go back to the Templates page.
		 *
		 * @return {void}
		 */
		backToTemplates() {
			this.cloneOpen = false
			this.$router?.push({ name: 'Templates' })
		},
	},
}
</script>
