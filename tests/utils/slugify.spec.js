/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest unit tests for src/utils/slugify.js: a human label becomes a
 * lower-case, hyphen-separated slug with no hyphen at either end.
 */

import { describe, expect, it } from 'vitest'
import { slugify } from '../../src/utils/slugify.js'

describe('slugify', () => {
	it('lower-cases a label and joins its words with hyphens', () => {
		expect(slugify('Nightly Export')).toBe('nightly-export')
	})

	it('collapses every run of other characters into one hyphen', () => {
		expect(slugify('Sync   &  push -- now!')).toBe('sync-push-now')
	})

	it('trims the label and leaves no hyphen at either end', () => {
		expect(slugify('  --Weekly report--  ')).toBe('weekly-report')
	})

	it('keeps digits and replaces accented letters with a hyphen', () => {
		expect(slugify('Plan 2027 café')).toBe('plan-2027-caf')
	})

	it('answers an empty slug for an empty, missing or symbol-only label', () => {
		expect(slugify('')).toBe('')
		expect(slugify(undefined)).toBe('')
		expect(slugify(null)).toBe('')
		expect(slugify('!!! ???')).toBe('')
	})

	it('reads a number as its digits', () => {
		expect(slugify(42)).toBe('42')
	})
})
