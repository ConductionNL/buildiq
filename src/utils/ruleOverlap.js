/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Overlap detection for decision-table rules (REQ-BRE-012). A numeric cell
 * (`>= 18`, `< 30`, `18..30`, `== 5` or a bare number) becomes an interval and
 * a don't-care cell is unbounded. Two rules overlap when every column's
 * intervals intersect. A cell this cannot read as a number only overlaps a
 * cell with the same text, so no overlap is ever claimed on a guess.
 */

const DONT_CARE = ['', '-', '*', 'any']
const NUMBER = '(-?\\d+(?:\\.\\d+)?)'
const COMPARISON = new RegExp('^(==|<=|>=|<|>)\\s*' + NUMBER + '$')
const RANGE = new RegExp('^' + NUMBER + '\\s*\\.\\.\\s*' + NUMBER + '$')
const BARE_NUMBER = new RegExp('^' + NUMBER + '$')

const UNBOUNDED = Object.freeze({
	lo: -Infinity,
	loInc: false,
	hi: Infinity,
	hiInc: false,
})

/**
 * The trimmed cell source, '' for none.
 *
 * @param {*} raw The cell.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function source(raw) {
	return raw === undefined || raw === null ? '' : String(raw).trim()
}

/**
 * The interval a comparison cell allows.
 *
 * @param {string} op The operator.
 * @param {number} n The operand.
 * @return {{lo: number, loInc: boolean, hi: number, hiInc: boolean}}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function comparisonInterval(op, n) {
	switch (op) {
		case '>=':
			return { ...UNBOUNDED, lo: n, loInc: true }
		case '>':
			return { ...UNBOUNDED, lo: n, loInc: false }
		case '<=':
			return { ...UNBOUNDED, hi: n, hiInc: true }
		case '<':
			return { ...UNBOUNDED, hi: n, hiInc: false }
		default:
			return { lo: n, loInc: true, hi: n, hiInc: true }
	}
}

/**
 * A cell as an interval, `null` when it is not numeric.
 *
 * @param {*} raw The cell condition source.
 * @return {{lo: number, loInc: boolean, hi: number, hiInc: boolean}|null}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function cellInterval(raw) {
	const value = source(raw)
	if (DONT_CARE.includes(value.toLowerCase())) {
		return { ...UNBOUNDED }
	}
	let m = value.match(COMPARISON)
	if (m) {
		return comparisonInterval(m[1], Number(m[2]))
	}
	m = value.match(RANGE)
	if (m) {
		return { lo: Number(m[1]), loInc: true, hi: Number(m[2]), hiInc: true }
	}
	m = value.match(BARE_NUMBER)
	if (m) {
		return comparisonInterval('==', Number(m[1]))
	}
	return null
}

/**
 * The tighter of two bounds: the larger lower bound or the smaller upper
 * bound. At equal values the bound is closed only when both are.
 *
 * @param {{value: number, inc: boolean}} a The first bound.
 * @param {{value: number, inc: boolean}} b The second bound.
 * @param {Function} pick Math.max for lower bounds, Math.min for upper ones.
 * @return {{value: number, inc: boolean}}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function tighter(a, b, pick) {
	const value = pick(a.value, b.value)
	if (a.value === b.value) {
		return { value, inc: a.inc && b.inc }
	}
	return { value, inc: value === a.value ? a.inc : b.inc }
}

/**
 * The intersection of two intervals, `null` when it is empty.
 *
 * @param {object} a An interval.
 * @param {object} b Another interval.
 * @return {object|null}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function intersect(a, b) {
	const lo = tighter(
		{ value: a.lo, inc: a.loInc },
		{ value: b.lo, inc: b.loInc },
		Math.max,
	)
	const hi = tighter(
		{ value: a.hi, inc: a.hiInc },
		{ value: b.hi, inc: b.hiInc },
		Math.min,
	)
	const empty =
		lo.value > hi.value || (lo.value === hi.value && !(lo.inc && hi.inc))
	return empty
		? null
		: { lo: lo.value, loInc: lo.inc, hi: hi.value, hiInc: hi.inc }
}

/**
 * How a one- or two-sided interval reads bound by bound: `> 1 and ≤ 5`.
 *
 * @param {object} iv The interval.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function describeBounds(iv) {
	const parts = []
	if (iv.lo !== -Infinity) {
		parts.push((iv.loInc ? '≥ ' : '> ') + iv.lo)
	}
	if (iv.hi !== Infinity) {
		parts.push((iv.hiInc ? '≤ ' : '< ') + iv.hi)
	}
	return parts.join(' and ')
}

/**
 * How an interval reads: `21–30`, `≥ 21`, `< 30`, `= 5`.
 *
 * @param {object} iv The interval.
 * @return {string} '' for an unbounded interval.
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function describeInterval(iv) {
	const closed = iv.lo !== -Infinity && iv.hi !== Infinity && iv.loInc && iv.hiInc
	if (closed && iv.lo === iv.hi) {
		return '= ' + iv.lo
	}
	if (closed) {
		return iv.lo + '–' + iv.hi
	}
	return describeBounds(iv)
}

/**
 * Where two rules overlap, per column, or `null` when they cannot both match.
 *
 * @param {object} a A rule (`conditions` keyed by column name).
 * @param {object} b Another rule.
 * @param {Array<string>} columns The input column names.
 * @return {Array<{column: string, range: string}>|null}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function ruleOverlap(a, b, columns) {
	const ranges = []
	for (const column of columns) {
		const ca = (a.conditions || {})[column]
		const cb = (b.conditions || {})[column]
		const ia = cellInterval(ca)
		const ib = cellInterval(cb)
		if (ia === null || ib === null) {
			if (source(ca) !== source(cb)) {
				return null
			}
			ranges.push({ column, range: '= ' + source(ca) })
			continue
		}
		const both = intersect(ia, ib)
		if (both === null) {
			return null
		}
		const range = describeInterval(both)
		if (range !== '') {
			ranges.push({ column, range })
		}
	}
	return ranges
}

/**
 * Every pair of overlapping rules (1-based numbers) with where they overlap.
 * A catch-all rule (no conditions) is left out: the unreachable-rule warning
 * already names it.
 *
 * @param {Array<object>} rules The table's rules.
 * @param {Array<string>} columns The input column names.
 * @return {Array<{a: number, b: number, ranges: Array<{column: string, range: string}>}>}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function overlappingRules(rules, columns) {
	const found = []
	const isCatchAll = (r) => Object.keys(r.conditions || {}).length === 0
	for (let i = 0; i < rules.length; i++) {
		for (let j = i + 1; j < rules.length; j++) {
			if (isCatchAll(rules[i]) || isCatchAll(rules[j])) {
				continue
			}
			const ranges = ruleOverlap(rules[i], rules[j], columns)
			if (ranges !== null) {
				found.push({ a: i + 1, b: j + 1, ranges })
			}
		}
	}
	return found
}
