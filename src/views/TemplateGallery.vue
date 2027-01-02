<!-- SPDX-License-Identifier: EUPL-1.2 -->
<template>
	<div class="template-gallery">
		<header class="template-gallery__header">
			<h1>{{ t('buildiq', 'App store') }}</h1>
			<p class="template-gallery__subtitle">
				{{
					t(
						'buildiq',
						'Start from a template that ships with Buildiq, or install an app published to GitHub. Either way you get your own copy of the app to change.',
					)
				}}
			</p>
		</header>

		<!-- component-blocks REQ-OBTC-003: top-level Templates/Blocks toggle. -->
		<div class="template-gallery__view-toggle" role="tablist">
			<button
				type="button"
				role="tab"
				:aria-selected="viewMode === 'templates'"
				class="template-gallery__view-btn"
				:class="[
					{
						'template-gallery__view-btn--active':
							viewMode === 'templates',
					},
				]"
				@click="viewMode = 'templates'">
				{{ t('buildiq', 'Templates') }}
			</button>
			<button
				type="button"
				role="tab"
				:aria-selected="viewMode === 'blocks'"
				class="template-gallery__view-btn"
				:class="[
					{ 'template-gallery__view-btn--active': viewMode === 'blocks' },
				]"
				@click="onSelectBlocksTab">
				{{ t('buildiq', 'Blocks') }}
			</button>
			<!-- REQ-BQGL-003: the form library beside templates and blocks. -->
			<button
				type="button"
				role="tab"
				data-testid="forms-tab"
				:aria-selected="viewMode === 'forms'"
				class="template-gallery__view-btn"
				:class="[
					{ 'template-gallery__view-btn--active': viewMode === 'forms' },
				]"
				@click="viewMode = 'forms'">
				{{ t('buildiq', 'Forms') }}
			</button>
		</div>

		<template v-if="viewMode === 'templates'">
			<!-- REQ-BQGL-001: one category filter for the built-in, organisation
			     and GitHub templates, kept in ?category= so a link opens the
			     same view. -->
			<div class="template-gallery__filters">
				<NcSelect
					data-testid="template-category-filter"
					:modelValue="selectedTemplateCategory"
					:inputLabel="t('buildiq', 'Filter by category')"
					:options="templateCategoryOptions"
					:clearable="true"
					:placeholder="t('buildiq', 'All categories')"
					@update:modelValue="onTemplateCategory" />
			</div>

			<!-- Built-in templates: the application-template records of the
			     buildiq register (seeded ones first, then organisation ones). -->
			<section
				class="template-gallery__section"
				data-testid="builtin-templates"
				aria-labelledby="builtin-templates-heading">
				<h2
					id="builtin-templates-heading"
					class="template-gallery__section-title">
					{{ t('buildiq', 'Built-in templates') }}
				</h2>

				<!-- REQ-BQRS-005: an admin without a shared catalogue is pointed
				     to the setup step that connects one. -->
				<NcNoteCard
					v-if="showCatalogueSetupNote"
					type="info"
					class="template-gallery__github-hint"
					data-testid="catalogue-setup-note">
					<p>
						{{
							t(
								'buildiq',
								'Connect a shared template catalogue in the Buildiq setup.',
							)
						}}
					</p>
					<NcButton
						variant="secondary"
						data-testid="catalogue-setup-open"
						@click="openCatalogueSetup">
						{{ t('buildiq', 'Open the setup') }}
					</NcButton>
				</NcNoteCard>

				<NcNoteCard
					v-if="templatesError"
					type="warning"
					class="template-gallery__github-hint">
					{{
						t(
							'buildiq',
							'The built-in templates could not be loaded. Reload the page to try again.',
						)
					}}
				</NcNoteCard>

				<div v-else-if="templatesLoading" class="template-gallery__loading">
					<NcLoadingIcon :size="32" />
					<span>{{ t('buildiq', 'Loading templates…') }}</span>
				</div>

				<NcEmptyContent
					v-else-if="sortedTemplates.length === 0"
					:name="t('buildiq', 'No built-in templates yet')"
					:description="
						t(
							'buildiq',
							'An admin can install the starter templates from the Buildiq admin settings.',
						)
					" />

				<NcEmptyContent
					v-else-if="templateGroups.length === 0"
					:name="t('buildiq', 'No templates in this category')" />

				<template v-else>
					<section
						v-for="group in templateGroups"
						:key="group.id"
						class="template-gallery__category"
						data-testid="template-category-group"
						:aria-labelledby="'template-category-' + group.id">
						<h3
							:id="'template-category-' + group.id"
							class="template-gallery__category-title">
							{{ group.label }}
						</h3>
						<ul class="template-gallery__grid">
							<li
								v-for="tpl in group.templates"
								:key="tpl.slug || tpl.id"
								class="template-card"
								data-testid="builtin-template-card">
								<div class="template-card__body">
									<h4 class="template-card__title">
										{{ tpl.title || tpl.slug }}
									</h4>
									<span
										v-if="tpl.isSeeded === false"
										class="template-card__badge">
										{{ t('buildiq', 'Organisation template') }}
									</span>
									<span
										v-if="tpl.category"
										class="template-card__category"
										>{{ categoryLabel(tpl.category) }}</span
									>
									<p
										v-if="tpl.useCase"
										class="template-card__usecase">
										{{ tpl.useCase }}
									</p>
									<p class="template-card__description">
										{{ tpl.description || '' }}
									</p>
								</div>
								<div class="template-card__actions">
									<NcButton
										variant="primary"
										@click="openClone(tpl)">
										{{ t('buildiq', 'Use this template') }}
									</NcButton>
									<TemplateCardManage
										:template="tpl"
										:categoryOptions="templateCategoryOptions"
										@updated="onTemplateUpdated"
										@deleted="onTemplateDeleted" />
								</div>
							</li>
						</ul>
					</section>
				</template>
			</section>

			<!-- The remote catalogue an administrator configured, between the
			     built-in templates and GitHub (reuse-remote-store-section). -->
			<SharedCatalogueSection
				ref="sharedCatalogue"
				:category="templateCategory || ''"
				:categoryLabel="categoryLabel"
				@configured="catalogueConfigured = $event"
				@install="openStoreInstall" />

			<h2 class="template-gallery__section-title">
				{{ t('buildiq', 'Apps on GitHub') }}
			</h2>

			<!-- GitHub store: server-backed search against topic:openbuild-app. -->
			<div class="template-gallery__filters">
				<NcTextField
					:modelValue="githubQuery"
					:label="t('buildiq', 'Search GitHub')"
					:placeholder="
						t(
							'buildiq',
							'Search apps published to GitHub (topic: openbuild-app)',
						)
					"
					@update:modelValue="onGithubQuery" />
			</div>

			<NcNoteCard
				v-if="githubUnavailable"
				type="warning"
				class="template-gallery__github-hint">
				{{
					githubRateLimited
						? t(
								'buildiq',
								'GitHub is rate-limiting anonymous browsing right now. Try again shortly.',
							)
						: t(
								'buildiq',
								'GitHub could not be reached right now. Try again shortly.',
							)
				}}
				<span v-if="githubRateLimited && !hasGithubCredential">
					{{
						t(
							'buildiq',
							'Add a GitHub credential in your OpenRegister credentials settings to raise the rate limit and browse private repositories.',
						)
					}}
				</span>
			</NcNoteCard>

			<div v-if="githubLoading" class="template-gallery__loading">
				<NcLoadingIcon :size="32" />
				<span>{{ t('buildiq', 'Searching GitHub…') }}</span>
			</div>

			<div
				v-else-if="visibleGithubCards.length === 0 && githubSearched"
				class="template-gallery__empty">
				<NcEmptyContent
					:name="t('buildiq', 'No GitHub apps match your search')" />
			</div>

			<ul
				v-else
				class="template-gallery__grid"
				data-walkthrough-id="templates-grid">
				<li
					v-for="card in visibleGithubCards"
					:key="card.owner + '/' + card.repo"
					class="template-card"
					data-testid="github-card">
					<div class="template-card__body">
						<h3 class="template-card__title">
							{{ card.name || card.slug || card.repo }}
						</h3>
						<span
							v-if="card.unparseable || !card.installable"
							class="template-card__badge template-card__badge--warn">
							{{ t('buildiq', 'Unreadable app descriptor') }}
						</span>
						<span v-if="card.category" class="template-card__category">{{
							categoryLabel(card.category)
						}}</span>
						<p class="template-card__description">
							{{ card.description || '' }}
						</p>
						<div class="template-card__github-meta">
							<span class="template-card__chip"
								>{{ card.owner }}/{{ card.repo }}</span
							>
							<span v-if="card.appType" class="template-card__chip">{{
								card.appType
							}}</span>
							<span v-if="card.version" class="template-card__chip"
								>v{{ card.version }}</span
							>
							<span v-if="card.stars" class="template-card__chip"
								>★ {{ card.stars }}</span
							>
						</div>
						<div
							v-if="card.credentials && card.credentials.length"
							class="template-card__github-meta">
							<span
								v-for="cred in card.credentials"
								:key="cred"
								class="template-card__chip template-card__chip--muted">
								{{
									t('buildiq', 'Needs credential: {name}', {
										name: cred,
									})
								}}
							</span>
						</div>
					</div>
					<div class="template-card__actions">
						<NcButton
							v-if="card.installable && !card.unparseable"
							variant="primary"
							@click="openGithubInstall(card)">
							{{ t('buildiq', 'Install') }}
						</NcButton>
						<span v-else class="template-card__disabled-hint">
							{{
								t(
									'buildiq',
									'This repository has no readable Buildiq descriptor and cannot be installed.',
								)
							}}
						</span>
					</div>
				</li>
			</ul>
		</template>

		<!-- component-blocks: "Blocks" filter — browse-only, no clone action
		     (blocks insert via the page designer's block library, per
		     REQ "Blocks filter shows blocks without the clone action"). -->
		<FormLibraryView
			v-else-if="viewMode === 'forms'"
			:categoryOptions="templateCategoryOptions"
			:category="templateCategory"
			@update:category="onTemplateCategory" />

		<template v-else>
			<div class="template-gallery__filters">
				<NcSelect
					v-model="blockCategoryFilter"
					:inputLabel="t('buildiq', 'Filter by category')"
					:options="blockCategoryOptions"
					:clearable="true"
					:placeholder="t('buildiq', 'All categories')" />
			</div>

			<div v-if="blocksLoading" class="template-gallery__loading">
				<NcLoadingIcon :size="32" />
			</div>

			<div
				v-else-if="filteredBlocks.length === 0"
				class="template-gallery__empty">
				<NcEmptyContent
					:name="t('buildiq', 'No blocks yet')"
					:description="
						t(
							'buildiq',
							'Save a widget or section from a page designer to build your first block.',
						)
					" />
			</div>

			<ul v-else class="template-gallery__grid">
				<li
					v-for="block in filteredBlocks"
					:key="block.slug"
					class="template-card">
					<div class="template-card__body">
						<h3 class="template-card__title">
							{{ block.name }}
						</h3>
						<span
							v-if="block.category"
							class="template-card__category"
							>{{ block.category }}</span
						>
						<p class="template-card__description">
							{{ block.description }}
						</p>
					</div>
				</li>
			</ul>
		</template>

		<CloneTemplateDialog
			ref="cloneDialog"
			:open="cloneOpen"
			:template="cloneTarget"
			:github="cloneMode === 'github'"
			:githubRepo="cloneGithubRepo"
			:remote="cloneMode === 'store'"
			:remoteSlug="cloneMode === 'store' ? cloneTarget?.slug || '' : ''"
			@close="cloneOpen = false"
			@submit="onCloneSubmit"
			@installed="onInstalled"
			@stale="onStaleStoreTemplate" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showWarning } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
import FormLibraryView from '../components/store/FormLibraryView.vue'
import SharedCatalogueSection from '../components/store/SharedCatalogueSection.vue'
import TemplateCardManage from '../components/store/TemplateCardManage.vue'
import CloneTemplateDialog from '../modals/CloneTemplateDialog.vue'
import {
	blocksInCategory,
	categoryOptionsOf,
	fetchComponentBlocks,
} from '../services/blockCatalogue.js'
import { templateRecordId } from '../services/templateManagement.js'

const OR_TEMPLATES = '/apps/openregister/api/objects/buildiq/application-template'

const CATEGORY_LABELS = {
	'government-services': 'Government services',
	'internal-operations': 'Internal operations',
	'citizen-engagement': 'Citizen engagement',
	'field-work': 'Field work',
}

// The group of templates and cards without one of the four categories.
const OTHER_CATEGORY = 'other'

/**
 * The category a template or GitHub card is grouped under.
 *
 * @param {object} item A template or a GitHub card.
 * @return {string} One of the four category ids, or OTHER_CATEGORY.
 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
 */
function categoryOf(item) {
	const category = item && item.category
	return Object.hasOwn(CATEGORY_LABELS, category) ? category : OTHER_CATEGORY
}

export default {
	name: 'TemplateGallery',
	components: {
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		NcTextField,
		CloneTemplateDialog,
		FormLibraryView,
		SharedCatalogueSection,
		TemplateCardManage,
	},

	data() {
		return {
			cloneOpen: false,
			cloneTarget: null,
			cloneGithubRepo: null,
			// 'local' for a built-in template, 'github' for a GitHub app,
			// 'store' for a template of the shared catalogue.
			cloneMode: 'github',
			// Built-in templates (application-template records).
			templates: [],
			templatesLoading: false,
			templatesError: false,
			// GitHub store.
			githubQuery: '',
			githubCards: [],
			githubLoading: false,
			githubSearched: false,
			githubOutcome: '',
			githubRateLimited: false,
			githubBrokerAvailable: false,
			githubCredentialId: null,
			hasGithubCredential: false,
			githubDebounce: null,
			// component-blocks REQ-OBTC-003: Templates/Blocks toggle + block list.
			viewMode: 'templates',
			blocks: [],
			blocksLoading: false,
			blocksLoaded: false,
			blockCategoryFilter: null,
			// REQ-BQGL-001: the picked template category id, or null for all.
			templateCategory: null,
			// REQ-BQRS-005: whether the shared catalogue is configured; null until it answers.
			catalogueConfigured: null,
		}
	},

	computed: {
		/**
		 * Whether to point an admin to the setup step that connects a shared
		 * catalogue: the catalogue answered `not_configured` and the user is a
		 * Nextcloud admin. The setup itself is admin-only on the server.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-admins-without-a-catalogue-are-pointed-to-the-setup-req-bqrs-005
		 */
		showCatalogueSetupNote() {
			if (this.catalogueConfigured !== false) {
				return false
			}
			return (
				typeof window.OC?.isUserAdmin === 'function'
				&& window.OC.isUserAdmin() === true
			)
		},

		/**
		 * The template categories the filter offers: the closed enum of
		 * ApplicationTemplate.category, in its own order.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
		 */
		templateCategoryOptions() {
			return Object.keys(CATEGORY_LABELS).map((id) => ({
				id,
				label: this.categoryLabel(id),
			}))
		},

		/**
		 * The filter's current option, or null when every category shows.
		 *
		 * @return {{id: string, label: string}|null}
		 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
		 */
		selectedTemplateCategory() {
			return (
				this.templateCategoryOptions.find(
					(option) => option.id === this.templateCategory,
				) || null
			)
		},

		/**
		 * The built-in and organisation templates under a heading per
		 * category, in the enum's order, with templates without a known
		 * category last under "Other". Inside a group the seeded templates
		 * come first. Narrowed to the picked category.
		 *
		 * @return {Array<{id: string, label: string, templates: Array<object>}>}
		 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
		 */
		templateGroups() {
			const ids = [...Object.keys(CATEGORY_LABELS), OTHER_CATEGORY]
			return ids
				.filter(
					(id) => !this.templateCategory || id === this.templateCategory,
				)
				.map((id) => ({
					id,
					label:
						id === OTHER_CATEGORY
							? t('buildiq', 'Other')
							: this.categoryLabel(id),
					templates: this.sortedTemplates.filter(
						(tpl) => categoryOf(tpl) === id,
					),
				}))
				.filter((group) => group.templates.length > 0)
		},

		/**
		 * The GitHub cards after the category filter, by the category
		 * their descriptor carries.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
		 */
		visibleGithubCards() {
			if (!this.templateCategory) {
				return this.githubCards
			}
			return this.githubCards.filter(
				(card) => categoryOf(card) === this.templateCategory,
			)
		},

		/**
		 * The built-in templates in display order: seeded ones first, then
		 * organisation templates, each group in the order the register
		 * returned them.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		sortedTemplates() {
			const list = this.templates.filter((tpl) => tpl && (tpl.slug || tpl.id))
			return [
				...list.filter((tpl) => tpl.isSeeded !== false),
				...list.filter((tpl) => tpl.isSeeded === false),
			]
		},

		/**
		 * Whether GitHub browsing is currently degraded (rate-limited or
		 * unreachable) — drives the non-blocking hint.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		githubUnavailable() {
			return (
				this.githubRateLimited
				|| (this.githubOutcome !== '' && this.githubOutcome !== 'ok')
			)
		},

		/**
		 * Distinct categories present across the loaded blocks, for the filter.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/specs/openbuild-template-catalogue/spec.md
		 */
		blockCategoryOptions() {
			return categoryOptionsOf(this.blocks)
		},

		/**
		 * The visible blocks after the category filter is applied.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/openbuild-template-catalogue/spec.md
		 */
		filteredBlocks() {
			return blocksInCategory(this.blocks, this.blockCategoryFilter)
		},
	},

	/**
	 * Open on the category a shared link names.
	 *
	 * @return {void}
	 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
	 */
	created() {
		// REQ-BQGL-001: a shared link opens on the category it names.
		const fromLink = this.$route?.query?.category
		this.templateCategory = Object.hasOwn(CATEGORY_LABELS, fromLink)
			? fromLink
			: null
	},

	/**
	 * Load the built-in templates, run the initial GitHub search and detect a
	 * GitHub credential.
	 *
	 * @return {void}
	 * @spec openspec/specs/template-catalogue-ui/spec.md
	 */
	mounted() {
		// The store is GitHub-only: run the initial (empty-query) search so the
		// topic:openbuild-app repositories appear, and feature-detect a github
		// credential for the raised rate limit + private repos.
		this.fetchTemplates()
		this.searchGithub()
		this.fetchGithubCredentials()
	},

	methods: {
		/**
		 * Open the setup wizard at its `store` step: the app root opens it for
		 * `?setup=<stepId>` (nextcloud-vue setup-wizard-opens-at-a-step).
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-admins-without-a-catalogue-are-pointed-to-the-setup-req-bqrs-005
		 */
		openCatalogueSetup() {
			const query = { ...(this.$route?.query || {}), setup: 'store' }
			this.$router?.push({ query })?.catch?.(() => {})
		},

		/**
		 * Apply a category picked in the filter and keep it in ?category=,
		 * leaving the rest of the query as it was.
		 *
		 * @param {{id: string}|string|null} option The picked option, or null when cleared.
		 * @return {void}
		 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/template-catalogue-ui/spec.md#requirement-templates-can-be-filtered-and-browsed-by-category-req-bqgl-001
		 */
		onTemplateCategory(option) {
			const id = option && (option.id ?? option)
			this.templateCategory = Object.hasOwn(CATEGORY_LABELS, id) ? id : null
			if (!this.$router || typeof this.$router.replace !== 'function') {
				return
			}
			const query = { ...(this.$route?.query || {}) }
			if (this.templateCategory) {
				query.category = this.templateCategory
			} else {
				delete query.category
			}
			const done = this.$router.replace({ query })
			if (done && typeof done.catch === 'function') {
				// Replacing with the same query is not an error worth showing.
				done.catch(() => {})
			}
		},

		/**
		 * Load the built-in templates from the buildiq register.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		async fetchTemplates() {
			this.templatesLoading = true
			this.templatesError = false
			try {
				const { data } = await axios.get(generateUrl(OR_TEMPLATES), {
					params: { _limit: 200 },
				})
				this.templates = Array.isArray(data?.results)
					? data.results
					: Array.isArray(data)
						? data
						: []
			} catch {
				this.templates = []
				this.templatesError = true
			} finally {
				this.templatesLoading = false
			}
		},

		/**
		 * Put an edited organisation template back in the list.
		 *
		 * @param {object} record The template after the edit.
		 * @return {void}
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 */
		onTemplateUpdated(record) {
			const id = templateRecordId(record)
			this.templates = this.templates.map((tpl) =>
				templateRecordId(tpl) === id ? record : tpl,
			)
		},

		/**
		 * Take a deleted organisation template out of the list.
		 *
		 * @param {string} id The deleted record's id.
		 * @return {void}
		 * @spec openspec/specs/save-as-template/spec.md#scenario-delete-leaves-clones-and-the-source-app-intact
		 */
		onTemplateDeleted(id) {
			this.templates = this.templates.filter(
				(tpl) => templateRecordId(tpl) !== id,
			)
		},

		/**
		 * Open the clone dialog for a built-in template.
		 *
		 * @param {object} template The template record.
		 * @return {void}
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		openClone(template) {
			this.cloneMode = 'local'
			this.cloneGithubRepo = null
			this.cloneTarget = template
			this.cloneOpen = true
		},

		/**
		 * Create a draft app from the built-in template the dialog was opened
		 * for, then open the new app. A failure stays in the dialog.
		 *
		 * @param {{name: string, slug: string, description?: string}} payload The dialog input.
		 * @return {Promise<void>}
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		async onCloneSubmit(payload) {
			const templateSlug = this.cloneTarget?.slug
			if (!templateSlug) {
				return
			}
			try {
				const url = generateUrl(
					'/apps/buildiq/api/applications/from-template/{templateSlug}',
					{ templateSlug },
				)
				const { data } = await axios.post(url, payload)
				this.cloneOpen = false
				this.showInstallWarnings(data)
				this.redirectAfterClone(data)
			} catch (e) {
				this.$refs.cloneDialog?.setError(this.cloneErrorMessage(e))
			}
		},

		/**
		 * A sentence for a failed create-from-template request. The endpoint
		 * answers codes (`slug_collision` carries only the slug as detail), so
		 * the known ones get their own text.
		 *
		 * @param {object} e The axios error.
		 * @return {string} The message to show in the dialog.
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		cloneErrorMessage(e) {
			const data = e?.response?.data || {}
			if (data.error === 'slug_collision') {
				return t(
					'buildiq',
					'An app with the slug {slug} already exists. Choose another slug.',
					{ slug: data.detail || '' },
				)
			}
			if (data.error === 'forbidden' || e?.response?.status === 403) {
				return t(
					'buildiq',
					'Only administrators can create an app from a template.',
				)
			}
			return (
				data.detail
				|| data.error
				|| t('buildiq', 'The app could not be created.')
			)
		},

		/**
		 * Debounced handler for the GitHub search box.
		 *
		 * @param {string} value The new query.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		onGithubQuery(value) {
			this.githubQuery = value
			if (this.githubDebounce) {
				clearTimeout(this.githubDebounce)
			}
			this.githubDebounce = setTimeout(() => {
				this.searchGithub()
			}, 350)
		},

		/**
		 * Call the GitHub shop search endpoint and render the result cards.
		 * Passes the user's advisory github credential id (when present) so
		 * private repos + the raised rate limit apply; anonymous otherwise.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		async searchGithub() {
			this.githubLoading = true
			try {
				const url = generateUrl('/apps/buildiq/api/shop/github/search')
				const params = { q: this.githubQuery.trim() }
				if (this.githubCredentialId) {
					params.credentialId = this.githubCredentialId
				}
				const { data } = await axios.get(url, { params })
				this.githubCards = Array.isArray(data?.cards) ? data.cards : []
				this.githubOutcome = data?.outcome || 'ok'
				this.githubRateLimited = !!data?.rateLimited
				this.githubBrokerAvailable = !!data?.brokerCredentialAvailable
			} catch (e) {
				this.githubCards = []
				this.githubOutcome = 'github_unreachable'
				this.githubRateLimited = false
			} finally {
				this.githubSearched = true
				this.githubLoading = false
			}
		},

		/**
		 * Feature-detect an allowed github credential via OpenRegister's
		 * credentials API (advisory only — the server-side broker is the
		 * authoritative gate). Populates the search credential id + the
		 * add-a-credential pointer.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		async fetchGithubCredentials() {
			try {
				const { data } = await axios.get(
					generateUrl('/apps/openregister/api/credentials'),
				)
				const list = Array.isArray(data)
					? data
					: Array.isArray(data?.results)
						? data.results
						: []
				const github = list.filter((c) => c && c.provider === 'github')
				this.hasGithubCredential = github.length > 0
				this.githubCredentialId = github.length ? github[0].id || null : null
			} catch (e) {
				this.hasGithubCredential = false
				this.githubCredentialId = null
			}
		},

		/**
		 * Open the clone dialog to install a GitHub app, seeded with the card.
		 *
		 * @param {object} card The GitHub result card.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		openGithubInstall(card) {
			this.cloneMode = 'github'
			this.cloneTarget = {
				title: card.name || card.slug || card.repo,
				slug: card.slug || card.repo,
				description: card.description,
			}
			this.cloneGithubRepo = { owner: card.owner, repo: card.repo }
			this.cloneOpen = true
		},

		/**
		 * Open the clone dialog to install a shared-catalogue template, in store mode.
		 *
		 * @param {object} card The catalogue card.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-a-maker-installs-a-catalogue-template-req-bqrs-004
		 */
		openStoreInstall(card) {
			this.cloneMode = 'store'
			this.cloneGithubRepo = null
			this.cloneTarget = {
				title: card.title || card.slug,
				slug: card.slug,
				description: card.description,
			}
			this.cloneOpen = true
		},

		/**
		 * A template that left the catalogue: read the section again.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-a-maker-installs-a-catalogue-template-req-bqrs-004
		 */
		onStaleStoreTemplate() {
			this.$refs.sharedCatalogue?.reload()
		},

		/**
		 * Redirect to the new application after a GitHub install (the dialog owns
		 * the POST and emits `installed`).
		 *
		 * @param {object} created The created application payload.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		onInstalled(created) {
			this.cloneOpen = false
			// The install still succeeds (best-effort, no atomicity — see
			// app-channel-application), but a warning (e.g. a credential
			// missing the scope the skills channel's hermiq delegation
			// needs) must not silently vanish just because this handler
			// redirects immediately afterwards.
			this.showInstallWarnings(created)
			this.redirectAfterClone(created)
		},

		/**
		 * Toast any top-level `warnings` the install response carries.
		 *
		 * @param {{warnings?: Array<{message: string}>}} created The install response.
		 * @return {void}
		 * @spec openspec/specs/app-channel-application/spec.md
		 */
		showInstallWarnings(created) {
			const warnings = Array.isArray(created?.warnings) ? created.warnings : []
			warnings.forEach((warning) => {
				showWarning(warning.message)
			})
		},

		/**
		 * Human-readable label for a template/app category.
		 *
		 * @param {string} category The category key.
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-template-catalogue-ui/tasks.md#task-1
		 */
		categoryLabel(category) {
			return t('buildiq', CATEGORY_LABELS[category] || category || '')
		},

		/**
		 * Observed behaviour of `redirectAfterClone` (retrofit annotation).
		 *
		 * @param {{slug: string}} created - The Application just cloned/installed from
		 *   a template, as returned by the clone endpoint. Only its `slug` is used, to
		 *   build the route params; a payload without one (a backend that answered 200
		 *   with no body) leaves the user on the gallery rather than navigating
		 *   nowhere.
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-template-catalogue-ui/tasks.md#task-1
		 */
		redirectAfterClone(created) {
			const slug = created?.slug
			if (!slug) {
				return
			}
			// Feature-detect chain #5 page editor; fall back to the manifest-driven
			// virtual-app manager, then the dashboard. Routes are registered from
			// the manifest with `name = page.id` (see main.js#routesFromManifest),
			// so probe by name against the registered route table first —
			// $router.resolve() on an unknown name emits a vue-router warning.
			if (this.hasRoute('PageEditor')) {
				this.$router.push({ name: 'PageEditor', params: { slug } })
				return
			}
			if (this.hasRoute('VirtualApps')) {
				this.$router.push({ name: 'VirtualApps', params: { slug } })
				return
			}
			this.$router.push({ name: 'Dashboard' })
		},

		/**
		 * Whether a named route is registered on the router. Routes are built
		 * from the manifest (flat, `name = page.id`), so a shallow scan of
		 * `$router.options.routes` is sufficient and avoids the vue-router
		 * warning that `$router.resolve()` logs for unknown route names.
		 *
		 * @param {string} name The route name to check.
		 * @return {boolean} True when a route with that name is registered.
		 */
		hasRoute(name) {
			const routes = this.$router?.options?.routes || []
			return routes.some((route) => route.name === name)
		},

		/**
		 * Switch to the "Blocks" filter, lazily fetching the block list the
		 * first time it is opened.
		 *
		 * @return {void}
		 * @spec openspec/specs/openbuild-template-catalogue/spec.md
		 */
		onSelectBlocksTab() {
			this.viewMode = 'blocks'
			if (!this.blocksLoaded) {
				this.fetchBlocks()
			}
		},

		/**
		 * Fetch every `ComponentBlock` visible to the caller (org-scoped, same
		 * OR REST listing the page designer's block-library panel uses).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/openbuild-template-catalogue/spec.md
		 */
		async fetchBlocks() {
			this.blocksLoading = true
			try {
				this.blocks = await fetchComponentBlocks()
			} catch (e) {
				this.blocks = []
			} finally {
				this.blocksLoading = false
				this.blocksLoaded = true
			}
		},
	},
}
</script>

<style scoped>
.template-gallery {
	padding: 24px;
	display: flex;
	flex-direction: column;
	gap: 20px;
	color: var(--color-main-text);
}

.template-gallery__header {
	/* Clear the Nextcloud navigation toggle, which is absolutely positioned at
	   the left edge of .app-content and sat on top of the first letter of the
	   title. Same 56px the library's page headers reserve
	   (.cn-dashboard-page__header). Only the HEADER shifts: the cards below
	   keep the full width. */
	padding-inline-start: 56px;
}

.template-gallery__header h1 {
	margin: 0 0 4px 0;
}

.template-gallery__subtitle {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.template-gallery__filters {
	display: flex;
	gap: 16px;
	flex-wrap: wrap;
}

.template-gallery__view-toggle {
	display: flex;
	gap: 4px;
	border-bottom: 1px solid var(--color-border);
}

.template-gallery__view-btn {
	padding: 8px 16px;
	border: none;
	background: transparent;
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	border-bottom: 2px solid transparent;
}

.template-gallery__view-btn--active {
	color: var(--color-main-text);
	border-bottom-color: var(--color-primary-element);
	font-weight: 600;
}

.template-gallery__section {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.template-gallery__section-title {
	margin: 0;
	font-size: 1.2rem;
}

.template-gallery__category-title {
	margin: 12px 0 8px;
	font-size: 1rem;
}

.template-card__usecase {
	margin: 0;
	font-weight: 600;
}

.template-gallery__github-hint {
	margin: 0;
}

.template-card__badge--warn {
	background: var(--color-warning, #d99000);
	color: var(--color-primary-element-text, #fff);
}

.template-card__github-meta {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin-top: 4px;
}

.template-card__chip {
	font-size: 0.75rem;
	padding: 2px 8px;
	border-radius: 12px;
	background: var(--color-background-dark);
	color: var(--color-main-text);
}

.template-card__chip--muted {
	color: var(--color-text-maxcontrast);
}

.template-card__disabled-hint {
	font-size: 0.8rem;
	color: var(--color-text-maxcontrast);
}

.template-gallery__loading {
	display: flex;
	gap: 12px;
	align-items: center;
	padding: 24px;
	color: var(--color-text-maxcontrast);
}

.template-gallery__empty {
	padding: 32px;
}

.template-gallery__grid {
	list-style: none;
	padding: 0;
	margin: 0;
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
	gap: 20px;
}

.template-card {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	display: flex;
	flex-direction: column;
	overflow: hidden;
}

.template-card__body {
	padding: 16px;
	display: flex;
	flex-direction: column;
	gap: 6px;
	flex: 1 1 auto;
}

.template-card__title {
	margin: 0;
	font-size: 1.05rem;
}

.template-card__category {
	font-size: 0.8rem;
	color: var(--color-primary-element);
	text-transform: uppercase;
	letter-spacing: 0.5px;
}

.template-card__badge {
	align-self: flex-start;
	font-size: 0.7rem;
	font-weight: 600;
	padding: 2px 8px;
	border-radius: 12px;
	background: var(--color-primary-element-light, var(--color-background-dark));
	color: var(--color-primary-element);
	text-transform: uppercase;
	letter-spacing: 0.5px;
}

.template-card__description {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.template-card__actions {
	padding: 0 16px 16px 16px;
	display: flex;
	justify-content: flex-end;
}
</style>
