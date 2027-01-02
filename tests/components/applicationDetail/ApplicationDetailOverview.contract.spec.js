// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec for two contracts of the application detail overview: the
 * activity graph draws one point per entry of the insights timeline, and the
 * manifest page for the detail view carries the header component and no
 * Overview sidebar tab.
 *
 * @spec openspec/specs/application-detail-overview/spec.md#scenario-activity-graph-renders-the-timeline
 * @spec openspec/specs/application-detail-overview/spec.md#scenario-manifest-carries-the-headercomponent-and-no-overview-sidebar-tab
 */

import { shallowMount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn().mockResolvedValue({ data: [] }) },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

import ApplicationDetailDashboard from '../../../src/components/applicationDetail/ApplicationDetailDashboard.vue'
import manifest from '../../../src/manifest.json'

function mountDashboard() {
	return shallowMount(ApplicationDetailDashboard, {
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
}

describe('activity graph timeline', () => {
	it('renders a chart with two data points for two timeline entries', async () => {
		const wrapper = mountDashboard()
		wrapper.vm.activity = [
			{ timestamp: '2026-05-08T00:00:00Z', eventCount: 142 },
			{ timestamp: '2026-05-09T00:00:00Z', eventCount: 198 },
		]
		await wrapper.vm.$nextTick()

		const chart = wrapper.find('.ob-detail-dashboard__activity-chart')
		expect(chart.exists()).toBe(true)
		const points = chart.find('polyline').attributes('points').split(' ')
		expect(points).toHaveLength(2)
		expect(wrapper.find('.ob-detail-dashboard__activity-empty').exists()).toBe(
			false,
		)
		expect(wrapper.vm.totalActivityEvents).toBe(340)
	})
})

describe('VirtualAppDetail manifest page', () => {
	const page = manifest.pages.find((p) => p.id === 'VirtualAppDetail')

	it('names ApplicationDetailHeader as its header component', () => {
		expect(page).toBeTruthy()
		expect(page.headerComponent).toBe('ApplicationDetailHeader')
	})

	it('has no sidebar tab with id overview and keeps the others', () => {
		const ids = page.config.sidebarTabs.map((tab) => tab.id)
		expect(ids).not.toContain('overview')
		expect(ids).toEqual([
			'manifest',
			'history',
			'diff',
			'tests',
			'icons',
			'exports',
			'api',
			'audit',
		])
	})
})
