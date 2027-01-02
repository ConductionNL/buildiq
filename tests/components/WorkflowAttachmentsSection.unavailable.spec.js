/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * WorkflowAttachmentsSection without Dossiq: Add is disabled with the
 * missing-app hint and never opens the dialog, while an attached case type can
 * still be edited and detached.
 *
 * Spec: procest-workflow-attachments (REQ-PWA-006).
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import WorkflowAttachmentsSection from '../../src/components/WorkflowAttachmentsSection.vue'

const stubs = {
	NcButton: {
		name: 'NcButton',
		props: ['disabled'],
		emits: ['click'],
		template:
			'<button :disabled="disabled || false" @click="$emit(\'click\')"><slot /></button>',
	},
	WorkflowAttachmentDialog: {
		name: 'WorkflowAttachmentDialog',
		template: '<div class="dialog-stub" />',
	},
	ConfirmActionDialog: {
		name: 'ConfirmActionDialog',
		template: '<div class="confirm-stub" />',
	},
}

const attached = {
	id: 'wf-1',
	schema: 'request',
	caseTypeUuid: 'ct-1',
	caseTypeName: 'Permit request',
	trigger: 'create',
	linkProperty: 'case',
}

/**
 * Mount the section with one attached case type.
 *
 * @param {boolean} procestAvailable Whether Dossiq is there.
 * @return {object} The wrapper.
 */
function factory(procestAvailable) {
	return mount(WorkflowAttachmentsSection, {
		propsData: {
			manifest: { runtime: { workflows: [attached] } },
			schemas: [],
			procestAvailable,
		},
		stubs,
	})
}

describe('WorkflowAttachmentsSection without Dossiq', () => {
	// @spec openspec/specs/procest-workflow-attachments/spec.md#scenario-designer-degrades-when-procest-is-missing
	it('disables Add with the missing-app hint but keeps rows editable and detachable', async () => {
		const wrapper = factory(false)
		const buttons = wrapper.findAll('button')
		const add = buttons.filter((b) => b.text() === 'Attach case type').at(0)
		expect(add.attributes('disabled')).toBeDefined()
		expect(wrapper.find('.ob-workflows-section__hint').exists()).toBe(true)

		wrapper.vm.openAdd()
		expect(wrapper.vm.dialogOpen).toBe(false)

		const edit = buttons.filter((b) => b.text() === 'Edit').at(0)
		const detach = buttons.filter((b) => b.text() === 'Detach').at(0)
		expect(edit.attributes('disabled')).toBeUndefined()
		expect(detach.attributes('disabled')).toBeUndefined()

		await edit.trigger('click')
		expect(wrapper.vm.dialogOpen).toBe(true)
		expect(wrapper.vm.editingAttachment).toEqual(attached)

		await detach.trigger('click')
		expect(wrapper.vm.confirmDetachOpen).toBe(true)
	})

	it('shows no hint and opens a fresh dialog when Dossiq is available', () => {
		const wrapper = factory(true)
		expect(wrapper.find('.ob-workflows-section__hint').exists()).toBe(false)
		wrapper.vm.editingAttachment = { id: 'stale' }
		wrapper.vm.openAdd()
		expect(wrapper.vm.dialogOpen).toBe(true)
		expect(wrapper.vm.editingAttachment).toBe(null)
	})
})
