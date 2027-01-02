/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec: a maker lays hearings on a date axis (REQ-PEC-010).
 *
 * @spec openspec/specs/page-editor-coverage/spec.md#scenario-hearings-on-a-date-axis
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import IndexViewModesBuilder from '../../../src/components/page-editor/fields/IndexViewModesBuilder.vue'

const NcSelectStub = {
	name: 'NcSelect',
	props: ['modelValue', 'options', 'clearable', 'placeholder', 'inputLabel'],
	emits: ['update:modelValue'],
	template: '<div class="ncselect-stub" />',
}

const zitting = {
	begin: { type: 'string', format: 'date' },
	einde: { type: 'string', format: 'date' },
	behandelaar: { type: 'string' },
}

describe('IndexViewModesBuilder date axis for hearings', () => {
	it('ticking Date axis and picking begin, einde and behandelaar writes the dateAxis block', async () => {
		const wrapper = mount(IndexViewModesBuilder, {
			props: { config: {}, schemaProperties: zitting },
			global: { stubs: { NcSelect: NcSelectStub } },
		})
		await wrapper.find('input[data-mode="dateAxis"]').setValue(true)
		expect(wrapper.emitted('update:config').at(-1)[0]).toEqual({
			viewModes: ['table', 'dateAxis'],
		})

		await wrapper.setProps({ config: { viewModes: ['table', 'dateAxis'] } })
		const pick = (field, value) =>
			wrapper
				.findAllComponents(NcSelectStub)
				.find((s) => s.attributes('data-field') === field)
				.vm.$emit('update:modelValue', value)
		pick('dateAxis.startField', 'begin')
		await wrapper.setProps({
			config: wrapper.emitted('update:config').at(-1)[0],
		})
		pick('dateAxis.endField', 'einde')
		await wrapper.setProps({
			config: wrapper.emitted('update:config').at(-1)[0],
		})
		pick('dateAxis.laneField', 'behandelaar')

		expect(wrapper.emitted('update:config').at(-1)[0]).toEqual({
			viewModes: ['table', 'dateAxis'],
			dateAxis: {
				startField: 'begin',
				endField: 'einde',
				laneField: 'behandelaar',
			},
		})
	})
})
