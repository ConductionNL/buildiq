/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest spec for ProductListFieldSettings: the products, the detail columns
 * and the row limit of a "Product list" form field.
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ProductListFieldSettings from '../../../src/components/page-editor/fields/ProductListFieldSettings.vue'

const FIELD = {
	key: 'items',
	label: 'Items',
	columns: [
		{ key: 'product', label: 'Product', options: ['Permit', 'Licence'] },
		{ key: 'quantity', label: 'quantity' },
		{ key: 'note', label: 'note' },
	],
	maxItems: 5,
}

function mountSettings(field = FIELD) {
	return mount(ProductListFieldSettings, { props: { field } })
}

const input = (wrapper, id) => wrapper.find(`[data-testid="product-list-${id}"]`)

describe('ProductListFieldSettings', () => {
	it('shows the products, detail columns and row limit of the field', () => {
		const wrapper = mountSettings()
		expect(input(wrapper, 'products').element.value).toBe('Permit, Licence')
		expect(input(wrapper, 'details').element.value).toBe('quantity, note')
		expect(input(wrapper, 'max-items').element.value).toBe('5')
		expect(input(wrapper, 'max-items').attributes('max')).toBe('25')
		expect(input(wrapper, 'max-items').attributes('min')).toBe('1')
	})

	it('starts a field without settings at the default of ten rows and no products', () => {
		const wrapper = mountSettings({ key: 'items' })
		expect(input(wrapper, 'products').element.value).toBe('')
		expect(input(wrapper, 'details').element.value).toBe('')
		expect(input(wrapper, 'max-items').element.value).toBe('10')
	})

	it('emits the field with the products split on commas, trimmed and without empties', async () => {
		const wrapper = mountSettings()
		await input(wrapper, 'products').setValue(' Permit ,, Fee , ')
		const [field] = wrapper.emitted('update')[0]
		expect(field.columns[0].options).toEqual(['Permit', 'Fee'])
		expect(field.columns.slice(1).map((c) => c.key)).toEqual([
			'quantity',
			'note',
		])
		expect(field.type).toBe('product-list')
		expect(field.widget).toBe('sub-objects')
		expect(field.key).toBe('items')
	})

	it('emits the detail columns, never repeating the product column', async () => {
		const wrapper = mountSettings()
		await input(wrapper, 'details').setValue('amount, product, remark')
		const [field] = wrapper.emitted('update')[0]
		expect(field.columns.map((c) => c.key)).toEqual([
			'product',
			'amount',
			'remark',
		])
		expect(field.columns[0].options).toEqual(['Permit', 'Licence'])
	})

	it('keeps the row limit between one and twenty-five', async () => {
		const wrapper = mountSettings()
		await input(wrapper, 'max-items').setValue('99')
		await input(wrapper, 'max-items').setValue('0')
		await input(wrapper, 'max-items').setValue('7')
		expect(wrapper.emitted('update').map(([field]) => field.maxItems)).toEqual([
			25, 1, 7,
		])
	})

	it('names the limit in its label and leaves the passed field untouched', async () => {
		const field = structuredClone(FIELD)
		const wrapper = mountSettings(field)
		expect(wrapper.text()).toContain('Most rows (at most {max})')
		await input(wrapper, 'products').setValue('Other')
		expect(field).toEqual(FIELD)
	})
})
