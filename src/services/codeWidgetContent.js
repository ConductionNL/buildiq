/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The settings of a detail page `code` widget (pages-qr-and-barcodes,
 * REQ-BQQR-003) and where they live in the manifest.
 *
 * nextcloud-vue's CnCodeWidget, like every content-driven widget, reads its
 * settings from the widget's `content`:
 * `{ type: "code", content: { format, source, field } }`. Buildiq used to write
 * `format`, `source` and `field` next to `type`, which the widget never reads,
 * so every code made in the editor said "This record has no value for the
 * code". Manifests saved that way are still read: `content` wins, the old
 * top-level keys fill what it lacks, and the next edit moves them into
 * `content`.
 */

/** The code settings the widget reads from `content`. */
export const CODE_SETTING_KEYS = ['format', 'source', 'field']

/**
 * Whether a value is a plain object.
 *
 * @param {unknown} value - anything.
 * @return {boolean}
 */
function isPlainObject(value) {
	return value !== null && typeof value === 'object' && !Array.isArray(value)
}

/**
 * The code settings of a widget, from `content` with the old top-level keys
 * as a fallback.
 *
 * @param {object} widget - a `code` widget.
 * @return {{format?: string, source?: string, field?: string}}
 * @spec openspec/specs/page-codes/spec.md#requirement-detail-pages-can-show-a-code-req-bqqr-003
 */
export function codeSettings(widget) {
	const legacy = {}
	for (const key of CODE_SETTING_KEYS) {
		if (widget && widget[key] !== undefined) {
			legacy[key] = widget[key]
		}
	}
	const content = widget && isPlainObject(widget.content) ? widget.content : {}
	return { ...legacy, ...content }
}

/**
 * Whether a widget keeps its code settings in `content` (the shape the
 * renderer reads), as opposed to the old top-level keys.
 *
 * @param {object} widget - a `code` widget.
 * @return {boolean}
 * @spec openspec/specs/page-codes/spec.md#requirement-detail-pages-can-show-a-code-req-bqqr-003
 */
export function keepsSettingsInContent(widget) {
	return Boolean(widget) && isPlainObject(widget.content)
}

/**
 * A widget with a change applied: code settings go into `content`, anything
 * else (id, title) stays on the widget, and the old top-level code keys are
 * dropped. A source other than `field` drops the field.
 *
 * @param {object} widget - a `code` widget.
 * @param {object} change - the keys to set.
 * @return {object} the new widget.
 * @spec openspec/specs/page-codes/spec.md#requirement-detail-pages-can-show-a-code-req-bqqr-003
 */
export function withCodeChange(widget, change = {}) {
	const content = { ...codeSettings(widget) }
	const next = { ...widget }
	for (const key of CODE_SETTING_KEYS) {
		delete next[key]
	}
	for (const [key, value] of Object.entries(change)) {
		if (CODE_SETTING_KEYS.includes(key)) {
			content[key] = value
		} else {
			next[key] = value
		}
	}
	if (content.source !== 'field') {
		delete content.field
	}
	next.content = content
	return next
}
