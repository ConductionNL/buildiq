/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for `src/services/placementCanvas.js` (hydra change
 * shared-page-editor-kit 3.3): the body slot as the kit's `CnPageEditor`
 * page, and its changes folded back into `widgets[]` without touching what
 * did not change.
 */

import { describe, expect, it } from 'vitest'
import { fromCanvasPage, toCanvasPage } from '../../src/services/placementCanvas.js'

const page = { type: 'dashboard', config: {} }

function placements() {
	return [
		{
			id: 'kpi',
			widgetKey: 'stats-block',
			slot: 'body',
			gridX: 0,
			gridY: 0,
			gridWidth: 6,
			gridHeight: 3,
			props: { title: 'Open', register: 'r' },
			roles: ['admin'],
		},
		{
			widgetKey: 'text',
			slot: 'body',
			gridX: 6,
			gridY: 0,
			gridWidth: 6,
			gridHeight: 2,
			_note: 'why',
		},
		{
			id: 'side',
			widgetKey: 'text',
			slot: 'sidebar',
			gridX: 0,
			gridY: 0,
			gridWidth: 1,
			gridHeight: 2,
		},
	]
}

describe('placementCanvas', () => {
	it('shows only the body slot, keyed by id or by position', () => {
		const canvas = toCanvasPage(placements(), page)
		expect(canvas.version).toBe(1)
		expect(canvas.widgets.map((w) => w.id)).toEqual(['kpi', 'placement-1'])
		expect(canvas.widgets[0]).toMatchObject({
			type: 'stats-block',
			gridWidth: 6,
			customTitle: 'Open',
			content: { title: 'Open', register: 'r' },
		})
	})

	it('an unchanged canvas gives back the same widgets', () => {
		const before = placements()
		const after = fromCanvasPage(toCanvasPage(before, page), before, page)
		expect(after).toEqual(before)
	})

	it('a move changes only the grid numbers, every other key survives', () => {
		const before = placements()
		const canvas = toCanvasPage(before, page)
		Object.assign(canvas.widgets[1], { gridX: 0, gridY: 3 })
		const after = fromCanvasPage(canvas, before, page)
		expect(after[1]).toEqual({ ...before[1], gridX: 0, gridY: 3 })
		expect(after[1].id).toBeUndefined()
		expect(after[0]).toEqual(before[0])
		expect(after[2]).toEqual(before[2])
	})

	it('a configure writes the props, keeping the ones the form does not show', () => {
		const before = placements()
		const canvas = toCanvasPage(before, page)
		canvas.widgets[0].customTitle = 'Closed'
		canvas.widgets[0].content = { ...canvas.widgets[0].content, schema: 's' }
		const after = fromCanvasPage(canvas, before, page)
		expect(after[0].props).toEqual({
			title: 'Closed',
			register: 'r',
			schema: 's',
		})
		expect(after[0].roles).toEqual(['admin'])
	})

	it('a remove drops the placement, a duplicate adds one with a fresh id', () => {
		const before = placements()
		const canvas = toCanvasPage(before, page)
		canvas.widgets.splice(1, 1)
		canvas.widgets.push({ ...canvas.widgets[0], id: 'widget-3', gridY: 3 })
		const after = fromCanvasPage(canvas, before, page)
		expect(after.map((w) => w.slot)).toEqual(['body', 'sidebar', 'body'])
		expect(after[2]).toMatchObject({
			widgetKey: 'stats-block',
			slot: 'body',
			gridY: 3,
			props: { title: 'Open', register: 'r' },
		})
		expect(after[2].id).toMatch(/^stats-block-[a-z0-9]+$/)
	})
})
