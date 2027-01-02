/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The cnPage dry run over buildiq's dashboard pages (hydra change
 * shared-page-editor-kit 5.3): found wherever they nest, read with no
 * problem, written back unchanged.
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import {
	dryRunDashboards,
	findDashboardPages,
} from '../../scripts/lib/cnPageDryRun.mjs'

function manifest() {
	return JSON.parse(
		readFileSync(join(__dirname, '..', '..', 'src', 'manifest.json'), 'utf8'),
	)
}

describe('cnPage dry run', () => {
	it('finds the dashboard pages of a manifest', () => {
		const found = findDashboardPages(manifest())
		expect(found.map((page) => page.id)).toEqual([
			'Dashboard',
			'TemplateForms',
			'ApplicationsReport',
			'DeliveryReport',
		])
		expect(found[0].layout.length).toBeGreaterThan(0)
	})

	it("reads buildiq's own dashboards with no problem and writes them back unchanged", () => {
		const report = dryRunDashboards(findDashboardPages(manifest()))
		expect(report.problems).toEqual([])
		expect(report.lossy).toEqual([])
		expect(report.ok).toBe(report.dashboards)
		expect(report.widgets).toBeGreaterThan(0)
	})

	it('reports a layout item without its definition', () => {
		const report = dryRunDashboards([
			{
				id: 'broken',
				widgets: [],
				layout: [
					{
						id: '1',
						widgetId: 'gone',
						gridX: 0,
						gridY: 0,
						gridWidth: 4,
						gridHeight: 2,
					},
				],
			},
		])
		expect(report.problems).toEqual([
			{ id: 'broken', problems: ['widget 1 has no type'] },
		])
	})

	it('keeps chart and count definitions (props, dataSource) through the round trip', () => {
		const config = {
			id: 'charts',
			widgets: [
				{
					id: 'chart-1',
					title: 'Per status',
					type: 'chart',
					props: { chartKind: 'bar' },
					dataSource: { register: 'r', schema: 's' },
				},
				{
					id: 'count-1',
					title: '',
					type: 'count',
					props: {},
					dataSource: {
						register: 'r',
						schema: 's',
						metric: 'count',
						filter: {},
					},
				},
			],
			layout: [
				{
					id: '1',
					widgetId: 'chart-1',
					gridX: 0,
					gridY: 0,
					gridWidth: 8,
					gridHeight: 4,
				},
				{
					id: '2',
					widgetId: 'count-1',
					gridX: 8,
					gridY: 0,
					gridWidth: 4,
					gridHeight: 2,
				},
			],
		}
		expect(dryRunDashboards([config])).toMatchObject({
			ok: 1,
			lossy: [],
			problems: [],
		})
	})
})
