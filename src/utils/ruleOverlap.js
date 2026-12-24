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
const UNBOUNDED = Object.freeze({
	lo: -Infinity,
	loInc: false,
	hi: Infinity,
	hiInc: false,
})

// The interval each comparison operator allows, given its operand.
const COMPARISONS = {
	'>=': (n) => ({ ...UNBOUNDED, lo: n, loInc: true }),
	'>': (n) => ({ ...UNBOUNDED, lo: n, loInc: false }),
	'<=': (n) => ({ ...UNBOUNDED, hi: n, hiInc: true }),
	'<': (n) => ({ ...UNBOUNDED, hi: n, hiInc: false }),
	'==': (n) => ({ lo: n, loInc: true, hi: n, hiInc: true }),
}

// Each numeric cell shape and the interval it reads as.
const SHAPES = [
	[
		new RegExp('^(==|<=|>=|<|>)\\s*' + NUMBER + '$'),
		(m) => COMPARISONS[m[1]](Number(m[2])),
	],
	[
		new RegExp('^' + NUMBER + '\\s*\\.\\.\\s*' + NUMBER + '$'),
		(m) => ({ lo: Number(m[1]), loInc: true, hi: Number(m[2]), hiInc: true }),
	],
	[new RegExp('^' + NUMBER + '$'), (m) => COMPARISONS['=='](Number(m[1]))],
]

/**
 * The trimmed cell source, '' for none.
 *
 * @param {string|number|undefined|null} raw The cell.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function source(raw) {
	return raw === undefined || raw === null ? '' : String(raw).trim()
}

/**
 * A cell as an interval, `null` when it is not numeric.
 *
 * @param {string|number|undefined|null} raw The cell condition source.
 * @return {{lo: number, loInc: boolean, hi: number, hiInc: boolean}|null}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function cellInterval(raw) {
	const value = source(raw)
	if (DONT_CARE.includes(value.toLowerCase())) {
		return { ...UNBOUNDED }
	}
	for (const [pattern, toInterval] of SHAPES) {
		const m = value.match(pattern)
		if (m) {
			return toInterval(m)
		}
	}
	return null
}

/**
 * The tighter of two bounds: `pick` is Math.max for lower bounds and Math.min
 * for upper ones. At equal values the bound is closed only when both are.
 *
 * @param {Array<{value: number, inc: boolean}>} pair The two bounds.
 * @param {Function} pick Math.max or Math.min.
 * @return {{value: number, inc: boolean}}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function tighter(pair, pick) {
	const [a, b] = pair
	const value = pick(a.value, b.value)
	if (a.value === b.value) {
		return { value, inc: a.inc && b.inc }
	}
	return { value, inc: value === a.value ? a.inc : b.inc }
}

/**
 * Whether a lower and an upper bound leave nothing between them.
 *
 * @param {{value: number, inc: boolean}} lo The lower bound.
 * @param {{value: number, inc: boolean}} hi The upper bound.
 * @return {boolean}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function isEmpty(lo, hi) {
	return lo.value > hi.value || (lo.value === hi.value && !(lo.inc && hi.inc))
}

/**
 * An interval's lower bound.
 *
 * @param {object} iv The interval.
 * @return {{value: number, inc: boolean}}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function lowerOf(iv) {
	return { value: iv.lo, inc: iv.loInc }
}

/**
 * An interval's upper bound.
 *
 * @param {object} iv The interval.
 * @return {{value: number, inc: boolean}}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function upperOf(iv) {
	return { value: iv.hi, inc: iv.hiInc }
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
	const lo = tighter([lowerOf(a), lowerOf(b)], Math.max)
	const hi = tighter([upperOf(a), upperOf(b)], Math.min)
	if (isEmpty(lo, hi)) {
		return null
	}
	return { lo: lo.value, loInc: lo.inc, hi: hi.value, hiInc: hi.inc }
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
 * Whether an interval is bounded and closed on both sides.
 *
 * @param {object} iv The interval.
 * @return {boolean}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function isClosed(iv) {
	return iv.lo !== -Infinity && iv.hi !== Infinity && iv.loInc && iv.hiInc
}

/**
 * How an interval reads: `21–30`, `≥ 21`, `< 30`, `= 5`.
 *
 * @param {object} iv The interval.
 * @return {string} '' for an unbounded interval.
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function describeInterval(iv) {
	if (!isClosed(iv)) {
		return describeBounds(iv)
	}
	return iv.lo === iv.hi ? '= ' + iv.lo : iv.lo + '–' + iv.hi
}

/**
 * Where two cells of one column both match, `null` when they cannot.
 *
 * @param {string|number|undefined|null} ca The first rule's cell.
 * @param {string|number|undefined|null} cb The second rule's cell.
 * @return {string|null} The overlap as text, '' when it is unbounded.
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function cellOverlap(ca, cb) {
	const ia = cellInterval(ca)
	const ib = cellInterval(cb)
	if (ia === null || ib === null) {
		return source(ca) === source(cb) ? '= ' + source(ca) : null
	}
	const both = intersect(ia, ib)
	return both === null ? null : describeInterval(both)
}

/**
 * A rule's cell for a column.
 *
 * @param {object} rule A rule.
 * @param {string} column The column name.
 * @return {string|number|undefined|null}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function conditionOf(rule, column) {
	return (rule.conditions || {})[column]
}

/**
 * Where two rules overlap, per column, or `null` when they cannot both match.
 *
 * @param {Array<object>} pair The two rules (`conditions` keyed by column name).
 * @param {Array<string>} columns The input column names.
 * @return {Array<{column: string, range: string}>|null}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function ruleOverlap(pair, columns) {
	const ranges = []
	for (const column of columns) {
		const range = cellOverlap(
			conditionOf(pair[0], column),
			conditionOf(pair[1], column),
		)
		if (range === null) {
			return null
		}
		if (range !== '') {
			ranges.push({ column, range })
		}
	}
	return ranges
}

/**
 * Whether a rule has no conditions at all.
 *
 * @param {object} rule A rule.
 * @return {boolean}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function isCatchAll(rule) {
	return Object.keys(rule.conditions || {}).length === 0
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
	rules.forEach((first, i) => {
		rules.slice(i + 1).forEach((second, k) => {
			const ranges =
				isCatchAll(first) || isCatchAll(second)
					? null
					: ruleOverlap([first, second], columns)
			if (ranges !== null) {
				found.push({ a: i + 1, b: i + k + 2, ranges })
			}
		})
	})
	return found
}

/**
 * The per-column overlaps as one phrase: `age ≥ 21 with income ≥ 2000`.
 *
 * @param {Array<{column: string, range: string}>} ranges The overlaps.
 * @param {string} joiner The translated word between columns.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
export function describeOverlap(ranges, joiner) {
	return ranges
		.map(({ column, range }) => column + ' ' + range)
		.join(' ' + joiner + ' ')
}
