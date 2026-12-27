<!--
  - SPDX-License-Identifier: EUPL-1.2
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  -
  - Version-history list for an Application. Reads ApplicationVersion rows from
  - the slug-based Buildiq endpoint (`/api/applications/{slug}/versions`) — the
  - OR objects endpoint + `applicationUuid` filter never matched this register
  - shape, so this is the working source (version-lifecycle-and-switcher,
  - version-routing-ui MODIFIED). Each row can be opened (view/use) in the live
  - shell, edited (editor+) in the designer, released to production (owner, draft
  - only), or rolled back. Archived versions are hidden by default (decision 4).
  -->
<template>
	<div class="version-history">
		<header class="version-history__header">
			<h3>{{ t('buildiq', 'Version history') }}</h3>
		</header>
		<p v-if="loading" class="version-history__empty">
			{{ t('buildiq', 'Loading…') }}
		</p>
		<p v-else-if="!versions.length" class="version-history__empty">
			{{
				t(
					'buildiq',
					'No versions yet. Create a draft to start a new version.',
				)
			}}
		</p>
		<ul v-else class="version-history__list">
			<li
				v-for="row in versions"
				:key="rowKey(row)"
				class="version-history__row"
				:class="{ 'version-history__row--current': isProduction(row) }">
				<a class="version-history__row-main" :href="versionUrl(row)">
					<div class="version-history__row-title">
						<strong>{{ rowName(row) }}</strong>
						<small class="version-history__semver">{{
							rowSemver(row)
						}}</small>
						<span
							class="version-history__badge"
							:class="`version-history__badge--${rowStatus(row)}`">
							{{ statusLabel(row) }}
						</span>
						<span
							v-if="isProduction(row)"
							class="version-history__badge version-history__badge--production">
							{{ t('buildiq', 'Production') }}
						</span>
					</div>
					<small
						v-if="rowPublishedLine(row)"
						class="version-history__published"
						data-test="version-published">
						{{ rowPublishedLine(row) }}
					</small>
					<p
						v-if="rowNotes(row)"
						class="version-history__notes"
						data-test="version-notes">
						{{ rowNotes(row) }}
					</p>
				</a>
				<div class="version-history__actions">
					<!-- Open leaves the SPA for the live shell, so it is an href;
					     Edit is the in-app page designer, so it is a router link.
					     Both are anchors: no click handler can give back
					     middle-click or "open in new tab". -->
					<a class="version-history__btn" :href="versionUrl(row)">
						{{ t('buildiq', 'Open') }}
					</a>
					<router-link
						v-if="canEdit"
						class="version-history__btn"
						:to="editRoute(row)">
						{{ t('buildiq', 'Edit') }}
					</router-link>
					<button
						v-if="canRelease && rowStatus(row) === 'draft'"
						class="version-history__btn version-history__btn--primary"
						:disabled="releasing === rowUuid(row)"
						@click="release(row)">
						{{ t('buildiq', 'Release') }}
					</button>
					<button
						v-if="canEdit && row.promotesTo"
						class="version-history__btn"
						@click="promote(row)">
						{{ t('buildiq', 'Promote') }}
					</button>
					<button
						v-if="canEdit"
						class="version-history__btn"
						data-test="version-branch"
						@click="askBranch(row)">
						{{ t('buildiq', 'Start a branch') }}
					</button>
					<button
						v-if="canEdit && mergeTargets(row).length"
						class="version-history__btn"
						data-test="version-merge"
						@click="askMerge(row)">
						{{ t('buildiq', 'Merge into') }}
					</button>
					<small v-if="row.githubBranch" class="version-history__branch">
						{{
							t('buildiq', 'Git branch: {branch}', {
								branch: row.githubBranch,
							})
						}}
					</small>
					<button
						v-if="appSlug"
						class="version-history__btn"
						data-test="version-saves"
						@click="savesVersion = row">
						{{ t('buildiq', 'Saves') }}
					</button>
					<button
						v-if="!isProduction(row)"
						class="version-history__btn version-history__btn--danger"
						@click="askRollback(row)">
						{{ t('buildiq', 'Roll back') }}
					</button>
				</div>
			</li>
		</ul>

		<PromptTextDialog
			:open="branchSource !== null"
			:name="t('buildiq', 'Start a branch')"
			:label="t('buildiq', 'Branch name')"
			:confirmLabel="t('buildiq', 'Start a branch')"
			@update:open="branchSource = null"
			@submit="startBranch" />
		<MergeVersionDialog
			:open="mergeSource !== null"
			:appSlug="appSlug"
			:source="mergeSource"
			:targets="mergeSource ? mergeTargets(mergeSource) : []"
			@update:open="mergeSource = null"
			@merged="refresh" />
		<RollbackConfirmModal
			:open="rollbackOpen"
			:version="rollbackTarget"
			@update:open="rollbackOpen = $event"
			@confirm="onRollbackConfirmed"
			@cancel="onRollbackCancelled" />
		<VersionSavesModal
			:open="savesVersion !== null"
			:appSlug="appSlug || ''"
			:version="savesVersion"
			:canEdit="canEdit"
			@update:open="savesVersion = null"
			@restored="refresh" />
		<ReleaseTestReportDialog
			v-model:open="testReportOpen"
			:run="testReport && testReport.run"
			:canOverride="canRelease"
			:busy="Boolean(releasing)"
			@override="releaseAnyway" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import MergeVersionDialog from '../dialogs/MergeVersionDialog.vue'
import PromptTextDialog from '../dialogs/PromptTextDialog.vue'
import ReleaseTestReportDialog from '../dialogs/ReleaseTestReportDialog.vue'
import RollbackConfirmModal from '../modals/RollbackConfirmModal.vue'
import VersionSavesModal from '../modals/VersionSavesModal.vue'
import { openPromoteDialog, promoteDialog } from '../composables/usePromoteDialog.js'
import { buildVersionedRoute } from '../router/helpers.js'

/**
 * The rows of a versions answer: a bare list or a `results` envelope.
 *
 * @param {Array<object>|object|null} data The response body.
 * @return {Array<object>}
 */
function versionRowsOf(data) {
	if (Array.isArray(data)) {
		return data
	}
	return data && data.results ? data.results : []
}

/**
 * A row's publishedAt, '' when it has none.
 *
 * @param {object} row A version row.
 * @return {string}
 */
function publishedAtOf(row) {
	return (row && row.publishedAt) || ''
}

/**
 * Newest first by publishedAt; equal dates keep their order.
 *
 * @param {object} a A version row.
 * @param {object} b Another version row.
 * @return {number}
 */
function compareNewestFirst(a, b) {
	const aDate = publishedAtOf(a)
	const bDate = publishedAtOf(b)
	return bDate > aDate ? 1 : bDate < aDate ? -1 : 0
}

/**
 * The server's `detail` for a failed request, if it gave one.
 *
 * @param {Error|null} e The failure.
 * @return {string|undefined}
 */
function responseDetailOf(e) {
	return e && e.response && e.response.data && e.response.data.detail
}

/**
 * What to show when a release failed: "Release failed", with the server's
 * detail or the request's message when there is one.
 *
 * @param {Error|null} e The failure.
 * @return {string}
 */
function releaseFailureMessage(e) {
	const detail = responseDetailOf(e) || (e && e.message) || ''
	return t('buildiq', 'Release failed') + (detail ? ': ' + detail : '')
}

/**
 * The test run a release answered with when its tests failed
 * (lifecycle-release-test-gate REQ-BQRT-004), or null for any other failure.
 *
 * @param {Error|null} e The failure.
 * @return {object|null}
 */
export function failedTestRunOf(e) {
	const data = e && e.response && e.response.data
	if (
		e
		&& e.response
		&& e.response.status === 422
		&& data
		&& data.error === 'release_tests_failed'
	) {
		return data.testRun || { report: [] }
	}
	return null
}

export default {
	name: 'VersionHistory',
	components: {
		MergeVersionDialog,
		PromptTextDialog,
		ReleaseTestReportDialog,
		RollbackConfirmModal,
		VersionSavesModal,
	},

	props: {
		/** The parent Application slug — drives the working versions endpoint. */
		appSlug: {
			type: String,
			default: '',
		},

		/** The parent Application UUID (kept for back-compat callers). */
		applicationUuid: {
			type: String,
			default: '',
		},

		/** The current production version UUID — marks the "Production" row. */
		currentVersionUuid: {
			type: String,
			default: '',
		},

		/** Whether the caller may edit versions (owner/editor/admin). */
		canEdit: {
			type: Boolean,
			default: false,
		},

		/** Whether the caller may release a draft to production (owner only). */
		canRelease: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['rollback', 'released'],
	data() {
		return {
			versions: [],
			loading: false,
			releasing: '',
			rollbackOpen: false,
			rollbackTarget: null,
			testReportOpen: false,
			testReport: null,
			branchSource: null,
			mergeSource: null,
			// The version row whose saves are open (REQ-BQCV-015), or null.
			savesVersion: null,
			promoteDialog,
		}
	},

	watch: {
		/**
		 * Reload the list after a promotion, so status and semver are current.
		 *
		 * @return {void}
		 */
		'promoteDialog.promotedAt': function () {
			this.refresh()
		},

		appSlug: {
			immediate: true,
			/**
			 * Reload the list when the parent slug resolves.
			 *
			 * @param {string} slug The parent Application slug.
			 * @return {void}
			 *
			 * @spec openspec/specs/version-routing-ui/spec.md
			 */
			handler(slug) {
				if (slug) {
					this.refresh()
				} else if (!this.applicationUuid) {
					this.versions = []
				}
			},
		},
	},

	methods: {
		/**
		 * Load the ApplicationVersion rows.  When appSlug is available the slug
		 * endpoint is used; otherwise fall back to the OR objects endpoint
		 * filtered by applicationUuid (e.g. when accessed via applicationUuid
		 * prop only).  Results are client-side filtered by applicationUuid when
		 * available (IDOR defence-in-depth).  Archived versions are hidden by
		 * default (decision 4).
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/version-routing-ui/spec.md
		 */
		async refresh() {
			// Only the slug endpoint exists. The uuid fallback asked for
			// `/api/applicationversions?applicationUuid=`, a route this app
			// never had, so every detail page logged a 404 before the slug
			// arrived. Without a slug there is nothing to load yet.
			if (!this.appSlug) {
				this.versions = []
				return
			}
			this.loading = true
			try {
				this.versions = this.visibleVersions(await this.readVersionRows())
			} catch (e) {
				this.versions = []
			} finally {
				this.loading = false
			}
		},

		/**
		 * Read the app's version rows from the slug endpoint.
		 *
		 * @return {Promise<Array<object>>}
		 */
		async readVersionRows() {
			const url = generateUrl(
				'/apps/buildiq/api/applications/{slug}/versions',
				{ slug: this.appSlug },
			)
			const { data } = await axios.get(url)
			return versionRowsOf(data)
		},

		/**
		 * The rows to list: this app's own, archived ones hidden, production
		 * first and then newest first.
		 *
		 * @param {Array<object>} raw The rows the endpoint returned.
		 * @return {Array<object>}
		 */
		visibleVersions(raw) {
			return this.ownRows(raw)
				.filter((r) => this.rowStatus(r) !== 'archived')
				.sort(this.compareRows)
		},

		/**
		 * The endpoint is already scoped to the app. A row that names another
		 * parent through its `application` relation is still dropped, as
		 * defence in depth.
		 *
		 * @param {Array<object>} raw The rows the endpoint returned.
		 * @return {Array<object>}
		 */
		ownRows(raw) {
			if (!this.applicationUuid) {
				return raw
			}
			return raw.filter(
				(r) =>
					r && (!r.application || r.application === this.applicationUuid),
			)
		},

		/**
		 * Sort order of the list: the production version first, then the
		 * newest by publishedAt.
		 *
		 * @param {object} a A version row.
		 * @param {object} b Another version row.
		 * @return {number}
		 */
		compareRows(a, b) {
			const bProd = this.isProduction(b) ? 1 : 0
			const aProd = this.isProduction(a) ? 1 : 0
			if (bProd !== aProd) {
				return bProd - aProd
			}
			return compareNewestFirst(a, b)
		},

		/**
		 * Stable key for a version row.
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 */
		rowKey(row) {
			return this.rowUuid(row) || this.rowSlug(row) + ':' + this.rowName(row)
		},

		/**
		 * The version row's own UUID (from `id` or the `@self` envelope).
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 */
		rowUuid(row) {
			if (!row) {
				return ''
			}
			const self = row['@self'] || {}
			return [row.id, self.id, self.uuid, row.uuid].find(Boolean) || ''
		},

		/**
		 * The version row's human label (name, falling back to slug).
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 */
		rowName(row) {
			return (row && (row.name || row.slug)) || ''
		},

		/**
		 * The version row's slug (used for `?_version=`).
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 */
		rowSlug(row) {
			return (row && row.slug) || ''
		},

		/**
		 * The version row's semver string.  Reads the canonical `semver` field
		 * first, then falls back to the `version` field used by the OR-backed
		 * shape (e.g. ApplicationVersion objects returned from the OR endpoint).
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 *
		 * @spec openspec/specs/version-routing-ui/spec.md
		 */
		rowSemver(row) {
			return (row && (row.semver || row.version)) || ''
		},

		/**
		 * When and by whom the row was released, localised; '' when it never was.
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 *
		 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
		 */
		rowPublishedLine(row) {
			const iso = publishedAtOf(row)
			if (!iso) {
				return ''
			}
			const date = new Date(iso)
			const when = Number.isNaN(date.getTime()) ? iso : date.toLocaleString()
			if (row.publishedBy) {
				return t('buildiq', 'Published {date} by {user}', {
					date: when,
					user: row.publishedBy,
				})
			}
			return t('buildiq', 'Published {date}', { date: when })
		},

		/**
		 * The row's release notes, '' when it has none.
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 *
		 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
		 */
		rowNotes(row) {
			return (row && typeof row.notes === 'string' && row.notes.trim()) || ''
		},

		/**
		 * The version row's lifecycle status.
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 */
		rowStatus(row) {
			return (row && row.status) || 'draft'
		},

		/**
		 * Translated label for a row's status.
		 *
		 * @param {object} row The version row.
		 * @return {string}
		 *
		 * @spec openspec/specs/application-versions/spec.md
		 */
		statusLabel(row) {
			const status = this.rowStatus(row)
			if (status === 'published') {
				return t('buildiq', 'Published')
			}
			if (status === 'archived') {
				return t('buildiq', 'Archived')
			}
			return t('buildiq', 'Draft')
		},

		/**
		 * Whether the row is the Application's current production version.
		 *
		 * @param {object} row The version row.
		 * @return {boolean}
		 */
		isProduction(row) {
			return (
				!!this.currentVersionUuid
				&& this.rowUuid(row) === this.currentVersionUuid
			)
		},

		/**
		 * A version's URL in the live shell — production at the canonical URL,
		 * any other version via `?_version=` (RBAC-gated server-side).
		 *
		 * @param {object} row The version row.
		 * @return {string|null} The URL, or null without an app slug.
		 *
		 * @spec openspec/specs/version-lifecycle-ui/spec.md
		 */
		versionUrl(row) {
			if (!this.appSlug) {
				return null
			}
			const base = generateUrl('/apps/buildiq/builder/{slug}', {
				slug: this.appSlug,
			})
			return this.isProduction(row)
				? base
				: base + '?_version=' + encodeURIComponent(this.rowSlug(row))
		},

		/**
		 * The page-designer route for a version, scoped via `?_version=` for
		 * non-production versions (editor+ only — gated by `canEdit`). A router
		 * location, so the Edit link stays inside the SPA.
		 *
		 * @param {object} row The version row.
		 * @return {object} A vue-router location.
		 *
		 * @spec openspec/specs/version-lifecycle-ui/spec.md
		 */
		editRoute(row) {
			return buildVersionedRoute(
				'PageDesigner',
				{ slug: this.appSlug },
				this.isProduction(row) ? undefined : this.rowSlug(row),
			)
		},

		/**
		 * Open the promotion dialog for a row (the page header mounts it).
		 *
		 * @param {object} row The version row.
		 * @return {void}
		 *
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		promote(row) {
			openPromoteDialog({ sourceVersion: row })
		},

		/**
		 * Ask for the name of a branch started from a version.
		 *
		 * @param {object} row The version row.
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-starts-a-branch-from-a-version-req-bqgb-001
		 */
		askBranch(row) {
			this.branchSource = row
		},

		/**
		 * Start the branch: POST its name, tell the maker, and reload the list.
		 *
		 * @param {string} name The branch name the maker entered.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-starts-a-branch-from-a-version-req-bqgb-001
		 */
		async startBranch(name) {
			const source = this.branchSource
			this.branchSource = null
			if (!source || !this.appSlug) {
				return
			}
			try {
				await axios.post(
					generateUrl(
						'/apps/buildiq/api/applications/{slug}/versions/{versionSlug}/branch',
						{
							slug: this.appSlug,
							versionSlug: this.rowSlug(source),
						},
					),
					{ name: name.trim() },
				)
				showSuccess(
					t('buildiq', 'Branch “{name}” started.', { name: name.trim() }),
				)
				await this.refresh()
			} catch (e) {
				showError(
					responseDetailOf(e)
						|| t('buildiq', 'The branch could not be started.'),
				)
			}
		},

		/**
		 * Open the merge dialog for a version.
		 *
		 * @param {object} row The version row merged in.
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
		 */
		askMerge(row) {
			this.mergeSource = row
		},

		/**
		 * The versions a version may merge into: the other drafts that are not production.
		 *
		 * @param {object} row The version merged in.
		 * @return {Array<object>}
		 */
		mergeTargets(row) {
			return this.versions.filter(
				(other) =>
					this.rowSlug(other) !== this.rowSlug(row)
					&& this.rowStatus(other) === 'draft'
					&& !this.isProduction(other),
			)
		},

		/**
		 * Release a draft version: set-as-production + publish + demote previous
		 * production (owner only, server-enforced). Refreshes on success.
		 *
		 * @param {object} row The version row.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/version-lifecycle-ui/spec.md
		 */
		async release(row) {
			const versionSlug = this.rowSlug(row)
			if (!this.appSlug || !versionSlug || this.releasing) {
				return
			}
			this.releasing = this.rowUuid(row)
			try {
				await this.postRelease(row, versionSlug)
			} catch (e) {
				this.onReleaseFailed(e, row, versionSlug)
			} finally {
				this.releasing = ''
			}
		},

		/**
		 * Show why a release failed: the test report when the tests stopped it,
		 * else the error.
		 *
		 * @param {Error} e The failure.
		 * @param {object} row The version row.
		 * @param {string} versionSlug The row's slug.
		 * @return {void}
		 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
		 */
		onReleaseFailed(e, row, versionSlug) {
			const run = failedTestRunOf(e)
			if (run) {
				this.testReport = { run, row, versionSlug }
				this.testReportOpen = true
				return
			}
			showError(releaseFailureMessage(e))
		},

		/**
		 * Release the stopped version anyway, with the owner's reason.
		 *
		 * @param {string} reason Why the failures are acceptable.
		 * @return {Promise<void>}
		 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
		 */
		async releaseAnyway(reason) {
			if (!this.testReport || this.releasing) {
				return
			}
			const { row, versionSlug } = this.testReport
			this.releasing = this.rowUuid(row)
			try {
				await this.postRelease(row, versionSlug, { override: { reason } })
				this.testReportOpen = false
				this.testReport = null
			} catch (e) {
				showError(releaseFailureMessage(e))
			} finally {
				this.releasing = ''
			}
		},

		/**
		 * POST the release, tell the maker, and reload the list.
		 *
		 * @param {object} row The version row.
		 * @param {string} versionSlug The row's slug.
		 * @param {object} body The request body: `{}`, or `{ override: { reason } }`.
		 * @return {Promise<void>}
		 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
		 */
		async postRelease(row, versionSlug, body = {}) {
			const url = generateUrl(
				'/apps/buildiq/api/applications/{slug}/versions/{versionSlug}/release',
				{ slug: this.appSlug, versionSlug },
			)
			await axios.post(url, body)
			showSuccess(
				t('buildiq', '“{name}” is now the production version.', {
					name: this.rowName(row),
				}),
			)
			this.$emit('released')
			await this.refresh()
		},

		/**
		 * Open the rollback confirmation for a non-production version.
		 *
		 * @param {object} row The version row.
		 * @return {void}
		 *
		 * @spec openspec/specs/version-lifecycle-ui/spec.md
		 */
		askRollback(row) {
			this.rollbackTarget = {
				uuid: this.rowUuid(row),
				version:
					this.rowSemver(row)
					|| (this.rowName(row) + ' ' + this.rowSemver(row)).trim(),

				manifest: row.manifest,
				publishedAt: (row && row.publishedAt) || '',
			}
			this.rollbackOpen = true
		},

		/**
		 * Forward a confirmed rollback to the parent (which performs the PUT).
		 *
		 * @param {object} version The rollback target.
		 * @return {void}
		 */
		onRollbackConfirmed(version) {
			this.$emit('rollback', version)
			this.rollbackOpen = false
			this.rollbackTarget = null
		},

		/**
		 * Dismiss the rollback confirmation.
		 *
		 * @return {void}
		 */
		onRollbackCancelled() {
			this.rollbackOpen = false
			this.rollbackTarget = null
		},
	},
}
</script>

<style scoped>
.version-history {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.version-history__header h3 {
	margin: 0;
	font-size: 15px;
}

.version-history__empty {
	color: var(--color-text-maxcontrast, #888);
	font-size: 13px;
	font-style: italic;
}

.version-history__list {
	list-style: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.version-history__row {
	display: flex;
	align-items: center;
	justify-content: space-between;
	flex-wrap: wrap;
	gap: 8px;
	padding: 10px 12px;
	border: 1px solid var(--color-border, #ddd);
	border-radius: var(--border-radius, 4px);
	background: var(--color-main-background, transparent);
	cursor: pointer;
}

.version-history__row:hover,
.version-history__row:focus-visible {
	background: var(--color-background-hover, #f5f5f5);
}

.version-history__row--current {
	border-color: var(--color-primary-element, #0082c9);
	background: var(--color-primary-light, #e6f0fa);
}

/* The row body is the link to the version in the live shell. */
.version-history__row-main {
	flex: 1;
	min-width: 0;
	color: inherit;
	text-decoration: none;
}

.version-history__row-title {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
}

.version-history__published {
	display: block;
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
}

.version-history__notes {
	margin: 4px 0 0;
	white-space: pre-line;
	color: var(--color-main-text);
}

.version-history__semver {
	font-size: 12px;
	color: var(--color-text-maxcontrast, #888);
}

.version-history__badge {
	font-size: 11px;
	padding: 1px 8px;
	border-radius: 10px;
	background: var(--color-background-dark, #f0f0f0);
	color: var(--color-text-maxcontrast, #666);
}

.version-history__badge--published {
	background: var(--color-success, #2d7d46);
	color: var(--color-success-text, #fff);
}

.version-history__badge--production {
	background: var(--color-primary-element, #0082c9);
	color: var(--color-primary-element-text, #fff);
}

.version-history__actions {
	display: flex;
	gap: 8px;
}

/* Open and Edit are anchors, the rest are buttons — this keeps them one row of
   identical controls. */
.version-history__btn {
	display: inline-flex;
	align-items: center;
	font-size: 13px;
	padding: 4px 8px;
	border-radius: var(--border-radius, 4px);
	cursor: pointer;
	border: 1px solid var(--color-border, #ddd);
	background: var(--color-main-background, #fff);
	color: var(--color-main-text, #222);
	text-decoration: none;
}

.version-history__btn--primary {
	background: var(--color-primary-element, #0082c9);
	color: var(--color-primary-element-text, #fff);
	border-color: var(--color-primary-element, #0082c9);
}

.version-history__branch {
	align-self: center;
	color: var(--color-text-maxcontrast);
}

.version-history__btn--danger {
	color: var(--color-error, #d63f3f);
}
</style>
