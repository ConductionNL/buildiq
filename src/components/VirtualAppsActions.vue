<!--
  - SPDX-License-Identifier: EUPL-1.2
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  -
  - VirtualAppsActions — the actions bar on the Apps index page
  - (`config.actionsComponent: "VirtualAppsActions"`).
  -
  - Renders an all/virtual/hybrid filter (persisted in the `?filter=` URL query
  - param so a filtered view is shareable) plus the "Add app" button which opens
  - the CreateApplicationWizard. On wizard completion, navigates the admin to
  - /applications/{applicationUuid} so they land on the detail page of the
  - newly-created app.
  -
  - spec: buildiq-app-creation-wizard REQ-OBWIZ-001
  - spec: openspec/changes/unify-apps-with-app-type/specs/unified-app-model/spec.md
  -->
<template>
	<div class="ob-va-actions">
		<div
			class="ob-va-actions__filter"
			role="group"
			:aria-label="t('buildiq', 'Filter apps by type')">
			<NcButton
				v-for="opt in filterOptions"
				:key="opt.value"
				:variant="activeFilter === opt.value ? 'secondary' : 'tertiary'"
				:pressed="activeFilter === opt.value"
				@click="setFilter(opt.value)">
				{{ opt.label }}
			</NcButton>
		</div>

		<!-- data-walkthrough-id: spotlighted by the tour's `add-app` step. -->
		<NcButton
			variant="primary"
			data-walkthrough-id="add-app"
			@click="showWizard = true">
			{{ t('buildiq', 'Add app') }}
		</NcButton>

		<NcButton
			variant="secondary"
			data-testid="import-app"
			@click="showImport = true">
			{{ t('buildiq', 'Import app') }}
		</NcButton>

		<CreateApplicationWizard
			v-if="showWizard"
			v-model:show="showWizard"
			@created="onWizardCreated" />

		<ImportAppDialog v-model:open="showImport" @imported="onImported" />
	</div>
</template>

<script>
import { showSuccess, showWarning } from '@nextcloud/dialogs'
import { NcButton } from '@nextcloud/vue'
import { defineAsyncComponent } from 'vue'
import ImportAppDialog from '../dialogs/ImportAppDialog.vue'

// The wizard (and the icon catalogues it builds) loads the first time it
// opens, not with the page.
// @spec openspec/changes/archive/2026-11-30-main-bundle-after-first-paint/specs/frontend-foundation/spec.md
const CreateApplicationWizard = defineAsyncComponent(
	() => import('../dialogs/CreateApplicationWizard.vue'),
)

/**
 * The route's query with `filter` set to a value, or cleared for 'all'; the
 * route's own query is left untouched.
 *
 * @param {?object} route The current route.
 * @param {string} value The filter value ('all' | 'virtual' | 'hybrid').
 * @return {object} The new query.
 */
function filterQuery(route, value) {
	const query = { ...(route ? route.query : {}) }
	if (value === 'all') {
		delete query.filter
	} else {
		query.filter = value
	}
	return query
}

export default {
	name: 'VirtualAppsActions',

	components: {
		NcButton,
		CreateApplicationWizard,
		ImportAppDialog,
	},

	data() {
		return {
			showWizard: false,
			showImport: false,
		}
	},

	computed: {
		/**
		 * The available all/virtual/hybrid filter options.
		 *
		 * @return {Array<{value: string, label: string}>}
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		filterOptions() {
			return [
				{ value: 'all', label: t('buildiq', 'All') },
				{ value: 'virtual', label: t('buildiq', 'Virtual') },
				{ value: 'hybrid', label: t('buildiq', 'Hybrid') },
			]
		},

		/**
		 * The active filter, read from the `?filter=` URL query param. Defaults
		 * to 'all' when absent or unrecognised.
		 *
		 * @return {string}
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		activeFilter() {
			const filter =
				this.$route && this.$route.query ? this.$route.query.filter : null
			return ['virtual', 'hybrid'].includes(filter) ? filter : 'all'
		},
	},

	methods: {
		/**
		 * Persist the chosen filter in the `?filter=` URL query param so the
		 * filtered view is shareable/bookmarkable. 'all' clears the param.
		 *
		 * @param {string} value The filter value ('all' | 'virtual' | 'hybrid').
		 *
		 * @return {void}
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		setFilter(value) {
			if (!this.$router) {
				return
			}
			const query = filterQuery(this.$route, value)
			// Avoid a NavigationDuplicated error when the filter is unchanged.
			if (this.changesFilter(query)) {
				this.$router.replace({ query }).catch(() => {})
			}
		},

		/**
		 * Whether a query names another filter than the one in force.
		 *
		 * @param {object} query The query about to be written.
		 * @return {boolean}
		 */
		changesFilter(query) {
			return (query.filter || 'all') !== (this.activeFilter || 'all')
		},

		/**
		 * Observed behaviour of `onWizardCreated` (retrofit annotation).
		 *
		 * @param {string|undefined} applicationUuid - OpenRegister UUID of the
		 *   Application the creation wizard just created, used as the `objectId` route
		 *   param to jump straight to its detail page. The wizard deliberately emits
		 *   `created` with no uuid on its AI-copilot path (which has already
		 *   navigated), so an absent value must only close the wizard, not navigate.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-4
		 */
		/**
		 * After an import: report each schema's records, then open the new app.
		 *
		 * @param {object} app The import's answer: the app's `uuid` and, with records, `records.schemas`.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-records-come-along-only-when-asked-req-bqic-003
		 */
		onImported(app) {
			const records = app && app.records ? app.records.schemas || [] : []
			records.forEach((line) => {
				if (line.imported > 0) {
					showSuccess(
						n(
							'buildiq',
							'%n {schema} record imported',
							'%n {schema} records imported',
							line.imported,
							{ schema: line.schema },
						),
					)
				}
				if (line.failed > 0) {
					showWarning(
						n(
							'buildiq',
							'%n {schema} record failed to import',
							'%n {schema} records failed to import',
							line.failed,
							{ schema: line.schema },
						),
					)
				}
			})
			this.onWizardCreated(app ? app.uuid : undefined)
		},

		onWizardCreated(applicationUuid) {
			this.showWizard = false

			if (this.$router && applicationUuid) {
				this.$router.push({
					name: 'VirtualAppDetail',
					params: { objectId: applicationUuid },
				})
			}
		},
	},
}
</script>

<style scoped>
.ob-va-actions {
	display: flex;
	align-items: center;
	gap: 8px;
}

.ob-va-actions__filter {
	display: flex;
	align-items: center;
	gap: 2px;
}
</style>
