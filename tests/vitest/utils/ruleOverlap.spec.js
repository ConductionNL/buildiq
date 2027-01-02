/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Overlap detection for decision-table rules (business-rules-engine REQ-BRE-012).
 */

import { describe, expect, it } from 'vitest'
import {
	cellInterval,
	describeInterval,
	overlappingRules,
} from '../../../src/utils/ruleOverlap.js'

const columns = ['age', 'income']

describe('overlappingRules', () => {
	// @spec openspec/specs/business-rules-engine/spec.md#scenario-overlap-warning
	it('names the pair and where the two rules overlap', () => {
		const rules = [
			{ conditions: { age: '>= 18', income: '>= 2000' } },
			{ conditions: { age: '>= 21', income: '>= 1500' } },
		]
		expect(overlappingRules(rules, columns)).toEqual([
			{
				a: 1,
				b: 2,
				ranges: [
					{ column: 'age', range: '≥ 21' },
					{ column: 'income', range: '≥ 2000' },
				],
			},
		])
	})

	it('finds no overlap when one column cannot match both', () => {
		const rules = [
			{ conditions: { age: '< 18' } },
			{ conditions: { age: '>= 18' } },
			{ conditions: { age: '18..30', income: '== 100' } },
			{ conditions: { age: '40..50', income: '100' } },
		]
		expect(overlappingRules(rules, columns)).toEqual([
			{
				a: 2,
				b: 3,
				ranges: [
					{ column: 'age', range: '18–30' },
					{ column: 'income', range: '= 100' },
				],
			},
			{
				a: 2,
				b: 4,
				ranges: [
					{ column: 'age', range: '40–50' },
					{ column: 'income', range: '= 100' },
				],
			},
		])
	})

	it('leaves catch-all rules to the unreachable-rule warning and never guesses on text', () => {
		const rules = [
			{ conditions: {} },
			{ conditions: { age: "'adult'" } },
			{ conditions: { age: "'minor'" } },
			{ conditions: { age: "'adult'", income: '-' } },
		]
		expect(overlappingRules(rules, columns)).toEqual([
			{ a: 2, b: 4, ranges: [{ column: 'age', range: "= 'adult'" }] },
		])
	})

	it('treats touching open bounds as apart and closed ones as touching', () => {
		expect(
			overlappingRules(
				[{ conditions: { age: '< 18' } }, { conditions: { age: '> 18' } }],
				columns,
			),
		).toEqual([])
		expect(
			overlappingRules(
				[{ conditions: { age: '<= 18' } }, { conditions: { age: '>= 18' } }],
				columns,
			),
		).toEqual([{ a: 1, b: 2, ranges: [{ column: 'age', range: '= 18' }] }])
	})
})

describe('cellInterval and describeInterval', () => {
	it.each([
		['>= 21', '≥ 21'],
		['> 21', '> 21'],
		['<= 30', '≤ 30'],
		['< 30', '< 30'],
		['18..30', '18–30'],
		['5', '= 5'],
		['== 5', '= 5'],
		['-', ''],
		['', ''],
	])('reads %s as %s', (cell, text) => {
		expect(describeInterval(cellInterval(cell))).toBe(text)
	})

	it('describes a half-open two-sided interval with both bounds', () => {
		expect(describeInterval({ lo: 1, loInc: false, hi: 5, hiInc: true })).toBe(
			'> 1 and ≤ 5',
		)
	})

	it('returns null for a cell it cannot read as a number', () => {
		expect(cellInterval("'adult'")).toBe(null)
		expect(cellInterval('in (1, 2)')).toBe(null)
	})
})
