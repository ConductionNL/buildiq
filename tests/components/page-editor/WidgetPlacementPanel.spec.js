/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for WidgetPlacementPanel (v2-widget-placement-editor tasks
 * 2.1 to 2.6 and 3.2).
 *
 * The panel is a controlled component: it never mutates the page it is given
 * and emits the whole replacement `widgets[]` array. Every assertion below
 * therefore reads the EMITTED array, which is the thing that reaches the
 * manifest, rather than any in-memory state of the panel.
 *
 * `CnWidgetGrid`, `CnAddWidgetModal` and `CnWidgetSettingsModal` come from the
 * vitest alias stub, which
 * declares the props and emits the real components declare. The widget type
 * catalogue is the REAL shared registry, seeded here with two types, so the
 * surface filtering under test is the library's own and not a fake of it.
 *
 * @spec openspec/specs/openbuild-page-designer/spec.md#scenario-a-maker-moves-and-widens-a-widget
 * @spec openspec/specs/openbuild-page-designer/spec.md#scenario-a-keyboard-user-moves-a-widget
 */

import { registerDashboardWidget } from '@conduction/nextcloud-vue'
import { mount } from '@vue/test-utils'
import { beforeAll, describe, expect, it, vi } from 'vitest'
import WidgetPlacementPanel from '../../../src/components/page-editor/WidgetPlacementPanel.vue'
import { fetchComponentBlocks } from '../../../src/services/blockCatalogue.js'

vi.mock('../../../src/services/blockCatalogue.js', () => ({
	fetchComponentBlocks: vi.fn(async () => []),
}))

/**
 * Save the open settings window with this content, as the kit's window does:
 * it writes onto its `widget` and emits `save` with it.
 *
 * @param {object} wrapper - the mounted panel.
 * @param {object} content - the form's content.
 * @param {object} chrome - chrome fields to write (customTitle, showTitle, ...).
 * @return {void}
 */
function saveSettings(wrapper, content, chrome = {}) {
	const settings = wrapper.findComponent({ name: 'CnWidgetSettingsModal' })
	const widget = settings.props('widget')
	widget.content = content
	Object.assign(widget, chrome)
	settings.vm.$emit('save', widget)
}

const ANY_SURFACE_TYPE = 'wpp-spec-stat'
const DETAIL_ONLY_TYPE = 'wpp-spec-detail-only'

beforeAll(() => {
	// A renderer-only entry (form: null) is never offered, so both of these
	// carry a form. `surfaces` omitted means "offerable everywhere".
	registerDashboardWidget(ANY_SURFACE_TYPE, {
		renderer: { name: 'SpecStat', render: () => null },
		form: { name: 'SpecStatForm', render: () => null },
		defaultContent: {},
		displayName: 'Spec stat',
	})
	registerDashboardWidget(DETAIL_ONLY_TYPE, {
		renderer: { name: 'SpecDetail', render: () => null },
		form: { name: 'SpecDetailForm', render: () => null },
		defaultContent: {},
		displayName: 'Spec detail',
		surfaces: ['detail-page'],
	})
})

/**
 * Mount the panel on a page.
 *
 * @param {object} page - the page under edit.
 * @return {object} the VTU wrapper.
 */
function mountPanel(page) {
	return mount(WidgetPlacementPanel, { props: { page } })
}

/**
 * The single `update:widgets` payload, failing loudly when the panel emitted
 * nothing (which is the shape design.md R3 warns about).
 *
 * @param {object} wrapper - the VTU wrapper.
 * @return {Array<object>} the emitted replacement array.
 */
function emittedWidgets(wrapper) {
	const emitted = wrapper.emitted('update:widgets')
	expect(emitted, 'the panel emitted no update:widgets at all').toBeTruthy()
	return emitted[emitted.length - 1][0]
}

/**
 * A body placement.
 *
 * @param {object} overrides - keys to override on the entry.
 * @return {object} the placement.
 */
function bodyWidget(overrides = {}) {
	return {
		id: 'first',
		widgetKey: ANY_SURFACE_TYPE,
		slot: 'body',
		gridX: 0,
		gridY: 0,
		gridWidth: 6,
		gridHeight: 3,
		...overrides,
	}
}

/**
 * A `type: "dashboard"` page carrying the given placements.
 *
 * @param {Array<object>} widgets - the page's placements.
 * @return {object} the page.
 */
function dashboardPage(widgets = []) {
	return { id: 'home', type: 'dashboard', config: {}, widgets }
}

describe('WidgetPlacementPanel', () => {
	describe('listing, adding, editing and deleting', () => {
		it('invites an author to add a placement when the page has none', () => {
			const wrapper = mountPanel(dashboardPage([]))
			expect(
				wrapper.find('[data-testid="placement-empty-state"]').exists(),
			).toBe(true)
			expect(wrapper.findAll('[data-testid="placement-row"]')).toHaveLength(0)
			// The empty state is an invitation, not an error.
			expect(wrapper.find('[role="alert"]').exists()).toBe(false)
		})

		it('lists one row per placement, grouped by slot', () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget(),
					bodyWidget({ id: 'aside', slot: 'sidebar', gridWidth: 1 }),
				]),
			)
			expect(wrapper.findAll('[data-testid="placement-row"]')).toHaveLength(2)
			expect(wrapper.text()).toContain('Sidebar')
		})

		it('writes a new placement carrying all six required fields', async () => {
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper.findComponent({ name: 'CnAddWidgetModal' }).vm.$emit('submit', {
				type: ANY_SURFACE_TYPE,
				content: { label: 'x' },
			})
			await wrapper.vm.$nextTick()

			const widgets = emittedWidgets(wrapper)
			expect(widgets).toHaveLength(1)
			for (const key of [
				'widgetKey',
				'slot',
				'gridX',
				'gridY',
				'gridWidth',
				'gridHeight',
			]) {
				expect(widgets[0]).toHaveProperty(key)
			}
			expect(widgets[0].widgetKey).toBe(ANY_SURFACE_TYPE)
			expect(widgets[0].props).toEqual({ label: 'x' })
		})

		it('updates a placement in place on edit and keeps its position', async () => {
			const page = dashboardPage([
				bodyWidget({ id: 'one' }),
				bodyWidget({ id: 'two', gridY: 3 }),
			])
			const wrapper = mountPanel(page)
			await wrapper
				.findAll('[data-testid="placement-edit"]')[1]
				.trigger('click')
			saveSettings(wrapper, { label: 'edited' })
			await wrapper.vm.$nextTick()

			const widgets = emittedWidgets(wrapper)
			expect(widgets).toHaveLength(2)
			expect(widgets[1].id).toBe('two')
			expect(widgets[1].props).toEqual({ label: 'edited' })
			// The neighbour is untouched. Identity is not assertable here: a
			// Vue 3 prop reaches the component as a reactive proxy of the raw
			// entry, so the useful claim is that nothing about it changed.
			expect(widgets[0]).toEqual(page.widgets[0])
		})

		it('deletes exactly one placement and leaves the rest as they were', async () => {
			const page = dashboardPage([
				bodyWidget({ id: 'one' }),
				bodyWidget({ id: 'two', gridX: 6 }),
				bodyWidget({ id: 'three', gridY: 3 }),
			])
			const wrapper = mountPanel(page)
			await wrapper
				.findAll('[data-testid="placement-delete"]')[1]
				.trigger('click')

			const widgets = emittedWidgets(wrapper)
			expect(widgets.map((w) => w.id)).toEqual(['one', 'three'])
			expect(widgets[0]).toEqual(page.widgets[0])
			expect(widgets[1]).toEqual(page.widgets[2])
		})

		it('reorders a placement without a pointer drag', async () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget({ id: 'one' }),
					bodyWidget({ id: 'two', gridY: 3 }),
				]),
			)
			await wrapper
				.findAll('[data-testid="placement-move-up"]')[1]
				.trigger('click')
			expect(emittedWidgets(wrapper).map((w) => w.id)).toEqual(['two', 'one'])
		})
	})

	describe('the field path', () => {
		it('positions a sidebar placement through numeric fields', async () => {
			const page = dashboardPage([
				bodyWidget({ id: 'aside', slot: 'sidebar', gridWidth: 1 }),
			])
			const wrapper = mountPanel(page)

			// The sidebar resolves to one column, so it offers no column or
			// span control at all — only the row and the height.
			expect(wrapper.find('[data-testid="placement-grid-x"]').exists()).toBe(
				false,
			)
			expect(
				wrapper.find('[data-testid="placement-grid-width"]').exists(),
			).toBe(false)

			const rowField = wrapper.find('[data-testid="placement-grid-y"]')
			await rowField.setValue('4')
			const heightField = wrapper.find('[data-testid="placement-grid-height"]')
			await heightField.setValue('8')

			const widgets = emittedWidgets(wrapper)
			expect(widgets[0]).toMatchObject({
				slot: 'sidebar',
				gridWidth: 1,
				gridHeight: 8,
			})
		})

		it('offers no row control in header-actions', () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget({
						slot: 'header-actions',
						gridWidth: 2,
						gridHeight: 1,
					}),
				]),
			)
			expect(wrapper.find('[data-testid="placement-grid-y"]').exists()).toBe(
				false,
			)
		})

		it('re-applies the target slot rules when a placement moves slot', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ gridX: 4, gridY: 5, gridWidth: 6 })]),
			)
			await wrapper
				.find('[data-testid="placement-slot"]')
				.setValue('header-actions')

			const moved = emittedWidgets(wrapper)[0]
			expect(moved.slot).toBe('header-actions')
			// header-actions pins the row to zero, and the clamp still holds.
			expect(moved.gridY).toBe(0)
			expect(moved.gridX + moved.gridWidth).toBeLessThanOrEqual(12)
		})

		it('constrains a column the author pushes past the last one', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ gridX: 0, gridWidth: 6 })]),
			)
			await wrapper.find('[data-testid="placement-grid-x"]').setValue('11')

			const widget = emittedWidgets(wrapper)[0]
			expect(widget.gridX + widget.gridWidth).toBeLessThanOrEqual(12)
			expect(widget.gridX).toBe(6)
		})
	})

	describe('the body canvas (CnPageEditor, embedded)', () => {
		it('mounts the kit page editor for the body slot only, embedded and in edit mode', () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget(),
					bodyWidget({ id: 'aside', slot: 'sidebar', gridWidth: 1 }),
				]),
			)
			const editors = wrapper.findAllComponents({ name: 'CnPageEditor' })
			expect(editors).toHaveLength(1)
			expect(editors[0].props('editing')).toBe(true)
			expect(editors[0].props('embedded')).toBe(true)
			expect(editors[0].props('hostAdds')).toBe(true)
			expect(editors[0].props('page').widgets.map((w) => w.id)).toEqual([
				'first',
			])
			expect(wrapper.findAllComponents({ name: 'CnWidgetGrid' })).toHaveLength(
				0,
			)
		})

		it('stores the geometry a drag produced and leaves the sidebar alone', async () => {
			const page = dashboardPage([
				bodyWidget({ id: 'one' }),
				bodyWidget({
					id: 'aside',
					slot: 'sidebar',
					gridWidth: 1,
					gridHeight: 4,
				}),
			])
			const wrapper = mountPanel(page)
			const editor = wrapper.findComponent({ name: 'CnPageEditor' })
			const changed = JSON.parse(JSON.stringify(editor.props('page')))
			Object.assign(changed.widgets[0], {
				gridX: 3,
				gridY: 2,
				gridWidth: 4,
				gridHeight: 5,
			})
			editor.vm.$emit('change', changed)
			await wrapper.vm.$nextTick()

			const widgets = emittedWidgets(wrapper)
			expect(widgets[0]).toMatchObject({
				id: 'one',
				gridX: 3,
				gridY: 2,
				gridWidth: 4,
				gridHeight: 5,
			})
			expect(widgets[1]).toMatchObject({ id: 'aside', gridHeight: 4 })
		})

		it('a widget removed on the canvas leaves widgets[]', async () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget({ id: 'one' }),
					bodyWidget({ id: 'two' }),
				]),
			)
			const editor = wrapper.findComponent({ name: 'CnPageEditor' })
			const changed = JSON.parse(JSON.stringify(editor.props('page')))
			changed.widgets.shift()
			editor.vm.$emit('change', changed)
			await wrapper.vm.$nextTick()
			expect(emittedWidgets(wrapper).map((w) => w.id)).toEqual(['two'])
		})

		it('Add widget on the canvas goes the panel path, into the body slot', async () => {
			const wrapper = mountPanel(dashboardPage([]))
			wrapper.vm.pendingSlot = 'sidebar'
			const editor = wrapper.findComponent({ name: 'CnPageEditor' })
			editor.vm.$emit('add', {
				card: { type: 'text', kind: 'content' },
				spot: { x: 0, y: 0, w: 4, h: 3 },
			})
			await wrapper.vm.$nextTick()
			expect(wrapper.vm.pendingSlot).toBe('body')
			expect(wrapper.vm.preselectedType).toBe('text')
			expect(wrapper.vm.modalOpen).toBe(true)
		})
	})

	describe('the type picker', () => {
		it('asks the modal for the administrator catalogue on the page surface', () => {
			const wrapper = mountPanel(dashboardPage([]))
			const modal = wrapper.findComponent({ name: 'CnAddWidgetModal' })
			expect(modal.props('surface')).toBe('app-dashboard')
			expect(modal.props('userAddableOnly')).toBe(false)
			expect(modal.props('editingWidget')).toBe(null)
		})

		it('names the page over the set-up window, as the picker does (board BqAddWidget kicker)', () => {
			const page = { ...dashboardPage([]), title: 'Overzicht' }
			const wrapper = mountPanel(page)
			expect(
				wrapper.findComponent({ name: 'CnAddWidgetModal' }).props('kicker'),
			).toBe('Overzicht')
		})

		it('asks for the detail surface on a detail page, and passes its object context', () => {
			const wrapper = mountPanel({
				id: 'case',
				type: 'detail',
				config: { register: 'dossiq', schema: 'zaak' },
				widgets: [],
			})
			const modal = wrapper.findComponent({ name: 'CnAddWidgetModal' })
			expect(modal.props('surface')).toBe('detail-page')
			expect(modal.props('dataContext')).toEqual({
				register: 'dossiq',
				schema: 'zaak',
			})
		})

		it('does not offer a detail-only type on a dashboard page', () => {
			const dashboard = mountPanel(dashboardPage([]))
			expect(dashboard.vm.offerableTypes).toContain(ANY_SURFACE_TYPE)
			expect(dashboard.vm.offerableTypes).not.toContain(DETAIL_ONLY_TYPE)

			const detail = mountPanel({ id: 'case', type: 'detail', widgets: [] })
			expect(detail.vm.offerableTypes).toContain(DETAIL_ONLY_TYPE)
		})

		it('seeds the modal from the placement being edited', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ props: { label: 'current' } })]),
			)
			await wrapper.find('[data-testid="placement-edit"]').trigger('click')
			expect(
				wrapper.findComponent({ name: 'CnAddWidgetModal' }).props('show'),
			).toBe(false)
			const settings = wrapper.findComponent({ name: 'CnWidgetSettingsModal' })
			expect(settings.props('open')).toBe(true)
			expect(settings.props('widget')).toMatchObject({
				type: ANY_SURFACE_TYPE,
				content: { label: 'current' },
			})
		})

		it('writes the settings window chrome inside props', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ props: { label: 'current' } })]),
			)
			await wrapper.find('[data-testid="placement-edit"]').trigger('click')
			saveSettings(
				wrapper,
				{ label: 'current' },
				{
					customTitle: 'Open cases',
					showTitle: true,
					customIcon: 'Briefcase',
					styleConfig: { backgroundColor: '#fff', borderColor: null },
				},
			)
			await wrapper.vm.$nextTick()
			expect(emittedWidgets(wrapper)[0].props).toEqual({
				label: 'current',
				title: 'Open cases',
				showTitle: true,
				icon: 'Briefcase',
				styleConfig: { backgroundColor: '#fff' },
			})
			expect(
				wrapper.findComponent({ name: 'CnWidgetSettingsModal' }).exists(),
			).toBe(false)
		})

		it('removes the placement on Delete in the settings window', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ props: { label: 'current' } })]),
			)
			await wrapper.find('[data-testid="placement-edit"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnWidgetSettingsModal' })
				.vm.$emit('delete')
			await wrapper.vm.$nextTick()
			expect(emittedWidgets(wrapper)).toEqual([])
		})

		it('writes nothing when the settings window is closed', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ props: { label: 'current' } })]),
			)
			await wrapper.find('[data-testid="placement-edit"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnWidgetSettingsModal' })
				.vm.$emit('close')
			await wrapper.vm.$nextTick()
			expect(wrapper.emitted('update:widgets')).toBeFalsy()
			expect(
				wrapper.findComponent({ name: 'CnWidgetSettingsModal' }).exists(),
			).toBe(false)
		})
	})

	describe('the note a custom page demands', () => {
		const customPage = (widgets = []) => ({
			id: 'bespoke',
			type: 'custom',
			config: {},
			widgets,
		})

		it('blocks the placement while the note is empty and says what it is for', async () => {
			const wrapper = mountPanel(customPage([]))
			const addButton = wrapper.find('[data-testid="placement-add"]')
			expect(addButton.attributes('disabled')).toBeDefined()
			expect(
				wrapper.find('[data-testid="pending-note-hint"]').text(),
			).toContain('document why a standard page type was not feasible')

			await addButton.trigger('click')
			expect(
				wrapper.findComponent({ name: 'CnAddWidgetModal' }).props('show'),
			).toBe(false)
			expect(wrapper.emitted('update:widgets')).toBeFalsy()
		})

		it('writes the note onto the placement once it is given', async () => {
			const wrapper = mountPanel(customPage([]))
			await wrapper
				.find('[data-testid="pending-note"]')
				.setValue('the dossier viewer has no standard page type')
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnAddWidgetModal' })
				.vm.$emit('submit', { type: ANY_SURFACE_TYPE, content: {} })
			await wrapper.vm.$nextTick()

			expect(emittedWidgets(wrapper)[0]._note).toBe(
				'the dossier viewer has no standard page type',
			)
		})

		it('writes no _note key on a dashboard page', async () => {
			const wrapper = mountPanel(dashboardPage([]))
			expect(wrapper.find('[data-testid="pending-note"]').exists()).toBe(false)
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnAddWidgetModal' })
				.vm.$emit('submit', { type: ANY_SURFACE_TYPE, content: {} })
			await wrapper.vm.$nextTick()

			expect(emittedWidgets(wrapper)[0]).not.toHaveProperty('_note')
		})

		it('preserves an existing note on a page of another type', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ _note: 'written by the copilot' })]),
			)
			await wrapper.find('[data-testid="placement-grid-y"]').setValue('2')
			expect(emittedWidgets(wrapper)[0]._note).toBe('written by the copilot')
		})
	})

	describe('the custom page in disguise', () => {
		const lone12x12 = (widgetKey) =>
			dashboardPage([
				{
					id: 'only',
					widgetKey,
					slot: 'body',
					gridX: 0,
					gridY: 0,
					gridWidth: 12,
					gridHeight: 12,
				},
			])

		it('says so, and names both ways out', () => {
			const wrapper = mountPanel(lone12x12('case-timeline'))
			const warning = wrapper.find('[data-testid="disguise-warning"]')
			expect(warning.exists()).toBe(true)
			const text = warning.text()
			expect(text).toContain('custom page in disguise')
			// Way out (a): declare the page as custom, naming the component.
			expect(text).toContain('Declare this page as custom')
			expect(warning.find('[data-testid="disguise-component"]').text()).toBe(
				'case-timeline',
			)
			// Way out (b): add a second widget.
			expect(text).toContain('add a second widget')
		})

		it('stays quiet for a widget the library renders itself', () => {
			const wrapper = mountPanel(lone12x12('object-table'))
			expect(wrapper.find('[data-testid="disguise-warning"]').exists()).toBe(
				false,
			)
		})
	})

	describe('placement ids', () => {
		it('mints a different id for two placements of the same type', async () => {
			const page = dashboardPage([])
			const wrapper = mountPanel(page)

			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnAddWidgetModal' })
				.vm.$emit('submit', { type: ANY_SURFACE_TYPE, content: {} })
			await wrapper.vm.$nextTick()
			const first = emittedWidgets(wrapper)

			// The parent is controlled: feed the emitted array back in, which is
			// what PageDesigner does through the manifest.
			await wrapper.setProps({ page: dashboardPage(first) })
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnAddWidgetModal' })
				.vm.$emit('submit', { type: ANY_SURFACE_TYPE, content: {} })
			await wrapper.vm.$nextTick()
			const second = emittedWidgets(wrapper)

			expect(second).toHaveLength(2)
			expect(second[0].id).toBeTruthy()
			expect(second[1].id).toBeTruthy()
			expect(second[1].id).not.toBe(second[0].id)
			// Kebab-case, matching the widgetEntry id pattern.
			for (const entry of second) {
				expect(entry.id).toMatch(/^[a-z0-9]+(-[a-z0-9]+)*$/)
			}
		})

		it('never regenerates an id on an edit', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ id: 'keeps-its-name' })]),
			)
			await wrapper.find('[data-testid="placement-edit"]').trigger('click')
			saveSettings(wrapper, { a: 1 })
			await wrapper.vm.$nextTick()

			expect(emittedWidgets(wrapper)[0].id).toBe('keeps-its-name')
		})
	})

	describe('keys the panel does not surface', () => {
		it('carries them through a geometry edit untouched', async () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget({
						tabGroup: 'general',
						roles: ['beheerders'],
						visibleWhen: { field: 'status', value: 'open' },
						requiredApp: 'openregister',
						dateChip: true,
						ncDashboard: { panel: 'cases' },
					}),
				]),
			)
			await wrapper.find('[data-testid="placement-grid-x"]').setValue('2')

			const stored = emittedWidgets(wrapper)[0]
			expect(stored.tabGroup).toBe('general')
			expect(stored.roles).toEqual(['beheerders'])
			expect(stored.visibleWhen).toEqual({ field: 'status', value: 'open' })
			expect(stored.requiredApp).toBe('openregister')
			expect(stored.dateChip).toBe(true)
			// The sibling change's property, which this change does not add and
			// must not drop either (design.md D8).
			expect(stored.ncDashboard).toEqual({ panel: 'cases' })
		})

		it('keeps props the sub-form does not own through an edit', async () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget({ props: { label: 'old', keptByNobody: 'here' } }),
				]),
			)
			await wrapper.find('[data-testid="placement-edit"]').trigger('click')
			saveSettings(wrapper, { label: 'new' })
			await wrapper.vm.$nextTick()

			expect(emittedWidgets(wrapper)[0].props).toEqual({
				label: 'new',
				keptByNobody: 'here',
			})
		})

		it('writes the modal chrome inside props, where the schema accepts it', async () => {
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper.findComponent({ name: 'CnAddWidgetModal' }).vm.$emit('submit', {
				type: ANY_SURFACE_TYPE,
				content: {},
				chrome: {
					customTitle: 'Open cases',
					showTitle: true,
					customIcon: 'mdi-folder',
					backgroundColor: '#eeeeee',
				},
			})
			await wrapper.vm.$nextTick()

			const stored = emittedWidgets(wrapper)[0]
			// The v2 widgetEntry is additionalProperties:false and declares no
			// title / showTitle / icon / styleConfig, so a top-level write would
			// produce a placement the schema rejects.
			expect(stored).not.toHaveProperty('title')
			expect(stored).not.toHaveProperty('styleConfig')
			expect(stored.props).toEqual({
				title: 'Open cases',
				showTitle: true,
				icon: 'mdi-folder',
				styleConfig: { backgroundColor: '#eeeeee' },
			})
		})

		it('writes no empty props key when the widget has no content', async () => {
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			wrapper
				.findComponent({ name: 'CnAddWidgetModal' })
				.vm.$emit('submit', { type: ANY_SURFACE_TYPE, content: {} })
			await wrapper.vm.$nextTick()

			expect(emittedWidgets(wrapper)[0]).not.toHaveProperty('props')
		})
	})

	describe('promoting to the Nextcloud dashboard (publish-widgets-to-nc-dashboard 8.1)', () => {
		it('is off for every existing widget, and a page left alone emits nothing', () => {
			const page = dashboardPage([
				bodyWidget(),
				bodyWidget({ id: 'second', gridX: 6 }),
			])
			const before = JSON.stringify(page)
			const wrapper = mountPanel(page)

			const toggles = wrapper.findAll('[data-testid="placement-promote"]')
			expect(toggles).toHaveLength(2)
			toggles.forEach((toggle) => expect(toggle.element.checked).toBe(false))
			expect(
				wrapper.find('[data-testid="placement-panel-title"]').exists(),
			).toBe(false)
			expect(wrapper.emitted('update:widgets')).toBeFalsy()
			expect(JSON.stringify(page)).toBe(before)
		})

		it('promoting writes ncDashboard, mints an id when there is none, and shows the panel fields', async () => {
			const unnamed = bodyWidget()
			delete unnamed.id
			const wrapper = mountPanel(dashboardPage([unnamed]))

			await wrapper.find('[data-testid="placement-promote"]').setValue(true)
			const [promoted] = emittedWidgets(wrapper)

			expect(promoted.ncDashboard).toEqual({})
			expect(promoted.id).toMatch(
				new RegExp('^' + ANY_SURFACE_TYPE + '-[a-z0-9]+$'),
			)
			expect(promoted.widgetKey).toBe(ANY_SURFACE_TYPE)
			expect(promoted.gridWidth).toBe(6)

			await wrapper.setProps({ page: dashboardPage([promoted]) })
			expect(
				wrapper.find('[data-testid="placement-panel-title"]').exists(),
			).toBe(true)
			expect(
				wrapper.find('[data-testid="placement-panel-icon"]').exists(),
			).toBe(true)
		})

		it('promoting keeps an id the placement already has', async () => {
			const wrapper = mountPanel(dashboardPage([bodyWidget()]))
			await wrapper.find('[data-testid="placement-promote"]').setValue(true)

			expect(emittedWidgets(wrapper)[0].id).toBe('first')
		})

		it('writes the panel title and only an icon from the shared set', async () => {
			const wrapper = mountPanel(
				dashboardPage([bodyWidget({ ncDashboard: {} })]),
			)

			await wrapper
				.find('[data-testid="placement-panel-title"]')
				.setValue('Open requests')
			expect(emittedWidgets(wrapper)[0].ncDashboard).toEqual({
				title: 'Open requests',
			})

			const icons = wrapper
				.findAll('[data-testid="placement-panel-icon"] option')
				.map((option) => option.element.value)
			expect(icons).toEqual(['', 'ViewDashboard', 'ChartBar', 'Calendar'])
			await wrapper
				.find('[data-testid="placement-panel-icon"]')
				.setValue('ChartBar')
			expect(emittedWidgets(wrapper)[0].ncDashboard).toEqual({
				icon: 'ChartBar',
			})

			const count = wrapper.emitted('update:widgets').length
			wrapper.vm.updatePanel(0, 'icon', 'NotAnIcon')
			expect(wrapper.emitted('update:widgets')).toHaveLength(count)
		})

		it('demoting removes ncDashboard and keeps the id, so promoting again gives the same id', async () => {
			const wrapper = mountPanel(
				dashboardPage([
					bodyWidget({
						id: 'open-requests-ab12cd',
						ncDashboard: { title: 'Open requests' },
					}),
				]),
			)

			await wrapper.find('[data-testid="placement-promote"]').setValue(false)
			const [demoted] = emittedWidgets(wrapper)
			expect(demoted).not.toHaveProperty('ncDashboard')
			expect(demoted.id).toBe('open-requests-ab12cd')

			await wrapper.setProps({ page: dashboardPage([demoted]) })
			await wrapper.find('[data-testid="placement-promote"]').setValue(true)
			expect(emittedWidgets(wrapper)[0]).toMatchObject({
				id: 'open-requests-ab12cd',
				ncDashboard: {},
			})
		})
	})

	// hydra shared-page-editor-kit 3.1: Add widget opens the kit's one add-widget window first.
	describe("the kit's add-widget window", () => {
		const picker = (wrapper) => wrapper.findComponent({ name: 'CnWidgetPicker' })
		const modal = (wrapper) =>
			wrapper.findComponent({ name: 'CnAddWidgetModal' })

		it("opens the window for the page's surface, not the form", async () => {
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			expect(picker(wrapper).props('open')).toBe(true)
			expect(
				picker(wrapper)
					.props('catalogue')
					.some((card) => card.type === ANY_SURFACE_TYPE),
			).toBe(true)
			expect(modal(wrapper).props('show')).toBe(false)
		})

		it("opens the chosen type's form, preselected, and places it", async () => {
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			picker(wrapper).vm.$emit('add', {
				card: { type: ANY_SURFACE_TYPE, size: { w: 4, h: 2 } },
				spot: { x: 0, y: 0, w: 4, h: 2, makeRoom: false },
			})
			await wrapper.vm.$nextTick()
			expect(picker(wrapper).props('open')).toBe(false)
			expect(modal(wrapper).props('show')).toBe(true)
			expect(modal(wrapper).props('preselectedType')).toBe(ANY_SURFACE_TYPE)
			modal(wrapper).vm.$emit('submit', {
				type: ANY_SURFACE_TYPE,
				content: {},
			})
			await wrapper.vm.$nextTick()
			expect(emittedWidgets(wrapper)[0]).toMatchObject({
				widgetKey: ANY_SURFACE_TYPE,
			})
			expect(modal(wrapper).props('preselectedType')).toBeNull()
		})

		it('places nothing when the window is closed', async () => {
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			picker(wrapper).vm.$emit('close')
			await wrapper.vm.$nextTick()
			expect(picker(wrapper).props('open')).toBe(false)
			expect(modal(wrapper).props('show')).toBe(false)
			expect(wrapper.emitted('update:widgets')).toBeFalsy()
		})
	})

	// hydra shared-page-editor-kit 3.1: saved blocks are the window's kind Blocks.
	describe('blocks in the add-widget window', () => {
		const picker = (wrapper) => wrapper.findComponent({ name: 'CnWidgetPicker' })
		const remap = (wrapper) =>
			wrapper.findComponent({ name: 'BlockRemapDialog' })
		const blockCards = (wrapper) =>
			picker(wrapper)
				.props('catalogue')
				.filter((card) => card.kind === 'blocks')
		const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
		const block = (slug, schemaDependencies = []) => ({
			slug,
			name: 'Open requests',
			description: 'A list of open requests',
			category: 'lists',
			schemaDependencies,
			fragment: {
				widgetKey: ANY_SURFACE_TYPE,
				widgetEntry: {
					id: 'open-requests',
					type: ANY_SURFACE_TYPE,
					widgetKey: ANY_SURFACE_TYPE,
				},
			},
		})

		it('lists each saved block as an item of kind blocks', async () => {
			fetchComponentBlocks.mockResolvedValueOnce([block('open-requests')])
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			await flush()
			const items = blockCards(wrapper)
			expect(items).toHaveLength(1)
			expect(items[0]).toMatchObject({
				type: 'block:open-requests',
				title: 'Open requests',
				kind: 'blocks',
				synonyms: ['lists'],
			})
		})

		it('inserts a chosen block as widgets, not through the form', async () => {
			fetchComponentBlocks.mockResolvedValueOnce([block('open-requests')])
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			await flush()
			picker(wrapper).vm.$emit('add', {
				card: blockCards(wrapper)[0],
				spot: { x: 0, y: 0, w: 4, h: 3, makeRoom: false },
			})
			await wrapper.vm.$nextTick()
			const inserted = wrapper.emitted('insertWidgets')
			expect(inserted).toHaveLength(1)
			expect(Array.isArray(inserted[0][0])).toBe(true)
			expect(
				wrapper.findComponent({ name: 'CnAddWidgetModal' }).props('show'),
			).toBe(false)
		})

		it('asks to map missing schemas first, then inserts', async () => {
			fetchComponentBlocks.mockResolvedValueOnce([block('cases', ['case'])])
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			await flush()
			picker(wrapper).vm.$emit('add', {
				card: blockCards(wrapper)[0],
				spot: { x: 0, y: 0, w: 4, h: 3, makeRoom: false },
			})
			await wrapper.vm.$nextTick()
			expect(remap(wrapper).props('open')).toBe(true)
			expect(wrapper.emitted('insertWidgets')).toBeFalsy()
			remap(wrapper).vm.$emit('resolved', {
				remapMap: {},
				unresolvedDependencies: ['case'],
			})
			await wrapper.vm.$nextTick()
			expect(wrapper.emitted('insertWidgets')).toHaveLength(1)
		})

		it('shows no blocks when they cannot be read', async () => {
			fetchComponentBlocks.mockRejectedValueOnce(new Error('offline'))
			const wrapper = mountPanel(dashboardPage([]))
			await wrapper.find('[data-testid="placement-add"]').trigger('click')
			await flush()
			expect(blockCards(wrapper)).toEqual([])
		})
	})
})
