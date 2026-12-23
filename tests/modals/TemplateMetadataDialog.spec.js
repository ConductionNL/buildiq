/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Editing an organisation template's details (REQ-SAT-005): the form loads
 * the record, refuses a blank required field and emits metadata only.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 */

import { shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DeleteTemplateDialog from '../../src/modals/DeleteTemplateDialog.vue'
import TemplateMetadataDialog from '../../src/modals/TemplateMetadataDialog.vue'

const template = {
	title: 'Permit pack',
	description: 'D',
	useCase: 'U',
	category: 'field-work',
	manifest: { pages: [] },
}

const categoryOptions = [{ id: 'field-work', label: 'Field work' }]

describe('TemplateMetadataDialog', () => {
	it('loads the template on open and emits only the metadata on save', () => {
		const wrapper = shallowMount(TemplateMetadataDialog, {
			props: { open: true, template, categoryOptions },
		})
		expect(wrapper.vm.form.title).toBe('Permit pack')
		expect(wrapper.vm.selectedCategory).toEqual(categoryOptions[0])

		wrapper.vm.form.title = ' Permits '
		wrapper.vm.onSave()

		expect(wrapper.emitted('submit')[0][0]).toEqual({
			title: 'Permits',
			description: 'D',
			useCase: 'U',
			category: 'field-work',
			sourceUrl: '',
		})
		expect(wrapper.vm.saving).toBe(true)
	})

	it('does not save while a required field is blank', () => {
		const wrapper = shallowMount(TemplateMetadataDialog, {
			props: { open: true, template, categoryOptions },
		})
		wrapper.vm.form.description = ''
		wrapper.vm.onSave()

		expect(wrapper.vm.savable).toBe(false)
		expect(wrapper.emitted('submit')).toBeUndefined()
	})

	it('shows a failed save and lets the user try again', () => {
		const wrapper = shallowMount(TemplateMetadataDialog, {
			props: { open: true, template, categoryOptions },
		})
		wrapper.vm.onSave()
		wrapper.vm.setError('Nope')

		expect(wrapper.vm.error).toBe('Nope')
		expect(wrapper.vm.saving).toBe(false)
	})
})

describe('DeleteTemplateDialog', () => {
	it('names the template and emits confirm once asked', () => {
		const wrapper = shallowMount(DeleteTemplateDialog, {
			props: { open: true, template },
		})
		expect(wrapper.vm.templateTitle).toBe('Permit pack')

		wrapper.vm.onConfirm()

		expect(wrapper.emitted('confirm')).toHaveLength(1)
		expect(wrapper.vm.deleting).toBe(true)
		wrapper.vm.setError('Nope')
		expect(wrapper.vm.deleting).toBe(false)
	})
})
