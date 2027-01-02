/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for ScriptStepForm.vue (logic-script-step D1, D5, REQ-BQSS-001).
 *
 * @spec openspec/specs/automation-script-step/spec.md#scenario-an-editor-cannot-change-the-code
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/services/scriptSteps.js', async (importOriginal) => ({
	...(await importOriginal()),
	testScriptStep: vi.fn(),
}))

import ScriptStepForm from '../../src/components/ScriptStepForm.vue'
import { testScriptStep } from '../../src/services/scriptSteps.js'

const stubs = {
	CnJsonViewer: {
		name: 'CnJsonViewer',
		props: ['value', 'language', 'readOnly', 'height'],
		emits: ['update:value'],
		template:
			'<textarea class="cnjsonviewer-stub" :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
	},
	NcTextField: {
		name: 'NcTextField',
		props: ['modelValue', 'label', 'type', 'disabled'],
		emits: ['update:modelValue'],
		template:
			'<input class="nctextfield-stub" :data-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
	},
	NcButton: {
		name: 'NcButton',
		props: ['disabled'],
		emits: ['click'],
		template:
			'<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
	},
}

/**
 * Mount the form over one editor action.
 *
 * @param {object} modelValue The action.
 * @return {object} The wrapper.
 */
function mountForm(modelValue, readOnly = false) {
	return mount(ScriptStepForm, {
		props: { modelValue, readOnly },
		global: { stubs },
	})
}

describe('ScriptStepForm', () => {
	it('edits the code as plain text and shows the time limit and note', () => {
		const wrapper = mountForm({
			code: 'return items',
			timeoutSeconds: 10,
			note: 'Keeps the items',
		})

		const viewer = wrapper.findComponent({ name: 'CnJsonViewer' })
		expect(viewer.props('value')).toBe('return items')
		expect(viewer.props('language')).toBe('text')
		expect(viewer.props('readOnly')).toBe(false)
		expect(
			wrapper.find('[data-testid="script-step-timeout"]').element.value,
		).toBe('10')
		expect(wrapper.find('[data-testid="script-step-note"]').element.value).toBe(
			'Keeps the items',
		)
		expect(wrapper.text()).toContain('code runner')
		expect(wrapper.find('[data-testid="script-step-locked"]').exists()).toBe(
			false,
		)
	})

	it('hands every change to the composer, the time limit as a number', async () => {
		const wrapper = mountForm({ code: '', timeoutSeconds: 10, note: '' })

		await wrapper.find('.cnjsonviewer-stub').setValue('return items.slice(0, 1)')
		await wrapper.find('[data-testid="script-step-timeout"]').setValue('5')
		await wrapper.find('[data-testid="script-step-timeout"]').setValue('')
		await wrapper
			.find('[data-testid="script-step-note"]')
			.setValue('First item only')

		expect(wrapper.emitted('update')).toEqual([
			[{ key: 'code', value: 'return items.slice(0, 1)' }],
			[{ key: 'timeoutSeconds', value: 5 }],
			[{ key: 'timeoutSeconds', value: '' }],
			[{ key: 'note', value: 'First item only' }],
		])
	})

	it('REQ-BQSS-002: an editor reads the script but cannot change it', async () => {
		const wrapper = mountForm(
			{ code: 'return items', timeoutSeconds: 10, note: '' },
			true,
		)

		expect(wrapper.find('[data-testid="script-step-locked"]').text()).toBe(
			'Only app owners can change a script step.',
		)
		expect(
			wrapper.findComponent({ name: 'CnJsonViewer' }).props('readOnly'),
		).toBe(true)
		const fields = wrapper.findAllComponents({ name: 'NcTextField' })
		expect(fields.map((field) => field.props('disabled'))).toEqual([true, true])

		await wrapper.find('.cnjsonviewer-stub').setValue('return []')
		expect(wrapper.emitted('update')).toBeUndefined()
	})

	describe('REQ-BQSS-004: Test script', () => {
		beforeEach(() => {
			testScriptStep.mockReset()
		})

		/**
		 * Type sample items into the sample box.
		 *
		 * @param {object} wrapper The mounted form.
		 * @param {string} text The sample items.
		 * @return {Promise<void>}
		 */
		async function typeSample(wrapper, text) {
			await wrapper.find('[data-testid="script-step-sample"]').setValue(text)
		}

		it('shows the items the runner returned, and writes nothing', async () => {
			testScriptStep.mockResolvedValue({
				items: [{ postcode: '1234AB' }],
				logs: ['1 item'],
				error: '',
			})
			const action = {
				code: 'return items.map((i) => ({ ...i, postcode: i.postcode.toUpperCase() }))',
				timeoutSeconds: 10,
				note: '',
			}
			const wrapper = mountForm(action)

			await typeSample(wrapper, '{"postcode": "1234ab"}')
			await wrapper
				.find('[data-testid="script-step-test-button"]')
				.trigger('click')
			await flushPromises()

			expect(testScriptStep).toHaveBeenCalledWith(action, [
				{ postcode: '1234ab' },
			])
			const result = wrapper
				.findAllComponents({ name: 'CnJsonViewer' })
				.find(
					(viewer) =>
						viewer.attributes('data-testid')
						=== 'script-step-test-result',
				)
			expect(JSON.parse(result.props('value'))).toEqual([
				{ postcode: '1234AB' },
			])
			expect(result.props('readOnly')).toBe(true)
			expect(
				wrapper.find('[data-testid="script-step-test-logs"]').text(),
			).toBe('1 item')
			expect(wrapper.emitted('update')).toBeUndefined()
		})

		it('shows the error the runner gave, with its logs', async () => {
			testScriptStep.mockResolvedValue({
				items: [],
				logs: ['before boom'],
				error: 'boom',
			})
			const wrapper = mountForm({
				code: 'throw new Error("boom")',
				timeoutSeconds: 10,
				note: '',
			})

			await typeSample(wrapper, '[{"a": 1}]')
			await wrapper
				.find('[data-testid="script-step-test-button"]')
				.trigger('click')
			await flushPromises()

			expect(
				wrapper.find('[data-testid="script-step-test-error"]').text(),
			).toBe('boom')
			expect(
				wrapper.find('[data-testid="script-step-test-result"]').exists(),
			).toBe(false)
			expect(
				wrapper.find('[data-testid="script-step-test-logs"]').text(),
			).toBe('before boom')
		})

		it('refuses unusable sample items without calling the runner', async () => {
			const wrapper = mountForm({
				code: 'return items',
				timeoutSeconds: 10,
				note: '',
			})

			await typeSample(wrapper, '{not json')
			await wrapper
				.find('[data-testid="script-step-test-button"]')
				.trigger('click')
			await flushPromises()

			expect(testScriptStep).not.toHaveBeenCalled()
			expect(
				wrapper.find('[data-testid="script-step-test-error"]').text(),
			).toBe('The sample items are not valid JSON.')
		})

		it('cannot test before there is code', () => {
			const wrapper = mountForm({ code: '  ', timeoutSeconds: 10, note: '' })

			expect(
				wrapper
					.find('[data-testid="script-step-test-button"]')
					.attributes('disabled'),
			).toBeDefined()
		})
	})
})
