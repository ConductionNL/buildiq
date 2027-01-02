/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Edit and Delete on an organisation template card (REQ-SAT-005).
 *
 * @spec openspec/specs/save-as-template/spec.md#scenario-management-actions-are-rights-gated
 * @spec openspec/specs/save-as-template/spec.md#scenario-delete-leaves-clones-and-the-source-app-intact
 * @spec openspec/specs/save-as-template/spec.md#scenario-seeded-cards-remain-read-only
 */

import { shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock, user } = vi.hoisted(() => ({
	axiosMock: { patch: vi.fn(), delete: vi.fn() },
	user: { uid: 'anna' },
}))

vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => user }))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (_, key) => params[key]),
}))

import TemplateCardManage from '../../../src/components/store/TemplateCardManage.vue'

const orgTemplate = {
	isSeeded: false,
	title: 'Permit pack',
	description: 'D',
	useCase: 'U',
	category: 'field-work',
	'@self': { id: 'tpl-1', owner: 'anna' },
}

function mountManage(template = orgTemplate) {
	return shallowMount(TemplateCardManage, {
		props: { template },
		global: { mocks: { t: (app, text) => text } },
	})
}

describe('TemplateCardManage', () => {
	beforeEach(() => {
		axiosMock.patch.mockReset()
		axiosMock.delete.mockReset()
		user.uid = 'anna'
		window.OC = { isUserAdmin: () => false }
	})

	afterEach(() => {
		delete window.OC
	})

	it('shows Edit and Delete to the template owner', () => {
		const wrapper = mountManage()
		expect(wrapper.find('[data-testid="template-edit"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="template-delete"]').exists()).toBe(true)
	})

	it('shows nothing to a user without rights on the record', () => {
		user.uid = 'bert'
		expect(mountManage().html()).toBe('<!--v-if-->')
	})

	it('shows nothing on a seeded template', () => {
		window.OC = { isUserAdmin: () => true }
		expect(mountManage({ ...orgTemplate, isSeeded: true }).html()).toBe(
			'<!--v-if-->',
		)
	})

	it('patches only the metadata and emits the updated record', async () => {
		axiosMock.patch.mockResolvedValue({ data: { title: 'New' } })
		const wrapper = mountManage()
		wrapper.vm.editOpen = true
		await wrapper.vm.onEditSubmit({
			title: 'New',
			description: 'D',
			useCase: 'U',
			category: 'field-work',
			sourceUrl: '',
		})

		expect(axiosMock.patch).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/buildiq/application-template/tpl-1',
			{
				title: 'New',
				description: 'D',
				useCase: 'U',
				category: 'field-work',
				sourceUrl: '',
			},
		)
		expect(wrapper.vm.editOpen).toBe(false)
		expect(wrapper.emitted('updated')[0][0].title).toBe('New')
		expect(wrapper.emitted('updated')[0][0]['@self'].id).toBe('tpl-1')
	})

	it('deletes only the template record and emits its id', async () => {
		axiosMock.delete.mockResolvedValue({ data: null })
		const wrapper = mountManage()
		await wrapper.vm.onDeleteConfirm()

		expect(axiosMock.delete).toHaveBeenCalledTimes(1)
		expect(axiosMock.delete).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/buildiq/application-template/tpl-1',
		)
		expect(axiosMock.patch).not.toHaveBeenCalled()
		expect(wrapper.emitted('deleted')[0]).toEqual(['tpl-1'])
	})

	it('keeps the dialog open with a message when OpenRegister refuses', async () => {
		axiosMock.delete.mockRejectedValue({ response: { status: 403 } })
		const wrapper = mountManage()
		const setError = vi.fn()
		wrapper.vm.$refs.deleteDialog.setError = setError
		wrapper.vm.deleteOpen = true
		await wrapper.vm.onDeleteConfirm()

		expect(wrapper.vm.deleteOpen).toBe(true)
		expect(setError).toHaveBeenCalledWith('You may not change this template.')
		expect(wrapper.emitted('deleted')).toBeUndefined()
	})
})
