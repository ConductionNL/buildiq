/*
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
	if (text === '') {
		return undefined
	}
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
		const name = (col.name || '').trim()
		const value = sampleValue((samples || {})[name])
		if (name === '' || value === undefined) {
			continue
		}
		const path = ((col.expressionPath || '').trim() || name).split('.')
		let node = payload
		for (const key of path.slice(0, -1)) {
			if (typeof node[key] !== 'object' || node[key] === null) {
				node[key] = {}
			}
			node = node[key]
		}
		node[path[path.length - 1]] = value
	}
	return payload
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
