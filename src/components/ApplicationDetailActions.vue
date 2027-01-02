<!--
  - SPDX-License-Identifier: EUPL-1.2
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  -
  - ApplicationDetailActions — the actions bar on the VirtualAppDetail
  - (`type: detail`) page (`config.actionsComponent: "ApplicationDetailActions"`).
  - The whole cluster is ONE CnActionButtons, fed by the `actionDescriptors`
  - computed: "Open app" primary (carrying the version list as its chevron
  - `children`), then Settings and the page's own Edit, then everything else
  - (chrome editors, permissions, Save as template, GitHub, Documentation,
  - Export, Delete). `inline` is 2, so those two stay buttons beside the primary
  - and the rest collapse into a single "··· Actions".
  - Descriptors are composed in JS, not declared in the manifest, because each
  - drives this component's own modals and the applicationContext gating.
  - Page/walkthrough design happens inside the running app via the in-app
  - Buildiq edit menu (CnBuildiqEditButton, ADR-041), not from here.
  - Reads/writes the Application via OR's REST API (ADR-022) + the dedicated
  - publish/delete endpoints, using the applicationContext mixin. Modals/dialogs
  - live in their own files per ADR-004 gate-modal-isolation.
  -->
<template>
	<div class="ob-detail-actions">
		<!-- The whole cluster is ONE CnActionButtons: `inline` decides how many
		     stay buttons and the rest collapse into a single `···`, so there is
		     one overflow menu on the page rather than this component's and the
		     page's side by side. Descriptors are built in JS rather than
		     declared in the manifest because every one of them drives this
		     component's own modals and mixin gating — `onSelect` exists for
		     exactly that. Open app keeps `variant: 'primary'` (never collapsed,
		     costs no inline slot) and carries the version list as `children`, so
		     it renders as the same split button it always was. -->
		<CnActionButtons
			:actions="actionDescriptors"
			:inline="2"
			:overflowLabel="t('buildiq', 'Actions')" />
		<span v-if="toast" class="ob-detail-actions__toast">{{ toast }}</span>
		<span v-if="error" class="ob-detail-actions__error">{{ error }}</span>

		<ExportDialog
			v-if="exportOpen && obApp"
			:applicationSlug="obApp.slug"
			:data-registers="obApp.dataRegisters || []"
			:flows="obApp.flows || []"
			@close="exportOpen = false" />
		<GitHubSyncModal
			v-if="obApp && obApp.slug"
			:open="githubOpen"
			:slug="obApp.slug"
			:isOwner="obAppRole === 'owner'"
			@update:open="githubOpen = $event" />
		<SupportEditorModal
			v-if="supportOpen"
			:slug="obApp.slug"
			:working="supportWorkingManifest"
			@failed="onSupportFailed"
			@close="onSupportClose" />
		<AppSettingsModal
			:open="settingsOpen"
			:appName="(obApp && (obApp.name || obApp.slug)) || ''"
			:isPublished="(obApp && obApp.status) === 'published'"
			:allowUserOverrides="!!(obApp && obApp.allowUserOverrides)"
			:appSlug="(obApp && obApp.slug) || ''"
			:embed="(obApp && obApp.embed) || null"
			:data-registers="(obApp && obApp.dataRegisters) || []"
			:flows="(obApp && obApp.flows) || []"
			:shortName="(obApp && obApp.shortName) || ''"
			:themeColor="(obApp && obApp.themeColor) || ''"
			:availableFlows="availableFlows"
			:loadingFlows="loadingFlows"
			:schemas="flowSchemas"
			:busy="publishing || savingLanguages"
			:sourceLanguage="appLanguages.sourceLanguage"
			:languages="appLanguages.languages"
			:canEditLanguages="canSaveAsTemplate"
			:offlineAllowed="offlineAllowed"
			:offline="offlineBlock"
			:organisationScope="(obApp && obApp.organisationScope) || 'all'"
			:organisationScopeAvailable="organisationScopeAvailable"
			:isOwner="obAppRole === 'owner'"
			@update:languages="setLanguages"
			@loadLanguages="loadLanguages"
			@update:organisationScope="setOrganisationScope"
			@update:open="onSettingsOpen"
			@setPublished="setPublished"
			@update:allowOverrides="setAllowOverrides"
			@update:embed="setEmbed"
			@update:dataRegisters="setDataRegisters"
			@update:flows="setFlows"
			@update:installable="setInstallable"
			@update:offline="setOffline" />
		<DeleteAppDialog
			:open="deleteOpen"
			:appName="(obApp && (obApp.name || obApp.slug)) || ''"
			:busy="deleting"
			@update:open="deleteOpen = $event"
			@confirm="deleteApp" />
		<PermissionsModal
			:open="permissionsOpen"
			:application="obApp"
			:availableGroups="availableGroups"
			@update:open="permissionsOpen = $event"
			@save="onPermissionsSave" />
		<PermissionHistoryModal
			v-if="obApp"
			:open="historyOpen"
			:applicationUuid="obAppUuid"
			@update:open="historyOpen = $event" />
		<ChangeHistoryModal
			v-if="changeHistoryOpen && obApp && obApp.slug"
			:open="changeHistoryOpen"
			:slug="obApp.slug"
			@update:open="changeHistoryOpen = $event" />
		<CopyAppDialog
			v-if="copyOpen && obApp"
			:open="copyOpen"
			:application="obApp"
			@close="copyOpen = false"
			@copied="onCopied" />
		<SaveAsTemplateDialog
			v-if="saveTemplateOpen && obApp"
			:open="saveTemplateOpen"
			:application="obApp"
			:manifest="saveTemplateManifest"
			:schemas="saveTemplateSchemas"
			:existingTemplates="existingTemplates"
			@update:open="saveTemplateOpen = $event"
			@saved="onTemplateSaved" />
	</div>
</template>

<script>
// The action cluster names its icons as STRINGS in the CnActionButtons
// descriptors, resolved by CnIcon through the registry src/icons.js fills — so
// this file imports no icon components of its own any more.
import { CnActionButtons } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import { defineAsyncComponent } from 'vue'
import DeleteAppDialog from '../dialogs/DeleteAppDialog.vue'
import SaveAsTemplateDialog from '../dialogs/SaveAsTemplateDialog.vue'
import AppSettingsModal from '../modals/AppSettingsModal.vue'
import ChangeHistoryModal from '../modals/ChangeHistoryModal.vue'
import CopyAppDialog from '../modals/CopyAppDialog.vue'
import GitHubSyncModal from '../modals/GitHubSyncModal.vue'
import PermissionHistoryModal from '../modals/PermissionHistoryModal.vue'
import PermissionsModal from '../modals/PermissionsModal.vue'
import SupportEditorModal from '../modals/SupportEditorModal.vue'
import { openPromoteDialog, promoteDialog } from '../composables/usePromoteDialog.js'
import { useRegisterPicker } from '../composables/useRegisterPicker.js'
import { getCurrentUserGroups } from '../composables/useRole.js'
import applicationContext from '../mixins/applicationContext.js'
import { buildVersionedRoute } from '../router/helpers.js'
import { appI18n, withLanguages } from '../services/appLanguages.js'
import { fetchProductionRegister } from '../services/appRegister.js'
import {
	demoRecordCount,
	fillDemoRecords,
	fillMessage,
	removeDemoRecords,
	removeMessage,
} from '../services/demoRecords.js'
import { withOffline } from '../services/offlineManifest.js'
import {
	loadSharedFlowOptions,
	withSharedGroup,
} from '../services/sharedAutomations.js'

// Vue 3 requires `defineAsyncComponent()` around a lazy import. The bare
// `() => import(…)` form is Vue 2 syntax: Vue 3 accepts a plain function as a
// FUNCTIONAL component, so this was registered as a component whose render
// function returns a Promise — it rendered nothing, with no error and no
// warning. The Export button set `exportOpen = true`, the `v-if` passed, and
// still no dialog ever appeared: Export was dead for every user of the app
// detail page. This is the only such import left in src/; every sibling dialog
// here is imported eagerly.
const ExportDialog = defineAsyncComponent(
	() => import('../dialogs/ExportDialog.vue'),
)

const OR_TEMPLATES = '/apps/openregister/api/objects/buildiq/application-template'

/**
 * The descriptors of the rows whose gate is truthy, in row order. A row is
 * `[gate, build]`; `build` returns one descriptor or an array of them and is
 * only called for a shown row.
 *
 * @param {Array<Array>} rows The gated rows.
 * @return {Array<object>} The shown descriptors.
 */
function shownEntries(rows) {
	return rows.filter(([shown]) => shown).flatMap(([, build]) => build())
}

/**
 * The first truthy value of a list, or `''` when none is.
 *
 * @param {Array} values Candidate values, in order of preference.
 * @return {string}
 */
function firstTruthy(values) {
	return values.find(Boolean) || ''
}

/**
 * The server's detail of a failed request, else the error message, else the
 * error itself.
 *
 * @param {Error} e The rejected request.
 * @return {string|Error}
 */
function failureDetail(e) {
	return (
		(e.response && e.response.data && e.response.data.detail) || e.message || e
	)
}

/**
 * The version rows of a versions response (a bare array or `{ results }`).
 *
 * @param {Array|object|null} data The response body.
 * @return {Array<object>}
 */
function versionList(data) {
	if (Array.isArray(data)) {
		return data
	}
	return data && data.results ? data.results : []
}

/**
 * The flows of a flows response (`results`, `items` or a bare list).
 *
 * @param {Array|object} data The response body.
 * @return {Array<object>}
 */
function flowList(data) {
	return data.results || data.items || data || []
}

/**
 * The app version's schemas as "Run on" options: label by title, value by slug.
 *
 * @param {Array<object>} schemas The register's schemas.
 * @return {Array<{label: string, value: string}>}
 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-bound-flow-declares-where-it-runs-req-bqsf-001
 */
function schemaOptions(schemas) {
	return (Array.isArray(schemas) ? schemas : [])
		.filter((schema) => schema && schema.slug)
		.map((schema) => ({
			label: schema.title || schema.slug,
			value: schema.slug,
		}))
}

/**
 * A flow as a picker option. Label by NAME, value by UUID: the binding is a
 * UUID because the Flow entity has no slug, and a UUID in a picker is
 * unreadable.
 *
 * @param {object} flow The flow record.
 * @return {{label: string, value: string}}
 */
function toFlowOption(flow) {
	return {
		label: flow.name || flow.uuid,
		value: flow.uuid || (flow['@self'] && flow['@self'].id),
	}
}

/**
 * The toast shown after a publish or unpublish.
 *
 * @param {boolean} shouldPublish Whether the app was published.
 * @return {string}
 */
function publishToast(shouldPublish) {
	return shouldPublish
		? t('buildiq', 'App published. It now appears in the app menu.')
		: t('buildiq', 'App unpublished and removed from the app menu.')
}

/**
 * The error shown after a failed publish or unpublish.
 *
 * @param {boolean} shouldPublish Whether a publish was attempted.
 * @param {string|Error} detail The failure detail.
 * @return {string}
 */
function publishFailure(shouldPublish, detail) {
	return shouldPublish
		? `${t('buildiq', 'Publish failed')}: ${detail}`
		: `${t('buildiq', 'Unpublish failed')}: ${detail}`
}

/**
 * The manifest an Application record carries itself, else `{}`.
 *
 * @param {object} app The Application record.
 * @return {object}
 */
function recordManifest(app) {
	return app.manifest || (app.currentVersion && app.currentVersion.manifest) || {}
}

export default {
	name: 'ApplicationDetailActions',
	components: {
		CnActionButtons,
		PermissionsModal,
		ChangeHistoryModal,
		PermissionHistoryModal,
		AppSettingsModal,
		SupportEditorModal,
		GitHubSyncModal,
		DeleteAppDialog,
		SaveAsTemplateDialog,
		CopyAppDialog,
		ExportDialog,
	},

	mixins: [applicationContext],

	props: {
		/**
		 * CnDetailPage's own record-edit opener, handed down through its
		 * `#actions` slot scope. Lets Edit live inside this component's action
		 * cluster instead of as a separate button beside it; the manifest sets
		 * `showEditAction: false` so the page renders none of its own.
		 */
		openEditForm: {
			type: Function,
			default: null,
		},
	},

	data() {
		return {
			// Whether OpenRegister's multitenancy is on, so the settings can
			// offer the organisation scope (REQ-BQOS-001).
			organisationScopeAvailable:
				loadState('buildiq', 'organisationScopeAvailable', false) === true,

			versions: [],
			publishing: false,
			deleting: false,
			githubOpen: false,
			settingsOpen: false,
			// experience-multilingual-apps: the active version's languages,
			// read from its manifest when the settings modal opens.
			appLanguages: { sourceLanguage: '', languages: [] },
			savingLanguages: false,
			// Whether this instance lets apps work offline (REQ-BQOM-002), and
			// the active version's offline block, read when the settings open.
			offlineAllowed:
				loadState('buildiq', 'offlineAppsAllowed', false) === true,

			offlineBlock: null,
			// The support-note editor mutates a working manifest copy in place
			// and emits `close`, so it needs its own copy to edit and a flag to
			// mount it. Held here rather than in the modal so a cancel simply
			// drops the copy.
			supportOpen: false,
			supportWorkingManifest: null,
			// Every flow on the instance, as picker options. Loaded lazily when
			// the settings modal opens — see onSettingsOpen().
			availableFlows: [],
			loadingFlows: false,
			// The app version's schemas as "Run on" options (REQ-BQSF-001),
			// loaded with the flows when the settings modal opens.
			flowSchemas: [],
			deleteOpen: false,
			permissionsOpen: false,
			historyOpen: false,
			changeHistoryOpen: false,
			exportOpen: false,
			saveTemplateOpen: false,
			copyOpen: false,
			saveTemplateLoading: false,
			saveTemplateManifest: null,
			saveTemplateSchemas: [],
			existingTemplates: [],
			toast: '',
			error: '',
			promoteDialog,
		}
	},

	computed: {
		/**
		 * The app's slug, '' before it is loaded.
		 *
		 * @return {string} The slug.
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-be-shared-with-other-apps-req-bqsf-003
		 */
		obAppSlug() {
			return (this.obApp && this.obApp.slug) || ''
		},

		/**
		 * The whole action cluster as CnActionButtons descriptors, in the order
		 * they should appear: Open app (primary, with the version list as its
		 * chevron), then the app-level actions, then the chrome editors, then
		 * Edit last so it collapses before anything the app owns.
		 *
		 * Built here rather than declared in the manifest because each one
		 * drives this component's own modals and the applicationContext mixin's
		 * gating — `onSelect` is the hook for exactly that. The `v-if`s the old
		 * markup carried become plain filters, so a non-owner still simply sees
		 * fewer entries.
		 *
		 * @return {Array<object>} Descriptors for CnActionButtons.
		 *
		 * @spec exclude assembles the already-specified actions (`canPublish`,
		 * `publish`, `builderUrl`, `onPermissionsSave`) into descriptors
		 */
		actionDescriptors() {
			const isOwner = this.obAppRole === 'owner'

			return shownEntries([
				[Boolean(this.builderUrl), () => this.openAppDescriptor()],

				// ── Meant to stay BUTTONS, Edit last ──
				// CnActionButtons promotes the first N collapsible entries in
				// declaration order, so this block IS the inline set: whatever sits
				// here is what the header shows beside `···`. Both entries are
				// conditional (isOwner, openEditForm), so a non-owner promotes
				// whatever comes next instead — keep Edit at the end of the block
				// regardless, since that is what puts it immediately left of the
				// trigger whenever it is present. With the never-collapsed "Open
				// app" the owner case makes three buttons in the header.
				[
					isOwner,
					() => ({
						id: 'app-settings-action',
						label: t('buildiq', 'Settings'),
						icon: 'CogOutline',
						onSelect: () => this.onSettingsOpen(true),
					}),
				],
				[
					typeof this.openEditForm === 'function',
					() => ({
						id: 'app-edit-record',
						label: t('buildiq', 'Edit'),
						icon: 'PencilOutline',
						onSelect: () => this.openEditForm(),
					}),
				],

				// ── Everything below collapses into the `···` menu ──
				[this.canEditVersions, () => this.versionEditorDescriptors()],
				[
					isOwner,
					() => ({
						id: 'app-permissions',
						label: t('buildiq', 'Manage permissions'),
						icon: 'AccountMultipleOutline',
						onSelect: () => {
							this.permissionsOpen = true
						},
					}),
				],
				[
					this.canSaveAsTemplate,
					() => ({
						id: 'app-save-as-template',
						label: this.saveTemplateLoading
							? t('buildiq', 'Preparing…')
							: t('buildiq', 'Save as template'),
						icon: 'ContentSaveOutline',
						onSelect: () => this.openSaveAsTemplate(),
					}),
				],
				...this.demoRecordEntries(),
				[
					this.canCopyApp,
					() => ({
						id: 'app-copy',
						label: t('buildiq', 'Copy app'),
						icon: 'ContentCopy',
						onSelect: () => {
							this.copyOpen = true
						},
					}),
				],
				[
					this.obApp && this.obApp.slug,
					() => ({
						id: 'app-github',
						label: t('buildiq', 'GitHub'),
						icon: 'Github',
						onSelect: () => {
							this.githubOpen = true
						},
					}),
				],
				// REQ-BQCV-014: anyone with a role on the app reads who changed it.
				[
					Boolean(this.obApp && this.obApp.slug)
						&& ['owner', 'editor', 'viewer'].includes(this.obAppRole),
					() => ({
						id: 'app-change-history',
						label: t('buildiq', 'Change history'),
						icon: 'History',
						onSelect: () => {
							this.changeHistoryOpen = true
						},
					}),
				],
				[
					isOwner,
					() => ({
						id: 'app-permission-history',
						label: t('buildiq', 'Permission history'),
						icon: 'History',
						onSelect: () => {
							this.historyOpen = true
						},
					}),
				],
				[
					this.canEditVersions,
					() => ({
						id: 'app-edit-support',
						label: t('buildiq', 'Support & donation'),
						icon: 'HeartOutline',
						onSelect: () => this.openSupportEditor(),
					}),
				],
				[
					true,
					() => ({
						id: 'app-export',
						label: t('buildiq', 'Export'),
						icon: 'TrayArrowDown',
						onSelect: () => {
							this.exportOpen = true
						},
					}),
				],
				[
					true,
					() => ({
						id: 'app-documentation',
						label: t('buildiq', 'Documentation'),
						icon: 'HelpCircleOutline',
						href: 'https://buildiq.conduction.nl',
						target: '_blank',
					}),
				],
				[
					isOwner,
					() => ({
						id: 'app-delete',
						label: t('buildiq', 'Delete'),
						icon: 'DeleteOutline',
						variant: 'error',
						onSelect: () => {
							this.deleteOpen = true
						},
					}),
				],
			])
		},

		/**
		 * URL of the app's own manifest runtime (the nested CnAppRoot host at
		 * /builder/{slug}). Shown as the primary "Open app" action whenever the
		 * app slug is known. Top-level URL — the runtime is a sibling route.
		 *
		 * @return {string}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		builderUrl() {
			if (!this.obApp || !this.obApp.slug) {
				return ''
			}
			// Open the version selected in the header pills (`?_version=`),
			// not always production.
			const selected = this.selectedVersion
			if (selected) {
				return this.versionUrl(selected)
			}
			return generateUrl(`/apps/buildiq/builder/${this.obApp.slug}`)
		},

		/**
		 * The version the header pills selected, from `?_version=`, once the
		 * version list knows it.
		 *
		 * @return {object|null}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		selectedVersion() {
			const slug =
				(this.$route && this.$route.query && this.$route.query._version)
				|| ''
			if (!slug) {
				return null
			}
			return this.versions.find((v) => v.slug === slug) || null
		},

		/**
		 * "Save as template" is offered to owners and editors only — same
		 * rbac source of truth as the edit actions (REQ-SAT-001).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/save-as-template/spec.md
		 */
		canSaveAsTemplate() {
			return this.obAppRole === 'owner' || this.obAppRole === 'editor'
		},

		/**
		 * "Copy app" is offered to an owner or editor who is a Nextcloud
		 * administrator: the copy provisions a register, which the server
		 * refuses anyone else (REQ-BQCP-002).
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-apps-copy-app-and-page/specs/copy-app-page-and-form/spec.md#requirement-copying-an-app-has-the-gates-of-cloning-a-template-req-bqcp-002
		 */
		canCopyApp() {
			return (
				this.canSaveAsTemplate
				&& !!(this.obApp && this.obApp.slug)
				&& getCurrentUserGroups().includes('admin')
			)
		},

		/**
		 * Whether the caller may edit versions (owner / editor) — gates the
		 * per-version Edit entries in the Open-a-version chevron.
		 *
		 * @return {boolean}
		 */
		canEditVersions() {
			return this.obAppRole === 'owner' || this.obAppRole === 'editor'
		},

		/**
		 * The current production version UUID (handles string + inline-object).
		 *
		 * @return {string}
		 */
		productionUuid() {
			const pv = this.obApp && this.obApp.productionVersion
			if (!pv) {
				return ''
			}
			return typeof pv === 'string' ? pv : firstTruthy([pv.uuid, pv.id])
		},

		/**
		 * Versions offered in the Open-a-version chevron — non-archived, with the
		 * production version first (decision 4: archived hidden by default).
		 *
		 * @return {Array<object>}
		 */
		openableVersions() {
			return this.versions
				.filter((v) => (v.status || 'draft') !== 'archived')
				.slice()
				.sort(
					(a, b) =>
						(this.isProductionVersion(b) ? 1 : 0)
						- (this.isProductionVersion(a) ? 1 : 0),
				)
		},

		/**
		 * Non-archived versions that have a next version to promote into.
		 *
		 * @return {Array<object>}
		 *
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		promotableVersions() {
			return this.openableVersions.filter((v) => Boolean(v.promotesTo))
		},

		/**
		 * Group ids selectable in the permissions modal (current user's groups
		 * unioned with any already-referenced principals).
		 *
		 * @return {Array<string>}
		 */
		availableGroups() {
			const perms = (this.obApp && this.obApp.permissions) || {}
			const gids = new Set(getCurrentUserGroups())
			;['owners', 'editors', 'viewers'].forEach((b) => {
				if (Array.isArray(perms[b])) {
					perms[b].forEach((g) => gids.add(g))
				}
			})
			return Array.from(gids)
		},
	},

	watch: {
		/**
		 * Reload the version list after a promotion.
		 *
		 * @return {void}
		 */
		'promoteDialog.promotedAt': function () {
			this.loadVersions()
		},

		'obApp.slug': {
			immediate: true,
			/**
			 * Load the app's versions for the Open-a-version chevron once the
			 * slug resolves.
			 *
			 * @param {string} slug The app slug.
			 * @return {void}
			 */
			handler(slug) {
				if (slug) {
					this.loadVersions()
				}
			},
		},
	},

	methods: {
		/**
		 * The primary "Open app" entry, with one open (and, for an editor,
		 * one edit) child per openable version.
		 *
		 * @return {object} Descriptor for CnActionButtons.
		 *
		 * @spec exclude assembles the already-specified `builderUrl` and version links into a descriptor
		 */
		openAppDescriptor() {
			return {
				id: 'open-app',
				label: t('buildiq', 'Open app'),
				icon: 'OpenInNew',
				variant: 'primary',
				href: this.builderUrl,
				target: '_blank',
				childrenLabel: t('buildiq', 'Open a version'),
				children: this.openableVersions.flatMap((v) => [
					{
						id: `open-${v.slug}`,
						label: this.versionLabel(v),
						icon: 'OpenInNew',
						href: this.versionUrl(v),
						target: '_blank',
					},
					...(this.canEditVersions
						? [
								{
									id: `edit-${v.slug}`,
									label: t('buildiq', 'Edit {name}', {
										name: this.versionLabel(v),
									}),
									icon: 'PencilRulerOutline',
									onSelect: () => this.editVersion(v),
								},
							]
						: []),
				]),
			}
		},

		/**
		 * The version editor entries: one Promote per promotable version, then
		 * the setup wizard, walkthrough and automations editors.
		 *
		 * @return {Array<object>} Descriptors for CnActionButtons.
		 *
		 * @spec exclude assembles the already-specified promote and editor openers into descriptors
		 */
		versionEditorDescriptors() {
			return [
				// One Promote entry per version that has a next version.
				...this.promotableVersions.map((v) => ({
					id: `app-promote-${v.slug}`,
					label: t('buildiq', 'Promote {name}', {
						name: this.versionLabel(v),
					}),
					icon: 'ArrowUpBoldCircleOutline',
					onSelect: () => this.promoteVersion(v),
				})),
				{
					id: 'app-edit-setup',
					label: t('buildiq', 'Setup wizard'),
					icon: 'MapMarkerPath',
					onSelect: () => this.openWalkthroughDesigner('setup'),
				},
				{
					id: 'app-edit-walkthrough',
					label: t('buildiq', 'Walkthrough'),
					icon: 'MapMarkerPath',
					onSelect: () => this.openWalkthroughDesigner('walkthrough'),
				},
				{
					id: 'app-automations',
					label: t('buildiq', 'Automations'),
					icon: 'Sitemap',
					onSelect: () => this.openAutomations(),
				},
				{
					id: 'app-business-rules',
					label: t('buildiq', 'Business rules'),
					icon: 'ScaleBalance',
					onSelect: () => this.openBusinessRules(),
				},
				{
					id: 'app-agents',
					label: t('buildiq', 'Agents'),
					icon: 'RobotOutline',
					onSelect: () => this.openAgents(),
				},
			]
		},

		/**
		 * Load the app's ApplicationVersion rows for the Open-a-version chevron.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/version-lifecycle-ui/spec.md
		 */
		async loadVersions() {
			if (!this.obApp || !this.obApp.slug) {
				this.versions = []
				return
			}
			try {
				this.versions = await this.fetchVersions()
			} catch (e) {
				this.versions = []
			}
		},

		/**
		 * Fetch the app's ApplicationVersion rows.
		 *
		 * @return {Promise<Array<object>>}
		 */
		async fetchVersions() {
			const url = generateUrl(
				'/apps/buildiq/api/applications/{slug}/versions',
				{ slug: this.obApp.slug },
			)
			const { data } = await axios.get(url)
			return versionList(data)
		},

		/**
		 * The own UUID of a version row (`id` or the `@self` envelope).
		 *
		 * @param {object} v The version row.
		 * @return {string}
		 */
		versionRowUuid(v) {
			if (!v) {
				return ''
			}
			const self = v['@self'] || {}
			return firstTruthy([v.id, self.id, self.uuid, v.uuid])
		},

		/**
		 * Whether a version row is the current production version.
		 *
		 * @param {object} v The version row.
		 * @return {boolean}
		 */
		isProductionVersion(v) {
			return (
				!!this.productionUuid
				&& this.versionRowUuid(v) === this.productionUuid
			)
		},

		/**
		 * Human label for a version in the chevron (name + semver + marker).
		 *
		 * @param {object} v The version row.
		 * @return {string}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		versionLabel(v) {
			const name = (v && (v.name || v.slug)) || ''
			const semver = v && v.semver ? ` (${v.semver})` : ''
			const prod = this.isProductionVersion(v)
				? ` — ${t('buildiq', 'Production')}`
				: ''
			return `${name}${semver}${prod}`
		},

		/**
		 * A version's URL in the live shell — production at the canonical URL,
		 * any other via `?_version=` (RBAC-gated server-side). Fed to the action
		 * descriptor's `href`, so the entry is a real link.
		 *
		 * @param {object} v The version row.
		 * @return {string|null} The URL, or null when there is no app slug.
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		versionUrl(v) {
			if (!this.obApp || !this.obApp.slug) {
				return null
			}
			const base = generateUrl(`/apps/buildiq/builder/${this.obApp.slug}`)
			return this.isProductionVersion(v)
				? base
				: `${base}?_version=${encodeURIComponent(v.slug)}`
		},

		/**
		 * Edit a version in the page designer, scoped via `?_version=` for
		 * non-production versions.
		 *
		 * Routed, not `window.location.href`: `/builder/{slug}/pages` is the SPA's
		 * own PageDesigner route, so the hard navigation only bought a full
		 * reload — which also silently ended any in-progress walkthrough.
		 *
		 * @param {object} v The version row.
		 * @return {void}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		editVersion(v) {
			if (!this.obApp || !this.obApp.slug) {
				return
			}
			this.$router
				.push(
					buildVersionedRoute(
						'PageDesigner',
						{ slug: this.obApp.slug },
						this.isProductionVersion(v) ? undefined : v.slug,
					),
				)
				.catch(() => {})
		},

		/**
		 * Open the promotion dialog for a version (the page header mounts it).
		 *
		 * @param {object} v The version row.
		 * @return {void}
		 *
		 * @spec openspec/specs/version-promotion/spec.md
		 */
		promoteVersion(v) {
			openPromoteDialog({ sourceVersion: v, application: this.obApp })
		},

		/**
		 * Publish or unpublish the app (owner-only, enforced again server-side).
		 * Publishing makes it appear in the Nextcloud app menu.
		 *
		 * @param {boolean} shouldPublish True to publish, false to unpublish.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		async setPublished(shouldPublish) {
			if (this.obAppRole !== 'owner' || !this.obApp || this.publishing) {
				return
			}
			this.publishing = true
			this.toast = ''
			this.error = ''
			try {
				await this.publishAndRefresh(shouldPublish)
			} catch (e) {
				this.error = publishFailure(shouldPublish, failureDetail(e))
			} finally {
				this.publishing = false
			}
		},

		/**
		 * POST the publish or unpublish action, refetch the app and show the
		 * outcome toast.
		 *
		 * @param {boolean} shouldPublish True to publish, false to unpublish.
		 * @return {Promise<void>}
		 */
		async publishAndRefresh(shouldPublish) {
			const action = shouldPublish ? 'publish' : 'unpublish'
			await axios.post(
				generateUrl(
					`/apps/buildiq/api/applications/${this.obAppUuid}/${action}`,
				),
				{},
			)
			// Force a refetch — the `object` prop snapshot still carries the
			// pre-publish status, so the default load path would keep the
			// toggle/badge stale until a full page reload.
			await this.obLoadApp(true)
			this.toast = publishToast(shouldPublish)
		},

		/**
		 * Toggle per-user manifest overrides on the app.
		 *
		 * @param {boolean} allow Whether to allow per-user overrides.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		async setAllowOverrides(allow) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp({ allowUserOverrides: allow })
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			}
		},

		/**
		 * Persist the app's embedding setting (apps-embed-in-other-sites):
		 * owners only, like the other app settings.
		 *
		 * @param {{enabled: boolean, origins: string[]}} embed The setting.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/archive/2026-11-24-apps-embed-in-other-sites/specs/app-embedding/spec.md#requirement-a-maker-switches-embedding-on-and-lists-the-allowed-sites-req-bqem-001
		 */
		async setEmbed(embed) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp({ embed })
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			}
		},

		/**
		 * Set the app's organisation scope, `holder` or `all` (owners only).
		 *
		 * @param {string} scope The new scope.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-an-app-has-an-organisation-scope-req-bqos-001
		 */
		async setOrganisationScope(scope) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp({ organisationScope: scope })
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			}
		},

		/**
		 * Persist an add/remove/edit of the app's `dataRegisters` bindings
		 * from the settings modal — same shape as `setAllowOverrides()`
		 * (data-registers-runtime task 5.2).
		 *
		 * @param {Array<{register: string, label?: string}>} dataRegisters The full updated bindings array.
		 * @return {Promise<void>}
		 */
		/**
		 * Open/close the settings modal, loading the flow list on the way in.
		 *
		 * Loaded lazily rather than with the page: most visits never open
		 * settings, and an instance can hold many flows (86 on one dev box).
		 *
		 * @param {boolean} open Whether the modal is opening.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		/**
		 * Open the support-note editor.
		 *
		 * `CnEditSupportModal` edits `manifest.support` in place on a working
		 * copy, so this resolves the app's manifest first and hands over a
		 * clone. Editing a clone means cancelling costs nothing: the copy is
		 * simply dropped.
		 *
		 * The manifest is resolved from the ACTIVE VERSION through the app's
		 * own endpoint, not read off the Application record, because an
		 * Application carries no manifest — it lives on the ApplicationVersion.
		 * Reading `obApp.manifest` yields undefined and opens the editor on an
		 * empty object.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/archive/2026-11-24-apps-support-note-editor-saves/specs/support-note/spec.md#requirement-the-support-editor-saves-the-note-to-the-apps-manifest-req-bqsn-001
		 */
		async openSupportEditor() {
			if (!this.obApp || !this.obApp.slug) {
				return
			}

			this.error = ''
			try {
				const url = generateUrl(
					`/apps/buildiq/api/applications/${encodeURIComponent(this.obApp.slug)}/manifest`,
				)
				const { data } = await axios.get(url)
				this.supportWorkingManifest = JSON.parse(JSON.stringify(data || {}))
				this.supportOpen = true
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to load settings')}: ${e.message || e}`
			}
		},

		/**
		 * Close the support-note editor and drop the working copy.
		 *
		 * Reached after a successful save or a cancel; a failed save keeps
		 * the editor open (SupportEditorModal swallows that close).
		 *
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-11-24-apps-support-note-editor-saves/specs/support-note/spec.md#requirement-the-support-editor-saves-the-note-to-the-apps-manifest-req-bqsn-001
		 */
		onSupportClose() {
			this.supportOpen = false
			this.supportWorkingManifest = null
		},

		/**
		 * Say why the support note was not saved; the editor and its working copy stay.
		 *
		 * @param {Error} e The rejected save.
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-11-24-apps-support-note-editor-saves/specs/support-note/spec.md#requirement-a-failed-save-keeps-the-editor-open-req-bqsn-002
		 */
		onSupportFailed(e) {
			this.error = t('buildiq', 'Could not save the support note: {reason}', {
				reason: String(failureDetail(e)),
			})
		},

		/**
		 * Open the walkthrough designer for this app, on a chosen tab.
		 *
		 * The designer is a page (`WalkthroughDesigner` at
		 * `/builder/:slug/walkthrough`), not a modal, so this routes rather
		 * than opening a dialog. It hosts BOTH editors: the guided tour and
		 * the first-run setup wizard. `?mode=setup` selects the latter, so the
		 * Setup wizard button lands on its own tab rather than on the
		 * walkthrough with the user left to find it.
		 *
		 * @param {string} mode Which tab to open, `walkthrough` or `setup`.
		 *
		 * @return {void}
		 *
		 * @spec exclude routes to an existing page, no new behaviour
		 */
		openWalkthroughDesigner(mode) {
			const slug = this.obApp && this.obApp.slug
			if (!slug) {
				return
			}

			this.$router
				.push({
					name: 'WalkthroughDesigner',
					params: { slug },
					query: mode === 'setup' ? { mode: 'setup' } : {},
				})
				.catch(() => {})
		},

		/**
		 * Open the automations page for this app, on the version the header
		 * pills have selected.
		 *
		 * The page has no menu entry of its own: automations belong to an app,
		 * so they are reached from the app. Until this action existed the page
		 * could only be reached by typing its URL, which is why an app's
		 * automations were invisible from the app itself.
		 *
		 * @return {void}
		 *
		 * @spec exclude routes to an existing page, no new behaviour
		 */
		openAutomations() {
			const slug = this.obApp && this.obApp.slug
			if (!slug) {
				return
			}

			const query = this.automationsQuery(slug)
			this.$router.push({ name: 'Automations', query }).catch(() => {})
		},

		/**
		 * Open the business rules page with this app preselected: the rule
		 * sets this app owns and the global ones.
		 *
		 * Like automations, the page has no menu entry of its own; rules
		 * belong to an app and are reached from it.
		 *
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-the-app-leads-to-its-business-rules-req-bqar-008
		 */
		openBusinessRules() {
			const slug = this.obApp && this.obApp.slug
			if (!slug) {
				return
			}

			this.$router
				.push({ name: 'BusinessRules', query: { app: slug } })
				.catch(() => {})
		},

		/**
		 * Open the Agents page on this app (REQ-BQAG-003).
		 *
		 * Like automations, agents belong to an app and have no menu entry of
		 * their own, so the app is the way in. The page preselects the app
		 * named in `?app=`.
		 *
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-11-20-ai-agents-knowledge-and-run-trace/specs/agent-workspace/spec.md#requirement-the-app-detail-page-leads-to-its-agents-req-bqag-003
		 */
		openAgents() {
			const slug = this.obApp && this.obApp.slug
			if (!slug) {
				return
			}

			this.$router
				.push({ name: 'Agents', query: { applicationSlug: slug } })
				.catch(() => {})
		},

		/**
		 * The automations route query: the app, plus the version the header
		 * pills have selected.
		 *
		 * @param {string} slug The app slug.
		 * @return {object}
		 */
		automationsQuery(slug) {
			const query = { app: slug }
			const selected = this.selectedVersion
			if (selected) {
				query.version = selected.slug || selected.id
			}
			return query
		},

		/**
		 * Track the settings modal's open state and load the flow list once.
		 *
		 * The flows are fetched lazily rather than with the rest of the page:
		 * they are only ever read inside this modal, and most visits to an
		 * application never open it. The three guards make the fetch happen
		 * exactly once — not on close, not when a previous open already
		 * filled the list, and not while a request is still in flight.
		 *
		 * @param {boolean} open Whether the settings modal is now open.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-be-shared-with-other-apps-req-bqsf-003
		 */
		async onSettingsOpen(open) {
			this.settingsOpen = open
			if (open && this.offlineAllowed) {
				this.loadOfflineBlock()
			}
			if (!open || this.availableFlows.length || this.loadingFlows) {
				return
			}

			this.loadingFlows = true
			try {
				const [flows, schemas, shared] = await Promise.all([
					this.fetchFlowOptions(),
					this.loadTemplateSchemas().catch(() => []),
					// Shared automations of other apps join the picker (REQ-BQSF-003).
					loadSharedFlowOptions(this.obAppSlug),
				])
				this.availableFlows = withSharedGroup(
					flows,
					shared,
					t('buildiq', 'Shared automations'),
				)
				this.flowSchemas = schemaOptions(schemas)
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to load flows')}: ${e.message || e}`
			} finally {
				this.loadingFlows = false
			}
		},

		/**
		 * The active version's manifest, as the app's own endpoint returns it.
		 *
		 * @return {Promise<object>} The manifest.
		 */
		async fetchActiveManifest() {
			const { data } = await axios.get(
				generateUrl(
					`/apps/buildiq/api/applications/${encodeURIComponent(this.obApp.slug)}/manifest`,
				),
			)
			return data && typeof data === 'object' ? data : {}
		},

		/**
		 * Read the languages the active version offers, for the settings modal.
		 * An app that never set any shows the viewer's language as written.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-experience-multilingual-apps/specs/app-interface-languages/spec.md#requirement-a-maker-sets-the-app-s-languages-req-bqml-001
		 */
		async loadLanguages() {
			if (!this.obApp || !this.obApp.slug) {
				return
			}
			try {
				const i18n = appI18n(await this.fetchActiveManifest())
				this.appLanguages = {
					sourceLanguage: i18n.sourceLanguage,
					languages: i18n.languages,
				}
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to load settings')}: ${e.message || e}`
			}
		},

		/**
		 * Persist the app's languages into the active version's manifest
		 * (owner or editor). A removed language's translations go with it.
		 *
		 * Read-modify-write on the freshest manifest, so a concurrent edit to
		 * pages or menu is not overwritten with a stale copy.
		 *
		 * @param {{sourceLanguage: string, languages: string[]}} next The languages.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-experience-multilingual-apps/specs/app-interface-languages/spec.md#requirement-a-maker-sets-the-app-s-languages-req-bqml-001
		 */
		async setLanguages(next) {
			if (!this.canSaveAsTemplate || !this.obApp || !this.obApp.slug) {
				return
			}
			this.error = ''
			this.savingLanguages = true
			try {
				const manifest = withLanguages(
					await this.fetchActiveManifest(),
					next,
				)
				await axios.put(
					generateUrl(
						`/apps/buildiq/api/applications/${encodeURIComponent(this.obApp.slug)}/manifest`,
					),
					{ manifest },
				)
				const i18n = appI18n(manifest)
				this.appLanguages = {
					sourceLanguage: i18n.sourceLanguage,
					languages: i18n.languages,
				}
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			} finally {
				this.savingLanguages = false
			}
		},

		/**
		 * Fetch the flows as picker options, dropping flows without a UUID.
		 *
		 * @return {Promise<Array<{label: string, value: string}>>}
		 */
		async fetchFlowOptions() {
			const { data } = await axios.get(
				generateUrl('/apps/openregister/api/flows'),
			)
			return flowList(data)
				.map(toFlowOption)
				.filter((option) => !!option.value)
		},

		/**
		 * The "Fill with demo records" and "Remove demo records" entries, for
		 * an owner or editor of an app with an id (REQ-BQCV-030). Remove is
		 * offered only while the app lists demo records.
		 *
		 * @return {Array<Array>} `[shown, descriptor]` pairs for `shownEntries`.
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/application-creation-wizard/spec.md#requirement-a-maker-fills-a-new-app-with-demo-records-req-bqcv-030
		 */
		demoRecordEntries() {
			const allowed = this.canEditVersions && Boolean(this.obAppUuid)
			return [
				[
					allowed,
					() => ({
						id: 'app-demo-records-fill',
						label: t('buildiq', 'Fill with demo records'),
						icon: 'DatabasePlusOutline',
						onSelect: () =>
							this.onDemoRecords(fillDemoRecords, fillMessage),
					}),
				],
				[
					allowed && demoRecordCount(this.obApp) > 0,
					() => ({
						id: 'app-demo-records-remove',
						label: t('buildiq', 'Remove demo records'),
						icon: 'DatabaseRemoveOutline',
						onSelect: () =>
							this.onDemoRecords(removeDemoRecords, removeMessage),
					}),
				],
			]
		},

		/**
		 * Fill or remove the demo records, show the outcome, and re-read the app
		 * so its list of demo records is current.
		 *
		 * @param {Function} request `fillDemoRecords` or `removeDemoRecords`.
		 * @param {Function} message The outcome message for the answer.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/application-creation-wizard/spec.md#requirement-a-maker-fills-a-new-app-with-demo-records-req-bqcv-030
		 */
		async onDemoRecords(request, message) {
			this.error = ''
			try {
				this.toast = message(await request(this.obAppUuid))
				await this.obLoadApp(true)
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to change the demo records')}: ${e.message || e}`
			}
		},

		/**
		 * Persist the app's `flows` bindings from the settings modal.
		 *
		 * @param {Array<{flow: string, label?: string}>} flows The full updated bindings array.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		async setFlows(flows) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp({ flows })
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
				return
			}
			await this.wireFlows()
		},

		/**
		 * Have the server save, publish and bind the wrapper flows of the
		 * bindings' "Run on" entries, and take the bindings it answers with,
		 * wrappers included, so the next save carries them (REQ-BQSF-002).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-binding-runs-the-flow-on-the-apps-records-req-bqsf-002
		 */
		async wireFlows() {
			try {
				const { data } = await axios.post(
					generateUrl(
						`/apps/buildiq/api/applications/${encodeURIComponent(this.obAppUuid)}/flow-wrappers`,
					),
				)
				if (data && Array.isArray(data.flows)) {
					this.obApp = { ...this.obApp, flows: data.flows }
				}
				if (data && Array.isArray(data.failed) && data.failed.length) {
					this.error = t(
						'buildiq',
						'Saved, but some "Run on" entries could not be wired. Save again to retry.',
					)
				}
			} catch (e) {
				this.error = `${t('buildiq', 'Saved, but the "Run on" entries could not be wired')}: ${e.message || e}`
			}
		},

		/**
		 * Persist the app's data-register selection (owner only).
		 *
		 * @param {Array<string>} dataRegisters The selected register slugs.
		 * @return {Promise<void>}
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		/**
		 * Persist the Installable section: the installed app's short name and
		 * theme colour, read by the run route's web app manifest. Owner-only.
		 *
		 * @param {{shortName: string, themeColor: string}} installable The section's values.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T02
		 */
		async setInstallable(installable) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			const patch = {
				shortName: String(installable?.shortName || ''),
				themeColor: String(installable?.themeColor || ''),
			}
			if (
				patch.shortName === (this.obApp.shortName || '')
				&& patch.themeColor === (this.obApp.themeColor || '')
			) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp(patch)
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			}
		},

		/**
		 * Read the active version's offline block for the settings' Offline section.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T04
		 */
		async loadOfflineBlock() {
			if (!this.obApp || !this.obApp.slug) {
				return
			}
			try {
				const { data } = await axios.get(
					generateUrl(
						`/apps/buildiq/api/applications/${encodeURIComponent(this.obApp.slug)}/manifest`,
					),
				)
				this.offlineBlock = (data && data.offline) || null
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to load settings')}: ${e.message || e}`
			}
		},

		/**
		 * Save the Offline section into the active version's manifest.
		 *
		 * The manifest is read fresh and only its `offline` block (and the
		 * "Waiting to sync" page that follows the offline forms) is replaced,
		 * so edits made elsewhere since the settings opened are kept.
		 * Owner and editor only, as the manifest endpoint itself checks.
		 *
		 * @param {object|null} offline The new offline block, or null for none.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T04
		 */
		async setOffline(offline) {
			if (!this.obApp || !this.obApp.slug || !this.offlineAllowed) {
				return
			}
			this.error = ''
			try {
				const url = generateUrl(
					`/apps/buildiq/api/applications/${encodeURIComponent(this.obApp.slug)}/manifest`,
				)
				const { data } = await axios.get(url)
				const manifest = withOffline(data || {}, offline)
				await axios.put(url, { manifest })
				this.offlineBlock = manifest.offline || null
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			}
		},

		async setDataRegisters(dataRegisters) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp({ dataRegisters })
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save settings')}: ${e.message || e}`
			}
		},

		/**
		 * Delete the app (Application + versions + per-version registers + routes),
		 * then navigate back to the apps list. Owner-only (enforced server-side
		 * too). When `deleteData` is true the underlying registers and all their
		 * data are wiped too; otherwise that data is preserved.
		 *
		 * @param {boolean} deleteData Whether to also delete all app data.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		async deleteApp(deleteData = false) {
			if (this.obAppRole !== 'owner' || !this.obApp || this.deleting) {
				return
			}
			this.deleting = true
			this.error = ''
			try {
				await this.deleteAndLeave(deleteData)
			} catch (e) {
				this.error = `${t('buildiq', 'Delete failed')}: ${failureDetail(e)}`
			} finally {
				this.deleting = false
			}
		},

		/**
		 * DELETE the app, keeping or wiping its data, then close the dialog
		 * and leave the deleted app.
		 *
		 * @param {boolean} deleteData Whether to also delete all app data.
		 * @return {Promise<void>}
		 */
		async deleteAndLeave(deleteData) {
			await axios.delete(
				generateUrl(`/apps/buildiq/api/applications/${this.obAppUuid}`),
				{
					params: { deleteData: deleteData ? 1 : 0 },
				},
			)
			this.deleteOpen = false
			this.leaveDeletedApp()
		},

		/**
		 * Navigate back to the apps list after the app was deleted.
		 *
		 * @return {void}
		 */
		leaveDeletedApp() {
			if (this.$router) {
				this.$router.push({ name: 'VirtualApps' }).catch(() => {})
			} else {
				window.location.href = generateUrl('/apps/buildiq/applications')
			}
		},

		/**
		 * Persist edited permissions from the permissions modal.
		 *
		 * @param {object} permissions The new permissions block.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		async onPermissionsSave(permissions) {
			if (this.obAppRole !== 'owner' || !this.obApp) {
				return
			}
			this.error = ''
			try {
				await this.obPatchApp({ permissions })
				this.permissionsOpen = false
			} catch (e) {
				this.error = `${t('buildiq', 'Failed to save permissions')}: ${e.message || e}`
			}
		},

		/**
		 * Open the copy once the server made it.
		 *
		 * @param {{uuid: string, slug: string}} created The new app.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-apps-copy-app-and-page/specs/copy-app-page-and-form/spec.md#requirement-a-maker-copies-an-app-req-bqcp-001
		 */
		onCopied(created) {
			this.copyOpen = false
			if (created && created.uuid && this.$router) {
				this.$router.push({
					name: 'VirtualAppDetail',
					params: { objectId: created.uuid },
				})
			}
		},

		/**
		 * Gather the app's manifest + companion schemas + visible templates, then
		 * open the SaveAsTemplateDialog (REQ-SAT-001).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/save-as-template/spec.md
		 */
		async openSaveAsTemplate() {
			if (!this.canSaveAsTemplate || !this.obApp || this.saveTemplateLoading) {
				return
			}
			this.saveTemplateLoading = true
			this.error = ''
			try {
				await this.captureTemplate()
			} catch (e) {
				this.error = `${t('buildiq', 'Could not prepare template capture')}: ${e.message || e}`
			} finally {
				this.saveTemplateLoading = false
			}
		},

		/**
		 * Capture the manifest, companion schemas and visible templates, then
		 * open the dialog.
		 *
		 * @return {Promise<void>}
		 */
		async captureTemplate() {
			this.saveTemplateManifest = await this.resolveTemplateManifest()
			this.saveTemplateSchemas = await this.loadTemplateSchemas()
			this.existingTemplates = await this.loadExistingTemplates()
			this.saveTemplateOpen = true
		},

		/**
		 * The manifest to capture: the app's ACTIVE VERSION manifest from the
		 * endpoint that owns that resolution, else what the record carries.
		 *
		 * @return {Promise<object>}
		 */
		async resolveTemplateManifest() {
			// Resolve the manifest from the app's ACTIVE VERSION, through the
			// endpoint that owns that resolution.
			//
			// This used to read `obApp.manifest`, falling back to
			// `obApp.currentVersion.manifest`. An Application record carries
			// NEITHER: the manifest lives on the ApplicationVersion, and
			// `GET /api/applications` returns no `manifest` and no
			// `currentVersion` for any app — the seeded hello-world included.
			// So the capture always fell through to `{}`, the dialog validated
			// an empty object and opened with "The captured manifest is invalid
			// and cannot be published: /version must be a string /menu must be
			// an array /pages must be an array", with Save permanently
			// disabled. Saving an app as a template was impossible for EVERY
			// application.
			const manifestUrl = generateUrl(
				`/apps/buildiq/api/applications/${encodeURIComponent(this.obApp.slug)}/manifest`,
			)
			const { data: resolvedManifest } = await axios.get(manifestUrl)
			return resolvedManifest || recordManifest(this.obApp)
		},

		/**
		 * The companion schemas of the template. The manifest is the
		 * production version's, so its companion schemas live in the
		 * production version's register.
		 *
		 * @return {Promise<Array<object>>}
		 */
		async loadTemplateSchemas() {
			const register = await fetchProductionRegister(
				this.obApp.slug,
				this.obApp.productionVersion,
			)
			const picker = useRegisterPicker({
				appSlug: this.obApp.slug,
				appRegister: register,
				dataRegisters: this.obApp.dataRegisters || [],
			})
			return register ? await picker.fetchSchemas(register) : []
		},

		/**
		 * Read the templates visible to the caller (for slug-collision
		 * resolution). Plain OR REST read — no new PHP (REQ-SAT-006).
		 *
		 * @return {Promise<Array>}
		 * @spec openspec/specs/save-as-template/spec.md
		 */
		async loadExistingTemplates() {
			try {
				const { data } = await axios.get(generateUrl(OR_TEMPLATES))
				return Array.isArray(data?.results)
					? data.results
					: Array.isArray(data)
						? data
						: []
			} catch (e) {
				return []
			}
		},

		/**
		 * Surface a toast after a successful template save/update.
		 *
		 * @param {{slug: string, mode: string}} payload The save result.
		 * @return {void}
		 * @spec openspec/specs/save-as-template/spec.md
		 */
		onTemplateSaved(payload) {
			this.saveTemplateOpen = false
			this.toast =
				payload && payload.mode === 'update'
					? t('buildiq', 'Template "{slug}" updated', {
							slug: payload.slug,
						})
					: t('buildiq', 'Saved as template "{slug}"', {
							slug: payload.slug,
						})
		},
	},
}
</script>

<style scoped>
.ob-detail-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: center;
}

.ob-detail-actions__open {
	display: inline-flex;
	align-items: center;
	gap: 2px;
}

.ob-detail-actions__toast {
	font-size: 13px;
	color: var(--color-success-text, #2d8a3e);
}

.ob-detail-actions__error {
	font-size: 13px;
	color: var(--color-error, #d63f3f);
}
</style>
