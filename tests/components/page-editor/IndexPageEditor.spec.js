/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for IndexPageEditor (REQ-OBPD-004).
 *
 * Covers:
 *  - Register picker calls useRegisterPicker.fetchRegisters on mount.
 *  - Schema picker is disabled until a register is selected.
 *  - Picking a register clears the previously-selected schema.
 *  - ColumnBuilder add/remove/reorder forwards via update:config.
 *  - ActionBuilder add forwards via update:config.
 *  - Sidebar toggle adds/removes the `sidebar` config key.
 *
 * The `useRegisterPicker` composable is mocked at the module boundary so
 * the spec doesn't hit fetch().
 *
 * @spec openspec/specs/page-designer-ui/spec.md#scenario-edit-a-config-field
 * @spec openspec/specs/page-designer-ui/spec.md#populate-register-schema-pickers
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const fetchRegisters = vi.fn(async () => [
	{ slug: 'openbuild-hello-world', title: 'Hello World' },
	{ slug: 'buildiq', title: 'Buildiq apps' },
])
const fetchSchemas = vi.fn(async () => [
	{ slug: 'page', title: 'Page' },
	{ slug: 'application', title: 'Application' },
])
const fetchSchemaProperties = vi.fn(async () => ({
	title: { type: 'string' },
	route: { type: 'string' },
}))
// Spies on the composable factory call itself — asserts the `dataRegisters`
// prop is forwarded into useRegisterPicker's opts (data-registers-runtime
// task 2.4), separate from the returned fetch-fn spies above.
const useRegisterPickerSpy = vi.fn()

vi.mock('../../../src/composables/useRegisterPicker.js', () => ({
	useRegisterPicker: (opts) => {
		useRegisterPickerSpy(opts)
		return {
			fetchRegisters,
			fetchSchemas,
			fetchSchemaProperties,
			resolveAppRegister: () => 'openbuild-hello-world',
		}
	},
}))

// Stub the field builders — they have their own specs; here we only
// verify that update:config propagates through them.
// `vi.mock` factories are hoisted above the imports, so `h` is pulled in with
// a lazy dynamic import inside each (async) factory. Vue 3 does not pass `h`
// into render(), and vnode classes use `class`, not Vue 2's `staticClass`.
vi.mock('../../../src/components/page-editor/fields/ColumnBuilder.vue', async () => {
	const { h } = await import('vue')
	return {
		default: {
			name: 'ColumnBuilder',
			props: ['modelValue', 'schemaProperties'],
			render() {
				return h('div', { class: 'column-builder-stub' })
			},
		},
	}
})
vi.mock('../../../src/components/page-editor/fields/ActionBuilder.vue', async () => {
	const { h } = await import('vue')
	return {
		default: {
			name: 'ActionBuilder',
			props: ['modelValue'],
			render() {
				return h('div', { class: 'action-builder-stub' })
			},
		},
	}
})
vi.mock(
	'../../../src/components/page-editor/fields/SidebarSectionBuilder.vue',
	async () => {
		const { h } = await import('vue')
		return {
			default: {
				name: 'SidebarSectionBuilder',
				props: ['modelValue'],
				render() {
					return h('div', { class: 'sidebar-section-builder-stub' })
				},
			},
		}
	},
)

const IndexPageEditor = (
	await import('../../../src/components/page-editor/IndexPageEditor.vue')
).default

function mountEditor(config = {}, appSlug = 'hello-world', dataRegisters) {
	const propsData = { config, appSlug }
	if (dataRegisters !== undefined) {
		propsData.dataRegisters = dataRegisters
	}
	return mount(IndexPageEditor, { propsData })
}

describe('IndexPageEditor', () => {
	beforeEach(() => {
		fetchRegisters.mockClear()
		fetchSchemas.mockClear()
		fetchSchemaProperties.mockClear()
		useRegisterPickerSpy.mockClear()
	})

	it('renders the editor title', () => {
		const wrapper = mountEditor()
		expect(wrapper.text()).toContain('Index page')
	})

	it('calls fetchRegisters on mount', async () => {
		mountEditor()
		await new Promise((r) => setTimeout(r, 0))
		expect(fetchRegisters).toHaveBeenCalled()
	})

	it('renders register options after fetch resolves', async () => {
		const wrapper = mountEditor()
		await new Promise((r) => setTimeout(r, 0))
		await wrapper.vm.$nextTick()
		// VTU v2 returns a plain array from findAll() — the v1 `.wrappers`
		// property no longer exists.
		const slugs = wrapper.findAll('option').map((w) => w.element.value)
		expect(slugs).toContain('openbuild-hello-world')
		expect(slugs).toContain('buildiq')
	})

	it('schema picker is disabled until a register is selected', () => {
		const wrapper = mountEditor({})
		const selects = wrapper.findAll('select')
		// First select = register, second = schema. Schema should be disabled.
		expect(selects.at(1).element.disabled).toBe(true)
	})

	it('schema picker is enabled when a register is set', async () => {
		const wrapper = mountEditor({ register: 'openbuild-hello-world' })
		await wrapper.vm.$nextTick()
		const selects = wrapper.findAll('select')
		expect(selects.at(1).element.disabled).toBe(false)
	})

	it('picking a register clears the previously-set schema', async () => {
		const wrapper = mountEditor({
			register: 'openbuild-hello-world',
			schema: 'page',
		})
		wrapper.vm.update('register', 'buildiq')
		await wrapper.vm.$nextTick()
		const emitted = wrapper.emitted('update:config')
		expect(emitted).toBeTruthy()
		const next = emitted[0][0]
		expect(next.register).toBe('buildiq')
		expect(next).not.toHaveProperty('schema')
	})

	it('column add via ColumnBuilder forwards through update:config', async () => {
		const wrapper = mountEditor({ register: 'r', schema: 's', columns: [] })
		const cb = wrapper.findComponent({ name: 'ColumnBuilder' })
		cb.vm.$emit('update:modelValue', [{ key: 'title' }, { key: 'route' }])
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:config')[0][0]
		expect(next.columns).toHaveLength(2)
		expect(next.columns[0].key).toBe('title')
	})

	it('clearing columns to [] deletes the key from config', async () => {
		const wrapper = mountEditor({
			register: 'r',
			schema: 's',
			columns: [{ key: 'foo' }],
		})
		const cb = wrapper.findComponent({ name: 'ColumnBuilder' })
		cb.vm.$emit('update:modelValue', [])
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:config')[0][0]
		expect(next).not.toHaveProperty('columns')
	})

	it('action add via ActionBuilder forwards through update:config', async () => {
		const wrapper = mountEditor({ register: 'r', schema: 's', actions: [] })
		const ab = wrapper.findComponent({ name: 'ActionBuilder' })
		ab.vm.$emit('update:modelValue', [{ id: 'edit', label: 'Edit' }])
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:config')[0][0]
		expect(next.actions).toHaveLength(1)
		expect(next.actions[0].id).toBe('edit')
	})

	it('sidebar toggle adds the `sidebar` key with enabled:true', async () => {
		const wrapper = mountEditor({ register: 'r', schema: 's' })
		wrapper.vm.onSidebarToggle(true)
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:config')[0][0]
		expect(next.sidebar).toEqual({ enabled: true })
	})

	it('sidebar untoggle deletes the `sidebar` key', async () => {
		const wrapper = mountEditor({
			register: 'r',
			schema: 's',
			sidebar: { enabled: true, columnGroups: [] },
		})
		wrapper.vm.onSidebarToggle(false)
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:config')[0][0]
		expect(next).not.toHaveProperty('sidebar')
	})

	// pages-qr-and-barcodes REQ-BQQR-001: the Scan section writes config.scan.
	it('scan toggle writes config.scan opening the match, and untoggle deletes it', async () => {
		const wrapper = mountEditor({ register: 'r', schema: 's' })
		await wrapper
			.find('[data-testid="index-page-scan"] input[type="checkbox"]')
			.setValue(true)
		expect(wrapper.emitted('update:config')[0][0].scan).toEqual({
			enabled: true,
			field: '',
			onMatch: 'open',
		})

		const on = mountEditor({
			register: 'r',
			schema: 's',
			scan: { enabled: true, field: 'serienummer', onMatch: 'filter' },
		})
		await on
			.find('[data-testid="index-page-scan"] input[type="checkbox"]')
			.setValue(false)
		expect(on.emitted('update:config')[0][0]).not.toHaveProperty('scan')
	})

	it("scan offers the schema's fields and writes the chosen field and match action", async () => {
		const wrapper = mountEditor({
			register: 'r',
			schema: 's',
			scan: { enabled: true, field: '', onMatch: 'open' },
		})
		await flushPromises()
		// The schema's properties come from the mocked picker: title and route.
		const options = wrapper
			.findAll('[data-testid="index-page-scan-field"] option')
			.map((o) => o.attributes('value'))
		expect(options).toEqual(['', 'route', 'title'])

		await wrapper.find('[data-testid="index-page-scan-field"]').setValue('route')
		expect(wrapper.emitted('update:config')[0][0].scan).toEqual({
			enabled: true,
			field: 'route',
			onMatch: 'open',
		})
		await wrapper
			.find('[data-testid="index-page-scan-match"]')
			.setValue('filter')
		expect(wrapper.emitted('update:config')[1][0].scan).toEqual({
			enabled: true,
			field: '',
			onMatch: 'filter',
		})
	})

	it('scan keeps a chosen field listed before the schema loads, and hides its pickers when off', () => {
		const on = mountEditor({
			register: 'r',
			schema: 's',
			scan: { enabled: true, field: 'serienummer', onMatch: 'open' },
		})
		expect(on.vm.scanFieldOptions).toContain('serienummer')
		const off = mountEditor({ register: 'r', schema: 's' })
		expect(off.find('[data-testid="index-page-scan-field"]').exists()).toBe(
			false,
		)
	})

	it('updates `cardComponent` via the optional input', async () => {
		const wrapper = mountEditor({ register: 'r' })
		wrapper.vm.update('cardComponent', 'BuildiqDefaultCard')
		await wrapper.vm.$nextTick()
		const next = wrapper.emitted('update:config')[0][0]
		expect(next.cardComponent).toBe('BuildiqDefaultCard')
	})

	// data-registers-runtime task 2.4/2.1: dataRegisters prop pass-through.
	it('forwards the dataRegisters prop into useRegisterPicker', () => {
		const dataRegisters = [
			{ register: 'spectr', label: 'Spectr market intelligence data' },
		]
		mountEditor({}, 'hello-world', dataRegisters)
		expect(useRegisterPickerSpy).toHaveBeenCalledWith({
			appSlug: 'hello-world',
			appRegister: expect.any(Function),
			dataRegisters,
		})
	})

	it('defaults dataRegisters to [] when the prop is not passed', () => {
		mountEditor({}, 'hello-world')
		expect(useRegisterPickerSpy).toHaveBeenCalledWith({
			appSlug: 'hello-world',
			appRegister: expect.any(Function),
			dataRegisters: [],
		})
	})

	it('fills the column picker from the loaded schema list at once on a schema switch', async () => {
		// Regression: every schema switch refetched the register's schemas,
		// so the column picker lagged 2 to 4 seconds behind the selection.
		fetchSchemas.mockResolvedValueOnce([
			{ slug: 'term', properties: { name: { type: 'string' } } },
			{ slug: 'concept', properties: { notation: { type: 'string' } } },
		])
		const wrapper = mountEditor({ register: 'vocab', schema: 'term' })
		await flushPromises()
		fetchSchemaProperties.mockClear()
		await wrapper.setProps({ config: { register: 'vocab', schema: 'concept' } })
		expect(fetchSchemaProperties).not.toHaveBeenCalled()
		expect(wrapper.vm.schemaProperties).toEqual({ notation: { type: 'string' } })
	})

	it('drops a late answer for a schema that is no longer selected', async () => {
		let answerTerm
		fetchSchemaProperties.mockImplementationOnce(
			() =>
				new Promise((resolve) => {
					answerTerm = resolve
				}),
		)
		const wrapper = mountEditor({ register: 'vocab', schema: 'term' })
		await wrapper.setProps({ config: { register: 'vocab', schema: 'concept' } })
		await flushPromises()
		const current = wrapper.vm.schemaProperties
		answerTerm({ name: { type: 'string' } })
		await flushPromises()
		expect(wrapper.vm.schemaProperties).toBe(current)
	})

	it('hands the picker the app register it was given', async () => {
		const wrapper = mount(IndexPageEditor, {
			propsData: { config: {}, appSlug: 'hello-world' },
		})
		const getter = useRegisterPickerSpy.mock.calls.at(-1)[0].appRegister
		expect(getter()).toBe('')
		await wrapper.setProps({ appRegister: 'openbuild-hello-world-development' })
		expect(getter()).toBe('openbuild-hello-world-development')
	})

	it('the drag order switch emits manualOrder for the page, not a config key (REQ-PEC-009)', async () => {
		const wrapper = mount(IndexPageEditor, {
			propsData: {
				config: { columns: ['title'] },
				appSlug: 'hello-world',
				manualOrder: false,
			},
		})
		const toggle = wrapper.find('input[data-manual-order]')
		expect(toggle.element.checked).toBe(false)
		await toggle.setValue(true)
		expect(wrapper.emitted('update:manualOrder').at(-1)).toEqual([true])
		expect(wrapper.emitted('update:config')).toBeUndefined()

		await wrapper.setProps({ manualOrder: true })
		expect(toggle.element.checked).toBe(true)
		await toggle.setValue(false)
		expect(wrapper.emitted('update:manualOrder').at(-1)).toEqual([false])
	})

	it('a view change from the Views section reaches update:config (REQ-PEC-008)', async () => {
		const wrapper = mountEditor({ columns: ['title'] })
		await wrapper.find('input[data-mode="calendar"]').setValue(true)
		expect(wrapper.emitted('update:config').at(-1)[0]).toEqual({
			columns: ['title'],
			viewModes: ['table', 'calendar'],
		})
	})
})
