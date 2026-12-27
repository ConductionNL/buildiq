// SPDX-License-Identifier: EUPL-1.2
/**
 * dashboardCanvas — a v1 dashboard page (`config.widgets` definitions plus
 * `config.layout` items) as the kit's `CnPageEditor` page, and its changes
 * back (hydra change shared-page-editor-kit, task 3.3).
 *
 * The page is read with the kit's own `toCnPage(config, 'manifest-dashboard')`.
 * The fold-back only takes what the canvas owns: the four grid numbers of each
 * layout item, which items are left, and duplicates. Widget settings stay with
 * the widget list (`WidgetBuilder`), so a definition is never rewritten here
 * and every key of a layout item the canvas does not move survives.
 *
 * No Vue import, so it is testable without a browser.
 *
 * @spec openspec/specs/openbuild-page-designer/spec.md
 */

import { toCnPage } from '@conduction/nextcloud-vue/dist/esm/utils/cnPage.js'

const GEOMETRY = ['gridX', 'gridY', 'gridWidth', 'gridHeight']

/**
 * The dashboard config as a cnPage for the canvas.
 *
 * @param {object} config - the page's `config` block.
 * @return {object} the cnPage v1 page.
 */
export function dashboardCanvasPage(config) {
	const source = config || {}
	return toCnPage(
		{
			widgets: Array.isArray(source.widgets) ? source.widgets : [],
			layout: Array.isArray(source.layout) ? source.layout : [],
		},
		'manifest-dashboard',
	)
}

/**
 * The canvas id of a layout item, the way `toCnPage` names it.
 *
 * @param {object} item - the layout item.
 * @param {number} index - its index in `layout`.
 * @return {string} the canvas id.
 */
function canvasIdOf(item, index) {
	return String(item && item.id !== undefined ? item.id : `widget-${index + 1}`)
}

/**
 * A definition id not yet taken: the source id with `-copy`, `-copy-2`, ...
 *
 * @param {string} base - the definition id being copied.
 * @param {Set<string>} used - the ids taken (mutated: the new id is added).
 * @return {string} the new id.
 */
function freeDefId(base, used) {
	let id = `${base}-copy`
	let n = 2
	while (used.has(id)) {
		id = `${base}-copy-${n}`
		n++
	}
	used.add(id)
	return id
}

/**
 * @param {object} widget - a canvas widget.
 * @return {object} Only the geometry keys the widget defines.
 */
function geometryOf(widget) {
	const geometry = {}
	for (const key of GEOMETRY) {
		if (widget[key] !== undefined) {
			geometry[key] = widget[key]
		}
	}
	return geometry
}

/**
 * Place every canvas widget: a widget still in the layout keeps its keys with
 * the canvas's geometry, a duplicate gets a copy of its source definition.
 *
 * @param {object[]} canvasWidgets - the widgets the canvas emitted.
 * @param {object[]} defs - the config's widget definitions.
 * @param {object[]} layout - the config's layout items.
 * @return {{newDefs: object[], nextLayout: object[]}} the added definitions and the next layout.
 */
function placeCanvasWidgets(canvasWidgets, defs, layout) {
	const byCanvasId = new Map(
		layout.map((item, index) => [canvasIdOf(item, index), item]),
	)
	const usedDefIds = new Set(defs.map((def) => def && def.id))
	let nextLayoutId =
		layout.reduce((max, item) => Math.max(max, Number(item && item.id) || 0), 0)
		+ 1

	const newDefs = []
	const nextLayout = []
	for (const widget of canvasWidgets) {
		const geometry = geometryOf(widget)
		const original = byCanvasId.get(String(widget.id))
		if (original) {
			nextLayout.push({ ...original, ...geometry })
			continue
		}
		const fromId = widget._from && widget._from.widgetId
		const def = defs.find((candidate) => candidate && candidate.id === fromId)
		if (!def) {
			continue
		}
		const id = freeDefId(String(def.id), usedDefIds)
		newDefs.push({ ...JSON.parse(JSON.stringify(def)), id })
		nextLayout.push({ id: nextLayoutId++, widgetId: id, ...geometry })
	}
	return { newDefs, nextLayout }
}

/**
 * The definitions to keep: one that was placed before and is no longer placed
 * is dropped, one that was never placed stays.
 *
 * @param {object[]} defs - the config's widget definitions.
 * @param {object[]} layout - the config's layout items before.
 * @param {object[]} nextLayout - the layout items now.
 * @return {object[]} the definitions that stay.
 */
function keptDefinitions(defs, layout, nextLayout) {
	const placedBefore = new Set(layout.map((item) => item && item.widgetId))
	const placedNow = new Set(nextLayout.map((item) => item.widgetId))
	return defs.filter(
		(def) => !def || !placedBefore.has(def.id) || placedNow.has(def.id),
	)
}

/**
 * Fold a canvas page back into the dashboard config.
 *
 * - a layout item still on the canvas keeps every key, with the canvas's grid numbers;
 * - a layout item gone from the canvas is dropped, and so is its definition when no
 *   other item places it (definitions that were never placed stay);
 * - a widget the canvas added (Duplicate) gets a copy of its source definition under
 *   a fresh id and a layout item with the next numeric id.
 *
 * @param {object} canvas - the page `CnPageEditor` emitted.
 * @param {object} config - the page's current `config` block.
 * @return {object} the next `config` (other keys untouched).
 * @spec openspec/specs/openbuild-page-designer/spec.md
 */
export function fromDashboardCanvas(canvas, config) {
	const source = config || {}
	const defs = Array.isArray(source.widgets) ? source.widgets : []
	const layout = Array.isArray(source.layout) ? source.layout : []
	const { newDefs, nextLayout } = placeCanvasWidgets(
		canvas && Array.isArray(canvas.widgets) ? canvas.widgets : [],
		defs,
		layout,
	)
	const keptDefs = keptDefinitions(defs, layout, nextLayout)
	const next = {
		...source,
		widgets: [...keptDefs, ...newDefs],
		layout: nextLayout,
	}
	for (const key of ['widgets', 'layout']) {
		if (next[key].length === 0) {
			delete next[key]
		}
	}
	return next
}
