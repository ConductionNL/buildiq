<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- @visual exclude thin wrapper that mounts a library component (the form library; the clone dialog), covered by the template-catalogue-ui e2e scenarios; no baseline of its own yet -->
<!--
  The page a Templates store-section card leads to (ConductionNL/buildiq#2876):
  it opens the clone dialog for one template, from the section the card came
  from. Built-in templates clone locally, shared-catalogue templates install
  through the store endpoint and GitHub apps through the shop endpoint, all
  with the rights checks of those routes. Closing the dialog goes back to the
  Templates page. An organisation template also offers Edit details and
  Delete next to Cancel, to its owner and to admins (REQ-SAT-005).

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
			@close="onDialogClose"
			@submit="onCloneSubmit"
			@installed="onInstalledHere"
			@stale="backToTemplates">
			<template #extraActions>
				<TemplateCardManage
					v-if="templateRecord"
					:template="templateRecord"
					:categoryOptions="categoryOptions"
					@updated="templateRecord = $event"
					@deleted="backToTemplates" />
			</template>
		</CloneTemplateDialog>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import TemplateCardManage from '../components/store/TemplateCardManage.vue'
import CloneTemplateDialog from '../modals/CloneTemplateDialog.vue'
import cloneTemplateFlow from '../mixins/cloneTemplateFlow.js'
import { templateCategoryOptions } from '../services/templateManagement.js'

const OR_TEMPLATES = '/apps/openregister/api/objects/buildiq/application-template'

const SOURCES = ['builtin', 'catalogue', 'github']

/**
 * One query value as a string.
 *
 * @param {string|string[]|undefined} value The query value.
 * @return {string} The first value, or ''.
 */
function queryValue(value) {
	const first = Array.isArray(value) ? value[0] : value
	return first === undefined || first === null ? '' : String(first)
}

export default {
	name: 'TemplateUsePage',

	components: { CloneTemplateDialog, TemplateCardManage },

	mixins: [cloneTemplateFlow],

	data() {
		return {
			cloneOpen: true,
			installedDone: false,
			templateRecord: null,
			categoryOptions: templateCategoryOptions(),
		}
	},

	computed: {
		/**
		 * The section the card came from; an unknown one is treated as built-in.
		 *
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
		 * @return {string}
		 */
		source() {
			const source = queryValue(this.$route?.query?.source)
			return SOURCES.includes(source) ? source : 'builtin'
		},

		/**
		 * The template the dialog is for, from the route.
		 *
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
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
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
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

	created() {
		this.loadTemplateRecord()
	},

	methods: {
		/**
		 * Read the application-template record of a built-in card, so its
		 * owner or an admin can manage it from here. A failed read only
		 * leaves the manage actions out.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#management-actions-are-rights-gated
		 * @return {Promise<void>}
		 */
		async loadTemplateRecord() {
			const slug = this.cloneTarget.slug
			if (this.source !== 'builtin' || slug === '') {
				return
			}
			try {
				this.templateRecord = await this.fetchTemplateRecord(slug)
			} catch {
				this.templateRecord = null
			}
		},

		/**
		 * Read the application-template record with this slug.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#management-actions-are-rights-gated
		 * @param {string} slug The template slug.
		 * @return {Promise<object|null>} The record, or null when there is none.
		 */
		async fetchTemplateRecord(slug) {
			const { data } = await axios.get(generateUrl(OR_TEMPLATES), {
				params: { slug, _limit: 1 },
			})
			return (data?.results || []).find((item) => item?.slug === slug) || null
		},

		/**
		 * Remember that an install succeeded, then open the new app. The dialog
		 * emits `close` right after `installed`; that must not send the maker back.
		 *
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
		 * @param {object} created The created application payload.
		 * @return {void}
		 */
		onInstalledHere(created) {
			this.installedDone = true
			this.onInstalled(created)
		},

		/**
		 * The dialog closed: go back to Templates unless an install just opened the new app.
		 *
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
		 * @return {void}
		 */
		onDialogClose() {
			if (this.installedDone === true) {
				return
			}
			this.backToTemplates()
		},

		/**
		 * Close the dialog and go back to the Templates page.
		 *
		 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
		 * @return {void}
		 */
		backToTemplates() {
			this.cloneOpen = false
			this.$router?.push({ name: 'Templates' })
		},
	},
}
</script>
