/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * REQ-BQDM-001, REQ-BQDM-002: the page designer's error log (board BqPageDesignerErrors).
 *
 * @spec openspec/changes/archive/2026-11-24-operate-debug-log-and-monitoring/specs/builder-debug-log/spec.md
 * @spec openspec/specs/builder-debug-log/spec.md#scenario-the-log-can-be-filtered-reloaded-and-cleared
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DebugLogPanel from '../../../src/components/page-editor/DebugLogPanel.vue'

const ENTRIES = [
	{
		key: 'b',
		kind: 'binding',
		pageId: 'ticket',
		problem: 'missing-property',
		property: 'subjectReference.title',
		schema: 'onderwerp',
		register: 'pipelinq',
		where: 'column',
		count: 12,
		lastAt: 0,
	},
	{
		key: 'r',
		kind: 'request',
		pageId: 'ticket',
		request: 'GET /objects/buildiq/agent?app',
		status: 403,
		durationMs: 40,
		count: 1,
		lastAt: 0,
	},
]

describe('DebugLogPanel', () => {
	it('names each problem, its page and its request', () => {
		const wrapper = mount(DebugLogPanel, {
			propsData: { entries: ENTRIES, pageTitles: { ticket: 'Ticket' } },
		})
		const rows = wrapper.findAll('[data-testid="debug-log-row"]')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('Ticket')
		// The test t() does not fill {placeholders}; the sentence shows which kind it is.
		expect(rows[0].text()).toContain('is not a field of schema')
		expect(rows[1].text()).toContain('GET /objects/buildiq/agent?app')
	})

	it("filters on failed requests and opens a problem's page", async () => {
		const wrapper = mount(DebugLogPanel, { propsData: { entries: ENTRIES } })
		await wrapper.find('[data-testid="debug-log-filter"]').setValue('request')
		expect(wrapper.findAll('[data-testid="debug-log-row"]')).toHaveLength(1)

		await wrapper.find('.ob-debug-log__toggle').trigger('click')
		const goTo = wrapper
			.findAll('button')
			.find((b) => b.text() === 'Go to the page')
		await goTo.trigger('click')
		expect(wrapper.emitted('selectPage')[0]).toEqual(['ticket'])
	})

	it('filters each kind to its own entries, and offers reload and clear', async () => {
		const entries = [
			...ENTRIES,
			{
				key: 'e',
				kind: 'render-error',
				pageId: 'ticket',
				message: 'boom',
				count: 1,
				lastAt: 0,
			},
		]
		const wrapper = mount(DebugLogPanel, { propsData: { entries } })
		const filter = wrapper.find('[data-testid="debug-log-filter"]')

		expect(filter.findAll('option').map((o) => o.element.value)).toEqual([
			'all',
			'request',
			'binding',
			'error',
		])
		const kept = {}
		for (const value of ['all', 'request', 'binding', 'error']) {
			await filter.setValue(value)
			kept[value] = wrapper.vm.shown.map((entry) => entry.key)
		}
		expect(kept).toEqual({
			all: ['b', 'r', 'e'],
			request: ['r'],
			binding: ['b'],
			error: ['e'],
		})

		await wrapper.find('[data-testid="debug-log-reload"]').trigger('click')
		await wrapper.find('[data-testid="debug-log-clear"]').trigger('click')
		expect(wrapper.emitted('reload')).toHaveLength(1)
		expect(wrapper.emitted('clear')).toHaveLength(1)
	})

	it('says there is nothing wrong, and offers clear and reload', async () => {
		const wrapper = mount(DebugLogPanel, { propsData: { entries: [] } })
		expect(wrapper.find('[data-testid="debug-log-empty"]').exists()).toBe(true)
		await wrapper.find('[data-testid="debug-log-reload"]').trigger('click')
		expect(wrapper.emitted('reload')).toHaveLength(1)
	})
	describe('describe', () => {
		/**
		 * Mount the panel with an interpolating `t`.
		 *
		 * @return {import('@vue/test-utils').Wrapper}
		 */
		function mountPanel() {
			return mount(DebugLogPanel, {
				propsData: { entries: [], pageTitles: {} },
				mocks: {
					t: (app, key, vars = {}) =>
						key.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])),
				},
			})
		}

		it.each([
			[{ kind: 'request', status: 0 }, 'The request did not complete'],
			[{ kind: 'request', status: 404 }, 'The server answered 404'],
			[
				{ kind: 'binding', problem: 'missing-schema', schema: 's' },
				'Schema s does not exist',
			],
			[
				{ kind: 'binding', problem: 'missing-register', register: 'r' },
				'Register r does not exist',
			],
			[
				{
					kind: 'binding',
					problem: 'missing-property',
					property: 'p',
					schema: 's',
				},
				'p is not a field of schema s',
			],
			[
				{ kind: 'unknown-component', component: 'CnFoo' },
				'Unknown component CnFoo',
			],
			[
				{ kind: 'render-error', component: 'CnBar', what: 'boom' },
				'CnBar failed to draw: boom',
			],
			[
				{ kind: 'other', component: 'CnBaz', what: 'x' },
				'CnBaz failed to draw: x',
			],
		])('describes %j as %j', (entry, sentence) => {
			expect(mountPanel().vm.describe(entry)).toBe(sentence)
		})
	})
})
