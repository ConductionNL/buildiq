/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for PageListEditor (REQ-OBPD-002).
 *
 * Covers:
 *  - Empty-state render.
 *  - "Add page" -> picker -> confirm flow emits `update:pages` with the
 *    correct DEFAULT_CONFIGS shape per page-type.
 *  - Unique-id constraint: duplicate ids surface the error paragraph and
 *    flag the row with `--error` class.
 *  - Route-pattern validation: invalid route surfaces the error paragraph;
 *    a valid route (incl. `/:param` shape) passes.
 *  - Delete fires `update:pages` minus the row and emits `select(-1)` when
 *    the deleted row was selected.
 *  - vuedraggable @input forwards a re-ordered array.
 *
 * @spec openspec/specs/openbuild-page-designer/spec.md#scenario-drag-reorder-updates-the-manifest-in-order
 *
 * @spec openspec/specs/page-editor-coverage/spec.md#scenario-add-page-lists-the-four-new-types
 * @spec openspec/specs/page-editor-coverage/spec.md#scenario-adding-a-map-page-seeds-the-map-shaped-default-config
 *
 * @spec openspec/specs/page-designer-ui/spec.md#scenario-add-and-reorder-a-row
 * @spec openspec/specs/page-designer-ui/spec.md#scenario-reject-duplicate-page-ids
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PageListEditor, {
	GRID_CHOICE,
	gridPageShape,
	PAGE_TYPES,
} from '../../../src/components/page-editor/PageListEditor.vue'
// The shared stub mirrors vuedraggable v4 (`modelValue` + `#item` scoped
// slot). The v2-shaped local stub this replaced never invoked `#item`, so
// every row silently vanished from the render.
import stubDraggable from '../../vitest/stubs/vuedraggable.js'

function mountEditor(pages = [], selectedIndex = -1) {
	return mount(PageListEditor, {
		propsData: { pages, selectedIndex },
		stubs: { Draggable: stubDraggable },
	})
}

describe('PageListEditor', () => {
	it('renders the empty state with no pages', () => {
		const wrapper = mountEditor([])
		expect(wrapper.text()).toContain('No pages yet')
	})

	it('exports the canonical PAGE_TYPES enum (13 entries, incl. REQ-PEC-002 additions)', () => {
		expect(PAGE_TYPES).toHaveLength(13)
		expect(PAGE_TYPES).toContain('index')
		expect(PAGE_TYPES).toContain('form')
		expect(PAGE_TYPES).toContain('custom')
		expect(PAGE_TYPES).toContain('map')
		expect(PAGE_TYPES).toContain('roadmap')
		expect(PAGE_TYPES).toContain('search')
		expect(PAGE_TYPES).toContain('wiki')
	})

	it('clicking Add reveals the type picker', async () => {
		const wrapper = mountEditor([])
		expect(wrapper.find('.page-list-editor__add-row').exists()).toBe(false)
		await wrapper.find('.page-list-editor__add').trigger('click')
		expect(wrapper.find('.page-list-editor__add-row').exists()).toBe(true)
	})

	it('confirmAdd appends a new page with the right DEFAULT_CONFIGS shape', async () => {
		const wrapper = mountEditor([])
		wrapper.vm.startAdd()
		wrapper.vm.addingType = 'index'
		wrapper.vm.confirmAdd()
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:pages')[0][0]
		expect(next).toHaveLength(1)
		expect(next[0].type).toBe('index')
		expect(next[0].route).toBe('/')
		expect(next[0].config).toMatchObject({ columns: [], actions: [] })
		// select(0) follows the add.
		expect(wrapper.emitted('select')[0][0]).toBe(0)
	})

	it('confirmAdd for form-type seeds submitMethod + mode defaults', async () => {
		const wrapper = mountEditor([])
		wrapper.vm.startAdd()
		wrapper.vm.addingType = 'form'
		wrapper.vm.confirmAdd()
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:pages')[0][0]
		expect(next[0].type).toBe('form')
		expect(next[0].config.submitMethod).toBe('POST')
		expect(next[0].config.mode).toBe('public')
	})

	it('confirmAdd for map-type seeds the pinned map-shaped default config (REQ-PEC-002)', async () => {
		const wrapper = mountEditor([])
		wrapper.vm.startAdd()
		wrapper.vm.addingType = 'map'
		wrapper.vm.confirmAdd()
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:pages')[0][0]
		expect(next[0].type).toBe('map')
		expect(next[0].route).toBe('/map')
		expect(next[0].config).toEqual({
			center: [52.1326, 5.2913],
			zoom: 7,
			layers: [],
			markers: {},
		})
	})

	it('confirmAdd for roadmap/search/wiki types seeds their pinned default configs', async () => {
		const cases = [
			{ type: 'roadmap', config: {} },
			{ type: 'search', config: { register: '', schema: '', facets: [] } },
			{ type: 'wiki', config: { register: '', schema: '' } },
		]
		for (const { type, config } of cases) {
			const wrapper = mountEditor([])
			wrapper.vm.startAdd()
			wrapper.vm.addingType = type
			wrapper.vm.confirmAdd()
			await wrapper.vm.$nextTick()
			const next = wrapper.emitted('update:pages')[0][0]
			expect(next[0].type).toBe(type)
			expect(next[0].config).toEqual(config)
		}
	})

	it('confirmAdd is a no-op when type is empty', () => {
		const wrapper = mountEditor([])
		wrapper.vm.startAdd()
		wrapper.vm.addingType = ''
		wrapper.vm.confirmAdd()
		expect(wrapper.emitted('update:pages')).toBeUndefined()
	})

	it('flags duplicate ids and surfaces the error paragraph', async () => {
		const wrapper = mountEditor([
			{ id: 'home', type: 'index', route: '/' },
			{ id: 'home', type: 'detail', route: '/foo' },
		])
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.duplicateIds).toContain('home')
		expect(wrapper.find('.page-list-editor__error').exists()).toBe(true)
		expect(wrapper.find('.page-list-editor__error').text()).toContain('home')
		expect(wrapper.findAll('.page-list-editor__row--error')).toHaveLength(2)
	})

	it('valid routes do NOT surface an error', () => {
		const wrapper = mountEditor([
			{ id: 'home', type: 'index', route: '/' },
			{ id: 'detail', type: 'detail', route: '/items/:id' },
			{ id: 'nested', type: 'detail', route: '/a/b/c-d_e' },
		])
		expect(wrapper.vm.invalidRoutes).toEqual([])
	})

	it('invalid routes surface the error paragraph', () => {
		const wrapper = mountEditor([
			{ id: 'broken', type: 'index', route: 'no-leading-slash' },
		])
		expect(wrapper.vm.invalidRoutes).toContain('no-leading-slash')
	})

	it('updateField clears the key when value is empty', async () => {
		const wrapper = mountEditor([{ id: 'home', route: '/', type: 'index' }])
		wrapper.vm.updateField(0, 'route', '')
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:pages')[0][0]
		expect(next[0]).not.toHaveProperty('route')
	})

	it('removePage emits update:pages minus the deleted row', async () => {
		const wrapper = mountEditor([
			{ id: 'a', type: 'index' },
			{ id: 'b', type: 'detail' },
		])
		wrapper.vm.removePage(0)
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:pages')[0][0]
		expect(next).toHaveLength(1)
		expect(next[0].id).toBe('b')
	})

	it('removePage of the selected row emits select(-1)', async () => {
		const wrapper = mountEditor([{ id: 'a', type: 'index' }], 0)
		wrapper.vm.removePage(0)
		await wrapper.vm.$nextTick()
		expect(wrapper.emitted('select')).toContainEqual([-1])
	})

	it('vuedraggable @input forwards re-ordered array', async () => {
		const wrapper = mountEditor([
			{ id: 'a', type: 'index' },
			{ id: 'b', type: 'detail' },
		])
		wrapper.vm.onReorder([
			{ id: 'b', type: 'detail' },
			{ id: 'a', type: 'index' },
		])
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:pages')[0][0]
		expect(next.map((p) => p.id)).toEqual(['b', 'a'])
	})

	it('row click emits select(index)', async () => {
		const wrapper = mountEditor([
			{ id: 'a', type: 'index' },
			{ id: 'b', type: 'detail' },
		])
		await wrapper.findAll('.page-list-editor__row').at(1).trigger('click')
		expect(wrapper.emitted('select')[0][0]).toBe(1)
	})

	// ---------------------------------------------------------------------
	// Keyboard parity (WCAG 2.2 AA 2.1.1 Keyboard).
	//
	// Every field inside a row carries `@click.stop`, so the row's own
	// `@click` never fires for a user who reaches the fields with Tab — they
	// were editing a page that had never been selected. `@focusin` closes
	// that: focus reaching any descendant selects the row, which is the same
	// outcome the mouse always had.
	//
	// Asserted on the EMITTED EVENT, not on the presence of the attribute:
	// an `aria-*`/`tabindex` assertion would pass over a handler that does
	// nothing.
	// ---------------------------------------------------------------------
	it('focusing a field inside a row emits select(index) — keyboard parity with click', async () => {
		const wrapper = mountEditor([
			{ id: 'a', type: 'index' },
			{ id: 'b', type: 'detail' },
		])
		const secondRow = wrapper.findAll('.page-list-editor__row').at(1)

		// The field's own click is stopped, so this is genuinely the only
		// path a keyboard user has.
		await secondRow.findAll('input').at(0).trigger('click')
		expect(wrapper.emitted('select')).toBeUndefined()

		await secondRow.findAll('input').at(0).trigger('focusin')
		expect(wrapper.emitted('select')[0][0]).toBe(1)
	})

	it('a row is a named group rather than a button, so its inputs stay exposed', () => {
		const wrapper = mountEditor([{ id: 'a', type: 'index' }])
		const row = wrapper.findAll('.page-list-editor__row').at(0)

		// role="button" would make the row's children presentational and hide
		// the inputs from assistive technology — the wrong fix for gate-32.
		expect(row.attributes('role')).toBe('group')
		expect(row.attributes('aria-label')).toBeTruthy()
	})

	it('cancelAdd hides the picker without emitting', async () => {
		const wrapper = mountEditor([])
		wrapper.vm.startAdd()
		wrapper.vm.cancelAdd()
		await wrapper.vm.$nextTick()
		expect(wrapper.find('.page-list-editor__add-row').exists()).toBe(false)
		expect(wrapper.emitted('update:pages')).toBeUndefined()
	})

	describe('adding a page with a title and a slug', () => {
		it('stores the typed title and slug, and routes the page on its slug', async () => {
			const wrapper = mountEditor([
				{ id: 'Dashboard', route: '/', type: 'dashboard', config: {} },
			])
			wrapper.vm.startAdd()
			await wrapper.vm.$nextTick()
			wrapper.vm.addingType = 'index'
			await wrapper.find('.page-list-editor__add-title').setValue('Concepts')
			await wrapper.find('.page-list-editor__add-id').setValue('Concept list')
			wrapper.vm.confirmAdd()
			const added = wrapper.emitted('update:pages')[0][0][1]
			expect(added).toMatchObject({
				id: 'concept-list',
				route: '/concept-list',
				title: 'Concepts',
			})
		})

		it('never stores a translation key as the title', () => {
			// Regression: a new page got `title: "index.title"`, which the
			// running app printed as its heading.
			const wrapper = mountEditor([])
			wrapper.vm.startAdd()
			wrapper.vm.addingType = 'form'
			wrapper.vm.confirmAdd()
			const added = wrapper.emitted('update:pages')[0][0][0]
			expect(added.title).toBe('Form')
		})

		it('does not put a second index page on "/"', () => {
			// Regression: every new index page got route "/", the Dashboard's.
			const wrapper = mountEditor([
				{ id: 'Dashboard', route: '/', type: 'dashboard', config: {} },
			])
			wrapper.vm.startAdd()
			wrapper.vm.addingType = 'index'
			wrapper.vm.confirmAdd()
			const added = wrapper.emitted('update:pages')[0][0][1]
			expect(added.route).toBe('/index')
		})

		it('keeps ids and routes unique', () => {
			const wrapper = mountEditor([
				{ id: 'form-page-2', route: '/form', type: 'form', config: {} },
			])
			wrapper.vm.startAdd()
			wrapper.vm.addingType = 'form'
			wrapper.vm.confirmAdd()
			const added = wrapper.emitted('update:pages')[0][0][1]
			expect(added.id).toBe('form-page-2-2')
			expect(added.route).toBe('/form-2')
		})

		it('warns when two pages share a route', () => {
			const wrapper = mountEditor([
				{ id: 'Dashboard', route: '/', type: 'dashboard' },
				{ id: 'list', route: '/', type: 'index' },
			])
			expect(wrapper.vm.duplicateRoutes).toEqual(['/'])
			expect(wrapper.text()).toContain('More than one page uses the route:')
			expect(wrapper.findAll('.page-list-editor__row--error').length).toBe(2)
		})

		it('edits the title of an existing page', async () => {
			const wrapper = mountEditor([
				{ id: 'list', route: '/list', type: 'index', title: 'index.title' },
			])
			await wrapper.find('.page-list-editor__title').setValue('Concepts')
			expect(wrapper.emitted('update:pages')[0][0][0].title).toBe('Concepts')
		})
	})
})

describe('PageListEditor — Grid choice (data-index-grid-and-saved-views T04)', () => {
	it('adds a custom page with the record-grid component and an empty grid config', () => {
		expect(gridPageShape()).toEqual({
			type: 'custom',
			component: 'record-grid',
			config: { register: '', schema: '', columns: [], editable: [] },
		})
		const wrapper = mountEditor([
			{ id: 'home', route: '/', type: 'index', config: {} },
		])
		wrapper.vm.startAdd()
		wrapper.vm.addingType = GRID_CHOICE
		wrapper.vm.addingTitle = 'Stock'
		wrapper.vm.confirmAdd()
		const pages = wrapper.emitted('update:pages').at(-1)[0]
		expect(pages[1]).toEqual({
			id: 'grid-page-2',
			route: '/grid',
			type: 'custom',
			title: 'Stock',
			component: 'record-grid',
			config: { register: '', schema: '', columns: [], editable: [] },
		})
		expect(wrapper.emitted('select').at(-1)).toEqual([1])
	})

	it('offers Grid in the type picker without adding it to the page types', async () => {
		expect(PAGE_TYPES).not.toContain('grid')
		const wrapper = mountEditor([])
		wrapper.vm.startAdd()
		await wrapper.vm.$nextTick()
		const values = wrapper
			.findAll('select.page-list-editor__select option')
			.map((o) => o.element.value)
		expect(values).toContain('grid')
	})
})
