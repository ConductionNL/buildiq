/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for the steps manager of the form page editor
 * (REQ-OBFEL-001): adding, reordering and deleting steps, and the
 * single-step state of a form without steps. The component is controlled, so
 * each scenario asserts what it emits on `update:steps`; field definitions
 * are passed in and never touched.
 *
 * Not covered here: the save-time auto-assignment of a still unassigned
 * field to the last step, which belongs to the form page editor.
 *
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-adding-a-step-groups-fields-by-reference
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-reordering-steps-reorders-the-wizard
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-deleting-a-step-returns-its-fields-to-the-unassigned-pool
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-absent-steps-renders-the-single-step-state
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FormStepsManager from '../../src/components/page-editor/fields/FormStepsManager.vue'

const FIELDS = [
	{ key: 'wantsContact', type: 'boolean' },
	{ key: 'email', type: 'string' },
	{ key: 'name', type: 'string' },
]

/**
 * Mount the manager and return the wrapper.
 *
 * @param {Array<object>|undefined} steps - the steps prop, left out when undefined.
 * @return {object} The wrapper.
 */
function mountManager(steps) {
	const props = { fields: FIELDS }
	if (steps !== undefined) {
		props.steps = steps
	}
	return mount(FormStepsManager, { props })
}

/**
 * The last payload emitted on update:steps.
 *
 * @param {object} wrapper - the mounted wrapper.
 * @return {*} The payload.
 */
function lastEmit(wrapper) {
	const events = wrapper.emitted('update:steps')
	return events[events.length - 1][0]
}

describe('FormStepsManager: adding a step groups fields by reference', () => {
	it('titles a step with a kebab-case id and assigns the chosen field keys', async () => {
		const wrapper = mountManager([])
		await wrapper.find('.form-steps-manager__add').trigger('click')
		const added = lastEmit(wrapper)
		expect(added).toHaveLength(1)
		expect(added[0].fields).toEqual([])

		await wrapper.setProps({ steps: added })
		await wrapper.find('.form-steps-manager__field').setValue('Contact')
		const titled = lastEmit(wrapper)
		expect(titled[0]).toMatchObject({ id: 'contact', title: 'Contact' })

		await wrapper.setProps({ steps: titled })
		for (const key of ['wantsContact', 'email']) {
			await wrapper.find('.form-steps-manager__select').setValue(key)
			await wrapper.find('.form-steps-manager__assign button').trigger('click')
			await wrapper.setProps({ steps: lastEmit(wrapper) })
		}

		expect(lastEmit(wrapper)).toEqual([
			{ id: 'contact', title: 'Contact', fields: ['wantsContact', 'email'] },
		])
	})

	it('does not change or duplicate the field definitions', async () => {
		const before = JSON.stringify(FIELDS)
		const wrapper = mountManager([
			{ id: 'contact', title: 'Contact', fields: [] },
		])
		await wrapper.find('.form-steps-manager__select').setValue('email')
		await wrapper.find('.form-steps-manager__assign button').trigger('click')

		expect(JSON.stringify(FIELDS)).toBe(before)
		expect(JSON.stringify(lastEmit(wrapper))).not.toContain('"type"')
	})
})

describe('FormStepsManager: reordering steps reorders the wizard', () => {
	it('moves the second of three steps to the first position and leaves contents unchanged', async () => {
		const steps = [
			{ id: 'one', title: 'One', fields: ['name'] },
			{ id: 'two', title: 'Two', fields: ['email'] },
			{ id: 'three', title: 'Three', fields: ['wantsContact'] },
		]
		const wrapper = mountManager(steps)
		const up = wrapper
			.findAll('.form-steps-manager__step')[1]
			.findAll('.form-steps-manager__icon-button')[0]
		await up.trigger('click')

		expect(lastEmit(wrapper)).toEqual([steps[1], steps[0], steps[2]])
	})

	it('disables moving the first step up and the last step down', () => {
		const wrapper = mountManager([
			{ id: 'one', title: 'One', fields: [] },
			{ id: 'two', title: 'Two', fields: [] },
		])
		const buttons = wrapper.findAll('.form-steps-manager__icon-button')

		expect(buttons[0].attributes('disabled')).toBeDefined()
		expect(buttons[3].attributes('disabled')).toBeDefined()
		expect(buttons[1].attributes('disabled')).toBeUndefined()
	})
})

describe('FormStepsManager: deleting a step returns its fields to the unassigned pool', () => {
	it('removes the step and lists its field in the unassigned pool', async () => {
		const wrapper = mountManager([
			{ id: 'one', title: 'One', fields: ['name'] },
			{ id: 'two', title: 'Two', fields: ['email'] },
		])
		expect(
			wrapper.findAll('.form-steps-manager__pool-key').map((n) => n.text()),
		).toEqual(['wantsContact'])

		await wrapper.findAll('.form-steps-manager__remove')[1].trigger('click')
		const remaining = lastEmit(wrapper)
		expect(remaining).toEqual([{ id: 'one', title: 'One', fields: ['name'] }])

		await wrapper.setProps({ steps: remaining })
		expect(
			wrapper
				.findAll('.form-steps-manager__pool-key')
				.map((n) => n.text())
				.sort(),
		).toEqual(['email', 'wantsContact'])
	})

	it('emits null after the last step is deleted, so the steps key is removed', async () => {
		const wrapper = mountManager([
			{ id: 'only', title: 'Only', fields: ['email'] },
		])
		await wrapper.find('.form-steps-manager__remove').trigger('click')

		expect(lastEmit(wrapper)).toBeNull()
	})
})

describe('FormStepsManager: absent steps renders the single-step state', () => {
	it('shows the single-step note and an add affordance without an error', () => {
		const wrapper = mountManager()

		expect(wrapper.find('.form-steps-manager__empty').exists()).toBe(true)
		expect(wrapper.find('.form-steps-manager__add').exists()).toBe(true)
		expect(wrapper.findAll('.form-steps-manager__step')).toHaveLength(0)
	})

	it('emits nothing until a step is added', () => {
		const wrapper = mountManager()

		expect(wrapper.emitted('update:steps')).toBeUndefined()
	})
})
