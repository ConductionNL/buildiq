/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest spec for AiStepForm: the "Ask AI" step of the automation composer.
 * It reports one changed key at a time and shows which fields are sent to the
 * model.
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import AiStepForm from '../../src/components/AiStepForm.vue'

// The library inputs, reduced to what the form talks to: their model value,
// their options and the `update:modelValue` they emit.
function stub(name) {
	return {
		name,
		props: [
			'modelValue',
			'options',
			'inputLabel',
			'label',
			'helperText',
			'multiple',
		],
		emits: ['update:modelValue'],
		template: '<div class="stub"><slot /></div>',
	}
}
const stubs = {
	NcSelect: stub('NcSelect'),
	NcTextField: stub('NcTextField'),
	NcTextArea: stub('NcTextArea'),
	NcNoteCard: stub('NcNoteCard'),
}

const FIELDS = [
	{ value: 'subject', label: 'Subject' },
	{ value: 'body', label: 'Body' },
	{ value: 'category', label: 'Category' },
]
const AGENTS = [
	{ id: 'a-1', label: 'Triage' },
	{ id: 'a-2', label: 'Writer' },
]

function mountForm(modelValue = {}, props = {}) {
	return mount(AiStepForm, {
		props: {
			modelValue: { preset: 'classify', ...modelValue },
			fieldOptions: FIELDS,
			...props,
		},
		global: { stubs },
	})
}
const part = (wrapper, id) => wrapper.findComponent(`[data-testid="ai-step-${id}"]`)

describe('AiStepForm', () => {
	it('offers the five presets and selects the one of the step, the first for an unknown one', () => {
		const wrapper = mountForm({ preset: 'translate' })
		const preset = part(wrapper, 'preset')
		expect(preset.props('options').map((o) => o.value)).toEqual([
			'classify',
			'summarise',
			'extract',
			'translate',
			'prompt',
		])
		expect(preset.props('modelValue').value).toBe('translate')
		expect(
			part(mountForm({ preset: 'bogus' }), 'preset').props('modelValue').value,
		).toBe('classify')
	})

	it('reports a preset pick, and falls back to classify when it is cleared', () => {
		const wrapper = mountForm()
		part(wrapper, 'preset').vm.$emit('update:modelValue', { value: 'extract' })
		part(wrapper, 'preset').vm.$emit('update:modelValue', null)
		expect(wrapper.emitted('update')).toEqual([
			[{ key: 'preset', value: 'extract' }],
			[{ key: 'preset', value: 'classify' }],
		])
	})

	it('lets the maker pick a Hermiq agent when agents are known, by id', () => {
		const wrapper = mountForm({ agent: 'a-2' }, { agentOptions: AGENTS })
		const select = part(wrapper, 'agent-select')
		expect(select.props('modelValue')).toEqual(AGENTS[1])
		expect(part(wrapper, 'agent-text').exists()).toBe(false)
		select.vm.$emit('update:modelValue', AGENTS[0])
		select.vm.$emit('update:modelValue', null)
		expect(wrapper.emitted('update')).toEqual([
			[{ key: 'agent', value: 'a-1' }],
			[{ key: 'agent', value: '' }],
		])
	})

	it('selects no agent for an id that is not listed', () => {
		const wrapper = mountForm({ agent: 'gone' }, { agentOptions: AGENTS })
		expect(part(wrapper, 'agent-select').props('modelValue')).toBeNull()
	})

	it('asks for the agent id as text when no agent can be listed', () => {
		const wrapper = mountForm({ agent: 'typed' })
		expect(part(wrapper, 'agent-select').exists()).toBe(false)
		const text = part(wrapper, 'agent-text')
		expect(text.props('modelValue')).toBe('typed')
		text.vm.$emit('update:modelValue', 'a-9')
		expect(wrapper.emitted('update')).toEqual([[{ key: 'agent', value: 'a-9' }]])
	})

	it('shows the fields the AI reads by their option, keeping a name without an option as its own label', () => {
		const wrapper = mountForm({
			sourceFields: ['subject', 'unknown', 'subject', ' '],
		})
		const sources = part(wrapper, 'sources')
		expect(sources.props('multiple')).toBe(true)
		expect(sources.props('modelValue')).toEqual([
			{ value: 'subject', label: 'Subject' },
			{ value: 'unknown', label: 'unknown' },
		])
		sources.vm.$emit('update:modelValue', [
			{ value: 'body' },
			null,
			{ value: 'body' },
		])
		sources.vm.$emit('update:modelValue', null)
		expect(wrapper.emitted('update')).toEqual([
			[{ key: 'sourceFields', value: ['body'] }],
			[{ key: 'sourceFields', value: [] }],
		])
	})

	it('writes the answer to one target field, or to several fields when extracting', () => {
		const single = mountForm({ targetField: 'category' })
		expect(part(single, 'target').props('modelValue')).toEqual({
			value: 'category',
			label: 'Category',
		})
		expect(part(single, 'extract-fields').exists()).toBe(false)
		part(single, 'target').vm.$emit('update:modelValue', { value: 'body' })
		part(single, 'target').vm.$emit('update:modelValue', null)
		expect(single.emitted('update')).toEqual([
			[{ key: 'targetField', value: 'body' }],
			[{ key: 'targetField', value: '' }],
		])

		const extract = mountForm({ preset: 'extract', fields: ['subject', 'body'] })
		expect(part(extract, 'target').exists()).toBe(false)
		expect(part(extract, 'extract-fields').props('modelValue')).toHaveLength(2)
		part(extract, 'extract-fields').vm.$emit('update:modelValue', [
			{ value: 'body' },
		])
		expect(extract.emitted('update')).toEqual([
			[{ key: 'fields', value: ['body'] }],
		])
	})

	it('has no selected target while none is set', () => {
		expect(part(mountForm(), 'target').props('modelValue')).toBeNull()
	})

	it('shows only the inputs of the chosen preset', () => {
		const ids = ['labels', 'language', 'prompt']
		const shown = (preset) =>
			ids.filter((id) => part(mountForm({ preset }), id).exists())
		expect(shown('classify')).toEqual(['labels'])
		expect(shown('translate')).toEqual(['language'])
		expect(shown('prompt')).toEqual(['prompt'])
		expect(shown('summarise')).toEqual([])
		expect(shown('extract')).toEqual([])
	})

	it('shows the labels as a comma separated list and reports them split, trimmed and without repeats', () => {
		const wrapper = mountForm({ labels: ['Urgent', 'Normal'] })
		const labels = part(wrapper, 'labels')
		expect(labels.props('modelValue')).toBe('Urgent, Normal')
		labels.vm.$emit('update:modelValue', ' Urgent , ,Low, Urgent ')
		labels.vm.$emit('update:modelValue', undefined)
		expect(wrapper.emitted('update')).toEqual([
			[{ key: 'labels', value: ['Urgent', 'Low'] }],
			[{ key: 'labels', value: [] }],
		])
	})

	it('reports the language and the own instruction as typed', () => {
		const translate = mountForm({ preset: 'translate', language: 'Dutch' })
		expect(part(translate, 'language').props('modelValue')).toBe('Dutch')
		part(translate, 'language').vm.$emit('update:modelValue', 'French')
		expect(translate.emitted('update')).toEqual([
			[{ key: 'language', value: 'French' }],
		])

		const prompt = mountForm({ preset: 'prompt', prompt: 'Be brief' })
		expect(part(prompt, 'prompt').props('modelValue')).toBe('Be brief')
		part(prompt, 'prompt').vm.$emit('update:modelValue', 'Be very brief')
		expect(prompt.emitted('update')).toEqual([
			[{ key: 'prompt', value: 'Be very brief' }],
		])
	})

	it('names the fields that are sent to the model, and shows no summary when none are', () => {
		const sending = mountForm({ sourceFields: ['subject', 'body'] })
		expect(part(sending, 'summary').exists()).toBe(true)
		expect(part(sending, 'summary').element.textContent).toContain('Sends')
		expect(part(mountForm(), 'summary').exists()).toBe(false)
	})
})
