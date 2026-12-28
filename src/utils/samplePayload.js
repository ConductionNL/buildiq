/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Sample payloads for the decision-table editor's live preview
 * (business-rules-engine REQ-BRE-012, 'Hit-policy preview shows overlaps').
 */

/**
 * A typed sample value: a number when the text is one, a boolean for
 * true/false, otherwise the trimmed text. An empty field yields undefined.
 *
 * @param {string|number|boolean|null|undefined} raw What the analyst typed.
 * @return {string|number|boolean|undefined}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
export function sampleValue(raw) {
	if (raw === null || raw === undefined) {
		return undefined
	}
	const text = String(raw).trim()
	return text === '' ? undefined : typedText(text)
}

/**
 * Non-empty text as a boolean for true/false, a number when it is one,
 * otherwise the text itself.
 *
 * @param {string} text The trimmed, non-empty text.
 * @return {string|number|boolean}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function typedText(text) {
	if (text === 'true' || text === 'false') {
		return text === 'true'
	}
	const number = Number(text)
	return Number.isFinite(number) ? number : text
}

/**
 * The payload a sample input per column describes. Each value is placed at
 * the column's payload path (dot-separated), or at its name when the path is
 * empty, so the server resolves it exactly as it resolves a real payload.
 *
 * @param {Array<{name: string, expressionPath: string}>} columns The input columns.
 * @param {Object<string, string>} samples What the analyst typed, by column name.
 * @return {object}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
export function samplePayload(columns, samples) {
	const payload = {}
	for (const col of columns) {
		const entry = columnSample(col, samples || {})
		if (entry !== null) {
			placeAt(payload, entry)
		}
	}
	return payload
}

/**
 * One column's sample as a path and a typed value, or null when the column
 * has no name or no value was typed.
 *
 * @param {{name: string, expressionPath: string}} col The input column.
 * @param {Object<string, string>} samples What the analyst typed, by column name.
 * @return {{path: Array<string>, value: string|number|boolean}|null}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function columnSample(col, samples) {
	const name = (col.name || '').trim()
	const value = name === '' ? undefined : sampleValue(samples[name])
	if (value === undefined) {
		return null
	}
	return { path: ((col.expressionPath || '').trim() || name).split('.'), value }
}

/**
 * Set a value at a path in an object, creating the objects on the way.
 *
 * @param {object} payload The object to write into.
 * @param {{path: Array<string>, value: *}} entry Where and what.
 * @return {void}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function placeAt(payload, entry) {
	let node = payload
	for (const key of entry.path.slice(0, -1)) {
		if (typeof node[key] !== 'object' || node[key] === null) {
			node[key] = {}
		}
		node = node[key]
	}
	node[entry.path[entry.path.length - 1]] = entry.value
}

/**
 * The 1-based numbers of the rules a preview outcome matched.
 *
 * @param {{matches?: Array<number>}|null} outcome The server's outcome.
 * @return {Array<number>}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
export function matchedRuleNumbers(outcome) {
	const matches = outcome && Array.isArray(outcome.matches) ? outcome.matches : []
	return matches.map((index) => Number(index) + 1)
}
