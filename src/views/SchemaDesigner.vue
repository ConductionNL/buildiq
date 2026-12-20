<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - SchemaDesigner — the top-level view for the Buildiq schema
  - designer (REQ-OBSD-001 — REQ-OBSD-008). Mounted at
  - `/builder/:slug/schemas` (list mode) and
  - `/builder/:slug/schemas/:schemaId` (detail mode). Owns the staged
  - copy of the schema being edited; sub-editors emit `update:*`
  - events that mutate the staged copy; Save composes the JSON Schema
  - body and PUTs via the schemas store.
  -
  - Every behaviour-shaping field is a typed declarative record drawn
  - from OR's declarative vocabulary; the editor itself is code, but its
  - output is declarative JSON.
  -
  - Schema CRUD goes through the `useSchemasStore` Pinia store (which
  - wraps `createObjectStore` from `@conduction/nextcloud-vue`). The list
  - is the exception: it reads the per-version register's own schema set
  - (`GET /api/registers/{register}/schemas`), which is what makes a
  - schema "belong" to an app under the hybrid register model — system
  - schemas live in shared `buildiq`, user-authored schemas per-app.
  -->
<template>
	<!-- data-walkthrough-id: the tour's `define-schema` step spotlights the whole
	     designer — anything outside its cutout is dimmed and unclickable. -->
	<div class="buildiq-schema-designer" data-walkthrough-id="schema-designer">
		<!-- List mode -->
		<template v-if="!schemaId">
			<div class="buildiq-schema-designer__toolbar">
				<!-- REQ-BQMD-001: the list and the diagram are two views of the
				     same register; the choice lives in `?view=diagram`. -->
				<div
					class="buildiq-schema-designer__views"
					role="group"
					:aria-label="t('buildiq', 'Show schemas as')">
					<NcButton
						class="buildiq-schema-designer__view-list"
						:variant="isDiagram ? 'tertiary' : 'secondary'"
						:aria-pressed="isDiagram ? 'false' : 'true'"
						@click="setView('list')">
						{{ t('buildiq', 'List') }}
					</NcButton>
					<NcButton
						class="buildiq-schema-designer__view-diagram"
						:variant="isDiagram ? 'secondary' : 'tertiary'"
						:aria-pressed="isDiagram ? 'true' : 'false'"
						@click="setView('diagram')">
						{{ t('buildiq', 'Diagram') }}
					</NcButton>
				</div>
				<NcButton
					v-if="canImport"
					variant="secondary"
					@click="showImportWizard = true">
					{{ t('buildiq', 'Import data') }}
				</NcButton>
				<!-- REQ-BQDB-005/006: administrators only; OpenRegister refuses
				     everyone else server side, so this is a convenience. -->
				<NcButton
					v-if="isAdministrator"
					data-testid="add-query-table"
					variant="secondary"
					@click="showQueryDialog = true">
					{{ t('buildiq', 'Add a query table') }}
				</NcButton>
			</div>
			<template v-if="isDiagram">
				<!-- REQ-BQMD-005: the version's own register and the app's data registers. -->
				<div
					v-if="diagramRegisters.length > 1"
					class="buildiq-schema-designer__register">
					<label for="buildiq-diagram-register">{{
						t('buildiq', 'Register')
					}}</label>
					<select
						id="buildiq-diagram-register"
						:value="activeDiagramRegister"
						@change="onDiagramRegisterChange($event.target.value)">
						<option
							v-for="option in diagramRegisters"
							:key="option.register"
							:value="option.register">
							{{ option.label }}
						</option>
					</select>
				</div>
				<DataModelDiagram
					:model="model"
					:loading="modelLoading || loadingList || versionLoading"
					:error="modelError"
					@open="openSchema" />
			</template>
			<SchemaListPanel
				v-else
				:schemas="schemas"
				:loading="loadingList || versionLoading"
				@add="addSchema"
				@open="openSchema"
				@delete="deleteSchema" />
		</template>

		<!-- Detail mode -->
		<div v-else class="buildiq-schema-designer__detail">
			<header class="buildiq-schema-designer__detail-header">
				<div>
					<NcButton variant="tertiary" @click="goToList">
						<template #icon>
							<ArrowLeftIcon :size="20" />
						</template>
						{{ t('buildiq', 'Back to schemas') }}
					</NcButton>
					<h2 v-if="staged">
						{{ staged.title || schemaId }}
					</h2>
				</div>
				<div class="buildiq-schema-designer__detail-actions">
					<NcButton
						variant="tertiary"
						:disabled="!canUndo"
						:title="t('buildiq', 'Undo (Ctrl+Z)')"
						@click="undo">
						<template #icon>
							<UndoIcon :size="20" />
						</template>
						{{ t('buildiq', 'Undo') }}
					</NcButton>
					<NcButton
						variant="tertiary"
						:disabled="!canRedo"
						:title="t('buildiq', 'Redo (Ctrl+Shift+Z / Ctrl+Y)')"
						@click="redo">
						<template #icon>
							<RedoIcon :size="20" />
						</template>
						{{ t('buildiq', 'Redo') }}
					</NcButton>
					<NcButton
						:disabled="!hasStagedChanges || saving"
						@click="discardChanges">
						{{ t('buildiq', 'Discard staged edits') }}
					</NcButton>
					<NcButton variant="primary" :disabled="!canSave" @click="save">
						{{ saving ? t('buildiq', 'Saving…') : t('buildiq', 'Save') }}
					</NcButton>
				</div>
			</header>

			<!--
				Show the spinner until the detail load has actually been ATTEMPTED,
				not merely while its request is in flight. `mounted()` awaits
				refreshList() before calling loadDetail(), so there is a window
				where a schemaId is present, `staged` is still null and
				`loadingDetail` is still false — during which the v-else below
				rendered "Schema not found" for a schema that exists and is about
				to load. That false empty state is what a freshly created schema
				lands on right after Add-schema navigates here.
			-->
			<div
				v-if="loadingDetail || !detailAttempted"
				class="buildiq-schema-designer__loading">
				<NcLoadingIcon :size="32" />
			</div>

			<template v-else-if="staged">
				<NcNoteCard v-if="saveError" type="error">
					{{ saveError }}
				</NcNoteCard>

				<NcNoteCard
					v-if="!hasInitialLifecycleState && hasLifecycleStates"
					type="warning">
					{{
						t(
							'buildiq',
							'Exactly one lifecycle state must be marked as initial before you can save.',
						)
					}}
				</NcNoteCard>

				<SchemaHeaderForm
					:value="headerValue"
					:lockedSlug="true"
					@input="onHeaderChange" />

				<FieldEditor
					:fields="staged.fields"
					:schemaSlugs="otherSchemaSlugs"
					:schemaSlug="staged.slug || ''"
					:propertySources="propertySources"
					:sourceRefusals="sourceRefusals"
					:availableGroups="availableGroups"
					:schemaAuthorization="stagedAuthorization"
					@update:fields="onFieldsChange" />

				<LifecycleEditor
					:states="staged.states"
					:transitions="staged.transitions"
					@update:states="onStatesChange"
					@update:transitions="onTransitionsChange" />

				<RelationEditor
					:relations="staged.relations"
					:fieldRelations="fieldRelations"
					:schemaSlugs="otherSchemaSlugs"
					@update:relations="onRelationsChange" />

				<NcNoteCard v-if="authorLockedOut" type="warning">
					{{
						t(
							'buildiq',
							"After you save this read scope, you can no longer see this schema's records. You can still save, for example to hand the schema to another team.",
						)
					}}
				</NcNoteCard>

				<AccessEditor
					:access="staged.access"
					:fieldNames="fieldNames"
					:availableGroups="availableGroups"
					:readOnly="accessReadOnly"
					@update:access="onAccessChange" />

				<WidgetEditor
					:widgets="staged.widgets"
					@update:widgets="onWidgetsChange" />

				<AggregationEditor :aggregations="staged.aggregations" />
				<CalculationEditor
					:calculations="staged.calculations"
					:propertyCalculations="staged.propertyCalculations"
					:fieldNames="fieldNames"
					:refusals="calculationRefusals"
					@update:propertyCalculations="onPropertyCalculationsChange" />
				<AiFieldEditor
					ref="aiFields"
					:schemaSlug="staged.slug"
					:applicationSlug="appSlug"
					:versionUuid="applicationVersionUuid"
					:fieldNames="fieldNames"
					@declare="onAiFieldDeclare"
					@remove="onAiFieldRemove" />
				<NotificationEditor :notifications="staged.notifications" />
			</template>

			<NcEmptyContent
				v-else
				:name="t('buildiq', 'Schema not found')"
				:description="
					t(
						'buildiq',
						'No schema with this slug exists in the current app.',
					)
				">
				<template #action>
					<NcButton @click="goToList">
						{{ t('buildiq', 'Back to schemas') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</div>

		<BreakingSchemaChangeDialog
			:open="breakingChanges !== null"
			:changes="breakingChanges || []"
			:busy="saving"
			@confirm="save({ acknowledgeBreaking: true })"
			@cancel="breakingChanges = null" />

		<ImportDataWizard
			v-if="showImportWizard"
			:registerId="importRegisterId"
			:schemas="schemas"
			:initialSchema="schemaId || ''"
			@imported="onSchemaImported"
			@close="showImportWizard = false" />

		<SqlQueryDialog
			v-if="showQueryDialog"
			v-model:open="showQueryDialog"
			@saved="onSchemaImported" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import RedoIcon from 'vue-material-design-icons/Redo.vue'
import UndoIcon from 'vue-material-design-icons/Undo.vue'
import AccessEditor, {
	accessToEditor,
	editorToAccess,
} from '../components/schema-editor/AccessEditor.vue'
import AggregationEditor from '../components/schema-editor/AggregationEditor.vue'
import AiFieldEditor from '../components/schema-editor/AiFieldEditor.vue'
import CalculationEditor from '../components/schema-editor/CalculationEditor.vue'
import DataModelDiagram from '../components/schema-editor/DataModelDiagram.vue'
import FieldEditor, {
	fieldsToSchema,
	schemaToFields,
} from '../components/schema-editor/FieldEditor.vue'
import LifecycleEditor, {
	editorToLifecycle,
	lifecycleToEditor,
} from '../components/schema-editor/LifecycleEditor.vue'
import NotificationEditor from '../components/schema-editor/NotificationEditor.vue'
import RelationEditor, {
	editorToRelations,
	relationsFromFields,
	relationsToEditor,
} from '../components/schema-editor/RelationEditor.vue'
import SchemaHeaderForm from '../components/schema-editor/SchemaHeaderForm.vue'
import SchemaListPanel from '../components/schema-editor/SchemaListPanel.vue'
import WidgetEditor, {
	editorToWidgets,
	widgetsToEditor,
} from '../components/schema-editor/WidgetEditor.vue'
import BreakingSchemaChangeDialog from '../dialogs/BreakingSchemaChangeDialog.vue'
import ImportDataWizard from '../dialogs/ImportDataWizard.vue'
import SqlQueryDialog from '../dialogs/SqlQueryDialog.vue'
import { useApplicationVersion } from '../composables/useApplicationVersion.js'
import { getCurrentUserGroups, useRole } from '../composables/useRole.js'
import { useSessionHistory } from '../composables/useSessionHistory.js'
import { buildVersionedRoute } from '../router/helpers.js'
import {
	applyCalculations,
	calculationsFromProperties,
	refusalsByProperty,
} from '../services/calculations.js'
import {
	listPropertySources,
	sourceRefusalsByField,
} from '../services/propertySources.js'
import { describeBreakingChanges } from '../services/schemaChanges.js'
import { exportableConfiguration } from '../services/schemaExportable.js'
import { registerSlugForApp, useSchemasStore } from '../store/schemas.js'
import { isEditableTarget } from '../utils/isEditableTarget.js'
import { mirrorVersionLoad } from '../utils/mirrorVersionLoad.js'

/**
 * Schema object type slug as registered with the store factory.
 * See `src/store/schemas.js` for the URL shape.
 */
const SCHEMA_TYPE = 'schema'

export default {
	name: 'SchemaDesigner',
	components: {
		AccessEditor,
		AggregationEditor,
		AiFieldEditor,
		ArrowLeftIcon,
		UndoIcon,
		RedoIcon,
		CalculationEditor,
		DataModelDiagram,
		FieldEditor,
		LifecycleEditor,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NotificationEditor,
		RelationEditor,
		SchemaHeaderForm,
		SchemaListPanel,
		WidgetEditor,
		BreakingSchemaChangeDialog,
		ImportDataWizard,
		SqlQueryDialog,
	},

	/**
	 * REQ-BUR-005: the same shared nc-vue history engine (depth 100) the
	 * page designer uses, here operating over the staged editor model
	 * (design.md D5) rather than the composed JSON-Schema body.
	 *
	 * @return {object}
	 */
	setup() {
		const history = useSessionHistory(null, { limit: 100 })
		return { history }
	},

	data() {
		return {
			schemas: [],
			loadingList: false,
			loadingDetail: false,
			// Whether loadDetail() has run to completion for the current
			// schemaId. Distinct from `loadingDetail` (which only covers the
			// request itself) so the "Schema not found" empty state can never be
			// shown before the load has actually been attempted.
			detailAttempted: false,
			saving: false,
			saveError: '',
			// Save refusals of property calculations, by calculation name (REQ-BQCF-004).
			calculationRefusals: {},
			// Save refusals of registry-source declarations, by field name (REQ-BQRF-003).
			sourceRefusals: {},
			// The registry providers integriq publishes, fetched once per session (design D2).
			propertySources: { loaded: false, available: false, results: [] },
			staged: null,
			persisted: null,
			// REQ-OBVR-004: reactive version state resolved by useApplicationVersion.
			applicationVersion: null,
			versionLoading: false,
			versionError: null,
			// Import-data wizard state (buildiq-data-import-wizard).
			applicationRecord: null,
			showImportWizard: false,
			showQueryDialog: false,
			// The instance's groups, offered in the Access group picker.
			instanceGroups: [],
			// Plain-language breaking changes awaiting confirmation; null when
			// no confirmation is pending.
			breakingChanges: null,
			// Diagram view (data-model-diagram): the register model, the
			// register it was read for, and the register the maker picked
			// ('' = the version's own register).
			model: null,
			modelFor: '',
			modelLoading: false,
			modelPending: '',
			modelError: '',
			diagramRegister: '',
		}
	},

	computed: {
		/**
		 * Resolve the active application slug from the route (seed fallback).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {string} App slug.
		 */
		appSlug() {
			// Falls back to the hello-world seed app when reached via the
			// top-level /schemas shortcut (which carries no :slug param).
			return this.$route.params.slug || 'hello-world'
		},

		/**
		 * Resolve the active schema id from the route.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {string} Schema id.
		 */
		schemaId() {
			return this.$route.params.schemaId || ''
		},

		/**
		 * REQ-OBVR-004: read `?_version=` from the URL query.
		 * The underscore-prefix param name is Buildiq's system-reserved marker
		 * to avoid colliding with user-defined `?version=` params.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {string|undefined}
		 */
		versionSlug() {
			return this.$route.query._version || undefined
		},

		/**
		 * Resolve the schemas store bound to the active app/version register.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {object} Pinia store instance.
		 */
		store() {
			// Re-creates the binding when appSlug changes; the store
			// factory re-registers the `schema` type to the per-app
			// register `buildiq-{slug}` on every call (idempotent).
			// REQ-OBVR-007: pass versionSlug so the store targets the correct register.
			return useSchemasStore(this.appSlug, this.versionSlug)
		},

		/**
		 * The resolved version's own per-version register: the schema list's
		 * scope, and the ONLY import target the wizard writes into (ADR-002).
		 *
		 * Read off the version record rather than rebuilt from the route,
		 * because `registerSlugForApp` has no version to work with when the URL
		 * carries no `?_version=` and falls back to the legacy per-app register
		 * — a register that does not exist for any app the wizard created.
		 *
		 * @return {string} Register slug, or '' until the version resolves.
		 * @spec openspec/specs/openbuild-schema-designer/spec.md#requirement-schema-list-panel-scoped-to-the-virtual-app-s-register-namespace
		 */
		registerSlug() {
			const fromVersion =
				this.applicationVersion && this.applicationVersion.register
			if (fromVersion) {
				return fromVersion
			}
			return this.versionSlug
				? registerSlugForApp(this.appSlug, this.versionSlug)
				: ''
		},

		/**
		 * Whether the list mode shows the diagram (`?view=diagram`).
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @return {boolean}
		 */
		isDiagram() {
			return Boolean(this.$route.query && this.$route.query.view === 'diagram')
		},

		/**
		 * The registers the diagram can draw: the version's own register first,
		 * then each of the app's `dataRegisters` bindings.
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @return {Array<{register: string, label: string}>}
		 */
		diagramRegisters() {
			const options = []
			if (this.registerSlug) {
				options.push({
					register: this.registerSlug,
					label: this.t('buildiq', 'This version ({register})', {
						register: this.registerSlug,
					}),
				})
			}
			const bound =
				(this.applicationRecord && this.applicationRecord.dataRegisters)
				|| []
			for (const binding of Array.isArray(bound) ? bound : []) {
				const register =
					binding && typeof binding.register === 'string'
						? binding.register
						: ''
				if (
					register
					&& !options.some((option) => option.register === register)
				) {
					options.push({ register, label: binding.label || register })
				}
			}
			return options
		},

		/**
		 * The register the diagram draws: the one picked, while it is still on
		 * offer, else the version's own.
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @return {string} Register slug, or '' until the version resolves.
		 */
		activeDiagramRegister() {
			if (
				this.diagramRegister
				&& this.diagramRegisters.some(
					(option) => option.register === this.diagramRegister,
				)
			) {
				return this.diagramRegister
			}
			return this.registerSlug
		},

		/**
		 * @spec openspec/changes/archive/2026-07-07-openbuild-data-import-wizard/tasks.md#2.2
		 * @return {string} Register slug.
		 */
		importRegisterId() {
			return this.registerSlug
		},

		/**
		 * Whether the caller holds a build/manage role (owner or editor) on the
		 * Application. Gates the "Import data" affordance; the write is
		 * independently re-gated server-side by OpenRegister's own register
		 * manage-permission.
		 *
		 * @spec openspec/changes/archive/2026-07-07-openbuild-data-import-wizard/tasks.md#2.2
		 * @return {boolean}
		 */
		canImport() {
			const role = useRole(this.applicationRecord)
			return role === 'owner' || role === 'editor'
		},

		/**
		 * Whether the caller is a Nextcloud administrator. Gates "Add a query
		 * table"; OpenRegister refuses a non-administrator's preview and save.
		 *
		 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-only-a-safe-query-from-an-administrator-runs-req-bqdb-006
		 * @return {boolean}
		 */
		isAdministrator() {
			return !!(
				typeof OC !== 'undefined'
				&& OC.isUserAdmin
				&& OC.isUserAdmin()
			)
		},

		/**
		 * List the slugs of the other schemas (relation targets).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {Array<string>} Other schema slugs.
		 */
		otherSchemaSlugs() {
			return this.schemas
				.map((s) => s.slug || (s['@self'] && s['@self'].slug) || s.id)
				.filter((slug) => slug && slug !== this.schemaId)
		},

		/**
		 * The staged schema's relation fields, for the Relations section.
		 *
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-schema-designer/spec.md#requirement-a-maker-links-one-object-type-to-another-req-bqcv-003
		 * @return {Array<{name: string, target: string, cardinality: string}>} The relation fields.
		 */
		fieldRelations() {
			return relationsFromFields(this.staged ? this.staged.fields : [])
		},

		/**
		 * Project the staged schema header fields for the header form.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {object} Header value object.
		 */
		headerValue() {
			if (!this.staged) {
				return { slug: '', title: '', description: '', version: '0.1.0' }
			}
			return {
				slug: this.staged.slug,
				title: this.staged.title,
				description: this.staged.description,
				version: this.staged.version,
			}
		},

		hasLifecycleStates() {
			return this.staged && this.staged.states && this.staged.states.length > 0
		},

		/**
		 * Field names from the staged FieldEditor model, fed to
		 * `AccessEditor`'s condition-row field picker.
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-001
		 * @return {string[]} Staged field names.
		 */
		/**
		 * The uuid of the resolved ApplicationVersion, '' while it loads.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-a-schema-field-can-be-filled-by-ai-req-bqls-004
		 */
		applicationVersionUuid() {
			const version = this.applicationVersion || {}
			return String(
				version.uuid
					|| version.id
					|| (version['@self'] && version['@self'].id)
					|| '',
			)
		},

		/**
		 * The schema's `authorization` block as the staged access rows compile,
		 * so a field's access table can warn about creators it locks out.
		 *
		 * @spec openspec/specs/field-access/spec.md#requirement-the-field-editor-authors-who-may-see-and-change-a-field
		 * @return {object|null} The block, or null when the schema has none.
		 */
		stagedAuthorization() {
			if (!this.staged) {
				return null
			}
			return (
				editorToAccess(this.staged.access, this.staged.rawAuthorization)
				|| null
			)
		},

		fieldNames() {
			if (!this.staged) {
				return []
			}
			return this.staged.fields.map((f) => f.name).filter((name) => !!name)
		},

		/**
		 * Group ids already referenced by the Application's `permissions`
		 * block, seeding the AccessEditor group picker without a new
		 * full-group-directory endpoint (design.md Decision 2).
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-001
		 * @return {string[]} Deduplicated group ids.
		 */
		availableGroups() {
			const perms =
				(this.applicationRecord && this.applicationRecord.permissions) || {}
			const all = [
				...(Array.isArray(perms.owners) ? perms.owners : []),
				...(Array.isArray(perms.editors) ? perms.editors : []),
				...(Array.isArray(perms.viewers) ? perms.viewers : []),
			]
			// Permission buckets carry `user:<uid>`, `group:<gid>` OR a bare gid
			// (useRole.js). Everything downstream wants the BARE gid: the saved
			// access rule goes to OpenRegister, which matches read rules against
			// getUserGroupIds() output, and authorLockedOut compares against
			// getCurrentUserGroups() — both bare. Leaking the `group:` prefix
			// through produced a rule that matched nobody: measured on a live
			// instance, read:["group:rbac-editors"] showed a member 0 objects
			// where read:["rbac-editors"] showed 22. It also made the lock-out
			// warning fire for members, since the comparison could never hit.
			const groups = all
				.filter((p) => typeof p === 'string' && !p.startsWith('user:'))
				.map((p) => (p.startsWith('group:') ? p.slice('group:'.length) : p))
				.filter((gid) => gid !== '')
			// The instance's groups (admins can list them) and the author's own
			// groups (always known), so a group does not have to be typed in.
			return [
				...new Set([
					...groups,
					...this.instanceGroups,
					...getCurrentUserGroups(),
				]),
			]
		},

		/**
		 * Whether the caller is a Nextcloud admin (bypasses OR enforcement,
		 * so admins are never subject to the author lock-out warning).
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-004
		 * @return {boolean}
		 */
		isNcAdmin() {
			return !!(
				typeof OC !== 'undefined'
				&& OC.isUserAdmin
				&& OC.isUserAdmin()
			)
		},

		/**
		 * Whether the active ApplicationVersion is the Application's
		 * `productionVersion`.
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-007
		 * @return {boolean}
		 */
		isProductionVersion() {
			if (!this.applicationVersion || !this.applicationRecord) {
				return false
			}
			const pv = this.applicationRecord.productionVersion
			const productionUuid =
				typeof pv === 'string' ? pv : (pv && (pv.uuid || pv.id)) || null
			// The version endpoint serves the uuid as `id`; `uuid` is absent.
			const v = this.applicationVersion
			const versionUuid =
				v.uuid || v.id || (v['@self'] && v['@self'].id) || null
			return !!productionUuid && productionUuid === versionUuid
		},

		/**
		 * Gate the Access sub-editor read-only on the production version
		 * for editors — owners and NC admins retain edit access
		 * (REQ-OBDSA-007). Mirrors the owner-only release rule
		 * (REQ-OBRBAC-004 / `ApplicationVersionOwnerGuard`); the
		 * authoritative write gate remains OR's register manage-permission
		 * plus the publish guard, this is a consistency surface only.
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-007
		 * @return {boolean}
		 */
		accessReadOnly() {
			if (!this.isProductionVersion) {
				return false
			}
			return useRole(this.applicationRecord) === 'editor'
		},

		/**
		 * Advisory warning: the staged `read` scope is group-based, the
		 * groups do not intersect the caller's own groups, and the caller
		 * is not an NC admin — saving would hide this schema's own records
		 * from the author. Save stays enabled regardless (REQ-OBDSA-004).
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-004
		 * @return {boolean}
		 */
		authorLockedOut() {
			if (!this.staged || !this.staged.access || this.isNcAdmin) {
				return false
			}
			const readRow = this.staged.access.rows.find((r) => r.op === 'read')
			if (!readRow || readRow.kind !== 'group') {
				return false
			}
			const groups = Array.isArray(readRow.groups) ? readRow.groups : []
			if (groups.length === 0) {
				return false
			}
			const userGroups = getCurrentUserGroups()
			return !groups.some((g) => userGroups.includes(g))
		},

		/**
		 * Validate that exactly one initial lifecycle state is set.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {boolean} True when valid (or no lifecycle states).
		 */
		hasInitialLifecycleState() {
			if (!this.hasLifecycleStates) {
				return true
			}
			return this.staged.states.filter((s) => s.initial).length === 1
		},

		/**
		 * Validate that all staged field names are present and unique.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {boolean} True when unique.
		 */
		fieldNamesUnique() {
			if (!this.staged) {
				return true
			}
			const seen = new Set()
			for (const field of this.staged.fields) {
				if (!field.name) {
					return false
				}
				if (seen.has(field.name)) {
					return false
				}
				seen.add(field.name)
			}
			return true
		},

		/**
		 * Gate Save on dirty-state plus all validation gates.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {boolean} True when the staged schema may be saved.
		 */
		canSave() {
			if (!this.staged || this.saving) {
				return false
			}
			if (!this.hasInitialLifecycleState) {
				return false
			}
			if (!this.fieldNamesUnique) {
				return false
			}
			// Widget editor JSON parse errors block Save.
			if (this.staged.widgets.some((w) => w.configError)) {
				return false
			}
			return this.hasStagedChanges
		},

		/**
		 * Detect whether the staged body differs from the persisted one.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {boolean} True when there are unsaved changes.
		 */
		hasStagedChanges() {
			if (!this.staged || !this.persisted) {
				return false
			}
			return (
				JSON.stringify(this.composeSchemaBody(this.staged))
				!== JSON.stringify(this.persisted)
			)
		},

		/**
		 * REQ-BUR-002 / REQ-BUR-005: whether an earlier staged state exists.
		 *
		 * @return {boolean}
		 */
		canUndo() {
			return !!(this.history && this.history.canUndo.value)
		},

		/**
		 * REQ-BUR-002 / REQ-BUR-005: whether an undone staged state exists.
		 *
		 * @return {boolean}
		 */
		canRedo() {
			return !!(this.history && this.history.canRedo.value)
		},
	},

	watch: {
		/**
		 * Load the model when the address switches to the diagram (back and
		 * forward included).
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @param {boolean} shown Whether the diagram is shown.
		 * @return {void}
		 */
		isDiagram(shown) {
			if (shown) {
				this.loadModel()
			}
		},

		schemaId: {
			/**
			 * Reload schema detail when the route schema id changes.
			 *
			 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
			 * @return {void}
			 */
			handler() {
				// New schemaId — the previous attempt says nothing about this one,
				// so fall back to the spinner rather than briefly showing the old
				// state or a false "Schema not found".
				this.detailAttempted = false
				this.loadDetail()
			},
		},

		appSlug: {
			/**
			 * Re-resolve version and refresh the list when the app changes.
			 * REQ-BUR-004: an app switch is a session boundary — reset the
			 * undo/redo history (design.md D3/D5).
			 *
			 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
			 * @spec openspec/specs/builder-undo-redo/spec.md#req-bur-005
			 * @return {void}
			 */
			async handler() {
				await this.resolveVersion()
				await this.refreshList()
				if (this.history) {
					this.history.reset(this.staged)
				}
			},
		},

		versionSlug: {
			/**
			 * Re-resolve version and refresh the list when the version changes.
			 * REQ-BUR-004: a version switch is a session boundary — reset the
			 * undo/redo history (design.md D3/D5).
			 *
			 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
			 * @spec openspec/specs/builder-undo-redo/spec.md#req-bur-005
			 * @return {void}
			 */
			async handler() {
				await this.resolveVersion()
				await this.refreshList()
				if (this.history) {
					this.history.reset(this.staged)
				}
			},
		},
	},

	/**
	 * On mount: resolve version, load the list, and load detail if a schema
	 * is selected in the route.
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
	 * @return {Promise<void>}
	 */
	async mounted() {
		// REQ-OBVR-004: resolve the active ApplicationVersion via useApplicationVersion.
		const versionReady = this.resolveVersion()
		this.loadApplicationRecord()
		this.loadInstanceGroups()
		this.loadPropertySources()
		// Load the SELECTED SCHEMA FIRST, then the list: the detail is what the
		// user is looking at, and it needs no version to resolve.
		if (this.schemaId) {
			await this.loadDetail()
		}
		// The list is scoped by the version's register, so it can only run once
		// the version has settled.
		await versionReady
		await this.refreshList()
		// REQ-BUR-003/-005: document-level undo/redo shortcuts. `onKeydown`
		// itself no-ops outside detail mode (no staged model to act on), so
		// the listener is safe to keep attached across list/detail navigation
		// on this same component instance.
		document.addEventListener('keydown', this.onKeydown)
	},

	beforeUnmount() {
		document.removeEventListener('keydown', this.onKeydown)
	},

	methods: {
		/**
		 * Load the registry providers integriq publishes, once per designer
		 * session. Without integriq the list is unavailable and existing
		 * declarations are kept as they are (REQ-BQRF-002).
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-registry-backed-field-option/specs/schema-designer-ui/spec.md#requirement-an-existing-declaration-survives-a-session-without-integriq-req-bqrf-002
		 * @return {Promise<void>}
		 */
		async loadPropertySources() {
			const list = await listPropertySources()
			this.propertySources = { loaded: true, ...list }
		},

		/**
		 * Load the instance's groups for the Access group picker.
		 *
		 * Listing groups needs admin or group-admin rights. Anyone else keeps
		 * the app's own groups and their own groups, plus free entry.
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md
		 * @return {Promise<void>}
		 */
		async loadInstanceGroups() {
			try {
				const response = await axios.get(generateOcsUrl('cloud/groups'), {
					params: { format: 'json' },
				})
				const groups = response?.data?.ocs?.data?.groups
				this.instanceGroups = Array.isArray(groups)
					? groups.filter((gid) => typeof gid === 'string' && gid !== '')
					: []
			} catch {
				this.instanceGroups = []
			}
		},

		/**
		 * Resolve the caller's Application record (from the "my applications"
		 * list) so the "Import data" affordance can be gated by the caller's
		 * build/manage role. The list only returns apps the caller has a role
		 * on; `useRole` then derives owner/editor/viewer from its permissions.
		 *
		 * @spec openspec/changes/archive/2026-07-07-openbuild-data-import-wizard/tasks.md#2.2
		 * @return {Promise<void>}
		 */
		async loadApplicationRecord() {
			try {
				const url = generateUrl('/apps/buildiq/api/applications')
				const { data } = await axios.get(url, {
					headers: { 'OCS-APIREQUEST': 'true' },
				})
				const list = (data && (data.results || data)) || []
				const apps = Array.isArray(list) ? list : []
				this.applicationRecord =
					apps.find((a) => a && a.slug === this.appSlug) || null
			} catch (e) {
				this.applicationRecord = null
			}
		},

		/**
		 * Refresh the schema list after a successful import (a create-from-file
		 * import may have added a new schema to the register).
		 *
		 * @spec openspec/changes/archive/2026-07-07-openbuild-data-import-wizard/tasks.md#2.2
		 * @return {Promise<void>}
		 */
		async onSchemaImported() {
			await this.refreshList()
		},

		/**
		 * Resolve the active ApplicationVersion via useApplicationVersion composable
		 * (REQ-OBVR-004 / REQ-OBVR-005). Called on mount and when appSlug / versionSlug
		 * change. Wires the reactive version state into component data so the template
		 * and store can read it.
		 *
		 * NOTE: we do NOT call $router.replace() here — that would strip ?_version=
		 * and break bookmarkability (REQ-OBVR-008). We just read what the URL contains.
		 *
		 * Returns the composable's `ready` promise: `refreshList()` needs the
		 * resolved version's register, not merely a reactive render of it.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {Promise<void>}
		 */
		resolveVersion() {
			const { applicationVersion, loading, error, ready } =
				useApplicationVersion(this.appSlug, this.versionSlug)
			// Watch the reactive refs and mirror them into component data.
			this.applicationVersion = applicationVersion.value
			this.versionLoading = loading.value
			this.versionError = error.value
			mirrorVersionLoad(this, { applicationVersion, loading, error })

			return ready
		},

		/**
		 * List the schemas that belong to this app/version's register.
		 *
		 * Asks the register for its schema set rather than pulling the whole
		 * organisation's collection and keeping the slugs that start with
		 * `{appSlug}-`. That prefix is not an ownership test: schemas cloned for
		 * an app that was later deleted keep their slug forever, and every
		 * version of a live app carries the same one, so the list showed the
		 * same schema once per generation (issue: "shows the same schema 4
		 * times"). `register.schemas` is the authoritative set — and it costs one
		 * scoped request instead of ~1900 rows.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {Promise<void>}
		 */
		async refreshList() {
			if (!this.registerSlug) {
				// No resolved version means no register to ask. `versionLoading`
				// still holds the list spinner while that resolves.
				this.schemas = []
				return
			}
			this.loadingList = true
			try {
				const url = generateUrl(
					`/apps/openregister/api/registers/${encodeURIComponent(this.registerSlug)}/schemas`,
				)
				const { data } = await axios.get(url)
				const results = (data && data.results) || data
				this.schemas = Array.isArray(results) ? results : []
			} catch (e) {
				this.schemas = []
				showError(
					this.t('buildiq', 'Failed to load schemas: {error}', {
						error: this.errorMessage(e),
					}),
				)
			} finally {
				this.loadingList = false
			}
			// The diagram draws the same register: redraw it with the list.
			if (this.isDiagram && !this.schemaId) {
				await this.loadModel({ force: true })
			}
		},

		/**
		 * Read the chosen register's model from OpenRegister
		 * (`GET /api/registers/{id}/model`): its schemas as nodes and their
		 * links as edges. OpenRegister resolves references and decides which
		 * external schema the maker may see; the diagram only draws it.
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @param {{force?: boolean}} [options] `force` reloads a register already read.
		 * @return {Promise<void>}
		 */
		async loadModel({ force = false } = {}) {
			const register = this.activeDiagramRegister
			if (!register) {
				this.model = null
				this.modelFor = ''
				return
			}
			if (!force && this.modelFor === register && this.model) {
				return
			}
			// A second ask for the register already being read waits for nothing new.
			if (this.modelLoading && this.modelPending === register) {
				return
			}
			this.modelPending = register
			this.modelLoading = true
			this.modelError = ''
			try {
				const url = generateUrl(
					`/apps/openregister/api/registers/${encodeURIComponent(register)}/model`,
				)
				const { data } = await axios.get(url)
				this.model =
					data && typeof data === 'object'
						? data
						: { nodes: [], edges: [] }
				this.modelFor = register
			} catch (e) {
				this.model = null
				this.modelFor = ''
				this.modelError = this.errorMessage(e)
			} finally {
				this.modelLoading = false
				this.modelPending = ''
			}
		},

		/**
		 * Switch between the list and the diagram, keeping the choice in the
		 * address (`?view=diagram`) next to `?_version=`.
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @param {string} view `list` or `diagram`.
		 * @return {Promise<void>}
		 */
		async setView(view) {
			const query = { ...(this.$route.query || {}) }
			if (view === 'diagram') {
				query.view = 'diagram'
			} else {
				delete query.view
			}
			try {
				await this.$router.replace({ query })
			} catch {
				// A duplicate navigation is no failure.
			}
			if (view === 'diagram') {
				await this.loadModel()
			}
		},

		/**
		 * Draw another register picked in the register switch.
		 *
		 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T05
		 * @param {string} register The register slug.
		 * @return {Promise<void>}
		 */
		async onDiagramRegisterChange(register) {
			this.diagramRegister = register
			await this.loadModel()
		},

		/**
		 * Load a single schema's detail and stage it for editing.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {Promise<void>}
		 */
		async loadDetail() {
			if (!this.schemaId) {
				this.staged = null
				this.persisted = null
				// REQ-BUR-005: no schema selected — reset to an empty session.
				if (this.history) {
					this.history.reset(null)
				}
				return
			}
			// Already holding exactly this schema — skip the re-fetch. This is the
			// state straight after Add-schema, which stages the object the create
			// call returned and then navigates here: re-fetching it is redundant,
			// and on that path the shared object store (which has just serviced a
			// saveObject + fetchCollection for the same type) never issues the
			// request at all, leaving the view spinning indefinitely.
			if (this.staged !== null && this.persistedSlug() === this.schemaId) {
				this.detailAttempted = true
				return
			}
			this.loadingDetail = true
			this.saveError = ''
			try {
				const data = await this.store.fetchObject(SCHEMA_TYPE, this.schemaId)
				if (!data) {
					this.staged = null
					this.persisted = null
					const err = this.store.errors[SCHEMA_TYPE]
					if (err) {
						showError(
							this.t('buildiq', 'Failed to load schema: {error}', {
								error: err,
							}),
						)
					}
					return
				}
				this.persisted = data
				this.staged = this.bodyToStaged(data)
			} catch (e) {
				this.staged = null
				this.persisted = null
				showError(
					this.t('buildiq', 'Failed to load schema: {error}', {
						error: this.errorMessage(e),
					}),
				)
			} finally {
				this.loadingDetail = false
				// The load has now been attempted for this schemaId — from here on
				// a null `staged` genuinely means "not found" and the empty state
				// may render.
				this.detailAttempted = true
				// REQ-BUR-005: a `schemaId` route change is a session boundary —
				// re-baseline the undo/redo history to the freshly staged model
				// (or `null` on a load failure / not-found) regardless of which
				// branch above ran.
				if (this.history) {
					this.history.reset(this.staged)
				}
			}
		},

		/**
		 * Convert a persisted schema body into the staged editor model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {object} body Persisted schema body.
		 * @return {object} Staged editor model.
		 */
		bodyToStaged(body) {
			const fields = schemaToFields(body)
			const lifecycle = body['x-openregister-lifecycle']
			const { states, transitions } = lifecycleToEditor(lifecycle)
			return {
				slug:
					body.slug
					|| (body['@self'] && body['@self'].slug)
					|| this.schemaId,

				title: body.title || '',
				description: body.description || '',
				version: body.version || '0.1.0',
				fields,
				states,
				transitions,
				relations: relationsToEditor(body['x-openregister-relations']),
				// REQ-OBDSA-002: preserve the raw persisted `authorization` block
				// alongside the parsed editor rows so composeSchemaBody() can
				// merge edits back over it losslessly — this is also the fix
				// for the pre-existing strip-on-save bug (composeSchemaBody()
				// used to never carry `authorization` through at all).
				access: accessToEditor(body.authorization),
				rawAuthorization: body.authorization || null,
				widgets: widgetsToEditor(body['x-openregister-widgets']),
				aggregations: body['x-openregister-aggregations'] || null,
				calculations: body['x-openregister-calculations'] || null,
				propertyCalculations: calculationsFromProperties(body.properties),
				notifications: body['x-openregister-notifications'] || null,
			}
		},

		/**
		 * Compose a canonical schema body from the staged editor model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {object} staged Staged editor model.
		 * @return {object} Canonical schema body.
		 */
		composeSchemaBody(staged) {
			const composed = fieldsToSchema(staged.fields, staged.slug)
			const { required } = composed
			// REQ-BQCF-001: property calculations ride on their property.
			const { properties, order } = applyCalculations(
				composed.properties,
				composed.order,
				staged.propertyCalculations,
			)
			const body = {
				slug: staged.slug,
				title: staged.title,
				description: staged.description || '',
				version: staged.version,
				type: 'object',
				properties,
				...(required.length > 0 ? { required } : {}),
				...(order.length > 0 ? { 'x-property-order': order } : {}),
			}
			const lifecycle = editorToLifecycle(staged.states, staged.transitions)
			if (lifecycle) {
				body['x-openregister-lifecycle'] = lifecycle
			}
			const relations = editorToRelations(staged.relations)
			if (relations) {
				body['x-openregister-relations'] = relations
			}
			// REQ-OBDSA-002: compile the Access sub-editor rows back over the
			// preserved raw block so a Save never strips or reorders an
			// `authorization` block set outside the designer (fixes the
			// pre-existing strip bug — this used to be entirely absent).
			const authorization = editorToAccess(
				staged.access,
				staged.rawAuthorization,
			)
			if (authorization) {
				body.authorization = authorization
			}
			const widgets = editorToWidgets(staged.widgets)
			if (widgets) {
				body['x-openregister-widgets'] = widgets
			}
			// v1.1 stubs pass through any pre-existing block unchanged.
			if (staged.aggregations) {
				body['x-openregister-aggregations'] = staged.aggregations
			}
			if (staged.calculations) {
				body['x-openregister-calculations'] = staged.calculations
			}
			if (staged.notifications) {
				body['x-openregister-notifications'] = staged.notifications
			}
			return body
		},

		/**
		 * REQ-BUR-005 (design.md D5): the single commit point every staged
		 * mutation — and `discardChanges()` — routes through. Replaces
		 * `this.staged` and pushes the new snapshot onto the undo/redo
		 * history in one step, so a discard is recorded as exactly one
		 * history entry alongside every other staged edit.
		 *
		 * @param {object} next The new staged editor model.
		 * @return {void}
		 */
		commitStaged(next) {
			this.staged = next
			if (this.history) {
				this.history.push(next)
			}
		},

		/**
		 * Apply a header-form change into the staged model (slug locked).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {object} value Header values.
		 * @return {void}
		 */
		onHeaderChange(value) {
			this.commitStaged({
				...this.staged,
				title: value.title,
				description: value.description,
				version: value.version,
				// slug is locked on detail view
			})
		},

		/**
		 * Apply a fields-editor change into the staged model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {Array} fields Updated fields.
		 * @return {void}
		 */
		onFieldsChange(fields) {
			this.commitStaged({ ...this.staged, fields })
		},

		/**
		 * Declare an AI field's read-only property on the staged schema (REQ-BQLS-004).
		 *
		 * @param {{name: string, property: object}} declared The field and its property.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-a-schema-field-can-be-filled-by-ai-req-bqls-004
		 */
		onAiFieldDeclare({ name, property }) {
			const [field] = schemaToFields({ properties: { [name]: property } })
			this.commitStaged({
				...this.staged,
				fields: [...this.staged.fields, field],
			})
		},

		/**
		 * Take a removed AI field's property off the staged schema (REQ-BQLS-004).
		 *
		 * @param {string} name The field name.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-a-schema-field-can-be-filled-by-ai-req-bqls-004
		 */
		onAiFieldRemove(name) {
			this.commitStaged({
				...this.staged,
				fields: this.staged.fields.filter((field) => field.name !== name),
			})
		},

		/**
		 * Apply a states change into the staged model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {Array} states Updated states.
		 * @return {void}
		 */
		onStatesChange(states) {
			this.commitStaged({ ...this.staged, states })
		},

		/**
		 * Apply a transitions change into the staged model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {Array} transitions Updated transitions.
		 * @return {void}
		 */
		onTransitionsChange(transitions) {
			this.commitStaged({ ...this.staged, transitions })
		},

		/**
		 * Apply a relations change into the staged model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {Array} relations Updated relations.
		 * @return {void}
		 */
		onRelationsChange(relations) {
			this.commitStaged({ ...this.staged, relations })
		},

		/**
		 * Apply an Access sub-editor change into the staged model. Routed
		 * through `commitStaged` (builder-undo-redo) like every other
		 * staged mutation, even though AccessEditor postdates the original
		 * design.md D5 list — data-scopes-authoring landed after that spec
		 * was written, and an access-scope edit is a staged-model mutation
		 * like any other; leaving it out of undo/redo would be an
		 * inconsistent gap in the same feature.
		 *
		 * @spec openspec/specs/data-scopes-authoring/spec.md#req-obdsa-001
		 * @param {object} access Updated access editor model ({ rows, extraKeys }).
		 * @return {void}
		 */
		onAccessChange(access) {
			this.commitStaged({ ...this.staged, access })
		},

		/**
		 * Apply a widgets change into the staged model.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {Array} widgets Updated widgets.
		 * @return {void}
		 */
		onWidgetsChange(widgets) {
			this.commitStaged({ ...this.staged, widgets })
		},

		/**
		 * Stage the property calculations the Calculations section emits.
		 *
		 * @spec openspec/specs/data-calculated-fields/spec.md#requirement-a-maker-adds-a-calculated-field-in-the-schema-designer-req-bqcf-001
		 * @param {object} propertyCalculations Declarations by property name.
		 * @return {void}
		 */
		onPropertyCalculationsChange(propertyCalculations) {
			this.commitStaged({ ...this.staged, propertyCalculations })
		},

		/**
		 * The numeric id of the currently loaded (persisted) schema — the only
		 * identifier OpenRegister's schema PUT resolves (slug and uuid both 404).
		 *
		 * @return {number|string|null} The numeric id, or null when unknown.
		 */
		persistedNumericId() {
			const p = this.persisted
			if (!p) {
				return null
			}
			const id = p.id ?? (p['@self'] && p['@self'].id)
			return id === undefined || id === null || id === '' ? null : id
		},

		/**
		 * The slug of the currently loaded (persisted) schema, if any.
		 *
		 * @return {string} The persisted schema's slug, or '' when none is loaded.
		 */
		persistedSlug() {
			const p = this.persisted
			if (!p) {
				return ''
			}
			return p.slug || (p['@self'] && p['@self'].slug) || ''
		},

		/**
		 * Namespace a user-typed schema slug to this app+version, matching the
		 * convention the creation wizard seeds with (`{appSlug}-{versionSlug}-X`,
		 * or `{appSlug}-X` on the legacy no-version register) and which
		 * refreshList() filters the global schema collection by. Already-prefixed
		 * input is returned unchanged so re-entering a full slug is idempotent.
		 *
		 * @param {string} slug The user-typed slug.
		 * @return {string} The namespaced slug.
		 */
		namespacedSlug(slug) {
			const raw = String(slug || '').trim()
			const prefix = this.versionSlug
				? `${this.appSlug}-${this.versionSlug}-`
				: `${this.appSlug}-`
			if (raw === '' || raw.startsWith(prefix)) {
				return raw
			}
			return `${prefix}${raw}`
		},

		/**
		 * Attach a freshly created schema to this app+version's OpenRegister
		 * register, so it is owned by the app rather than floating in the
		 * organisation. OpenRegister exposes the register-scoped schema route
		 * read-only (POST is 405), so association is done by PATCHing the
		 * register's `schemas` array — the same shape the creation wizard writes.
		 *
		 * @param {object} data The created schema as returned by the store.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/application-detail-ui/spec.md
		 */
		async attachSchemaToRegister(data) {
			const schemaId =
				(data && (data.id || (data['@self'] && data['@self'].id))) || null
			if (schemaId === null) {
				return
			}
			const register = this.importRegisterId
			try {
				// OpenRegister resolves GET /api/registers/{id} by slug, but its
				// PATCH counterpart resolves ONLY by the numeric id (slug and uuid
				// both 404), so read the register by slug first and PATCH by id.
				const readUrl = generateUrl(
					`/apps/openregister/api/registers/${encodeURIComponent(register)}`,
				)
				const { data: current } = await axios.get(readUrl)
				const existing = Array.isArray(current && current.schemas)
					? current.schemas
					: []
				// Compare as strings — the array mixes numeric ids and uuids.
				if (existing.some((id) => String(id) === String(schemaId))) {
					return
				}
				const numericId = current && current.id
				if (numericId === undefined || numericId === null) {
					throw new Error('register has no id')
				}
				const writeUrl = generateUrl(
					`/apps/openregister/api/registers/${encodeURIComponent(numericId)}`,
				)
				await axios.patch(writeUrl, { schemas: [...existing, schemaId] })
			} catch (e) {
				// Non-fatal: the schema exists and is editable; it just is not
				// listed on the register yet. Surface it so the builder knows.
				showError(
					this.t(
						'buildiq',
						'Schema created, but could not be attached to register {register}: {error}',
						{ register, error: this.errorMessage(e) },
					),
				)
			}
		},

		/**
		 * Create a new schema via the store, surfacing duplicate-slug errors.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-list-page-exports-its-records-to-csv-or-excel-req-bqcv-004
		 * @param {object} payload New schema payload.
		 * @return {Promise<void>}
		 */
		async addSchema(payload) {
			// OpenRegister exposes the register-scoped schema route read-only
			// (POST there is 405), so a schema is created globally and then
			// attached to the register. Namespace the slug to the wizard's
			// convention so it stays unique across the organisation, and keep the
			// attach BEFORE refreshList() — the list reads the register's schema
			// set, so an unattached schema is invisible in the list it was created
			// from and the follow-on detail navigation lands on "Schema not found"
			// (buildiq#41).
			const body = {
				slug: this.namespacedSlug(payload.slug),
				title: payload.title,
				description: payload.description || '',
				version: payload.version,
				type: 'object',
				properties: {},
				// REQ-BQCV-004: a list page's Export switch decides; the schema allows it.
				configuration: exportableConfiguration(null),
			}
			// No `id` field on the payload — store treats this as a POST.
			const data = await this.store.saveObject(SCHEMA_TYPE, body)
			if (!data) {
				const err =
					this.store.errors[SCHEMA_TYPE]
					|| this.t('buildiq', 'Unknown error')
				// Surface duplicate-slug specifically so the AddSchemaDialog
				// can render an inline field error per REQ-OBSD-002.
				if (
					typeof err === 'string'
					&& /409|already exists|duplicate/i.test(err)
				) {
					const duplicate = new Error('duplicate slug')
					duplicate.status = 409
					throw duplicate
				}
				throw new Error(
					typeof err === 'string'
						? err
						: this.t('buildiq', 'Failed to create schema'),
				)
			}
			const newSlug =
				(data && (data.slug || (data['@self'] && data['@self'].slug)))
				|| body.slug
			// The schema exists from here on, so the rest is best-effort: a throw
			// in attachSchemaToRegister() or refreshList() used to skip the
			// navigation silently — SchemaListPanel.onAddConfirm cannot report it
			// either, since Vue 3's $emit returns the instance, not the handler's
			// promise.
			try {
				await this.attachSchemaToRegister(data)
				await this.refreshList()
				// Stage what the create call just returned, so the detail view we
				// are about to navigate to renders immediately from it instead of
				// issuing a redundant fetch for an object we already hold (see
				// loadDetail()).
				const stagedFromCreate = this.bodyToStaged(data)
				this.persisted = data
				this.staged = stagedFromCreate
				this.detailAttempted = true
				if (this.history) {
					this.history.reset(this.staged)
				}
			} catch (e) {
				// Fall through to the normal fetch-on-navigate path.
				this.persisted = null
				this.staged = null
			}
			// Give the Add-schema dialog a tick to close before navigating: this
			// navigation unmounts SchemaListPanel (`v-if="!schemaId"`), which owns
			// that dialog.
			await this.$nextTick()
			// REQ-OBVR-006: use buildVersionedRoute to forward ?_version= on navigation.
			this.$router
				.push(
					buildVersionedRoute(
						'SchemaDesigner',
						{ slug: this.appSlug, schemaId: newSlug },
						this.versionSlug,
					),
				)
				.catch(() => {})
			showSuccess(
				this.t('buildiq', 'Schema {slug} created.', { slug: newSlug }),
			)
		},

		/**
		 * Navigate to a schema's detail, preserving ?_version=.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {string} slug Schema slug.
		 * @return {void}
		 */
		openSchema(slug) {
			// REQ-OBVR-006: use buildVersionedRoute to forward ?_version= on navigation.
			this.$router.push(
				buildVersionedRoute(
					'SchemaDesigner',
					{ slug: this.appSlug, schemaId: slug },
					this.versionSlug,
				),
			)
		},

		/**
		 * Navigate back to the schema list, preserving ?_version=.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @return {void}
		 */
		goToList() {
			// REQ-OBVR-006: use buildVersionedRoute to forward ?_version= on navigation.
			this.$router.push(
				buildVersionedRoute(
					'SchemaDesignerList',
					{ slug: this.appSlug },
					this.versionSlug,
				),
			)
		},

		/**
		 * Delete a schema via the store and refresh the list.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {string} slug Schema slug.
		 * @return {Promise<void>}
		 */
		async deleteSchema(slug) {
			// Delete by NUMERIC id, not the slug — OpenRegister's schema API is
			// read-by-slug but write-by-id (`PUT`/`DELETE` on a slug or uuid both
			// 404 "Schema not found"). Deleting by slug silently no-op'd: the
			// success toast fired but the schema stayed. Resolve the id from the
			// list row we were asked to delete; fall back to the slug so an
			// unlisted schema still attempts a delete rather than doing nothing.
			const target = (this.schemas || []).find(
				(s) => (s.slug || (s['@self'] && s['@self'].slug)) === slug,
			)
			const targetId = target
				? (target.id ?? (target['@self'] && target['@self'].id))
				: null
			const ok = await this.store.deleteObject(SCHEMA_TYPE, targetId ?? slug)
			if (!ok) {
				const err = this.store.errors[SCHEMA_TYPE]
				showError(
					this.t('buildiq', 'Failed to delete schema: {error}', {
						error: err || '',
					}),
				)
				return
			}
			await this.refreshList()
			showSuccess(this.t('buildiq', 'Schema {slug} deleted.', { slug }))
			if (this.schemaId === slug) {
				// goToList uses buildVersionedRoute internally — ?_version= is preserved.
				this.goToList()
			}
		},

		/**
		 * Persist the composed schema body via the store (PUT on existing).
		 *
		 * When OpenRegister refuses a breaking change, the designer asks the
		 * author to confirm and calls this again with `acknowledgeBreaking`.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {object} [options] Save options.
		 * @param {boolean} [options.acknowledgeBreaking] Whether the author confirmed a breaking change.
		 * @return {Promise<void>}
		 */
		async save(options = {}) {
			const acknowledgeBreaking = options.acknowledgeBreaking === true
			if (!this.staged || this.saving) {
				return
			}
			this.saving = true
			this.saveError = ''
			this.calculationRefusals = {}
			this.sourceRefusals = {}
			try {
				const body = this.writeBody(this.staged, acknowledgeBreaking)
				// `saveObject` switches to PUT when `id` is present, and the
				// store's `_buildUrl` puts that `id` on the URL tail.
				//
				// It MUST be the schema's numeric id, not the route's slug:
				// OpenRegister's schema API is read-by-slug but write-by-id —
				// `GET /api/schemas/{slug}` is 200 while `PUT /api/schemas/{slug}`
				// (and `PUT /api/schemas/{uuid}`) both 404 "Schema not found";
				// only `PUT /api/schemas/{numericId}` succeeds. Sending the slug
				// meant every save in the designer 404'd, so no schema edit —
				// fields, lifecycle, relations, access — ever persisted.
				const writeId = this.persistedNumericId() ?? this.schemaId
				const data = await this.store.saveObject(SCHEMA_TYPE, {
					...body,
					id: writeId,
				})
				if (!data) {
					const err = this.store.errors[SCHEMA_TYPE]
					if (!acknowledgeBreaking && this.isBreakingRefusal(err)) {
						// OpenRegister wants the author to confirm. Say what they
						// are confirming, then save again with the confirmation.
						this.breakingChanges = describeBreakingChanges(
							this.persisted,
							body,
						)
						return
					}
					this.breakingChanges = null
					this.saveError = this.saveErrorText(err)
					// REQ-BQCF-004: a refused calculation shows on its own field.
					this.calculationRefusals = refusalsByProperty(
						err && typeof err === 'object' ? err.fields : null,
						Object.keys(this.staged.propertyCalculations || {}),
					)
					// REQ-BQRF-003: a refused registry source shows on its own field.
					this.sourceRefusals = sourceRefusalsByField(
						err,
						(this.staged.fields || []).map((field) => field.name),
					)
					return
				}
				this.breakingChanges = null
				this.persisted = data
				this.staged = this.bodyToStaged(data)
				// REQ-BUR-005: a successful save is a session boundary —
				// re-baseline the undo/redo history to the freshly saved
				// staged model, disabling both Undo and Redo.
				if (this.history) {
					this.history.reset(this.staged)
				}
				showSuccess(
					this.t('buildiq', 'Schema saved as version {version}.', {
						version: data.version || this.staged.version,
					}),
				)
				// REQ-BQLS-004: the AI field automations compile against the
				// saved schema, so they are written after it.
				if (this.$refs.aiFields) {
					await this.$refs.aiFields.persist()
				}
			} catch (e) {
				this.saveError = this.errorMessage(e)
			} finally {
				this.saving = false
			}
		},

		/**
		 * The body a save sends.
		 *
		 * Two differences from composeSchemaBody(). `required` is always sent,
		 * because OpenRegister keeps the stored list when the key is missing, so
		 * clearing the last required field never stuck. `version` is left out
		 * while the author has not changed it, so OpenRegister moves the version
		 * to match the change instead of keeping the old number.
		 *
		 * @spec openspec/specs/schema-designer-ui/spec.md
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-list-page-exports-its-records-to-csv-or-excel-req-bqcv-004
		 * @param {object} staged Staged editor model.
		 * @param {boolean} acknowledgeBreaking Whether the author confirmed a breaking change.
		 * @return {object} Request body.
		 */
		writeBody(staged, acknowledgeBreaking) {
			const body = this.composeSchemaBody(staged)
			body.required = body.required || []
			const savedVersion = this.persisted && this.persisted.version
			if (savedVersion && body.version === savedVersion) {
				delete body.version
			}
			if (acknowledgeBreaking) {
				body.acknowledgeBreaking = true
			}
			// REQ-BQCV-004: mark a stored schema exportable on its next save,
			// keeping its other configuration keys; a flag already set stays.
			const configuration = this.persisted
				? exportableConfiguration(this.persisted)
				: null
			if (configuration) {
				body.configuration = configuration
			}
			return body
		},

		/**
		 * Whether a failed save is OpenRegister asking to confirm a breaking change.
		 *
		 * @spec openspec/specs/schema-designer-ui/spec.md
		 * @param {object|string|null} err The store's error for the save.
		 * @return {boolean} True for the 409 breaking-change refusal.
		 */
		isBreakingRefusal(err) {
			if (!err || typeof err !== 'object' || err.status !== 409) {
				return false
			}
			return /breaking/i.test(String(err.details || ''))
		},

		/**
		 * The message shown for a failed save.
		 *
		 * @spec openspec/specs/schema-designer-ui/spec.md
		 * @param {object|string|null} err The store's error for the save.
		 * @return {string} The message.
		 */
		saveErrorText(err) {
			if (typeof err === 'string' && err !== '') {
				return err
			}
			const detail =
				err && typeof err === 'object'
					? typeof err.details === 'string'
						? err.details
						: err.message
					: ''
			return detail
				? this.t('buildiq', 'Could not save the schema: {error}', {
						error: detail,
					})
				: this.t('buildiq', 'Could not save the schema.')
		},

		/**
		 * Revert staged edits back to the persisted body. Routed through
		 * `commitStaged` (REQ-BUR-005 / design.md D5) so the discard itself
		 * is recorded as exactly one history entry — a single undo brings
		 * the discarded staged edits back.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @spec openspec/specs/builder-undo-redo/spec.md#req-bur-005
		 * @return {void}
		 */
		discardChanges() {
			if (this.persisted) {
				this.commitStaged(this.bodyToStaged(this.persisted))
				this.saveError = ''
			}
		},

		/**
		 * REQ-BUR-005: step back one staged state (or no-op at the bottom).
		 *
		 * @return {void}
		 */
		undo() {
			if (!this.history) {
				return
			}
			const prev = this.history.undo()
			if (prev !== null) {
				this.staged = prev
			}
		},

		/**
		 * REQ-BUR-005: step forward one staged state (or no-op at the top).
		 *
		 * @return {void}
		 */
		redo() {
			if (!this.history) {
				return
			}
			const next = this.history.redo()
			if (next !== null) {
				this.staged = next
			}
		},

		/**
		 * REQ-BUR-003: document-level Undo/Redo shortcut handler, mirroring
		 * `PageDesigner.vue`'s guard (design.md D4). No-ops outside detail
		 * mode (no staged model to act on) and inside editable fields.
		 *
		 * @param {KeyboardEvent} event - the keydown event.
		 * @return {void}
		 * @spec openspec/specs/builder-undo-redo/spec.md#req-bur-003
		 */
		onKeydown(event) {
			if (!this.schemaId || !this.staged) {
				return
			}
			if (!event || !(event.ctrlKey || event.metaKey)) {
				return
			}
			if (isEditableTarget(event)) {
				return
			}
			const key = (event.key || '').toLowerCase()
			if (key === 'z' && !event.shiftKey) {
				event.preventDefault()
				this.undo()
			} else if ((key === 'z' && event.shiftKey) || key === 'y') {
				event.preventDefault()
				this.redo()
			}
		},

		/**
		 * Extract a human-readable message from an error/response.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-5
		 * @param {*} e Error.
		 * @return {string} Message.
		 */
		errorMessage(e) {
			if (!e) {
				return ''
			}
			if (e.response && e.response.data) {
				if (typeof e.response.data === 'string') {
					return e.response.data
				}
				if (e.response.data.message) {
					return e.response.data.message
				}
				if (e.response.data.error) {
					return e.response.data.error
				}
			}
			return e.message || String(e)
		},
	},
}
</script>

<style scoped>
.buildiq-schema-designer {
	padding: 16px;
	max-width: 1400px;
}

.buildiq-schema-designer__detail {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.buildiq-schema-designer__detail-header {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 16px;
}

.buildiq-schema-designer__detail-header h2 {
	margin: 8px 0 0;
	font-size: 22px;
	font-weight: 600;
}

.buildiq-schema-designer__detail-actions {
	display: flex;
	gap: 8px;
}

.buildiq-schema-designer__loading {
	display: flex;
	justify-content: center;
	padding: 32px 0;
}

.buildiq-schema-designer__toolbar {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
}

.buildiq-schema-designer__views {
	display: flex;
	gap: 4px;
}

.buildiq-schema-designer__register {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
}

.buildiq-schema-designer__register select {
	min-width: 240px;
	color: var(--color-main-text);
	background-color: var(--color-main-background);
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius-element, var(--border-radius));
}
</style>
