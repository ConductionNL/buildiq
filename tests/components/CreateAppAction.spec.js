/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for CreateAppAction.vue, the "Create app" action of the
 * Dashboard page: the button opens the wizard, and a finished wizard opens
 * the new app's detail page, or stays on the Dashboard for a hybrid app.
 *
 * @spec openspec/changes/declarative-pages/specs/declarative-pages/spec.md
 */

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import CreateAppAction from '../../src/components/dashboard/CreateAppAction.vue'

const NcButtonStub = {
	name: 'NcButton',
	props: ['variant'],
	emits: ['click'],
	template: '<button :data-variant="variant" @click="$emit(\'click\')"><slot /></button>',
}

const WizardStub = {
	name: 'CreateApplicationWizard',
	props: ['show'],
	emits: ['update:show', 'created'],
	template: '<div class="wizard-stub" />',
}

function mountAction(router) {
	return mount(CreateAppAction, {
		global: {
			mocks: { $router: router },
			stubs: { NcButton: NcButtonStub, CreateApplicationWizard: WizardStub },
		},
	})
}

const routerMock = () => ({ push: vi.fn(() => Promise.resolve()) })

describe('CreateAppAction', () => {
	it('shows a primary Create app button and no wizard at first', () => {
		const wrapper = mountAction(routerMock())

		const button = wrapper.find('button')
		expect(button.text()).toBe('Create app')
		expect(button.attributes('data-variant')).toBe('primary')
		expect(wrapper.find('.wizard-stub').exists()).toBe(false)
	})

	it('opens the wizard when the button is pressed', async () => {
		const wrapper = mountAction(routerMock())

		await wrapper.find('button').trigger('click')
		await flushPromises()

		expect(wrapper.vm.showWizard).toBe(true)
		expect(wrapper.find('.wizard-stub').exists()).toBe(true)
	})

	it('opens the new app and closes the wizard when it hands over a uuid', async () => {
		const router = routerMock()
		const wrapper = mountAction(router)
		await wrapper.find('button').trigger('click')
		await flushPromises()

		wrapper.findComponent(WizardStub).vm.$emit('created', 'uuid-1')
		await flushPromises()

		expect(router.push).toHaveBeenCalledWith({
			name: 'VirtualAppDetail',
			params: { objectId: 'uuid-1' },
		})
		expect(wrapper.vm.showWizard).toBe(false)
	})

	it('stays on the Dashboard for a hybrid app, which has no uuid', async () => {
		const router = routerMock()
		const wrapper = mountAction(router)
		await wrapper.find('button').trigger('click')
		await flushPromises()

		wrapper.findComponent(WizardStub).vm.$emit('created')
		await flushPromises()

		expect(router.push).not.toHaveBeenCalled()
		expect(wrapper.vm.showWizard).toBe(false)
	})
})
