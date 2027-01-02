import { mount } from '@vue/test-utils'
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for ExternalFormAccessDialog.vue.
 *
 * Spec: external-form-provisioning (REQ-EFP-002, REQ-EFP-003, REQ-EFP-004, REQ-EFP-005).
 *
 * @spec openspec/specs/external-form-provisioning/spec.md#scenario-builder-enables-external-access-from-the-form-page-editor
 * @spec openspec/specs/form-destination-authoring/spec.md#scenario-a-clean-external-form-gets-its-portal-page
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const service = vi.hoisted(() => ({
	enablePublicCreate: vi.fn(),
	revokePublicCreate: vi.fn(),
	provisionPortalPage: vi.fn(),
	draftPortalPage: vi.fn(),
}))
vi.mock('../../src/services/externalFormProvisioningService.js', () => ({
	...service,
	SIGN_IN_LEVELS: ['low', 'substantial', 'high'],
}))
const destination = vi.hoisted(() => ({ checkFormDestinations: vi.fn() }))
vi.mock('../../src/services/formDestinationCheck.js', () => destination)
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))

import ExternalFormAccessDialog from '../../src/dialogs/ExternalFormAccessDialog.vue'

const stubs = {
	NcDialog: {
		name: 'NcDialog',
		template: '<div><slot /><slot name="actions" /></div>',
	},
	NcButton: {
		name: 'NcButton',
		props: ['type', 'disabled'],
		template:
			'<button :disabled="disabled || false" @click="$emit(\'click\')"><slot /></button>',
	},
	NcTextField: {
		name: 'NcTextField',
		props: ['value', 'label'],
		template:
			'<input class="text-stub" @input="$emit(\'update:value\', $event.target.value)" >',
	},
	NcNoteCard: {
		name: 'NcNoteCard',
		props: ['type'],
		template: '<div class="note-stub"><slot /></div>',
	},
}

function factory(props = {}) {
	return mount(ExternalFormAccessDialog, {
		propsData: {
			open: false,
			register: 'intake',
			schema: 'report',
			pageId: 'page-1',
			...props,
		},
		stubs,
	})
}

describe('ExternalFormAccessDialog', () => {
	beforeEach(() => {
		Object.values(service).forEach((fn) => fn.mockReset())
		destination.checkFormDestinations.mockReset()
		destination.checkFormDestinations.mockResolvedValue({
			accepted: true,
			findings: [],
		})
	})

	it('a form its destination refuses is not provisioned, and the findings are shown (decision 179)', async () => {
		destination.checkFormDestinations.mockResolvedValue({
			accepted: false,
			findings: [
				{
					page: 'page-1',
					property: 'caseType',
					code: 'required-unmapped',
					message: 'caseType is required.',
				},
			],
		})
		const wrapper = factory({ formConfig: { fields: [{ key: 'title' }] } })
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.onSave()

		expect(service.enablePublicCreate).not.toHaveBeenCalled()
		expect(service.provisionPortalPage).not.toHaveBeenCalled()
		expect(wrapper.emitted().save).toBeUndefined()
		expect(wrapper.vm.findings).toHaveLength(1)
		const manifest = destination.checkFormDestinations.mock.calls[0][0]
		expect(manifest.pages[0].config.destination).toEqual({
			register: 'intake',
			schema: 'report',
		})
		expect(manifest.runtime).toEqual({})
	})

	it('a destination that still refuses a public visitor after the grant gets no portal page', async () => {
		service.enablePublicCreate.mockResolvedValue({})
		destination.checkFormDestinations
			.mockResolvedValueOnce({ accepted: true, findings: [] })
			.mockResolvedValueOnce({
				accepted: false,
				findings: [
					{
						property: '',
						code: 'destination-not-public',
						message: 'No public create.',
					},
				],
			})
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.onSave()

		expect(destination.checkFormDestinations.mock.calls[1][0].runtime).toEqual({
			externalForms: [{ pageId: 'page-1', status: 'enabled' }],
		})
		expect(service.provisionPortalPage).not.toHaveBeenCalled()
		expect(wrapper.emitted().save).toBeUndefined()
	})

	it('a clean anonymous form is provisioned with a honeypot', async () => {
		service.enablePublicCreate.mockResolvedValue({})
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.onSave()

		expect(wrapper.emitted().save[0][0].honeypot).toBe('_hp')
	})

	it('enabling provisions OR authorization + a portalPage and emits the resolved entry', async () => {
		service.enablePublicCreate.mockResolvedValue({})
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.onSave()
		expect(service.enablePublicCreate).toHaveBeenCalledWith({
			schema: 'report',
			publicRead: false,
		})
		expect(service.provisionPortalPage).toHaveBeenCalledWith({
			register: 'intake',
			schema: 'report',
			objectId: null,
		})
		const saved = wrapper.emitted().save[0][0]
		expect(saved).toMatchObject({
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
		})
		expect(saved.id).toMatch(/^ef-/)
	})

	it('degrades gracefully when Portaliq is unavailable — save still completes with portalPage null + hint', async () => {
		service.enablePublicCreate.mockResolvedValue({})
		service.provisionPortalPage.mockResolvedValue({
			objectId: null,
			portalPath: null,
			unavailable: true,
		})
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.onSave()
		expect(service.enablePublicCreate).toHaveBeenCalled()
		const saved = wrapper.emitted().save[0][0]
		expect(saved.status).toBe('enabled')
		expect(saved.portalPage).toBeNull()
		expect(wrapper.vm.portalHint).toBe(true)
	})

	it('a repeat save updates the SAME portalPage object (matched by stored objectId)', async () => {
		service.enablePublicCreate.mockResolvedValue({})
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const entry = {
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: false,
			organisationScope: null,
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
			trackLinkAction: { enabled: false },
		}
		const wrapper = factory({ entry })
		await wrapper.setProps({ open: true })
		await wrapper.vm.onSave()
		expect(service.provisionPortalPage).toHaveBeenCalledWith({
			register: 'intake',
			schema: 'report',
			objectId: 'pp-1',
		})
		const saved = wrapper.emitted().save[0][0]
		expect(saved.id).toBe('ef-1')
	})

	it('disabling revokes authorization and drafts the linked portalPage, never deleting it', async () => {
		service.revokePublicCreate.mockResolvedValue({})
		service.draftPortalPage.mockResolvedValue({})
		const entry = {
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: true,
			organisationScope: null,
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
			trackLinkAction: { enabled: false },
		}
		const wrapper = factory({ entry })
		await wrapper.setProps({ open: true })
		await wrapper.vm.onDisable()
		expect(service.revokePublicCreate).toHaveBeenCalledWith({
			schema: 'report',
			removeRead: true,
		})
		expect(service.draftPortalPage).toHaveBeenCalledWith('pp-1')
		const saved = wrapper.emitted().save[0][0]
		expect(saved.status).toBe('disabled')
		// portalPage entry is preserved (draftPortalPage sets status server-side, not deleted).
		expect(saved.portalPage).toEqual({ objectId: 'pp-1', portalPath: '/portal' })
	})

	it('disabling with no linked portalPage is a no-op for the Portaliq leg', async () => {
		service.revokePublicCreate.mockResolvedValue({})
		const entry = {
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: false,
			organisationScope: null,
			portalPage: null,
			trackLinkAction: { enabled: false },
		}
		const wrapper = factory({ entry })
		await wrapper.setProps({ open: true })
		await wrapper.vm.onDisable()
		expect(service.draftPortalPage).not.toHaveBeenCalled()
	})

	it('offers no sign-in and the three portaliq levels, and nothing else', async () => {
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.$nextTick()
		const select = wrapper.find('[data-testid="external-form-sign-in-level"]')
		expect(select.exists()).toBe(true)
		expect(select.findAll('option').map((o) => o.element.value)).toEqual([
			'',
			'low',
			'substantial',
			'high',
		])
	})

	it('a chosen sign-in level is sent to the portal page, stored on the entry, and opens no anonymous create', async () => {
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.$nextTick()
		await wrapper
			.find('[data-testid="external-form-sign-in-level"]')
			.setValue('substantial')
		await wrapper.vm.onSave()
		expect(service.provisionPortalPage).toHaveBeenCalledWith({
			register: 'intake',
			schema: 'report',
			objectId: null,
			minTrust: 'substantial',
		})
		// portaliq writes past OpenRegister's RBAC itself, so the public
		// create grant would only open a way around the sign-in.
		expect(service.enablePublicCreate).not.toHaveBeenCalled()
		expect(wrapper.emitted().save[0][0].minTrust).toBe('substantial')
	})

	it('raising a form that was anonymous takes its public create grant away again', async () => {
		service.revokePublicCreate.mockResolvedValue({})
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const entry = {
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: true,
			organisationScope: null,
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
			trackLinkAction: { enabled: false },
		}
		const wrapper = factory({ entry })
		await wrapper.setProps({ open: true })
		await wrapper.vm.$nextTick()
		await wrapper
			.find('[data-testid="external-form-sign-in-level"]')
			.setValue('high')
		await wrapper.vm.onSave()
		expect(service.revokePublicCreate).toHaveBeenCalledWith({
			schema: 'report',
			removeRead: false,
		})
		expect(service.enablePublicCreate).not.toHaveBeenCalled()
	})

	it('a repeat save that leaves the level alone asks the portal page to keep its stored level', async () => {
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const entry = {
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: false,
			organisationScope: null,
			minTrust: 'substantial',
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
			trackLinkAction: { enabled: false },
		}
		const wrapper = factory({ entry })
		await wrapper.setProps({ open: true })
		await wrapper.vm.onSave()
		const args = service.provisionPortalPage.mock.calls[0][0]
		expect(args).not.toHaveProperty('minTrust')
		expect(wrapper.emitted().save[0][0].minTrust).toBe('substantial')
		expect(service.enablePublicCreate).not.toHaveBeenCalled()
	})

	it('choosing no sign-in after a level sends null, so the portal page becomes anonymous again', async () => {
		service.enablePublicCreate.mockResolvedValue({})
		service.provisionPortalPage.mockResolvedValue({
			objectId: 'pp-1',
			portalPath: '/portal',
			unavailable: false,
		})
		const entry = {
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: false,
			organisationScope: null,
			minTrust: 'high',
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
			trackLinkAction: { enabled: false },
		}
		const wrapper = factory({ entry })
		await wrapper.setProps({ open: true })
		await wrapper.vm.$nextTick()
		await wrapper
			.find('[data-testid="external-form-sign-in-level"]')
			.setValue('')
		await wrapper.vm.onSave()
		expect(service.provisionPortalPage.mock.calls[0][0].minTrust).toBeNull()
		expect(service.enablePublicCreate).toHaveBeenCalled()
		expect(wrapper.emitted().save[0][0].minTrust).toBeNull()
	})

	it('surfaces an error message and does not emit save on failure', async () => {
		service.enablePublicCreate.mockRejectedValue(new Error('403'))
		const wrapper = factory()
		await wrapper.setProps({ open: true })
		wrapper.vm.enabled = true
		await wrapper.vm.onSave()
		// The stubbed t() in tests/vitest/setup.js returns the raw i18n key
		// without interpolating placeholders (see PageDesigner.spec.js note).
		expect(wrapper.vm.errorMessage).toContain(
			'Could not provision external access',
		)
		expect(wrapper.emitted().save).toBeUndefined()
	})

	describe('golden: onSave / onDisable outcomes before the split', () => {
		const linkedEntry = (extra = {}) => ({
			id: 'ef-1',
			pageId: 'page-1',
			register: 'intake',
			schema: 'report',
			status: 'enabled',
			publicRead: false,
			organisationScope: 'org-1',
			portalPage: { objectId: 'pp-1', portalPath: '/portal' },
			trackLinkAction: { enabled: true },
			...extra,
		})
		const provisioned = {
			objectId: 'pp-2',
			portalPath: '/portal/two',
			unavailable: false,
		}

		it('an anonymous enable grants, re-checks, provisions and emits the whole entry, in that order', async () => {
			const calls = []
			service.enablePublicCreate.mockImplementation(async (a) => {
				calls.push(['grant', a])
			})
			destination.checkFormDestinations.mockImplementation(async (m) => {
				calls.push(['check', m.runtime])
				return { accepted: true, findings: [] }
			})
			service.provisionPortalPage.mockImplementation(async (a) => {
				calls.push(['provision', a])
				return provisioned
			})
			const wrapper = factory({ entry: linkedEntry({ publicRead: true }) })
			await wrapper.setProps({ open: true })
			wrapper.vm.publicRead = true
			await wrapper.vm.onSave()

			expect(calls).toEqual([
				['check', {}],
				['grant', { schema: 'report', publicRead: true }],
				[
					'check',
					{ externalForms: [{ pageId: 'page-1', status: 'enabled' }] },
				],
				[
					'provision',
					{ register: 'intake', schema: 'report', objectId: 'pp-1' },
				],
			])
			expect(wrapper.emitted().save[0][0]).toEqual({
				id: 'ef-1',
				pageId: 'page-1',
				register: 'intake',
				schema: 'report',
				status: 'enabled',
				publicRead: true,
				organisationScope: 'org-1',
				minTrust: null,
				portalPage: { objectId: 'pp-2', portalPath: '/portal/two' },
				trackLinkAction: { enabled: true },
				honeypot: '_hp',
			})
			expect(Object.keys(wrapper.emitted().save[0][0])).toEqual([
				'id',
				'pageId',
				'register',
				'schema',
				'status',
				'publicRead',
				'organisationScope',
				'minTrust',
				'portalPage',
				'trackLinkAction',
				'honeypot',
			])
			expect(wrapper.vm.saved).toBe(true)
			expect(wrapper.vm.saving).toBe(false)
			expect(wrapper.vm.savedPortalUrl).toBe(
				window.location.origin + '/portal/two',
			)
			expect(wrapper.vm.portalHint).toBe(false)
		})

		it('a raised level on a form that already had a level revokes nothing and grants nothing', async () => {
			service.provisionPortalPage.mockResolvedValue({
				objectId: null,
				portalPath: null,
				unavailable: true,
			})
			const wrapper = factory({ entry: linkedEntry({ minTrust: 'low' }) })
			await wrapper.setProps({ open: true })
			wrapper.vm.onMinTrustChange('high')
			await wrapper.vm.onSave()

			expect(service.revokePublicCreate).not.toHaveBeenCalled()
			expect(service.enablePublicCreate).not.toHaveBeenCalled()
			expect(destination.checkFormDestinations).toHaveBeenCalledTimes(1)
			expect(service.provisionPortalPage).toHaveBeenCalledWith({
				register: 'intake',
				schema: 'report',
				objectId: 'pp-1',
				minTrust: 'high',
			})
			const saved = wrapper.emitted().save[0][0]
			expect(saved.portalPage).toBeNull()
			expect(saved.minTrust).toBe('high')
			expect(wrapper.vm.savedPortalUrl).toBe('')
			expect(wrapper.vm.portalHint).toBe(true)
		})

		it('a level chosen on a new form revokes nothing (there was no grant)', async () => {
			service.provisionPortalPage.mockResolvedValue(provisioned)
			const wrapper = factory()
			await wrapper.setProps({ open: true })
			wrapper.vm.enabled = true
			wrapper.vm.onMinTrustChange('low')
			await wrapper.vm.onSave()

			expect(service.revokePublicCreate).not.toHaveBeenCalled()
			expect(service.enablePublicCreate).not.toHaveBeenCalled()
		})

		it('a save with the toggle off disables instead', async () => {
			service.revokePublicCreate.mockResolvedValue({})
			service.draftPortalPage.mockResolvedValue({})
			const wrapper = factory({ entry: linkedEntry({ publicRead: true }) })
			await wrapper.setProps({ open: true })
			wrapper.vm.enabled = false
			await wrapper.vm.onSave()

			expect(destination.checkFormDestinations).not.toHaveBeenCalled()
			expect(service.enablePublicCreate).not.toHaveBeenCalled()
			expect(service.revokePublicCreate).toHaveBeenCalledWith({
				schema: 'report',
				removeRead: true,
			})
			expect(service.draftPortalPage).toHaveBeenCalledWith('pp-1')
			expect(wrapper.emitted().save[0][0]).toEqual({
				id: 'ef-1',
				pageId: 'page-1',
				register: 'intake',
				schema: 'report',
				status: 'disabled',
				publicRead: false,
				organisationScope: 'org-1',
				portalPage: { objectId: 'pp-1', portalPath: '/portal' },
				trackLinkAction: { enabled: false },
			})
			expect(wrapper.vm.enabled).toBe(false)
			expect(wrapper.vm.saved).toBe(false)
			expect(wrapper.vm.saving).toBe(false)
		})

		it('a save while saving, or without register or schema, does nothing', async () => {
			const busy = factory()
			await busy.setProps({ open: true })
			busy.vm.enabled = true
			busy.vm.saving = true
			await busy.vm.onSave()
			const unbound = factory({ schema: '' })
			await unbound.setProps({ open: true })
			unbound.vm.enabled = true
			await unbound.vm.onSave()
			await unbound.vm.onDisable()

			expect(destination.checkFormDestinations).not.toHaveBeenCalled()
			expect(service.revokePublicCreate).not.toHaveBeenCalled()
			expect(busy.vm.saving).toBe(true)
			expect(unbound.emitted().save).toBeUndefined()
		})

		it('a disable without an entry emits a fresh disabled entry', async () => {
			service.revokePublicCreate.mockResolvedValue({})
			const wrapper = factory()
			await wrapper.setProps({ open: true })
			await wrapper.vm.onDisable()

			expect(service.revokePublicCreate).toHaveBeenCalledWith({
				schema: 'report',
				removeRead: false,
			})
			const saved = wrapper.emitted().save[0][0]
			expect(saved.id).toMatch(/^ef-/)
			expect(saved).toMatchObject({
				status: 'disabled',
				organisationScope: null,
				portalPage: null,
			})
		})

		it('a failed disable surfaces its own message and emits nothing', async () => {
			service.revokePublicCreate.mockRejectedValue(new Error('403'))
			const wrapper = factory({ entry: linkedEntry() })
			await wrapper.setProps({ open: true })
			await wrapper.vm.onDisable()

			expect(wrapper.vm.errorMessage).toContain(
				'Could not disable external access',
			)
			expect(service.draftPortalPage).not.toHaveBeenCalled()
			expect(wrapper.emitted().save).toBeUndefined()
			expect(wrapper.vm.saving).toBe(false)
		})

		it('a failed portal provisioning surfaces the provision message and emits nothing', async () => {
			service.enablePublicCreate.mockResolvedValue({})
			service.provisionPortalPage.mockRejectedValue('offline')
			const wrapper = factory()
			await wrapper.setProps({ open: true })
			wrapper.vm.enabled = true
			await wrapper.vm.onSave()

			expect(wrapper.vm.errorMessage).toContain(
				'Could not provision external access',
			)
			expect(wrapper.emitted().save).toBeUndefined()
			expect(wrapper.vm.saved).toBe(false)
		})
	})
})
