import { mount } from '@vue/test-utils'
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for AutomationsPage.vue.
 *
 * Spec: automation-designer (REQ-AUTD-001, REQ-AUTD-006).
 *
 * @spec openspec/specs/automation-designer/spec.md#scenario-a-transition-webhook-is-disabled-and-says-why
 * @spec openspec/specs/automation-script-step/spec.md#scenario-an-administrator-turns-scripts-off
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))
vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

import axios from '@nextcloud/axios'
import AutomationsPage from '../../src/views/AutomationsPage.vue'

const NcButtonStub = {
	name: 'NcButton',
	props: ['type', 'disabled'],
	template:
		'<button :disabled="disabled || false" @click="$emit(\'click\')"><slot /></button>',
}
const NcSelectStub = {
	name: 'NcSelect',
	props: ['value', 'options', 'loading', 'inputLabel', 'disabled'],
	template: '<div class="ncselect-stub" :data-label="inputLabel" />',
}
const NcCheckboxRadioSwitchStub = {
	name: 'NcCheckboxRadioSwitch',
	props: ['checked', 'type'],
	template:
		'<label class="ncswitch-stub" @click="$emit(\'update:checked\', !checked)"><slot /></label>',
}
const NcLoadingIconStub = {
	name: 'NcLoadingIcon',
	template: '<div class="ncloading-stub" />',
}
const NcEmptyContentStub = {
	name: 'NcEmptyContent',
	props: ['name', 'description'],
	template: '<div class="ncempty-stub">{{ name }}</div>',
}
const NcNoteCardStub = {
	name: 'NcNoteCard',
	props: ['type'],
	template: '<div class="ncnotecard-stub"><slot /></div>',
}

const stubs = {
	NcButton: NcButtonStub,
	NcSelect: NcSelectStub,
	NcCheckboxRadioSwitch: NcCheckboxRadioSwitchStub,
	NcLoadingIcon: NcLoadingIconStub,
	NcEmptyContent: NcEmptyContentStub,
	NcNoteCard: NcNoteCardStub,
	AutomationEditDialog: {
		name: 'AutomationEditDialog',
		template: '<div class="edit-dialog-stub" />',
	},
	AutomationTestPanelModal: {
		name: 'AutomationTestPanelModal',
		template: '<div class="test-panel-stub" />',
	},
}

const flush = () => new Promise((r) => setTimeout(r, 0))

const application = { slug: 'permit-tracker', name: 'Permit Tracker' }
const version = {
	id: 'version-1',
	name: 'Development',
	register: 'openbuild-permit-tracker-development',
}

function automation(overrides = {}) {
	return {
		id: 'aut-1',
		slug: 'notify-caseworkers',
		name: 'Notify case workers',
		applicationSlug: 'permit-tracker',
		versionUuid: 'version-1',
		enabled: true,
		trigger: { type: 'object-created', schema: 'permit' },
		actions: [{ type: 'send-notification' }],
		...overrides,
	}
}

describe('AutomationsPage', () => {
	beforeEach(() => {
		axios.get.mockReset()
		axios.post.mockReset()
		axios.get.mockImplementation((url) => {
			if (url.includes('/api/applications') && !url.includes('versions')) {
				return Promise.resolve({ data: { results: [application] } })
			}
			if (url.includes('/versions')) {
				return Promise.resolve({ data: { results: [version] } })
			}
			if (url.includes('/status')) {
				return Promise.resolve({ data: { drift: false } })
			}
			if (url.includes('/automation')) {
				return Promise.resolve({ data: { results: [automation()] } })
			}
			return Promise.resolve({ data: { results: [] } })
		})
	})

	it.each(['new', 'flow-1'])(
		'REQ-AUTD-001: opens flow %s on the flow page of the selected application, in list mode',
		async (id) => {
			const push = vi.fn()
			const wrapper = mount(AutomationsPage, {
				global: { stubs, mocks: { $router: { push } } },
			})
			await flush()
			wrapper.vm.selectedApp = application
			wrapper.vm.openFlows()
			wrapper.vm.onFlowPicked(id)

			expect(wrapper.vm.flowPickerOpen).toBe(false)
			expect(push).toHaveBeenCalledWith({
				name: 'ApplicationFlow',
				params: { app: 'permit-tracker', id },
				query: { view: 'list' },
			})
		},
	)

	it('REQ-AUTD-001: renders each automation with name/trigger/action summary for the selected version', async () => {
		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()

		const rows = wrapper.findAll('[data-testid="automation-row"]')
		expect(rows).toHaveLength(1)
		expect(rows.at(0).text()).toContain('Notify case workers')
	})

	it('REQ-AUTD-001: empty state renders without error for a version with no automations', async () => {
		axios.get.mockImplementation((url) => {
			if (url.includes('/api/applications') && !url.includes('versions')) {
				return Promise.resolve({ data: { results: [application] } })
			}
			if (url.includes('/versions')) {
				return Promise.resolve({ data: { results: [version] } })
			}
			if (url.includes('/automation')) {
				return Promise.resolve({ data: { results: [] } })
			}
			return Promise.resolve({ data: { results: [] } })
		})

		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()

		expect(wrapper.find('.ncempty-stub').exists()).toBe(true)
		expect(wrapper.find('.ncnotecard-stub').exists()).toBe(false)
	})

	it('REQ-AUTD-006: toggling the switch calls the enable/disable controller endpoint', async () => {
		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()

		axios.post.mockResolvedValue({ data: {} })
		await wrapper.vm.toggleEnabled(automation(), false)

		expect(axios.post).toHaveBeenCalledWith(
			expect.stringContaining('/apps/buildiq/api/automations/aut-1/disable'),
			{},
		)
	})

	it('REQ-BQLS-004: an AI field automation is not listed; the schema designer edits it', async () => {
		axios.get.mockImplementation((url) => {
			if (url.includes('/api/applications') && !url.includes('versions')) {
				return Promise.resolve({ data: { results: [application] } })
			}
			if (url.includes('/versions')) {
				return Promise.resolve({ data: { results: [version] } })
			}
			if (url.includes('/status')) {
				return Promise.resolve({ data: { drift: false } })
			}
			if (url.includes('/automation')) {
				return Promise.resolve({
					data: {
						results: [
							automation({ id: 'aut-composer', origin: 'composer' }),
							automation({
								id: 'aut-ai',
								name: 'AI field summary_en',
								origin: 'ai-field',
							}),
							automation({ id: 'aut-old' }),
						],
					},
				})
			}
			return Promise.resolve({ data: { results: [] } })
		})

		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()

		expect(wrapper.vm.automations.map((a) => a.id)).toEqual([
			'aut-composer',
			'aut-old',
		])
		expect(wrapper.text()).not.toContain('AI field summary_en')
	})

	it('REQ-BQAR-007: a disabled automation says why it was disabled', async () => {
		const reason =
			'Record and webhook steps cannot run on a lifecycle transition yet.'
		axios.get.mockImplementation((url) => {
			if (url.includes('/api/applications') && !url.includes('versions')) {
				return Promise.resolve({ data: { results: [application] } })
			}
			if (url.includes('/versions')) {
				return Promise.resolve({ data: { results: [version] } })
			}
			if (url.includes('/status')) {
				return Promise.resolve({ data: { drift: false } })
			}
			if (url.includes('/automation')) {
				return Promise.resolve({
					data: {
						results: [
							automation({
								id: 'aut-off',
								enabled: false,
								disabledReason: ` ${reason} `,
							}),
							automation({
								id: 'aut-on',
								enabled: true,
								disabledReason: 'stale',
							}),
							automation({ id: 'aut-quiet', enabled: false }),
						],
					},
				})
			}
			return Promise.resolve({ data: { results: [] } })
		})

		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()

		const rows = wrapper.findAll('[data-testid="automation-row"]')
		expect(rows).toHaveLength(3)
		const shown = rows.at(0).find('[data-testid="disabled-reason"]')
		expect(shown.find('strong').text()).toBe('Disabled')
		expect(shown.text()).toBe(`Disabled ${reason}`)
		expect(rows.at(1).find('[data-testid="disabled-reason"]').exists()).toBe(
			false,
		)
		expect(rows.at(2).find('[data-testid="disabled-reason"]').exists()).toBe(
			false,
		)
		expect(
			wrapper.vm.disabledReasonFor({ enabled: false, disabledReason: 42 }),
		).toBe('')
	})

	it('drift badge renders when status reports drift', async () => {
		axios.get.mockImplementation((url) => {
			if (url.includes('/api/applications') && !url.includes('versions')) {
				return Promise.resolve({ data: { results: [application] } })
			}
			if (url.includes('/versions')) {
				return Promise.resolve({ data: { results: [version] } })
			}
			if (url.includes('/status')) {
				return Promise.resolve({ data: { drift: true } })
			}
			if (url.includes('/automation')) {
				return Promise.resolve({ data: { results: [automation()] } })
			}
			return Promise.resolve({ data: { results: [] } })
		})

		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()
		await flush()
		await wrapper.vm.$nextTick()

		expect(wrapper.find('[data-testid="drift-badge"]').exists()).toBe(true)
	})

	it("REQ-AUTD-001: switching versions refetches and shows only that version's automations", async () => {
		const otherVersion = {
			id: 'version-2',
			name: 'Production',
			register: 'openbuild-permit-tracker-production',
		}
		axios.get.mockImplementation((url) => {
			if (url.includes('/api/applications') && !url.includes('versions')) {
				return Promise.resolve({ data: { results: [application] } })
			}
			if (url.includes('/versions')) {
				return Promise.resolve({
					data: { results: [version, otherVersion] },
				})
			}
			if (url.includes('/automation')) {
				return Promise.resolve({
					data: {
						results: [
							automation({
								id: 'aut-1',
								versionUuid: 'version-1',
								name: 'Draft automation',
							}),
							automation({
								id: 'aut-2',
								versionUuid: 'version-2',
								name: 'Prod automation',
							}),
						],
					},
				})
			}
			if (url.includes('/status')) {
				return Promise.resolve({ data: { drift: false } })
			}
			return Promise.resolve({ data: { results: [] } })
		})

		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()

		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()
		expect(wrapper.vm.automations.map((a) => a.id)).toEqual(['aut-1'])

		wrapper.vm.selectedVersion = otherVersion
		wrapper.vm.onVersionChange()
		await flush()
		await flush()
		expect(wrapper.vm.automations.map((a) => a.id)).toEqual(['aut-2'])
	})

	it('lands on the app and version the link names, and keeps them in the URL', async () => {
		const $router = { replace: vi.fn().mockResolvedValue(undefined) }
		const $route = { query: { app: 'permit-tracker', version: 'version-1' } }
		const wrapper = mount(AutomationsPage, {
			stubs,
			global: { mocks: { $router, $route } },
		})
		await flush()
		await flush()
		await flush()

		// Before this, the page opened with both pickers empty whatever the
		// link said, so a reload meant picking the app again every time.
		expect(wrapper.vm.selectedApp.slug).toBe('permit-tracker')
		expect(wrapper.vm.selectedVersionId).toBe('version-1')
		expect(wrapper.findAll('[data-testid="automation-row"]')).toHaveLength(1)
	})

	it('asks the register for this app version\u2019s automations, not for every automation', async () => {
		const wrapper = mount(AutomationsPage, { stubs })
		await flush()
		wrapper.vm.selectedApp = application
		wrapper.vm.onAppChange()
		await flush()
		wrapper.vm.selectedVersion = version
		wrapper.vm.onVersionChange()
		await flush()
		await flush()

		// An unfiltered read is one default page long, so on a busy instance
		// an app's own automations fell off the end and the page said it had
		// none. `limit` would be read as a filter, hence `_limit`.
		const call = axios.get.mock.calls.find(([url]) =>
			String(url).includes('/objects/buildiq/automation'),
		)
		expect(call[1].params).toEqual({
			_limit: 200,
			applicationSlug: 'permit-tracker',
			versionUuid: 'version-1',
		})
	})
})
