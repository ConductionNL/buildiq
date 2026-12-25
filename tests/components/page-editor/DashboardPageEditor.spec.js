/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for DashboardPageEditor (buildiq#9 task 7.1).
 *
 * Asserts the simple `update(key, value)` round-trip:
 *  - assigning a non-empty array emits `update:config` with the value set.
 *  - assigning an empty array or falsy value DELETES the key (REQ-OBPD-005
 *    parity with the other sub-editors).
 *  - the validated key-set is exactly `['widgets', 'layout']` (the contract
 *    that `pageEditorValidationMixin` reads for inline-mark routing).
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import DashboardPageEditor from '../../../src/components/page-editor/DashboardPageEditor.vue'

function mountEditor(config = {}) {
	// Stub the heavy widget/layout builders + the inline mark — DashboardPageEditor
	// only owns the `update()` round-trip; the children are tested separately.
	return mount(DashboardPageEditor, {
		propsData: {
			config,
			pageType: 'dashboard',
			appSlug: 'hello-world',
			parentRoute: '/',
		},
		stubs: {
			WidgetBuilder: { template: '<div class="widget-builder-stub" />' },
			CnPageEditor: { template: '<div class="layout-builder-stub" />' },
			InlineFieldMark: { template: '<span class="inline-field-stub" />' },
		},
		mocks: {
			$validator: {
				register: vi.fn(),
				unregister: vi.fn(),
				errorsForPathPrefix: () => ({ errors: [], warnings: [] }),
				summaryForPathPrefix: () => null,
			},
		},
	})
}

describe('DashboardPageEditor', () => {
	it('validatedConfigKeys is exactly [widgets, layout]', () => {
		expect(mountEditor().vm.validatedConfigKeys).toEqual(['widgets', 'layout'])
	})

	it('update(widgets, [...]) emits update:config with widgets set', async () => {
		const wrapper = mountEditor({})
		wrapper.vm.update('widgets', [{ id: 'w1' }])
		await wrapper.vm.$nextTick()
		const emitted = wrapper.emitted('update:config')
		expect(emitted).toBeTruthy()
		expect(emitted[0][0]).toEqual({ widgets: [{ id: 'w1' }] })
	})

	it('update(layout, []) deletes the key (empty-array contract)', async () => {
		const wrapper = mountEditor({ layout: [{ id: 'l1', gridX: 0, gridY: 0 }] })
		wrapper.vm.update('layout', [])
		await wrapper.vm.$nextTick()
		const emitted = wrapper.emitted('update:config')[0][0]
		expect(emitted).not.toHaveProperty('layout')
	})

	it('update(widgets, null) deletes the key (falsy contract)', async () => {
		const wrapper = mountEditor({ widgets: [{ id: 'w1' }] })
		wrapper.vm.update('widgets', null)
		await wrapper.vm.$nextTick()
		expect(wrapper.emitted('update:config')[0][0]).not.toHaveProperty('widgets')
	})

	it('successive updates preserve previously-set keys', async () => {
		const wrapper = mountEditor({ widgets: [{ id: 'w1' }] })
		wrapper.vm.update('layout', [{ id: 'l1', gridX: 0, gridY: 0 }])
		await wrapper.vm.$nextTick()
		const out = wrapper.emitted('update:config')[0][0]
		expect(out.widgets).toEqual([{ id: 'w1' }])
		expect(out.layout).toEqual([{ id: 'l1', gridX: 0, gridY: 0 }])
	})
})

describe('DashboardPageEditor add chart (pages-chart-widget-authoring T02)', () => {
	it('adds a chart widget and its layout item in one config change', async () => {
		const wrapper = mountEditor({
			widgets: [
				{ id: 'a', type: 'custom' },
				{ id: 'b', type: 'custom' },
			],
			layout: [
				{
					id: 1,
					widgetId: 'a',
					gridX: 0,
					gridY: 0,
					gridWidth: 6,
					gridHeight: 2,
				},
				{
					id: 2,
					widgetId: 'b',
					gridX: 6,
					gridY: 0,
					gridWidth: 6,
					gridHeight: 2,
				},
			],
			title: 'Overview',
		})

		await wrapper.find('.dashboard-page-editor__add-chart').trigger('click')

		const emitted = wrapper.emitted('update:config')
		expect(emitted).toHaveLength(1)
		const next = emitted[0][0]
		expect(next.title).toBe('Overview')
		expect(next.widgets).toHaveLength(3)
		expect(next.widgets[2]).toEqual({
			id: 'chart-1',
			title: '',
			type: 'chart',
			props: { chartKind: 'bar' },
			dataSource: { register: '', schema: '' },
		})
		expect(next.layout).toHaveLength(3)
		expect(next.layout[2]).toEqual({
			id: 3,
			widgetId: 'chart-1',
			gridX: 0,
			gridY: 2,
			gridWidth: 6,
			gridHeight: 4,
		})
	})

	it('adds no second layout item when one already references the new id', async () => {
		const placed = {
			id: 7,
			widgetId: 'chart-1',
			gridX: 0,
			gridY: 0,
			gridWidth: 6,
			gridHeight: 4,
		}
		const wrapper = mountEditor({ layout: [placed] })

		await wrapper.find('.dashboard-page-editor__add-chart').trigger('click')

		const next = wrapper.emitted('update:config')[0][0]
		expect(next.widgets.map((w) => w.id)).toEqual(['chart-1'])
		expect(next.layout).toEqual([placed])
	})
})

describe('DashboardPageEditor layout canvas (shared-page-editor-kit 3.3)', () => {
	it('Add widget on the canvas places a count at the picked spot', async () => {
		const wrapper = mountEditor({ widgets: [], layout: [] })
		wrapper.vm.onCanvasAdd({
			card: { type: 'stats-block' },
			spot: { x: 3, y: 1, w: 4, h: 2 },
		})
		const next = wrapper.emitted('update:config')[0][0]
		expect(next.widgets.map((w) => [w.id, w.type])).toEqual([
			['count-1', 'stats-block'],
		])
		expect(next.layout).toEqual([
			{
				id: 1,
				widgetId: 'count-1',
				gridX: 3,
				gridY: 1,
				gridWidth: 4,
				gridHeight: 2,
			},
		])
	})

	it('a canvas move writes the layout item geometry only', () => {
		const config = {
			widgets: [{ id: 'chart-1', type: 'chart', title: 'Per status' }],
			layout: [
				{
					id: 1,
					widgetId: 'chart-1',
					gridX: 0,
					gridY: 0,
					gridWidth: 6,
					gridHeight: 4,
				},
			],
		}
		const wrapper = mountEditor(config)
		const page = wrapper.vm.canvasPage
		wrapper.vm.onCanvasChange({
			...page,
			widgets: [{ ...page.widgets[0], gridX: 6 }],
		})
		const next = wrapper.emitted('update:config')[0][0]
		expect(next.widgets).toEqual(config.widgets)
		expect(next.layout).toEqual([{ ...config.layout[0], gridX: 6 }])
	})
})
