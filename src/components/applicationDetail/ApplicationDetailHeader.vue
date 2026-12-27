<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->
<!--
	ApplicationDetailHeader — the IDENTITY + CONTROLS header for the
	`VirtualAppDetail` page (registered as `headerComponent` in src/manifest.json,
	rendered above the action-menu line). It owns three rows:

	  1. Hero strip    — icon, name, description, type/status/role/semver badges
	  2. Version pills — chain-ordered (production starred), Promote affordance
	  3. Window toggle — 7d / 30d / 90d (drives the body KPI/activity widgets)

	The analytics that this component used to render (KPI grid, activity graph,
	structural Register/Schemas/Groups/Pages/Menu widgets, and the
	"version no longer accessible" banner) now live in
	[ApplicationDetailDashboard], mounted in CnDetailPage's `#before-body` slot so
	they render in the page BODY (below the action line) as a proper grid — this
	page is now grid-built. The two components coordinate without prop-drilling:
	version selection via the `?_version=` URL query (written by the pills here),
	and the insights window via the shared `useInsightsWindow` singleton (driven
	by the toggle here).

	@spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
-->
<template>
	<div class="ob-detail-header">
		<!-- Until the record arrives there is nothing true to show: no name,
		     no status, no versions. A loading line instead of "Untitled
		     application" and an empty pill row (the instance can take ten
		     seconds to answer). -->
		<section
			v-if="!application"
			class="ob-detail-header__loading"
			role="status"
			aria-live="polite">
			<template v-if="error">
				{{
					t(
						'buildiq',
						'Could not load this app. Reload the page to try again.',
					)
				}}
			</template>
			<template v-else>
				<NcLoadingIcon :size="20" />
				{{ t('buildiq', 'Loading app…') }}
			</template>
		</section>

		<!-- 1. Hero strip -->
		<section v-else class="ob-detail-header__hero">
			<img
				v-if="iconUrl"
				:src="iconUrl"
				class="ob-detail-header__icon"
				alt="" />
			<div class="ob-detail-header__hero-text">
				<h1 class="ob-detail-header__name">
					{{ applicationName }}
				</h1>
				<p
					v-if="applicationDescription"
					class="ob-detail-header__description">
					{{ applicationDescription }}
				</p>
				<div class="ob-detail-header__hero-meta">
					<span
						class="ob-detail-header__badge ob-detail-header__badge--type"
						:class="`ob-detail-header__badge--type-${appTypeKey}`"
						>{{ appTypeLabel }}</span
					>
					<span
						class="ob-detail-header__badge ob-detail-header__badge--status"
						>{{ applicationStatus }}</span
					>
					<span
						v-if="callerRole"
						class="ob-detail-header__badge ob-detail-header__badge--role"
						>{{ callerRole }}</span
					>
					<span
						v-if="productionSemver"
						class="ob-detail-header__badge ob-detail-header__badge--semver">
						v{{ productionSemver }}
					</span>
				</div>
				<p v-if="isHybrid" class="ob-detail-header__hybrid-note">
					{{
						t(
							'buildiq',
							'This is a hybrid app. Its name and id mirror the installed Nextcloud app and are read-only. You can still customize its pages, widgets, and menu.',
						)
					}}
				</p>
				<!-- Hybrid apps ARE the live installed Nextcloud app — surface a
				     direct "Open app" link so it's obvious it's accessible. -->
				<p
					v-if="isHybrid && installedAppUrl"
					class="ob-detail-header__open-app">
					<a
						class="ob-detail-header__open-app-link"
						:href="installedAppUrl"
						target="_blank"
						rel="noopener noreferrer">
						<OpenInNew
							:size="16"
							class="ob-detail-header__open-app-icon" />
						{{ t('buildiq', 'Open {name}', { name: applicationName }) }}
					</a>
				</p>
			</div>
		</section>

		<!-- 2 + 3. Version pills and window toggle row -->
		<section v-if="application" class="ob-detail-header__controls">
			<div
				class="ob-detail-header__pills"
				role="tablist"
				:aria-label="t('buildiq', 'Version selection')">
				<div
					v-for="version in visibleVersions"
					:key="version.uuid"
					class="ob-detail-header__pill-group">
					<button
						class="ob-detail-header__pill"
						:class="[
							isActiveVersion(version)
								? 'ob-detail-header__pill--active'
								: '',
						]"
						role="tab"
						:aria-selected="isActiveVersion(version) ? 'true' : 'false'"
						type="button"
						@click="selectVersion(version)">
						<span
							v-if="isProductionVersion(version)"
							class="ob-detail-header__pill-star"
							>*</span
						>
						{{ version.name || version.slug }}
					</button>
					<button
						v-if="hasPromoteTarget(version)"
						class="ob-detail-header__pill-promote"
						:aria-label="
							t('buildiq', 'Promote {name}', {
								name: version.name || version.slug,
							})
						"
						type="button"
						@click.stop="onPromoteClick(version)">
						›
					</button>
				</div>
			</div>
			<p
				v-if="promoteNotice"
				class="ob-detail-header__promote-notice"
				:class="{ 'ob-detail-header__promote-notice--error': promoteFailed }"
				role="status">
				{{ promoteNotice }}
			</p>
		</section>

		<PromoteVersionDialog
			v-if="promoteDialog.open && promoteDialog.sourceVersion && application"
			:sourceVersion="promoteDialog.sourceVersion"
			:targetVersion="promoteTarget"
			:application="application"
			@confirm="onPromoteConfirm"
			@cancel="onPromoteCancel" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import PromoteVersionDialog from '../../dialogs/PromoteVersionDialog.vue'
import {
	closePromoteDialog,
	markPromoted,
	openPromoteDialog,
	promoteDialog,
	versionUuidOf,
} from '../../composables/usePromoteDialog.js'
import { applicationVersionsMixin } from '../../mixins/applicationVersions.js'
import { buildVersionedRoute } from '../../router/helpers.js'

/**
 * The permission buckets that give a role badge, highest first, with the
 * badge each one shows.
 */
const ROLE_BADGES = [
	['owners', () => t('buildiq', 'owner')],
	['editors', () => t('buildiq', 'editor')],
	['viewers', () => t('buildiq', 'viewer')],
]

/**
 * Whether a permission bucket lists the user (as `user:<uid>` or bare).
 *
 * @param {Array<string>|string|undefined} bucket The bucket from the permissions block.
 * @param {string} uid The user id.
 * @return {boolean}
 */
function inBucket(bucket, uid) {
	return (
		Array.isArray(bucket) && bucket.some((p) => p === `user:${uid}` || p === uid)
	)
}

/**
 * The display names of a promotion's source and target versions.
 *
 * @param {object} source The version being promoted.
 * @param {object|null} target The version it is promoted to.
 * @return {{source: string, target: string}}
 */
function promotionNames(source, target) {
	return {
		source: source.name || source.slug,
		target: (target && (target.name || target.slug)) || '',
	}
}

/**
 * The response body of a failed request, or `{}`.
 *
 * @param {Error|null} e The rejected request.
 * @return {object}
 */
function responseData(e) {
	return (e && e.response && e.response.data) || {}
}

/**
 * Why a promotion failed: the server's message or detail, else the error
 * message, else nothing.
 *
 * @param {Error|null} e The rejected request.
 * @return {string}
 */
function promotionFailureReason(e) {
	const data = responseData(e)
	return data.message || data.detail || (e && e.message) || ''
}

export default {
	name: 'ApplicationDetailHeader',
	components: { NcLoadingIcon, OpenInNew, PromoteVersionDialog },
	mixins: [applicationVersionsMixin],

	props: {
		// CnDetailPage passes the resolved record as `object` per the
		// manifest contract. We accept both `object` and a route-param
		// fallback so the component is mountable in tests + dev shells.
		object: { type: Object, default: null },
		objectId: { type: String, default: '' },
	},

	/**
	 * Local component state. The insights time-range control now lives in the
	 * body dashboard (ApplicationDetailDashboard), not the header.
	 */
	data() {
		return {
			// CnDetailPage's #header slot only forwards presentational props
			// (title/description/icon), not the resolved record — so we fetch
			// the Application ourselves by UUID via OR's API on mount.
			application: this.object || null,
			versions: [],
			selectedVersionUuid: null,
			error: null,
			callerUid:
				(typeof window !== 'undefined' && window.OC && window.OC.currentUser)
				|| '',

			// Shared with the Actions menu and the Version history tab, which
			// open the same dialog (the header is the one that mounts it).
			promoteDialog,
			promoting: false,
			promoteNotice: '',
			promoteFailed: false,
		}
	},

	computed: {
		/**
		 * The version the open promotion dialog promotes into.
		 *
		 * @return {object|null}
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		promoteTarget() {
			const source = this.promoteDialog.sourceVersion
			if (!source || !source.promotesTo) {
				return null
			}
			return this.versions.find((v) => v.uuid === source.promotesTo) || null
		},

		/**
		 * Display name of the application.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		applicationName() {
			return (
				(this.application && this.application.name)
				|| this.appSlug
				|| t('buildiq', 'Untitled application')
			)
		},

		/**
		 * Application description.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		applicationDescription() {
			return (this.application && this.application.description) || ''
		},

		/**
		 * Application lifecycle label for the header badge.
		 *
		 * Reads the PRODUCTION VERSION's status first. Spec C moved `status` off
		 * the Application and onto the ApplicationVersion, so the Application-level
		 * field is the legacy one — reading it made this badge disagree with the
		 * list row, which REQ-OBR-007b requires to carry "the same badge".
		 * Measured before the fix: hello-world's card read "Published" (from its
		 * production version) while this header read "Draft" (from the stale
		 * Application field) for the very same app.
		 *
		 * The Application-level value is kept as the fallback for legacy rows that
		 * predate the versioned model and have no resolvable production version.
		 *
		 * @return {string}
		 * @spec openspec/specs/openbuild-runtime/spec.md#req-obr-007b
		 */
		applicationStatus() {
			const fromVersion =
				this.productionVersion && this.productionVersion.status
			return (
				fromVersion
				|| (this.application && this.application.status)
				|| t('buildiq', 'draft')
			)
		},

		/**
		 * The app's type discriminator (unify-apps-with-app-type). Absent reads
		 * as 'virtual' (legacy default), matching the schema.
		 *
		 * @return {string} 'virtual' | 'hybrid'
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		appTypeKey() {
			return (this.application && this.application.appType) === 'hybrid'
				? 'hybrid'
				: 'virtual'
		},

		/**
		 * Human-readable label for the app-type badge.
		 *
		 * @return {string}
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		appTypeLabel() {
			return this.appTypeKey === 'hybrid'
				? t('buildiq', 'Hybrid')
				: t('buildiq', 'Virtual')
		},

		/**
		 * Whether this is a hybrid app whose identity metadata (name/slug) is
		 * read-only — it mirrors the installed Nextcloud app it customizes.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		isHybrid() {
			return this.appTypeKey === 'hybrid'
		},

		/**
		 * URL of the app's icon SVG.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		iconUrl() {
			if (!this.appSlug) return ''
			return generateUrl(
				`/apps/buildiq/icons/${encodeURIComponent(this.appSlug)}.svg`,
			)
		},

		/**
		 * URL of the live installed Nextcloud app a hybrid app mirrors. A hybrid
		 * app's slug equals the installed app id, so it is always reachable at
		 * `/apps/{slug}`. Empty for virtual apps (not installed NC apps).
		 *
		 * @return {string}
		 * @spec openspec/specs/unified-app-model/spec.md
		 */
		installedAppUrl() {
			if (this.isHybrid === false || !this.appSlug) return ''
			return generateUrl(`/apps/${encodeURIComponent(this.appSlug)}/`)
		},

		/**
		 * Active version UUID.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		activeVersionUuid() {
			return this.activeVersion ? this.activeVersion.uuid : ''
		},

		/**
		 * Semver of the production version (badge in the hero).
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		productionSemver() {
			return (this.productionVersion && this.productionVersion.semver) || ''
		},

		/**
		 * The caller's role on this application (owner / editor / viewer).
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		callerRole() {
			const permissions =
				(this.application && this.application.permissions) || {}
			const uid = this.callerUid
			if (!uid) return ''
			const badge = ROLE_BADGES.find(([bucket]) =>
				inBucket(permissions[bucket], uid),
			)
			return badge ? badge[1]() : ''
		},

		/**
		 * Versions visible as pills — production is always shown; non-production
		 * versions are shown to editors/owners only.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		visibleVersions() {
			const uid = this.callerUid
			const permissions =
				(this.application && this.application.permissions) || {}
			const inEditorOrOwner = (bucket) =>
				Array.isArray(bucket)
				&& bucket.some((p) => p === `user:${uid}` || p === uid)
			const isEditorOrOwner =
				inEditorOrOwner(permissions.editors)
				|| inEditorOrOwner(permissions.owners)
			return this.orderedVersions.filter((v) => {
				if (v.uuid === this.productionVersionUuid) return true
				return isEditorOrOwner
			})
		},
	},

	watch: {
		/**
		 * Re-load when the route's objectId changes.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		objectId() {
			this.refreshApplication()
		},

		/**
		 * Reload the versions after a promotion started anywhere on the page.
		 *
		 * @return {void}
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		'promoteDialog.promotedAt': function () {
			this.loadVersions()
		},
	},

	methods: {
		/**
		 * Check whether a given version is the currently selected one.
		 *
		 * @param {object} version The version row.
		 * @return {boolean}
		 */
		isActiveVersion(version) {
			return this.activeVersionUuid === version.uuid
		},

		/**
		 * Check whether the version is the production version (asterisked pill).
		 *
		 * @param {object} version The version row.
		 * @return {boolean}
		 */
		isProductionVersion(version) {
			return (
				this.productionVersionUuid
				&& version.uuid === this.productionVersionUuid
			)
		},

		/**
		 * Check whether the version has a downstream `promotesTo` target —
		 * controls Promote button visibility (REQ-OBADO-012).
		 *
		 * @param {object} version The version row.
		 * @return {boolean}
		 */
		hasPromoteTarget(version) {
			return Boolean(version && version.promotesTo)
		},

		/**
		 * Select a version — updates the URL with `?_version=` so both this
		 * header and the body dashboard re-resolve the active version.
		 *
		 * @param {object} version The version row.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-application-detail-ui/tasks.md#task-1
		 */
		selectVersion(version) {
			if (!version || !version.slug) return
			this.selectedVersionUuid = version.uuid
			const route = this.versionRoute(version.slug)
			if (this.$router) {
				this.$router.replace(route).catch(() => {
					/* ignore duplicate nav */
				})
			}
		},

		/**
		 * The current route, re-aimed at a version.
		 *
		 * @param {string} slug The version slug.
		 * @return {object}
		 */
		versionRoute(slug) {
			const current = this.$route
			return buildVersionedRoute(
				current ? current.name : 'VirtualAppDetail',
				current ? current.params : {},
				slug,
			)
		},

		/**
		 * Open the promotion dialog for a pill's version (REQ-OBADO-012).
		 *
		 * This used to look for a `window.buildiq.openPromoteDialog` that
		 * nothing registered, so the button did nothing and logged nothing
		 * a user could see.
		 *
		 * @param {object} version The version row.
		 * @return {void}
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		onPromoteClick(version) {
			this.promoteNotice = ''
			openPromoteDialog({
				sourceVersion: version,
				application: this.application,
			})
		},

		/**
		 * Close the promotion dialog without promoting.
		 *
		 * @return {void}
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		onPromoteCancel() {
			closePromoteDialog()
		},

		/**
		 * Promote the dialog's version with the chosen data strategy.
		 *
		 * @param {{strategy: string}} payload The dialog's choice.
		 * @return {Promise<void>}
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		async onPromoteConfirm({ strategy }) {
			const source = this.promoteDialog.sourceVersion
			const sourceUuid = versionUuidOf(source)
			if (!this.canPromote(source, sourceUuid)) return
			const names = promotionNames(source, this.promoteTarget)
			this.startPromotion(names)
			try {
				await this.postPromotion(sourceUuid, strategy)
				this.finishPromotion(names)
			} catch (e) {
				this.failPromotion(names, e)
			} finally {
				this.promoting = false
			}
		},

		/**
		 * Whether a promotion of this source version can start: none is
		 * running and both the app and the version have a UUID.
		 *
		 * @param {object|null} source The version being promoted.
		 * @param {string} sourceUuid Its UUID.
		 * @return {boolean}
		 */
		canPromote(source, sourceUuid) {
			return (
				!this.promoting
				&& !!source
				&& !!versionUuidOf(this.application)
				&& !!sourceUuid
			)
		},

		/**
		 * Mark the promotion as running, show it and close the dialog.
		 *
		 * @param {{source: string, target: string}} names The version names.
		 * @return {void}
		 */
		startPromotion(names) {
			this.promoting = true
			this.promoteFailed = false
			this.promoteNotice = t(
				'buildiq',
				'Promoting {source} to {target}…',
				names,
			)
			closePromoteDialog()
		},

		/**
		 * POST the promotion of a version with the chosen data strategy.
		 *
		 * @param {string} sourceUuid The UUID of the version being promoted.
		 * @param {string} strategy The chosen data strategy.
		 * @return {Promise<void>}
		 */
		async postPromotion(sourceUuid, strategy) {
			await axios.post(
				generateUrl(
					'/apps/buildiq/api/applications/{appUuid}/versions/{versionUuid}/promote',
					{
						appUuid: versionUuidOf(this.application),
						versionUuid: sourceUuid,
					},
				),
				{ strategy },
			)
		},

		/**
		 * Show the promotion as done and reload the versions.
		 *
		 * @param {{source: string, target: string}} names The version names.
		 * @return {void}
		 */
		finishPromotion(names) {
			this.promoteNotice = t(
				'buildiq',
				'{source} is promoted to {target}.',
				names,
			)
			markPromoted()
		},

		/**
		 * Show why the promotion failed.
		 *
		 * @param {{source: string, target: string}} names The version names.
		 * @param {Error|null} e The rejected request.
		 * @return {void}
		 */
		failPromotion(names, e) {
			this.promoteFailed = true
			this.promoteNotice = t(
				'buildiq',
				'Could not promote {source}: {reason}',
				{ ...names, reason: promotionFailureReason(e) },
			)
		},
	},
}
</script>

<style lang="scss" scoped>
.ob-detail-header {
	display: flex;
	flex-direction: column;
	gap: 24px;
	padding: 24px;
}

.ob-detail-header__hero {
	display: flex;
	align-items: center;
	gap: 16px;
}

.ob-detail-header__icon {
	width: 64px;
	height: 64px;
	border-radius: var(--border-radius-large, 8px);
	background: var(--color-background-dark, #eee);
}

.ob-detail-header__name {
	margin: 0;
	font-size: 24px;
	font-weight: 600;
}

.ob-detail-header__description {
	margin: 4px 0 0 0;
	color: var(--color-text-maxcontrast, #666);
}

.ob-detail-header__hero-meta {
	display: flex;
	gap: 8px;
	margin-top: 8px;
}

.ob-detail-header__badge {
	font-size: 12px;
	font-weight: 600;
	padding: 2px 8px;
	border-radius: 12px;
	background: var(--color-background-dark, #eee);
}

.ob-detail-header__badge--status {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element);
}

.ob-detail-header__badge--role {
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.ob-detail-header__badge--semver {
	background: var(--color-success-hover);
	color: var(--color-success-text);
}

.ob-detail-header__badge--type-virtual {
	background: var(--color-primary-element-light, rgba(0, 130, 201, 0.15));
	color: var(--color-primary-element, #0082c9);
}

.ob-detail-header__badge--type-hybrid {
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.ob-detail-header__hybrid-note {
	margin: 8px 0 0;
	font-size: 0.85rem;
	color: var(--color-text-maxcontrast, #888);
}

.ob-detail-header__open-app {
	margin: 10px 0 0;
}

.ob-detail-header__open-app-link {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	padding: 6px 14px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-primary-element, #4376fc);
	color: var(--color-primary-element-text, #fff);
	font-weight: 600;
	font-size: 13px;
	text-decoration: none;
}

.ob-detail-header__open-app-link:hover {
	background: var(--color-primary-element-hover, #3568e6);
}

.ob-detail-header__open-app-icon {
	display: inline-flex;
}

.ob-detail-header__controls {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	flex-wrap: wrap;
}

.ob-detail-header__pills {
	display: flex;
	gap: 4px;
	flex-wrap: wrap;
}

.ob-detail-header__pill-group {
	display: inline-flex;
	border: 1px solid var(--color-border, #ddd);
	border-radius: 999px;
	overflow: hidden;
}

/*
 * Nextcloud's core stylesheet styles EVERY plain <button> — see
 * `button:not(.button-vue, [class^="vs__"])` in core/css/inputs.scss, which
 * sets `border-radius: var(--border-radius)` and, one nesting level deeper,
 * `margin: 3px; margin-inline-start: 0`. Both land on these segments, and
 * inside a pill-shaped `overflow: hidden` group that reads as exactly the
 * reported damage: the parent's 999px curve shaves the corners off a child
 * rounded to a different radius, while the 3px margin leaves a gap down each
 * side.
 *
 * So the group's rounding is the ONLY rounding: square children, clipped by
 * the parent. The active segment then fills its end of the pill cleanly.
 *
 * Specificity is load-bearing. NC's margin rule scores (0,2,1); a scoped
 * `.ob-detail-header__pill` is only (0,2,0) and loses, which is why setting
 * `margin: 0` on the segment classes alone did nothing. Adding the parent
 * takes this to (0,3,0) and it wins on specificity rather than on
 * `!important`.
 */
.ob-detail-header__pill-group > .ob-detail-header__pill,
.ob-detail-header__pill-group > .ob-detail-header__pill-promote {
	border-radius: 0;
	margin: 0;
}

.ob-detail-header__pill {
	padding: 6px 12px;
	background: transparent;
	border: 0;
	cursor: pointer;
	font-size: 13px;
	font-weight: 500;
}

.ob-detail-header__pill--active {
	background: var(--color-primary-element, #4376fc);
	color: var(--color-primary-element-text, #fff);
}

.ob-detail-header__pill-promote {
	padding: 6px 10px;
	background: transparent;
	border: 0;
	border-left: 1px solid var(--color-border, #ddd);
	cursor: pointer;
}

.ob-detail-header__loading {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: 64px;
	color: var(--color-text-maxcontrast);
}

.ob-detail-header__promote-notice {
	margin: 0;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.ob-detail-header__promote-notice--error {
	color: var(--color-error-text, var(--color-error));
}

.ob-detail-header__pill-star {
	font-weight: 700;
	margin-right: 2px;
}
</style>
