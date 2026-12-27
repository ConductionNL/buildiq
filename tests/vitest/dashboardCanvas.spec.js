/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * dashboardCanvas: a v1 dashboard on the kit's CnPageEditor and back
 * (hydra shared-page-editor-kit 3.3).
 */

import { describe, expect, it } from 'vitest'
import {
	dashboardCanvasPage,
	fromDashboardCanvas,
} from '../../src/services/dashboardCanvas.js'

function config() {
	return {
		title: 'Overview',
		widgets: [
			{
				id: 'count-1',
				type: 'stats-block',
				title: 'Open',
				props: { countLabel: 'open' },
				dataSource: { register: 'r', schema: 's' },
			},
			{
				id: 'chart-1',
				type: 'chart',
				title: '',
				props: { chartKind: 'bar' },
				dataSource: { register: '', schema: '' },
			},
			{ id: 'spare', type: 'custom' },
		],
		layout: [
			{
				id: 1,
				widgetId: 'count-1',
				gridX: 0,
				gridY: 0,
				gridWidth: 6,
				gridHeight: 2,
				showTitle: false,
			},
			{
				id: 2,
				widgetId: 'chart-1',
				gridX: 6,
				gridY: 0,
				gridWidth: 6,
				gridHeight: 4,
			},
		],
	}
}

describe('dashboardCanvas', () => {
	it('reads one canvas widget per layout item with its definition', () => {
		const page = dashboardCanvasPage(config())
		expect(page.widgets.map((w) => [w.id, w.type, w.gridX])).toEqual(
			[
				['1', 'stats-block', 0],
				['2', 'chart', 6],
			].map(([id, t, x]) => [Number(id), t, x]),
		)
	})

	it('writes the config back unchanged when nothing moved', () => {
		const before = config()
		expect(fromDashboardCanvas(dashboardCanvasPage(before), before)).toEqual(
			before,
		)
	})

	it('a move writes only the grid numbers, keeping other item keys and every definition', () => {
		const before = config()
		const page = dashboardCanvasPage(before)
		page.widgets[0] = {
			...page.widgets[0],
			gridX: 6,
			gridY: 4,
			gridWidth: 3,
			title: 'changed on canvas',
		}
		const next = fromDashboardCanvas(page, before)
		expect(next.layout[0]).toEqual({
			id: 1,
			widgetId: 'count-1',
			gridX: 6,
			gridY: 4,
			gridWidth: 3,
			gridHeight: 2,
			showTitle: false,
		})
		expect(next.widgets).toEqual(before.widgets)
		expect(next.title).toBe('Overview')
	})

	it('a remove drops the item and its definition, but keeps a never-placed definition', () => {
		const before = config()
		const page = dashboardCanvasPage(before)
		page.widgets = page.widgets.filter((w) => w.type !== 'chart')
		const next = fromDashboardCanvas(page, before)
		expect(next.layout.map((i) => i.widgetId)).toEqual(['count-1'])
		expect(next.widgets.map((w) => w.id)).toEqual(['count-1', 'spare'])
	})

	it('a duplicate gets its own definition and layout item', () => {
		const before = config()
		const page = dashboardCanvasPage(before)
		page.widgets.push({ ...page.widgets[1], id: 'new-x', gridY: 4 })
		const next = fromDashboardCanvas(page, before)
		expect(next.widgets.at(-1)).toEqual({
			...before.widgets[1],
			id: 'chart-1-copy',
		})
		expect(next.layout.at(-1)).toEqual({
			id: 3,
			widgetId: 'chart-1-copy',
			gridX: 6,
			gridY: 4,
			gridWidth: 6,
			gridHeight: 4,
		})
	})

	it('removing everything deletes both keys', () => {
		const before = {
			widgets: [{ id: 'a', type: 'chart' }],
			layout: [
				{
					id: 1,
					widgetId: 'a',
					gridX: 0,
					gridY: 0,
					gridWidth: 6,
					gridHeight: 4,
				},
			],
		}
		const next = fromDashboardCanvas(
			{ version: 1, columns: 12, widgets: [] },
			before,
		)
		expect(next).toEqual({})
	})
})
