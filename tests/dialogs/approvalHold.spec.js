/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * "Hold the change until it is approved" (automation-approval-holds-the-change, REQ-BQHC-001).
 *
 * @spec openspec/specs/automation-approval-action/spec.md#scenario-a-maker-holds-a-suppliers-bank-account
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ApprovalHoldEditor from '../../src/components/ApprovalHoldEditor.vue'
import {
	canHold,
	holdFieldOptions,
	holdOf,
	storedHold,
} from '../../src/dialogs/approvalHold.js'
import { toPersistedAction } from '../../src/dialogs/automationPersistedActions.js'

function approval(holdChange) {
	return {
		type: 'approval',
		assigneeGroup: 'financieel-beheer',
		onApprove: [],
		onReject: [],
		formFields: [],
		holdChange,
	}
}

describe('the stored hold', () => {
	it('stores the hold on the approval action while it is on', () => {
		expect(
			toPersistedAction(
				approval({ enabled: true, properties: ['iban', 'iban', 'bic'] }),
			).holdChange,
		).toEqual({ enabled: true, properties: ['iban', 'bic'] })
	})

	it('stores nothing while it is off', () => {
		expect(
			toPersistedAction(approval({ enabled: false, properties: ['iban'] })),
		).not.toHaveProperty('holdChange')
		expect(storedHold(undefined)).toBeNull()
	})

	it('reads a stored action back, off and empty without a hold', () => {
		expect(
			holdOf({ holdChange: { enabled: true, properties: ['iban', '', 3] } }),
		).toEqual({ enabled: true, properties: ['iban'] })
		expect(holdOf({})).toEqual({ enabled: false, properties: [] })
	})

	it('only holds a new or a changed record', () => {
		expect(canHold('object-created')).toBe(true)
		expect(canHold('object-updated')).toBe(true)
		expect(canHold('object-deleted')).toBe(false)
		expect(canHold('lifecycle-transition')).toBe(false)
	})

	it('offers every property of the schema', () => {
		expect(holdFieldOptions({ iban: { title: 'IBAN' }, bic: {} })).toEqual([
			{ value: 'iban', label: 'IBAN' },
			{ value: 'bic', label: 'bic' },
		])
		expect(holdFieldOptions(null)).toEqual([])
	})
})

describe('ApprovalHoldEditor', () => {
	const stubs = {
		NcCheckboxRadioSwitch: {
			props: ['modelValue', 'disabled'],
			emits: ['update:modelValue'],
			template:
				'<button class="switch" :disabled="disabled" @click="$emit(\'update:modelValue\', !modelValue)"><slot /></button>',
		},
		NcSelect: {
			props: ['modelValue', 'options'],
			emits: ['update:modelValue'],
			template: '<div class="select" />',
		},
	}
	const options = [
		{ value: 'iban', label: 'IBAN' },
		{ value: 'bic', label: 'BIC' },
	]

	it('turns the hold on and picks the fields', async () => {
		const wrapper = mount(ApprovalHoldEditor, {
			props: {
				modelValue: { enabled: false, properties: [] },
				options,
				holdable: true,
			},
			global: { stubs },
		})
		expect(wrapper.find('.select').exists()).toBe(false)
		await wrapper.find('.switch').trigger('click')
		expect(wrapper.emitted('update:modelValue')[0][0]).toEqual({
			enabled: true,
			properties: [],
		})

		await wrapper.setProps({ modelValue: { enabled: true, properties: [] } })
		wrapper
			.findComponent(stubs.NcSelect)
			.vm.$emit('update:modelValue', [options[0]])
		expect(wrapper.emitted('update:modelValue')[1][0]).toEqual({
			enabled: true,
			properties: ['iban'],
		})
	})

	it('is disabled, and says why, on a trigger that cannot hold', () => {
		const wrapper = mount(ApprovalHoldEditor, {
			props: {
				modelValue: { enabled: true, properties: ['iban'] },
				options,
				holdable: false,
			},
			global: { stubs },
		})
		expect(wrapper.find('.switch').attributes('disabled')).toBeDefined()
		expect(
			wrapper.find('[data-testid="approval-hold-unavailable"]').exists(),
		).toBe(true)
		expect(wrapper.find('.select').exists()).toBe(false)
	})
})
