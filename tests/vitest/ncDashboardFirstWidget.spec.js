/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Two promoted buildiq widgets on one Dashboard: the widgets module is loaded
 * once, for the first widget drawn, and each widget mounts into its own panel
 * element.
 *
 * @spec openspec/specs/nc-dashboard-widgets/spec.md#scenario-the-first-buildiq-widget-is-drawn
 */

import { describe, expect, it, vi } from 'vitest'

const widgetsModule = vi.hoisted(() => ({
	evaluated: 0,
	mountNcDashboardWidget: vi.fn(),
}))

vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn(() => []) }))
vi.mock('../../src/ncDashboardWidgets.js', () => {
	widgetsModule.evaluated++
	return { mountNcDashboardWidget: widgetsModule.mountNcDashboardWidget }
})

const { loadWidgets, registerNcDashboardWidgets } =
	await import('../../src/ncDashboard.js')

describe('the first buildiq widget is drawn', () => {
	it('loads the widgets module once for two widgets and mounts each in its panel', async () => {
		const register = vi.fn()
		const descriptors = [
			{ id: 'buildiq-app-open-cases', widgetKey: 'spec-tile' },
			{ id: 'buildiq-app-recent-cases', widgetKey: 'object-table' },
		]

		expect(registerNcDashboardWidgets(descriptors, { register })).toBe(2)
		expect(widgetsModule.evaluated).toBe(0)

		const first = { id: 'panel-1' }
		const second = { id: 'panel-2' }
		await Promise.all([
			register.mock.calls[0][1](first),
			register.mock.calls[1][1](second),
		])

		expect(widgetsModule.evaluated).toBe(1)
		expect(loadWidgets()).toBe(loadWidgets())
		expect(widgetsModule.mountNcDashboardWidget.mock.calls).toEqual([
			[first, descriptors[0]],
			[second, descriptors[1]],
		])
	})
})
