// SPDX-License-Identifier: EUPL-1.2
/**
 * placementCanvas — the body slot's placements as the kit's `CnPageEditor`
 * page, and its changes back (hydra change shared-page-editor-kit, task 3.3).
 *
 * The page designer saves the page itself, so the editor runs `embedded`:
 * every change arrives as a whole page. `fromCanvasPage` folds that page back
 * into `widgets[]`: a moved widget changes only its four grid numbers, a
 * configured one its `props`, a removed one leaves, a duplicate is added with
 * a fresh id. Every other key of a placement (`slot`, `_note`, `ncDashboard`,
 * `tabGroup`, `roles`, `visibleWhen`, what the next library adds) is spread
 * through untouched, and placements outside the body slot are never touched.
 *
 * Also the two shape helpers between a v2 `widgetEntry` (`widgetKey` +
 * `props`) and the kit's widget (`type` + `content` + chrome), used by the
 * settings window as well.
 *
 * No Vue import, so it is testable without a browser.
 *
 * @spec openspec/specs/openbuild-page-designer/spec.md
 */

import { mintWidgetId } from './blockInsert.js'
import { applySlotRules, columnsForSlot } from './slotGeometry.js'

const GEOMETRY = ['gridX', 'gridY', 'gridWidth', 'gridHeight']

/**
 * @param {object|Array|undefined} value - plain JSON data.
 * @return {object|Array|undefined} a deep copy of it.
 */
function copy(value) {
	return value === undefined ? undefined : JSON.parse(JSON.stringify(value))
}

/**
 * Write the chrome labels from the settings window onto a props object.
 *
 * @param {object} props - the props being built (mutated).
 * @param {{customTitle?: string, showTitle?: boolean, customIcon?: string}} chrome - the chrome labels.
 * @return {void}
 */
export function applyChromeLabels(props, chrome) {
	if (chrome.customTitle) {
		props.title = chrome.customTitle
	}
	if (typeof chrome.showTitle === 'boolean') {
		props.showTitle = chrome.showTitle
	}
	if (chrome.customIcon) {
		props.icon = chrome.customIcon
	}
}

/**
 * Store props on an entry, or drop the key when nothing is left: an empty
 * `props` would be a change the author never made.
 *
 * @param {object} entry - the placement (mutated).
 * @param {object} props - the props.
 * @return {void}
 */
export function setOrDropProps(entry, props) {
	if (Object.keys(props).length > 0) {
		entry.props = props
	} else {
		delete entry.props
	}
}

/**
 * A placement in the kit's widget shape: the type, its props as `content`,
 * and the chrome the settings window's Appearance tab edits.
 *
 * @param {object} entry - the v2 placement.
 * @return {object} the kit widget.
 */
export function settingsWidgetFor(entry) {
	const props = entry.props && typeof entry.props === 'object' ? entry.props : {}
	const widget = {
		id: entry.id,
		type: entry.widgetKey,
		title: typeof props.title === 'string' ? props.title : '',
		content: copy(props),
		styleConfig:
			props.styleConfig && typeof props.styleConfig === 'object'
				? { ...props.styleConfig }
				: {},
		customTitle: typeof props.title === 'string' ? props.title : '',
		customIcon: typeof props.icon === 'string' ? props.icon : '',
	}
	if (typeof props.showTitle === 'boolean') {
		widget.showTitle = props.showTitle
	}
	return widget
}

/**
 * The props a kit widget stands for, over the placement's existing props so
 * keys the form does not show survive.
 *
 * @param {object} widget - the kit widget.
 * @param {object|null} existingProps - the placement's props.
 * @return {object} the new props.
 */
export function propsFromSettings(widget, existingProps) {
	const content =
		widget.content && typeof widget.content === 'object' ? widget.content : {}
	const props = { ...(existingProps || {}), ...content }
	applyChromeLabels(props, {
		customTitle: widget.customTitle,
		showTitle: widget.showTitle,
		customIcon: widget.customIcon,
	})
	const style = {}
	for (const [key, value] of Object.entries(widget.styleConfig || {})) {
		if (value !== null && value !== undefined) {
			style[key] = value
		}
	}
	if (Object.keys(style).length > 0) {
		props.styleConfig = style
	}
	return props
}

/**
 * The key a body placement has on the canvas: its id, or its position when it
 * has none (an id is optional on a v2 placement and is not minted here, so
 * opening the designer changes nothing).
 *
 * @param {object} entry - the placement.
 * @param {number} index - its index in `widgets[]`.
 * @return {string} the canvas id.
 */
export function canvasKey(entry, index) {
	return typeof entry.id === 'string' && entry.id !== ''
		? entry.id
		: `placement-${index}`
}

/**
 * One body placement as a canvas widget.
 *
 * @param {object} entry - the placement.
 * @param {number} index - its index in `widgets[]`.
 * @return {object} the canvas widget.
 */
function canvasWidget(entry, index) {
	const widget = settingsWidgetFor(entry)
	widget.id = canvasKey(entry, index)
	for (const key of GEOMETRY) {
		if (entry[key] !== undefined) {
			widget[key] = entry[key]
		}
	}
	return widget
}

/**
 * The settings part of a canvas widget, to tell a configure from a move.
 *
 * @param {object} widget - the canvas widget.
 * @return {string} its settings as JSON.
 */
function settingsOf(widget) {
	const rest = { ...(widget || {}) }
	for (const key of ['id', ...GEOMETRY]) {
		delete rest[key]
	}
	return JSON.stringify(rest)
}

/**
 * The body slot as a `cnPage` for `CnPageEditor`.
 *
 * @param {Array<object>} placements - the page's `widgets[]`.
 * @param {object|null} page - the page (for the slot's column count).
 * @return {{version: number, columns: number, widgets: Array<object>}} the canvas page.
 */
export function toCanvasPage(placements, page) {
	const widgets = []
	;(Array.isArray(placements) ? placements : []).forEach((entry, index) => {
		if (entry && entry.slot === 'body') {
			widgets.push(canvasWidget(entry, index))
		}
	})
	return { version: 1, columns: columnsForSlot('body', page), widgets }
}

/**
 * Fold a changed canvas page back into `widgets[]`.
 *
 * @param {{widgets: Array<object>}} canvas - the page `CnPageEditor` emitted.
 * @param {Array<object>} placements - the page's current `widgets[]`.
 * @param {object|null} page - the page (for the slot rules).
 * @return {Array<object>} the new `widgets[]`.
 */
export function fromCanvasPage(canvas, placements, page) {
	const current = Array.isArray(placements) ? placements : []
	const shown = Array.isArray(canvas && canvas.widgets) ? canvas.widgets : []
	const byKey = new Map(shown.map((widget) => [String(widget.id), widget]))
	const used = new Set()
	const next = []
	current.forEach((entry, index) => {
		if (!entry || entry.slot !== 'body') {
			next.push(entry)
			return
		}
		const key = canvasKey(entry, index)
		const widget = byKey.get(key)
		if (!widget) {
			return
		}
		used.add(key)
		const updated = { ...entry }
		for (const name of GEOMETRY) {
			if (widget[name] !== undefined) {
				updated[name] = widget[name]
			}
		}
		if (settingsOf(widget) !== settingsOf(canvasWidget(entry, index))) {
			setOrDropProps(updated, propsFromSettings(widget, entry.props))
		}
		next.push(applySlotRules(updated, page))
	})
	const ids = new Set(current.map((entry) => entry && entry.id).filter(Boolean))
	for (const widget of shown) {
		if (used.has(String(widget.id)) || !widget.type) {
			continue
		}
		const entry = {
			id: mintWidgetId(widget.type, ids),
			widgetKey: widget.type,
			slot: 'body',
		}
		for (const name of GEOMETRY) {
			if (widget[name] !== undefined) {
				entry[name] = widget[name]
			}
		}
		setOrDropProps(entry, propsFromSettings(widget, null))
		next.push(applySlotRules(entry, page))
	}
	return next
}
