// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec for the insights window of ApplicationDetailDashboard.
 *
 * Covers the window toggle (7d, 30d, 90d): 7d is selected when the page first
 * loads and the insights request carries it; choosing another window reads the
 * insights again with that window, and the windowed values follow the response
 * while the point-in-time totals are taken over as the server sent them.
 *
 * @spec openspec/specs/application-detail-overview/spec.md#scenario-default-window-is-7d
 * @spec openspec/specs/application-detail-overview/spec.md#scenario-changing-the-window-reloads-windowed-values-only
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock } = vi.hoisted(() => ({ axiosMock: { get: vi.fn() } }))

vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path, vars) =>
		vars ? path.replace(/\{(\w+)\}/g, (_, k) => vars[k]) : path,
}))
vi.mock('../../../src/composables/useRegisterPicker.js', () => ({
	useRegisterPicker: () => ({ fetchSchemas: vi.fn() }),
}))

import ApplicationDetailDashboard from '../../../src/components/applicationDetail/ApplicationDetailDashboard.vue'
import { useInsightsWindow } from '../../../src/composables/useInsightsWindow.js'

const PROD = {
	uuid: 'prod-uuid',
	slug: 'production',
	status: 'published',
	manifest: {},
}

const INSIGHTS = {
	'7d': {
		kpis: {
			activeUsers: 12,
			objectCount: 487,
			filesCount: 89,
			auditEventCount: 1043,
		},
		activity: [
			{ timestamp: '2026-05-08T00:00:00Z', eventCount: 142 },
			{ timestamp: '2026-05-09T00:00:00Z', eventCount: 198 },
		],
	},
	'30d': {
		kpis: {
			activeUsers: 40,
			objectCount: 487,
			filesCount: 89,
			auditEventCount: 4120,
		},
		activity: [
			{ timestamp: '2026-04-10T00:00:00Z', eventCount: 10 },
			{ timestamp: '2026-04-20T00:00:00Z', eventCount: 20 },
			{ timestamp: '2026-04-30T00:00:00Z', eventCount: 30 },
		],
	},
}

function insightsRequests() {
	return axiosMock.get.mock.calls.filter(([url]) => url.includes('/insights'))
}

async function mountDashboard() {
	const wrapper = shallowMount(ApplicationDetailDashboard, {
		props: {
			object: {
				uuid: 'app-uuid',
				slug: 'hello',
				productionVersion: 'prod-uuid',
			},
			objectId: 'app-uuid',
		},
		global: {
			mocks: {
				$router: {
					push: vi.fn(),
					replace: vi.fn().mockResolvedValue(undefined),
				},
				$route: {
					name: 'VirtualAppDetail',
					params: { objectId: 'app-uuid' },
					query: {},
				},
			},
		},
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	vi.useFakeTimers()
	axiosMock.get.mockReset()
	axiosMock.get.mockImplementation((url, options) => {
		if (url.includes('/insights')) {
			return Promise.resolve({
				data: INSIGHTS[options.params.window] ?? { kpis: {}, activity: [] },
			})
		}
		if (url.includes('/versions')) {
			return Promise.resolve({ data: [PROD] })
		}
		return Promise.resolve({ data: [] })
	})
	useInsightsWindow().selectedWindow.value = '7d'
})

afterEach(() => {
	vi.useRealTimers()
})

describe('ApplicationDetailDashboard window toggle', () => {
	it('offers 7d, 30d and 90d with 7d selected when the page first loads', async () => {
		const wrapper = await mountDashboard()

		const buttons = wrapper.findAll('.ob-detail-dashboard__range > *')
		expect(buttons).toHaveLength(3)
		expect(buttons.map((b) => b.attributes('aria-pressed'))).toEqual([
			'true',
			'false',
			'false',
		])
		expect(wrapper.vm.selectedWindow).toBe('7d')
	})

	it('sends window=7d with the first insights request', async () => {
		const wrapper = await mountDashboard()
		await vi.advanceTimersByTimeAsync(200)
		await flushPromises()

		const requests = insightsRequests()
		expect(requests.length).toBeGreaterThan(0)
		for (const [, options] of requests) {
			expect(options.params).toEqual({ window: '7d' })
		}
		expect(wrapper.vm.kpis.activeUsers).toBe(12)
		expect(wrapper.vm.activity).toHaveLength(2)
	})

	it('reads the insights again with window=30d when 30d is chosen', async () => {
		const wrapper = await mountDashboard()
		await vi.advanceTimersByTimeAsync(200)
		await flushPromises()
		const before = insightsRequests().length

		await wrapper.findAll('.ob-detail-dashboard__range > *')[1].trigger('click')
		expect(wrapper.vm.selectedWindow).toBe('30d')
		await vi.advanceTimersByTimeAsync(200)
		await flushPromises()

		const after = insightsRequests().slice(before)
		expect(after.length).toBeGreaterThan(0)
		for (const [, options] of after) {
			expect(options.params).toEqual({ window: '30d' })
		}
	})

	it('re-renders the windowed values and keeps the totals the server sent', async () => {
		const wrapper = await mountDashboard()
		await vi.advanceTimersByTimeAsync(200)
		await flushPromises()
		expect(wrapper.vm.kpis).toEqual(INSIGHTS['7d'].kpis)

		wrapper.vm.selectedWindow = '30d'
		await wrapper.vm.$nextTick()
		await vi.advanceTimersByTimeAsync(200)
		await flushPromises()

		expect(wrapper.vm.kpis.activeUsers).toBe(40)
		expect(wrapper.vm.kpis.auditEventCount).toBe(4120)
		expect(wrapper.vm.kpis.objectCount).toBe(487)
		expect(wrapper.vm.kpis.filesCount).toBe(89)
		expect(wrapper.vm.activity).toHaveLength(3)
		expect(wrapper.find('.ob-detail-dashboard__activity-card').exists()).toBe(
			true,
		)
		expect(wrapper.find('.ob-detail-dashboard__activity-empty').exists()).toBe(
			false,
		)
	})
})
