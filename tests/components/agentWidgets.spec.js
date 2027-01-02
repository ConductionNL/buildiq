/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The widgets and the form-dialog slot the declared Agents pages mount.
 *
 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path) => path,
}))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showInfo: vi.fn() }))

import axios from '@nextcloud/axios'
import { showInfo } from '@nextcloud/dialogs'
import AgentChatWidget from '../../src/components/agents/AgentChatWidget.vue'
import AgentFormDialogSlot from '../../src/components/agents/AgentFormDialogSlot.vue'
import AgentRunsWidget from '../../src/components/agents/AgentRunsWidget.vue'

function route (params = {}, query = {}) {
  return {
	global: { mocks: { $route: { params, query } } },
}
}

describe('AgentChatWidget', () => {
	beforeEach(() => {
		axios.get.mockReset()
	})

	it('scopes the chat to the agent the route names', async () => {
		axios.get.mockResolvedValue({
			data: {
				id: 'a-1',
				name: 'Builder',
				instructions: 'Be brief',
				applicationSlug: 'tool-library',
				enabledTools: ['buildiq.listApps'],
			},
		})
		const wrapper = shallowMount(AgentChatWidget, route({ objectId: 'a-1' }))
		await flushPromises()

		expect(axios.get).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/buildiq/buildAgent/a-1',
		)
		const panel = wrapper.findComponent({ name: 'CopilotPanel' })
		expect(panel.props()).toMatchObject({
			appSlug: 'tool-library',
			agentId: 'a-1',
			name: 'Builder',
			instructions: 'Be brief',
			enabledTools: ['buildiq.listApps'],
		})
	})

	it('shows an error and no chat when the agent cannot be read', async () => {
		axios.get.mockImplementation(() => Promise.reject(new Error('403')))
		const wrapper = shallowMount(AgentChatWidget, route({ objectId: 'a-2' }))
		await flushPromises()

		expect(wrapper.findComponent({ name: 'CopilotPanel' }).exists()).toBe(false)
		expect(wrapper.vm.errorMessage).not.toBe('')
	})
})

describe('AgentChatWidget reload and bound id', () => {
	it('reads the agent the bound objectId names and reloads when it changes', async () => {
		axios.get.mockReset()
		axios.get.mockResolvedValue({
			data: { id: 'a-1', name: 'One', applicationSlug: 'x', enabledTools: [] },
		})
		const wrapper = shallowMount(AgentChatWidget, {
			props: { objectId: 'a-1' },
			...route({}),
		})
		await flushPromises()
		expect(axios.get).toHaveBeenLastCalledWith(
			'/apps/openregister/api/objects/buildiq/buildAgent/a-1',
		)

		await wrapper.setProps({ objectId: 'a-2' })
		await flushPromises()
		expect(axios.get).toHaveBeenLastCalledWith(
			'/apps/openregister/api/objects/buildiq/buildAgent/a-2',
		)
	})
})

describe('AgentRunsWidget', () => {
	it('reads the run history of the agent the route names', () => {
		const wrapper = shallowMount(AgentRunsWidget, route({ objectId: 'a-1' }))
		expect(
			wrapper.findComponent({ name: 'AgentRunHistory' }).props('agentId'),
		).toBe('a-1')
	})

	it('renders nothing without an agent id', () => {
		const wrapper = shallowMount(AgentRunsWidget, route({}))
		expect(wrapper.findComponent({ name: 'AgentRunHistory' }).exists()).toBe(
			false,
		)
	})
})

describe('AgentFormDialogSlot', () => {
	it('opens the agent dialog for the list’s application and refreshes after a save', async () => {
		const close = vi.fn()
		const refresh = vi.fn()
		const wrapper = shallowMount(AgentFormDialogSlot, {
			props: { show: true, item: null, close, refresh },
			...route({}, { applicationSlug: 'tool-library' }),
		})
		const dialog = wrapper.findComponent({ name: 'AgentEditDialog' })
		expect(dialog.props()).toMatchObject({
			open: true,
			applicationSlug: 'tool-library',
		})

		dialog.vm.$emit('saved')
		expect(refresh).toHaveBeenCalled()
		expect(close).toHaveBeenCalled()
	})

	it('edits an agent under its own application', () => {
		const wrapper = shallowMount(AgentFormDialogSlot, {
			props: { show: true, item: { id: 'a-1', applicationSlug: 'crm' } },
			...route({}, { applicationSlug: 'other' }),
		})
		expect(
			wrapper
				.findComponent({ name: 'AgentEditDialog' })
				.props('applicationSlug'),
		).toBe('crm')
	})

	it('stays closed and closes the index when a new agent has no application', async () => {
		const close = vi.fn()
		const wrapper = shallowMount(AgentFormDialogSlot, {
			props: { show: false, item: null, close },
			...route({}, {}),
		})
		await wrapper.setProps({ show: true })
		expect(
			wrapper.findComponent({ name: 'AgentEditDialog' }).props('open'),
		).toBe(false)
		expect(showInfo).toHaveBeenCalled()
		expect(close).toHaveBeenCalled()
	})

	it('closes the index when the dialog closes itself', () => {
		const close = vi.fn()
		const wrapper = shallowMount(AgentFormDialogSlot, {
			props: { show: true, item: null, close },
			...route({}, { applicationSlug: 'crm' }),
		})
		wrapper
			.findComponent({ name: 'AgentEditDialog' })
			.vm.$emit('update:open', false)
		expect(close).toHaveBeenCalled()
	})
})
