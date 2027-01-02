import { mount } from '@vue/test-utils'
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for AppsEmptyState.vue, the empty state of the applications list.
 *
 * @spec openspec/specs/openbuild-runtime/spec.md#scenario-empty-list-when-user-has-no-roles
 * @spec openspec/specs/openbuild-template-catalogue/spec.md#scenario-empty-application-list-surfaces-the-gallery-cta
 */
import { describe, expect, it, vi } from 'vitest'
import AppsEmptyState from '../../src/components/AppsEmptyState.vue'
import manifest from '../../src/manifest.json'
import registry from '../../src/registry.js'

const stubs = {
	NcEmptyContent: {
		name: 'NcEmptyContent',
		props: ['name', 'description'],
		template:
			'<div class="ncempty-stub"><p class="name">{{ name }}</p><p class="description">{{ description }}</p><slot name="icon" /><slot name="action" /></div>',
	},
	NcButton: {
		name: 'NcButton',
		props: ['type'],
		template:
			'<button class="ncbutton-stub" @click="$emit(\'click\')"><slot /></button>',
	},
}

/**
 * Mount the empty state with a router spy.
 *
 * @return {{wrapper: object, push: Function}}
 */
function mountEmpty() {
	const push = vi.fn()
	const wrapper = mount(AppsEmptyState, {
		stubs,
		mocks: { t: (app, text) => text, $router: { push } },
	})
	return { wrapper, push }
}

describe('AppsEmptyState', () => {
	it('explains that an owner has to grant access', () => {
		const { wrapper } = mountEmpty()

		expect(wrapper.find('.name').text()).toBe(
			'No apps you can open yet. Create one, or ask an app owner to give you access.',
		)
	})

	it('shows a Create from template action that opens the template gallery', async () => {
		const { wrapper, push } = mountEmpty()

		const button = wrapper.find('.ncbutton-stub')
		expect(button.text()).toBe('Create from template')
		await button.trigger('click')

		expect(push).toHaveBeenCalledWith({ name: 'Templates' })
		const templates = manifest.pages.find((p) => p.id === 'Templates')
		expect(templates.route).toBe('/templates')
	})

	it('is the empty slot of the applications index', () => {
		const apps = manifest.pages.find((p) => p.id === 'VirtualApps')

		expect(apps.slots.empty).toBe('AppsEmptyState')
		expect(registry.AppsEmptyState.component).toBe(AppsEmptyState)
	})
})
