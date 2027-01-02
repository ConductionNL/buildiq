/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for the conditions builder of the form field editor
 * (REQ-OBFEL-002). The builder is a controlled component, so each scenario
 * asserts what it emits on `update:modelValue` after the pickers are used.
 *
 * Not covered here: what the surrounding field row does with the emitted
 * value (it keeps every other key of the field), which belongs to the field
 * builder.
 *
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-authoring-a-condition-with-the-field-op-and-value-pickers
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-ordering-op-coerces-the-value-to-a-number
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-clearing-the-condition-removes-the-key
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-advanced-endpoint-or-source-conditions-pass-through-untouched
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import VisibleWhenBuilder from '../../src/components/page-editor/fields/VisibleWhenBuilder.vue'

const SIBLINGS = ['wantsContact', 'name']

/**
 * Mount the builder.
 *
 * @param {object|null} modelValue - the field's current visibleWhen.
 * @return {object} The wrapper.
 */
function mountBuilder(modelValue = null) {
	return mount(VisibleWhenBuilder, {
		props: { modelValue, fieldOptions: SIBLINGS },
	})
}

/**
 * The last payload emitted on update:modelValue.
 *
 * @param {object} wrapper - the mounted wrapper.
 * @return {*} The payload.
 */
function lastEmit(wrapper) {
	const events = wrapper.emitted('update:modelValue')
	return events[events.length - 1][0]
}

describe('VisibleWhenBuilder: authoring a condition with the field, op and value pickers', () => {
	it('lists only the sibling fields it is given as the field picker', () => {
		const wrapper = mountBuilder()
		const options = wrapper
			.find('select[aria-label="Condition field"]')
			.findAll('option')
			.map((o) => o.text())

		expect(options).toEqual(['No condition', 'wantsContact', 'name'])
	})

	it('writes the picked field with a boolean true value and no op when the op stays eq', async () => {
		const wrapper = mountBuilder()
		await wrapper
			.find('select[aria-label="Condition field"]')
			.setValue('wantsContact')
		expect(lastEmit(wrapper)).toEqual({ field: 'wantsContact', value: '' })

		await wrapper.setProps({ modelValue: lastEmit(wrapper) })
		await wrapper.find('input[aria-label="Condition value"]').setValue('true')

		expect(lastEmit(wrapper)).toStrictEqual({
			field: 'wantsContact',
			value: true,
		})
	})

	it('offers exactly the six comparison ops once a field is picked', () => {
		const wrapper = mountBuilder({ field: 'wantsContact', value: true })
		const ops = wrapper
			.find('select[aria-label="Condition operator"]')
			.findAll('option')
			.map((o) => o.text())

		expect(ops).toEqual(['eq', 'neq', 'gt', 'gte', 'lt', 'lte'])
	})
})

describe('VisibleWhenBuilder: an ordering op coerces the value to a number', () => {
	it('writes op gt with the numeric value 3, not the string', async () => {
		const wrapper = mountBuilder({ field: 'name', value: '' })
		await wrapper.find('select[aria-label="Condition operator"]').setValue('gt')
		await wrapper.setProps({ modelValue: lastEmit(wrapper) })
		await wrapper.find('input[aria-label="Condition value"]').setValue('3')

		expect(lastEmit(wrapper)).toStrictEqual({
			field: 'name',
			op: 'gt',
			value: 3,
		})
	})

	it('keeps a non-numeric value as text', async () => {
		const wrapper = mountBuilder({ field: 'name', value: '' })
		await wrapper
			.find('input[aria-label="Condition value"]')
			.setValue('3 apples')

		expect(lastEmit(wrapper)).toStrictEqual({ field: 'name', value: '3 apples' })
	})
})

describe('VisibleWhenBuilder: clearing the condition removes the key', () => {
	it('emits null from the Clear button', async () => {
		const wrapper = mountBuilder({ field: 'wantsContact', value: true })
		await wrapper.find('.visible-when-builder__clear').trigger('click')

		expect(lastEmit(wrapper)).toBeNull()
	})

	it('emits null when the field picker goes back to No condition', async () => {
		const wrapper = mountBuilder({ field: 'wantsContact', value: true })
		await wrapper.find('select[aria-label="Condition field"]').setValue('')

		expect(lastEmit(wrapper)).toBeNull()
	})
})

describe('VisibleWhenBuilder: advanced endpoint or source conditions pass through untouched', () => {
	it.each([
		['endpoint', { endpoint: '/apps/x/api/check', field: 'wantsContact' }],
		['source', { source: 'user.groups', value: 'staff' }],
	])(
		'shows a read-only summary for a %s condition and writes nothing',
		(_mode, condition) => {
			const wrapper = mountBuilder(condition)

			expect(wrapper.find('.visible-when-builder__advanced').exists()).toBe(
				true,
			)
			expect(wrapper.find('select').exists()).toBe(false)
			expect(wrapper.find('input').exists()).toBe(false)
			expect(wrapper.emitted('update:modelValue')).toBeUndefined()
		},
	)
})
