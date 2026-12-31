/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

import { describe, expect, it } from 'vitest'
import {
	matchedRuleNumbers,
	samplePayload,
	sampleValue,
} from '../../../src/utils/samplePayload.js'

describe('samplePayload', () => {
	// @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
	it('types numbers and booleans and keeps other text', () => {
		expect(sampleValue(' 25 ')).toBe(25)
		expect(sampleValue('1500.5')).toBe(1500.5)
		expect(sampleValue('true')).toBe(true)
		expect(sampleValue('false')).toBe(false)
		expect(sampleValue('gold')).toBe('gold')
		expect(sampleValue('')).toBeUndefined()
		expect(sampleValue(null)).toBeUndefined()
	})

	it('places each value at its payload path, or at the column name', () => {
		const columns = [
			{ name: 'age', expressionPath: 'applicant.age' },
			{ name: 'tier', expressionPath: '' },
			{ name: 'income', expressionPath: 'applicant.income' },
			{ name: '', expressionPath: 'ignored' },
			{ name: 'empty', expressionPath: 'x.y' },
		]
		expect(
			samplePayload(columns, {
				age: '25',
				tier: 'gold',
				income: '3000',
				empty: ' ',
			}),
		).toEqual({
			applicant: { age: 25, income: 3000 },
			tier: 'gold',
		})
	})

	it('numbers matched rules from 1', () => {
		expect(matchedRuleNumbers({ matches: [0, 2] })).toEqual([1, 3])
		expect(matchedRuleNumbers(null)).toEqual([])
		expect(matchedRuleNumbers({})).toEqual([])
	})
})
