/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for the small pure helpers that the dialogs and page
 * editors share: the schedule cadence picker, the approval form field list,
 * the request error message, the list-response unwrapper and the grid column
 * key.
 */

import { describe, expect, it } from 'vitest'
import {
	askableFieldOptions,
	formFieldsOf,
	isAskableProperty,
	moved,
	storedForm,
} from '../../src/dialogs/approvalFormFields.js'
import {
	cadenceById,
	cadenceOptions,
	INTERVAL_PRESETS,
	presetById,
	presetForInterval,
} from '../../src/dialogs/scheduleCadence.js'
import { columnKey } from '../../src/utils/gridColumns.js'
import { listResults } from '../../src/utils/listResults.js'
import { requestErrorMessage } from '../../src/utils/requestErrorMessage.js'

describe('scheduleCadence', () => {
	it('offers the four presets and the two custom escape hatches, in order', () => {
		expect(cadenceOptions().map((o) => o.id)).toEqual([
			'hourly',
			'daily',
			'weekly',
			'monthly',
			'custom-cron',
			'custom-interval',
		])
	})

	it('finds a preset by its exact interval in seconds, and nothing for any other', () => {
		expect(presetForInterval(3600).id).toBe('hourly')
		expect(presetForInterval(86400).id).toBe('daily')
		expect(presetForInterval(604800).id).toBe('weekly')
		expect(presetForInterval(2592000).id).toBe('monthly')
		expect(presetForInterval(3601)).toBeUndefined()
		expect(presetForInterval(undefined)).toBeUndefined()
	})

	it('looks presets and cadence options up by id', () => {
		expect(presetById('weekly').interval).toBe(604800)
		expect(presetById(null)).toBeUndefined()
		expect(presetById('custom-cron')).toBeUndefined()
		expect(cadenceById(cadenceOptions(), 'custom-cron').id).toBe('custom-cron')
		expect(cadenceById(cadenceOptions(), 'nope')).toBeUndefined()
	})

	it('keeps the presets frozen so a dialog cannot rewrite them', () => {
		expect(Object.isFrozen(INTERVAL_PRESETS)).toBe(true)
	})
})

describe('approvalFormFields', () => {
	it('asks only for plain, writable, visible properties', () => {
		expect(isAskableProperty({ type: 'string' })).toBe(true)
		expect(isAskableProperty({ type: ['string', 'null'] })).toBe(true)
		expect(isAskableProperty({ type: 'string', readOnly: true })).toBe(false)
		expect(isAskableProperty({ type: 'string', visible: false })).toBe(false)
		expect(isAskableProperty({ type: 'array' })).toBe(false)
		expect(isAskableProperty({ type: ['object', 'null'] })).toBe(false)
		expect(isAskableProperty({ $ref: '#/x' })).toBe(false)
		expect(isAskableProperty({ type: 'string', inversedBy: 'x' })).toBe(false)
		expect(isAskableProperty({ type: 'string', objectConfiguration: {} })).toBe(
			false,
		)
		expect(isAskableProperty(null)).toBe(false)
		expect(isAskableProperty(['string'])).toBe(false)
	})

	it('lists the askable fields in schema order, titled by title or key', () => {
		const options = askableFieldOptions({
			amount: { type: 'number', title: 'Amount' },
			secret: { type: 'string', readOnly: true },
			note: { type: 'string' },
			items: { type: 'array' },
		})
		expect(options).toEqual([
			{ value: 'amount', label: 'Amount' },
			{ value: 'note', label: 'note' },
		])
		expect(askableFieldOptions(null)).toEqual([])
	})

	it('reads the stored form rows and drops entries without a field name', () => {
		const action = {
			form: {
				fields: [
					{ field: 'amount', required: true },
					{ field: 'note' },
					{ field: '' },
					{ required: true },
					null,
				],
			},
		}
		expect(formFieldsOf(action)).toEqual([
			{ field: 'amount', required: true },
			{ field: 'note', required: false },
		])
		expect(formFieldsOf({})).toEqual([])
		expect(formFieldsOf(null)).toEqual([])
	})

	it('stores no form for an empty list, and only true counts as required', () => {
		expect(storedForm([])).toBeNull()
		expect(storedForm(null)).toBeNull()
		expect(
			storedForm([
				{ field: 'a', required: 'yes' },
				{ field: 'b', required: true },
			]),
		).toEqual({
			fields: [
				{ field: 'a', required: false },
				{ field: 'b', required: true },
			],
		})
	})

	it('moves a row one place and leaves the ends and bad indexes alone, without mutating', () => {
		const rows = ['a', 'b', 'c']
		expect(moved(rows, 1, -1)).toEqual(['b', 'a', 'c'])
		expect(moved(rows, 1, 1)).toEqual(['a', 'c', 'b'])
		expect(moved(rows, 0, -1)).toEqual(['a', 'b', 'c'])
		expect(moved(rows, 2, 1)).toEqual(['a', 'b', 'c'])
		expect(moved(rows, 9, -1)).toEqual(['a', 'b', 'c'])
		expect(rows).toEqual(['a', 'b', 'c'])
		expect(moved(rows, 0, -1)).not.toBe(rows)
	})
})

describe('requestErrorMessage', () => {
	it('prefers the server detail, then its error, then the thrown message, then the fallback', () => {
		const response = (data) => ({
			response: { data },
			message: 'Request failed',
		})
		expect(requestErrorMessage(response({ detail: 'D', error: 'E' }), 'F')).toBe(
			'D',
		)
		expect(requestErrorMessage(response({ error: 'E' }), 'F')).toBe('E')
		expect(requestErrorMessage(response({}), 'F')).toBe('Request failed')
		expect(requestErrorMessage({}, 'F')).toBe('F')
		expect(requestErrorMessage(undefined, 'F')).toBe('F')
	})
})

describe('listResults', () => {
	it('returns a bare array as is, the results of an envelope, and an empty list otherwise', () => {
		const list = [{ id: 1 }]
		expect(listResults(list)).toBe(list)
		expect(listResults({ results: list })).toBe(list)
		expect(listResults({ results: 'nope' })).toEqual([])
		expect(listResults({})).toEqual([])
		expect(listResults(null)).toEqual([])
		expect(listResults('text')).toEqual([])
	})
})

describe('columnKey', () => {
	it('reads a string column as its own key and an object column by its key', () => {
		expect(columnKey('title')).toBe('title')
		expect(columnKey({ key: 'status', label: 'Status' })).toBe('status')
		expect(columnKey({ label: 'No key' })).toBe('')
		expect(columnKey({ key: 7 })).toBe('')
		expect(columnKey(null)).toBe('')
		expect(columnKey(undefined)).toBe('')
	})
})
