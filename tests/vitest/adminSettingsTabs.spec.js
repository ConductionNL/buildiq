import { flushPromises, mount } from '@vue/test-utils'
/**
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin page in tabs (admin-settings-tabs): the shell gets the board look,
 * the underline strip General | Starter templates, the open tab in the URL
 * fragment and only the open tab mounted. General is the shell's default slot
 * (version card, Configuration); Starter templates holds the install action.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-1.1
 */
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('../../src/store/store.js', () => ({
	initializeStores: vi.fn(() => Promise.resolve()),
}))

vi.mock('../../src/views/settings/Settings.vue', () => ({
	default: {
		name: 'Settings',
		render: () => h('section', { class: 'spec-configuration' }),
	},
}))

const { default: AdminRoot } = await import('../../src/views/settings/AdminRoot.vue')

/** A shell that records its props and draws the default slot and every `tab-<id>` slot. */
const ShellStub = defineComponent({
	name: 'CnAdminSettingsShell',
	props: [
		'appId',
		'appName',
		'look',
		'tabs',
		'tabsVariant',
		'tabInFragment',
		'lazyTabs',
	],
	render() {
		return h('div', { class: 'spec-shell' }, [
			h('div', { class: 'spec-default' }, this.$slots.default?.()),
			...(this.tabs || []).map((tab) =>
				h(
					'div',
					{ class: `spec-tab-${tab.id}` },
					this.$slots[`tab-${tab.id}`]?.(),
				),
			),
		])
	},
})

const ActionCardStub = defineComponent({
	name: 'CnAdminActionCard',
	props: ['appId', 'action', 'title', 'description', 'buttonLabel'],
	render() {
		return h('div', { class: 'spec-action-card' })
	},
})

/**
 * Mount the admin root with the shell and action card stubbed.
 *
 * @return {Promise<import('@vue/test-utils').VueWrapper>} The mounted root
 */
async function mountRoot() {
	const wrapper = mount(AdminRoot, {
		global: {
			stubs: {
				CnAdminSettingsShell: ShellStub,
				CnAdminActionCard: ActionCardStub,
			},
		},
	})
	await flushPromises()
	return wrapper
}

describe('AdminRoot tabs', () => {
	it('passes the board look, the underline strip, the fragment and lazy tabs to the shell', async () => {
		const shell = (await mountRoot()).findComponent(ShellStub)

		expect(shell.props('appId')).toBe('buildiq')
		expect(shell.props('look')).toBe('board')
		expect(shell.props('tabsVariant')).toBe('underline')
		expect(shell.props('tabInFragment')).not.toBe(false)
		expect(shell.props('lazyTabs')).not.toBe(false)
	})

	it('draws the strip General, Starter templates in that order', async () => {
		const shell = (await mountRoot()).findComponent(ShellStub)

		expect(shell.props('tabs')).toEqual([
			{ id: 'general', label: 'General' },
			{ id: 'templates', label: 'Starter templates' },
		])
	})

	it('keeps Configuration on General and the install action on Starter templates', async () => {
		const wrapper = await mountRoot()

		expect(wrapper.find('.spec-default .spec-configuration').exists()).toBe(true)
		expect(wrapper.find('.spec-default .spec-action-card').exists()).toBe(false)

		const card = wrapper
			.find('.spec-tab-templates')
			.findComponent(ActionCardStub)
		expect(card.exists()).toBe(true)
		expect(card.props('action')).toBe('seed-templates')
		expect(
			wrapper.find('.spec-tab-templates .spec-configuration').exists(),
		).toBe(false)
	})
})
