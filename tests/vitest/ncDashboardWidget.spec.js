/*!
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The browser half of a promoted virtual-app widget.
 *
 * Two things are asserted here, and the second is the load-bearing one: a
 * widget key the runtime registry does not hold must be visible as UNKNOWN,
 * naming the key. A blank panel reads as "this widget has nothing to show" and
 * sends nobody looking for the key that is missing.
 *
 * @spec openspec/specs/nc-dashboard-widgets/spec.md#scenario-an-unresolvable-widget-key-is-visible-as-unknown
 */

import { registerDashboardWidget } from '@conduction/nextcloud-vue'
import { mount } from '@vue/test-utils'
import { beforeAll, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { registerNcDashboardWidgets } from '../../src/ncDashboard.js'
import {
	createNcDashboardWidget,
	resolveWidgetComponent,
} from '../../src/ncDashboardWidgets.js'

const KNOWN_KEY = 'spec-open-cases-tile'
const UNKNOWN_KEY = 'spec-key-that-resolves-to-nothing'

const KnownWidget = {
	name: 'SpecKnownWidget',
	props: { content: { type: Object, default: () => ({}) } },
	render() {
		return h(
			'p',
			{ class: 'spec-known-widget', 'data-text': this.content.text || '' },
			'rendered by the registry',
		)
	},
}

/**
 * A promoted descriptor, as VirtualAppWidget provides it in initial state.
 *
 * @param {object} overrides Fields to override.
 * @return {object} The descriptor.
 */
function descriptor(overrides = {}) {
	return {
		id: 'buildiq-11111111-2222-3333-4444-555555555555-open-cases',
		applicationSlug: 'pet-store',
		applicationName: 'Pet Store',
		entryId: 'open-cases',
		widgetKey: KNOWN_KEY,
		pageRoute: '/overview',
		props: { label: 'Open cases' },
		dataSource: { register: 'r', schema: 's' },
		title: 'Open cases',
		icon: 'clipboard',
		order: 12,
		link: '',
		...overrides,
	}
}

describe('ncDashboard entry', () => {
	beforeAll(() => {
		registerDashboardWidget(KNOWN_KEY, {
			renderer: KnownWidget,
			form: null,
			defaultContent: {},
			displayName: 'Spec open cases tile',
			icon: 'Clipboard',
		})
	})

	it("hands a placement's props.content to the widget as its content", () => {
		const wrapper = mount(
			createNcDashboardWidget(
				descriptor({ props: { content: { text: 'Text the panel shows' } } }),
				{},
			),
		)

		expect(wrapper.find('.spec-known-widget').attributes('data-text')).toBe(
			'Text the panel shows',
		)
	})

	it('reads a flat props bag without content as the content itself', () => {
		const wrapper = mount(
			createNcDashboardWidget(descriptor({ props: { text: 'Flat bag' } }), {}),
		)

		expect(wrapper.find('.spec-known-widget').attributes('data-text')).toBe(
			'Flat bag',
		)
	})

	it('renders a promoted widget in the Nextcloud panel chrome', () => {
		const wrapper = mount(createNcDashboardWidget(descriptor(), {}))

		const panel = wrapper.find('.cn-widget-wrapper-stub')
		expect(panel.exists()).toBe(true)
		expect(panel.attributes('data-chrome')).toBe('nc-dashboard')
		// Nextcloud already draws the panel header from IWidget::getTitle();
		// a second title inside the body gives the panel two.
		expect(panel.attributes('data-show-title')).toBe('false')
		expect(wrapper.find('.spec-known-widget').exists()).toBe(true)
	})

	it('shows the unknown-widget state naming an unresolvable key', () => {
		const wrapper = mount(
			createNcDashboardWidget(descriptor({ widgetKey: UNKNOWN_KEY }), {}),
		)

		expect(wrapper.find('.spec-known-widget').exists()).toBe(false)
		expect(wrapper.text()).toContain(UNKNOWN_KEY)
		expect(wrapper.text()).not.toBe('')
	})

	it('prefers a consumer registry override over the built-in catalog', () => {
		const Override = {
			name: 'SpecOverrideWidget',
			render: () => h('p', { class: 'spec-override-widget' }, 'override'),
		}

		expect(resolveWidgetComponent(descriptor(), {})).toBe(KnownWidget)
		expect(resolveWidgetComponent(descriptor(), { [KNOWN_KEY]: Override })).toBe(
			Override,
		)
	})

	it('registers one dashboard widget per descriptor, and skips a descriptor with no id', () => {
		const register = vi.fn()
		const registered = registerNcDashboardWidgets(
			[
				descriptor(),
				descriptor({
					id: 'buildiq-11111111-2222-3333-4444-555555555555-recent',
				}),
				descriptor({ id: '' }),
			],
			{ register },
		)

		expect(registered).toBe(2)
		expect(register).toHaveBeenCalledTimes(2)
		expect(register.mock.calls.map((call) => call[0])).toEqual([
			'buildiq-11111111-2222-3333-4444-555555555555-open-cases',
			'buildiq-11111111-2222-3333-4444-555555555555-recent',
		])
	})

	it('registers nothing when Nextcloud has no dashboard registry', () => {
		expect(registerNcDashboardWidgets([descriptor()], undefined)).toBe(0)
	})

	it('resolves nothing without a key, unwraps an override component and falls back to the catalog', () => {
		const Inner = { name: 'SpecInner', render: () => h('i') }
		expect(resolveWidgetComponent(null, {})).toBeNull()
		expect(resolveWidgetComponent(descriptor({ widgetKey: '' }), {})).toBeNull()
		expect(
			resolveWidgetComponent(descriptor(), {
				[KNOWN_KEY]: { component: Inner },
			}),
		).toBe(Inner)
		expect(resolveWidgetComponent(descriptor(), null)).toBe(KnownWidget)
		expect(
			resolveWidgetComponent(descriptor({ widgetKey: UNKNOWN_KEY }), null),
		).toBeNull()
		expect(resolveWidgetComponent(descriptor(), { [KNOWN_KEY]: 0 })).toBe(
			KnownWidget,
		)
	})

	it('skips empty descriptors, refuses a registry without register(), and mounts on callback', async () => {
		expect(registerNcDashboardWidgets([descriptor()], { register: 'x' })).toBe(0)
		const register = vi.fn()
		expect(registerNcDashboardWidgets([null, descriptor()], { register })).toBe(
			1,
		)
		const el = document.createElement('div')
		document.body.appendChild(el)
		await register.mock.calls[0][1](el)
		expect(el.querySelector('.cn-widget-wrapper-stub')).not.toBeNull()
		expect(el.textContent).toContain('rendered by the registry')
	})
})
