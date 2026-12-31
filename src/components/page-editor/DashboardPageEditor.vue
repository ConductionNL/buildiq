<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - DashboardPageEditor — widgets list + layout canvas. Reuses
  - WidgetBuilder.vue and the kit's CnPageEditor.
  -->
<template>
	<div class="dashboard-page-editor">
		<h3 class="dashboard-page-editor__title">
			{{ t('buildiq', 'Dashboard page') }}
		</h3>

		<DataSourceOriginToggle
			:data-source="config.dataSource || {}"
			@update:dataSource="onDataSourceUpdate" />

		<fieldset class="dashboard-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Widgets') }}</legend>
			<WidgetBuilder
				:modelValue="config.widgets || []"
				@update:modelValue="update('widgets', $event)"
				@add:connectorWidget="placeConnectorWidget" />
			<button
				type="button"
				class="dashboard-page-editor__add-chart"
				@click="addChart">
				+ {{ t('buildiq', 'Add chart') }}
			</button>
			<button
				type="button"
				class="dashboard-page-editor__add-chart"
				data-testid="dashboard-page-add-count"
				@click="addCount">
				+ {{ t('buildiq', 'Add count') }}
			</button>
			<InlineFieldMark :error="markFor('widgets')" />
		</fieldset>

		<fieldset class="dashboard-page-editor__fieldset">
			<legend>{{ t('buildiq', 'Layout') }}</legend>
			<!-- The layout on the kit's page editor (hydra shared-page-editor-kit 3.3):
			     move, resize, duplicate, remove and Add widget; settings stay in the
			     widget list above, so Configure scrolls to the widget's row. -->
			<CnPageEditor
				class="dashboard-page-editor__canvas"
				:page="canvasPage"
				:editing="true"
				:embedded="true"
				:hostAdds="true"
				:hostConfigures="true"
				:columnChoices="[]"
				:includeRegistry="false"
				:catalogue="canvasCards"
				data-testid="dashboard-page-canvas"
				@change="onCanvasChange"
				@add="onCanvasAdd"
				@configure="onCanvasConfigure">
				<template #widget="{ item }">
					<span class="dashboard-page-editor__canvas-label">{{
						item.title || item.type || item.id
					}}</span>
				</template>
			</CnPageEditor>
			<InlineFieldMark :error="markFor('layout')" />
		</fieldset>
	</div>
</template>

<script>
import { CnPageEditor, widgetCatalogue } from '@conduction/nextcloud-vue'
import DataSourceOriginToggle from './DataSourceOriginToggle.vue'
import InlineFieldMark from './fields/InlineFieldMark.vue'
import WidgetBuilder from './fields/WidgetBuilder.vue'
import { pageEditorBaseMixin } from '../../mixins/pageEditorBase.js'
import { pageEditorValidationMixin } from '../../mixins/pageEditorValidation.js'
import {
	dashboardCanvasPage,
	fromDashboardCanvas,
} from '../../services/dashboardCanvas.js'
import {
	layoutWithItemFor,
	newChartWidget,
	nextChartId,
} from './fields/chartWidget.js'
import {
	COUNT_WIDGET_TYPE,
	newCountWidget,
	nextCountId,
} from './fields/countWidget.js'

export default {
	name: 'DashboardPageEditor',
	components: {
		CnPageEditor,
		WidgetBuilder,
		InlineFieldMark,
		DataSourceOriginToggle,
	},

	mixins: [pageEditorBaseMixin, pageEditorValidationMixin],
	props: {
		pageType: {
			type: String,
			default: 'dashboard',
		},
	},

	computed: {
		/**
		 * Observed behaviour of `validatedConfigKeys` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		validatedConfigKeys() {
			return ['widgets', 'layout']
		},

		/**
		 * The dashboard as the canvas's cnPage (format `manifest-dashboard`).
		 *
		 * @return {object} the cnPage v1 page.
		 */
		canvasPage() {
			return dashboardCanvasPage(this.config)
		},

		/**
		 * Add widget on the canvas offers what this editor can add: a chart and a count.
		 *
		 * @return {Array<object>} the picker cards.
		 */
		canvasCards() {
			return widgetCatalogue({ include: ['chart', COUNT_WIDGET_TYPE] })
		},
	},

	methods: {
		/**
		 * Write one key on the page's `config` block. Only the named key is
		 * touched, so config keys this editor does not surface round-trip
		 * losslessly.
		 *
		 * @param {string} key - the config key being written: `widgets` or `layout`.
		 * @param {Array<object>} value - the rebuilt list from WidgetBuilder or the layout canvas. Any falsy value or an empty array deletes the key rather than storing `[]`.
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-page-designer-ui/tasks.md#task-3
		 */
		update(key, value) {
			const next = { ...this.config }
			if (!value || (Array.isArray(value) && value.length === 0)) {
				delete next[key]
			} else {
				next[key] = value
			}
			this.$emit('update:config', next)
		},

		/**
		 * Add a connector widget to the dashboard: its definition to `widgets`
		 * and a full-width cell below the existing layout to `layout`, in one
		 * update so neither write overwrites the other (REQ-BQCB-003).
		 *
		 * @param {object} widget - the `connector-data` widget definition.
		 * @spec openspec/changes/archive/2026-11-24-integrations-connector-bound-pages/specs/connector-bound-page-runtime/spec.md#requirement-a-maker-can-place-a-connector-widget-on-a-dashboard-req-bqcb-003
		 */
		placeConnectorWidget(widget) {
			const widgets = Array.isArray(this.config.widgets)
				? this.config.widgets
				: []
			const layout = Array.isArray(this.config.layout)
				? this.config.layout
				: []
			const bottom = layout.reduce(
				(max, item) =>
					Math.max(
						max,
						(Number(item && item.gridY) || 0)
							+ (Number(item && item.gridHeight) || 0),
					),
				0,
			)
			this.$emit('update:config', {
				...this.config,
				widgets: [...widgets, widget],
				layout: [
					...layout,
					{
						id: widget.id,
						widgetId: widget.id,
						gridX: 0,
						gridY: bottom,
						gridWidth: 12,
						gridHeight: 4,
					},
				],
			})
		},

		/**
		 * Add a chart widget with a unique id and, in the same change, a
		 * layout item for it at the first free row, unless one already
		 * references that id: a widget without a layout item is not drawn.
		 *
		 * @spec openspec/changes/archive/2026-11-24-pages-chart-widget-authoring/specs/page-chart-authoring/spec.md#requirement-a-new-chart-is-placed-on-the-page-req-bqcw-003
		 */
		addChart() {
			const widgets = Array.isArray(this.config.widgets)
				? this.config.widgets
				: []
			const id = nextChartId(widgets)
			this.$emit('update:config', {
				...this.config,
				widgets: [...widgets, newChartWidget(id)],
				layout: layoutWithItemFor(this.config.layout, id),
			})
		},

		/**
		 * Add a count tile (a `stats-block` widget) with a unique id and, in
		 * the same change, a layout item for it at the first free row, so it
		 * is drawn on the page.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-maker-adds-a-dashboard-page-req-bqcv-007
		 */
		addCount() {
			const widgets = Array.isArray(this.config.widgets)
				? this.config.widgets
				: []
			const id = nextCountId(widgets)
			this.$emit('update:config', {
				...this.config,
				widgets: [...widgets, newCountWidget(id)],
				layout: layoutWithItemFor(this.config.layout, id),
			})
		},

		/**
		 * A move, resize, duplicate or remove on the canvas, folded back into
		 * `widgets` and `layout` (settings are never written from the canvas).
		 *
		 * @param {object} canvas - the page `CnPageEditor` emitted.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-maker-adds-a-dashboard-page-req-bqcv-007
		 */
		onCanvasChange(canvas) {
			this.$emit('update:config', fromDashboardCanvas(canvas, this.config))
		},

		/**
		 * Add widget on the canvas: a chart or a count at the spot the picker chose.
		 *
		 * @param {{card: object, spot: object}} added - the picked card and its spot.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-maker-adds-a-dashboard-page-req-bqcv-007
		 */
		onCanvasAdd({ card, spot }) {
			const widgets = Array.isArray(this.config.widgets)
				? this.config.widgets
				: []
			const layout = Array.isArray(this.config.layout)
				? this.config.layout
				: []
			const isCount = card && card.type === COUNT_WIDGET_TYPE
			const id = isCount ? nextCountId(widgets) : nextChartId(widgets)
			const widget = isCount ? newCountWidget(id) : newChartWidget(id)
			const nextId =
				layout.reduce(
					(max, item) => Math.max(max, Number(item && item.id) || 0),
					0,
				) + 1
			const item = spot
				? {
						id: nextId,
						widgetId: id,
						gridX: spot.x,
						gridY: spot.y,
						gridWidth: spot.w,
						gridHeight: spot.h,
					}
				: layoutWithItemFor(layout, id).slice(-1)[0]
			this.$emit('update:config', {
				...this.config,
				widgets: [...widgets, widget],
				layout: [...layout, item],
			})
		},

		/**
		 * Configure on the canvas: bring the widget's row in the widget list into view.
		 *
		 * @param {object} widget - the canvas widget.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-maker-adds-a-dashboard-page-req-bqcv-007
		 */
		onCanvasConfigure(widget) {
			const defId =
				widget && widget._from ? widget._from.widgetId : widget && widget.id
			const row = this.$el.querySelector(
				`[data-widget-id="${CSS.escape(String(defId))}"]`,
			)
			if (row) {
				row.scrollIntoView({ block: 'nearest' })
				const field = row.querySelector('input')
				if (field) {
					field.focus()
				}
			}
		},

		/**
		 * Persist a `dataSource` change from the origin toggle onto the
		 * dashboard config (REQ-OCAS-002).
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

.dashboard-page-editor {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 12px;
}

.dashboard-page-editor__title {
	margin: 0;
	font-size: 16px;
	font-weight: 600;
}

.dashboard-page-editor__fieldset {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	padding: 8px;
}

.dashboard-page-editor__add-chart {
	align-self: flex-start;
	margin-top: 6px;
	@include c.add-button;
}

.dashboard-page-editor__canvas {
	border: 1px dashed var(--color-border);
	border-radius: var(--border-radius);
	min-height: 60px;
}

.dashboard-page-editor__canvas-label {
	display: block;
	padding: 8px;
	font-size: 13px;
}

.dashboard-page-editor__fieldset legend {
	padding: 0 6px;
	font-weight: 600;
	font-size: 13px;
}
</style>
