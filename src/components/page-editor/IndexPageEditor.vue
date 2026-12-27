<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - IndexPageEditor — register picker (OR REST), schema picker (OR REST),
  - column selector with @self.* options, actions list, sidebar block,
  - optional cardComponent. Implements REQ-OBPD-004.
  -->
<template>
	<div class="index-page-editor">
		<h3 class="index-page-editor__title">
			{{ t('buildiq', 'Index page') }}
		</h3>
		<DataSourceOriginToggle
			:data-source="config.dataSource || {}"
			@update:dataSource="onDataSourceUpdate" />
		<div v-if="!connectorActive" class="index-page-editor__group">
			<RegisterSchemaFields
				:config="config"
				:registers="registers"
				:schemas="schemas"
				:databaseRegisters="databaseRegisters"
				@register="update('register', $event)"
				@schema="update('schema', $event)" />
			<label>
				{{ t('buildiq', 'Card component (optional)') }}
				<input
					type="text"
					:value="config.cardComponent || ''"
					:placeholder="t('buildiq', 'customComponents key')"
					:aria-invalid="isInvalid('cardComponent')"
					@input="update('cardComponent', $event.target.value)" />
				<InlineFieldMark :error="markFor('cardComponent')" />
			</label>
		</div>

		<fieldset class="index-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Columns') }}</legend>
			<ColumnBuilder
				:modelValue="config.columns || []"
				:schemaProperties="schemaProperties"
				@update:modelValue="update('columns', $event)" />
			<InlineFieldMark :error="markFor('columns')" />
		</fieldset>

		<fieldset
			class="index-page-editor__fieldset"
			data-testid="index-page-search">
			<legend>{{ t('buildiq', 'Search') }}</legend>
			<label class="index-page-editor__inline">
				<input
					type="checkbox"
					data-testid="index-page-inline-search"
					:checked="config.inlineSearch === true"
					@change="onInlineSearchToggle($event.target.checked)" />
				{{ t('buildiq', 'Show the search box above the list') }}
			</label>
			<label>
				{{ t('buildiq', 'Search placeholder') }}
				<input
					type="text"
					data-testid="index-page-search-placeholder"
					:value="config.searchPlaceholder || ''"
					:placeholder="t('buildiq', 'Search permits')"
					@input="update('searchPlaceholder', $event.target.value)" />
			</label>
		</fieldset>

		<fieldset class="index-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Views') }}</legend>
			<IndexViewModesBuilder
				:config="config"
				:schemaProperties="schemaProperties"
				@update:config="$emit('update:config', $event)" />
			<label class="index-page-editor__inline">
				<input
					type="checkbox"
					data-manual-order
					:checked="manualOrder"
					@change="$emit('update:manualOrder', $event.target.checked)" />
				{{ t('buildiq', 'Users can order rows by dragging') }}
			</label>
		</fieldset>

		<fieldset class="index-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Actions') }}</legend>
			<WriteActionSwitches
				:config="config"
				:actions="writeActions"
				:readOnly="databaseReadOnly"
				@set="setWriteAction" />
			<label class="index-page-editor__inline">
				<input
					type="checkbox"
					data-testid="index-page-allow-export"
					:checked="config.allowExport === true"
					@change="onExportToggle($event.target.checked)" />
				{{ t('buildiq', 'Export to CSV or Excel') }}
			</label>
			<ActionBuilder
				:modelValue="config.actions || []"
				:pages="pages"
				:flows="flows"
				@update:modelValue="update('actions', $event)" />
			<InlineFieldMark :error="markFor('actions')" />
		</fieldset>

		<fieldset class="index-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Sidebar') }}</legend>
			<label class="index-page-editor__inline">
				<input
					type="checkbox"
					:checked="sidebarEnabled"
					@change="onSidebarToggle($event.target.checked)" />
				{{ t('buildiq', 'Enabled') }}
			</label>
			<InlineFieldMark :error="markFor('sidebar')" />
			<SidebarSectionBuilder
				v-if="sidebarEnabled"
				:modelValue="(config.sidebar && config.sidebar.columnGroups) || []"
				@update:modelValue="updateSidebar('columnGroups', $event)" />
		</fieldset>

		<fieldset class="index-page-editor__fieldset" data-testid="index-page-scan">
			<legend>{{ t('buildiq', 'Scan') }}</legend>
			<label class="index-page-editor__inline">
				<input
					type="checkbox"
					:checked="scanEnabled"
					@change="onScanToggle($event.target.checked)" />
				{{ t('buildiq', 'Find a record by scanning its code') }}
			</label>
			<template v-if="scanEnabled">
				<label>
					{{ t('buildiq', 'Field that holds the code') }}
					<select
						:value="scan.field || ''"
						data-testid="index-page-scan-field"
						@change="updateScan('field', $event.target.value)">
						<option value="">
							{{ t('buildiq', 'Choose a field') }}
						</option>
						<option
							v-for="name in scanFieldOptions"
							:key="name"
							:value="name">
							{{ name }}
						</option>
					</select>
				</label>
				<label>
					{{ t('buildiq', 'When a code is scanned') }}
					<select
						:value="scan.onMatch || 'open'"
						data-testid="index-page-scan-match"
						@change="updateScan('onMatch', $event.target.value)">
						<option value="open">
							{{ t('buildiq', 'Open the matching record') }}
						</option>
						<option value="filter">
							{{ t('buildiq', 'Show the matching records') }}
						</option>
					</select>
				</label>
			</template>
			<InlineFieldMark :error="markFor('scan')" />
		</fieldset>

		<fieldset class="index-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Saved views') }}</legend>
			<label class="index-page-editor__inline">
				<input
					type="checkbox"
					:checked="config.allowSavedViews === true"
					@change="onSavedViewsToggle($event.target.checked)" />
				{{ t('buildiq', 'Let app users save their own views') }}
			</label>
			<p class="index-page-editor__hint">
				{{
					t(
						'buildiq',
						'Views for everyone: every app user of this page finds these in the views list.',
					)
				}}
			</p>
			<SavedViewsBuilder
				:modelValue="config.defaultSavedViews || []"
				:schemaProperties="schemaProperties"
				@update:modelValue="update('defaultSavedViews', $event)" />
			<InlineFieldMark :error="markFor('defaultSavedViews')" />
		</fieldset>
	</div>
</template>

<script>
import DataSourceOriginToggle from './DataSourceOriginToggle.vue'
import ActionBuilder from './fields/ActionBuilder.vue'
import ColumnBuilder from './fields/ColumnBuilder.vue'
import IndexViewModesBuilder from './fields/IndexViewModesBuilder.vue'
import InlineFieldMark from './fields/InlineFieldMark.vue'
import RegisterSchemaFields from './fields/RegisterSchemaFields.vue'
import SavedViewsBuilder from './fields/SavedViewsBuilder.vue'
import SidebarSectionBuilder from './fields/SidebarSectionBuilder.vue'
import WriteActionSwitches from './fields/WriteActionSwitches.vue'
import { useEditorRegisterPicker } from '../../composables/useEditorRegisterPicker.js'
import {
	pageEditorBaseMixin,
	pageEditorSchemaBoundMixin,
} from '../../mixins/pageEditorBase.js'
import { pageEditorDatabaseMixin } from '../../mixins/pageEditorDatabase.js'
import { pageEditorValidationMixin } from '../../mixins/pageEditorValidation.js'

export default {
	name: 'IndexPageEditor',
	components: {
		ColumnBuilder,
		ActionBuilder,
		SidebarSectionBuilder,
		InlineFieldMark,
		RegisterSchemaFields,
		DataSourceOriginToggle,
		IndexViewModesBuilder,
		SavedViewsBuilder,
		WriteActionSwitches,
	},

	mixins: [
		pageEditorBaseMixin,
		pageEditorValidationMixin,
		pageEditorSchemaBoundMixin,
		pageEditorDatabaseMixin,
	],

	props: {
		pageType: {
			type: String,
			default: 'index',
		},

		/** This app's pages, for a "go to a page" action. */
		pages: {
			type: Array,
			default: () => [],
		},

		/** The app's declared flows (`{flow, label?}`), for a "start a flow" action. */
		flows: {
			type: Array,
			default: () => [],
		},

		/** Whether users of the built app may order rows by dragging (`page.manualOrder`, REQ-PEC-009). */
		manualOrder: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:config', 'update:manualOrder'],

	setup: useEditorRegisterPicker,

	computed: {
		/**
		 * The config keys a read-only database switches off on an index page.
		 *
		 * @return {string[]}
		 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-pages-follow-the-databases-write-setting-req-bqdb-002
		 */
		writeActionKeys() {
			return ['showAdd', 'showEditAction', 'showDeleteAction']
		},

		/**
		 * The write action switches of an index page.
		 *
		 * @return {Array<{key: string, label: string}>}
		 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-pages-follow-the-databases-write-setting-req-bqdb-002
		 */
		writeActions() {
			return [
				{ key: 'showAdd', label: this.t('buildiq', 'Add button') },
				{ key: 'showEditAction', label: this.t('buildiq', 'Edit button') },
				{
					key: 'showDeleteAction',
					label: this.t('buildiq', 'Delete button'),
				},
			]
		},

		/**
		 * Observed behaviour of `validatedConfigKeys` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		validatedConfigKeys() {
			return [
				'register',
				'schema',
				'cardComponent',
				'columns',
				'actions',
				'sidebar',
				'scan',
				'viewModes',
				'calendar',
				'board',
				'dateAxis',
				'defaultSavedViews',
			]
		},

		/**
		 * The page's scan block, or an empty one.
		 *
		 * @return {object}
		 * @spec openspec/changes/archive/2026-11-24-pages-qr-and-barcodes/specs/page-codes/spec.md#requirement-index-pages-can-scan-to-find-a-record-req-bqqr-001
		 */
		scan() {
			const scan = this.config.scan
			return scan && typeof scan === 'object' ? scan : {}
		},

		/**
		 * Whether the page scans to find a record.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-pages-qr-and-barcodes/specs/page-codes/spec.md#requirement-index-pages-can-scan-to-find-a-record-req-bqqr-001
		 */
		scanEnabled() {
			return this.scan.enabled === true
		},

		/**
		 * The schema's properties the code can be in, with the chosen field kept
		 * even when the schema has not loaded yet.
		 *
		 * @return {Array<string>}
		 * @spec openspec/changes/archive/2026-11-24-pages-qr-and-barcodes/specs/page-codes/spec.md#requirement-index-pages-can-scan-to-find-a-record-req-bqqr-001
		 */
		scanFieldOptions() {
			const names = Object.keys(this.schemaProperties || {}).sort()
			const chosen = this.scan.field
			if (chosen && !names.includes(chosen)) {
				names.unshift(chosen)
			}
			return names
		},

		/**
		 * Whether this page binds an OpenConnector data source (hides the
		 * OpenRegister register/schema pickers). REQ-OCAS-002.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-06-14-openconnector-api-sources/tasks.md#task-3.2
		 */
		connectorActive() {
			return !!(this.config.dataSource && this.config.dataSource.connector)
		},

		/**
		 * Observed behaviour of `sidebarEnabled` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		sidebarEnabled() {
			const s = this.config.sidebar
			if (s == null) {
				return false
			}
			if (typeof s === 'boolean') {
				return s
			}
			return s && s.enabled !== false
		},
	},

	methods: {
		/**
		 * Write one key on the page's `config` block and emit the whole block
		 * back to PageDesigner. Only the named key is touched, so config keys
		 * this editor does not surface round-trip losslessly.
		 *
		 * @param {string} key - the config key being written: `register`, `schema`, `cardComponent`, `columns` or `actions`. Writing `register` also drops `schema`, since a schema is only meaningful inside its register.
		 * @param {string|Array<object>} value - the new value: a slug/component key from a `<select>`/`<input>`, or the rebuilt array from ColumnBuilder / ActionBuilder. An empty string, `null` or an empty array deletes the key instead of storing it.
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		update(key, value) {
			const next = { ...this.config }
			if (
				value === ''
				|| value === null
				|| (Array.isArray(value) && value.length === 0)
			) {
				delete next[key]
			} else {
				next[key] = value
			}
			// When register changes, clear schema dependency.
			if (key === 'register') {
				delete next.schema
			}
			this.$emit('update:config', next)
		},

		/**
		 * Turn the sidebar block on or off. Switching it off deletes
		 * `config.sidebar` outright — including any column groups authored
		 * under it — rather than leaving `{ enabled: false }` behind.
		 *
		 * @param {boolean} enabled - the checkbox's new `checked` state.
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		onSidebarToggle(enabled) {
			const next = { ...this.config }
			if (!enabled) {
				delete next.sidebar
			} else {
				const current =
					(typeof next.sidebar === 'object' && next.sidebar) || {}
				next.sidebar = { ...current, enabled: true }
			}
			this.$emit('update:config', next)
		},

		/**
		 * Show the list's search box above the table instead of in the
		 * sidebar. Off deletes `config.inlineSearch`, the library default.
		 *
		 * @param {boolean} enabled - the checkbox's new state.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-list-page-searches-its-records-by-keyword-req-bqcv-005
		 */
		onInlineSearchToggle(enabled) {
			const next = { ...this.config }
			if (enabled) {
				next.inlineSearch = true
			} else {
				delete next.inlineSearch
			}
			this.$emit('update:config', next)
		},

		/**
		 * Offer the list's Export menu (CSV or Excel through OpenRegister's
		 * export), or not. Off stores `allowExport: false`, so the maker's
		 * choice survives a later change of the default.
		 *
		 * @param {boolean} enabled - the checkbox's new state.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-list-page-exports-its-records-to-csv-or-excel-req-bqcv-004
		 */
		onExportToggle(enabled) {
			this.$emit('update:config', {
				...this.config,
				allowExport: enabled === true,
			})
		},

		/**
		 * Let app users save their own views on this page, or not. Off
		 * deletes `config.allowSavedViews` rather than storing `false`, which
		 * nextcloud-vue reads as "turn the Views tab off" and so would also
		 * hide the views the maker defined for everyone.
		 *
		 * @param {boolean} enabled - the switch's new state.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-data-index-grid-and-saved-views/tasks.md#t05
		 */
		onSavedViewsToggle(enabled) {
			const next = { ...this.config }
			if (enabled) {
				next.allowSavedViews = true
			} else {
				delete next.allowSavedViews
			}
			this.$emit('update:config', next)
		},

		/**
		 * Write one key inside the sidebar block, promoting a legacy boolean
		 * `sidebar: true` to the object form `{ enabled: true }` on the way.
		 *
		 * @param {string} key - the sidebar key being written; currently only `columnGroups`.
		 * @param {Array<object>} value - the rebuilt column-group list from SidebarSectionBuilder. Stored as-is, including when empty, so the sidebar stays enabled with no groups.
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		updateSidebar(key, value) {
			const next = { ...this.config }
			const current = (typeof next.sidebar === 'object' && next.sidebar) || {
				enabled: true,
			}
			next.sidebar = { ...current, [key]: value }
			this.$emit('update:config', next)
		},

		/**
		 * Turn scanning on or off. Off deletes `config.scan`; on starts it as
		 * opening the one matching record, keeping a field chosen before.
		 *
		 * @param {boolean} enabled - the checkbox's new state.
		 * @spec openspec/changes/archive/2026-11-24-pages-qr-and-barcodes/specs/page-codes/spec.md#requirement-index-pages-can-scan-to-find-a-record-req-bqqr-001
		 */
		onScanToggle(enabled) {
			const next = { ...this.config }
			if (!enabled) {
				delete next.scan
			} else {
				next.scan = {
					enabled: true,
					field: this.scan.field || '',
					onMatch: this.scan.onMatch || 'open',
				}
			}
			this.$emit('update:config', next)
		},

		/**
		 * Write one key of the scan block.
		 *
		 * @param {string} key - `field` or `onMatch`.
		 * @param {string} value - the chosen value.
		 * @spec openspec/changes/archive/2026-11-24-pages-qr-and-barcodes/specs/page-codes/spec.md#requirement-index-pages-can-scan-to-find-a-record-req-bqqr-001
		 */
		updateScan(key, value) {
			const next = { ...this.config }
			next.scan = {
				enabled: true,
				onMatch: 'open',
				...this.scan,
				[key]: value,
			}
			this.$emit('update:config', next)
		},

		/**
		 * Load the schemas of one register into the schema dropdown.
		 *
		 * @param {string} register - slug of the register to list schemas for, i.e. `config.register`.
		 * @return {Promise<void>} - resolves once `this.schemas` holds the result (`[]` when the request fails).
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		async fetchSchemas(register) {
			const schemas = await this.picker.fetchSchemas(register)
			// A slower answer for a register that is no longer selected must
			// not overwrite the current one.
			if (register === this.config.register) {
				this.schemas = schemas
			}
		},

		/**
		 * Load one schema's JSON-Schema `properties` map, which ColumnBuilder
		 * turns into the column field picker's options.
		 *
		 * @param {string} register - slug of the register the schema lives in.
		 * @param {string} schema - slug of the schema whose properties are wanted.
		 * @return {Promise<void>} - resolves once `this.schemaProperties` holds the map (`{}` when the request fails).
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		async fetchSchemaProperties(register, schema) {
			// The schema list already carries every schema's properties, so a
			// schema switch within the loaded register needs no request: the
			// column picker follows the selection at once.
			const loaded = (this.schemas || []).find(
				(entry) =>
					entry
					&& (String(entry.slug) === String(schema)
						|| String(entry.id) === String(schema)),
			)
			if (loaded && loaded.properties) {
				this.schemaProperties = loaded.properties
				return
			}
			const properties = await this.picker.fetchSchemaProperties(
				register,
				schema,
			)
			// Keep only the answer for the schema still selected.
			if (register === this.config.register && schema === this.config.schema) {
				this.schemaProperties = properties
			}
		},

		/**
		 * Persist a `dataSource` change from the origin toggle onto the page
		 * config. Clearing the connector block deletes `dataSource` entirely
		 * when nothing else lives there, so a register-bound page round-trips
		 * byte-identically (REQ-OCAS-002 regression guard).
		 *
		 * @param {object} dataSource - the updated dataSource object.
		 * @spec openspec/changes/archive/2026-06-14-openconnector-api-sources/tasks.md#task-3.2
		 */
		onDataSourceUpdate(dataSource) {
			const next = { ...this.config }
			if (!dataSource || Object.keys(dataSource).length === 0) {
				delete next.dataSource
			} else {
				next.dataSource = dataSource
			}
			this.$emit('update:config', next)
		},
	},
}
</script>

<style scoped lang="scss">
@use '../../assets/editor-controls.scss' as c;

.index-page-editor {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 12px;
}

.index-page-editor__title {
	margin: 0;
	font-size: 16px;
	font-weight: 600;
}

.index-page-editor__group {
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.index-page-editor__group label {
	display: flex;
	flex-direction: column;
	gap: 2px;
	font-size: 13px;
}

.index-page-editor__group input,
.index-page-editor__group select {
	@include c.control;
}

.index-page-editor__fieldset {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	padding: 8px;
}

.index-page-editor__fieldset legend {
	padding: 0 6px;
	font-weight: 600;
	font-size: 13px;
}

.index-page-editor__hint {
	margin: 0 0 6px;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.index-page-editor__inline {
	display: inline-flex;
	gap: 6px;
	align-items: center;
	margin-bottom: 6px;
}
</style>
