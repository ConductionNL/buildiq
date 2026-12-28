/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for three mixins the page and schema editors share: the
 * entry list of the detail page builders, the relation pickers of the schema
 * editors, and the connected database write setting of the page editors.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

const {
	fetchConnectedDatabases,
	databaseWriteSetting,
	updateRegister,
	updateSchema,
} = vi.hoisted(() => ({
	fetchConnectedDatabases: vi.fn(),
	databaseWriteSetting: vi.fn(),
	updateRegister: vi.fn(),
	updateSchema: vi.fn(),
}))
vi.mock('../../src/composables/useConnectedDatabases.js', () => ({
	fetchConnectedDatabases,
	databaseWriteSetting,
}))

import { entryListMixin } from '../../src/mixins/entryList.js'
import { pageEditorDatabaseMixin } from '../../src/mixins/pageEditorDatabase.js'
import { relationPickerMixin } from '../../src/mixins/relationPicker.js'

beforeEach(() => {
	fetchConnectedDatabases.mockReset()
	databaseWriteSetting.mockReset()
	updateRegister.mockReset()
	updateSchema.mockReset()
})

describe('entryListMixin', () => {
	/**
	 * A builder made of the mixin, with spies where a builder would add its own parts.
	 *
	 * @param {object} props the props to mount with.
	 * @return {object} the wrapper.
	 */
	function mountList(props = {}) {
		const Builder = defineComponent({
			mixins: [entryListMixin],
			methods: { updateRegister, updateSchema },
			render: () => h('div'),
		})
		return mount(Builder, { props })
	}

	it('treats a bound value that is no array as an empty list', () => {
		expect(mountList({ modelValue: null }).vm.localEntries).toEqual([])
		expect(mountList().vm.localEntries).toEqual([])
		expect(
			mountList({ modelValue: [{ register: 'a' }] }).vm.localEntries,
		).toEqual([{ register: 'a' }])
	})

	it('loads the schemas of every entry register on mount, tolerating an entry without one', async () => {
		const fetchSchemas = vi.fn().mockResolvedValue([])
		const wrapper = mountList({
			modelValue: [
				{ register: 'a' },
				null,
				{ register: 'b' },
				{ register: 'a' },
			],
			picker: { fetchSchemas },
		})
		await flushPromises()
		expect(fetchSchemas.mock.calls.map((call) => call[0]).sort()).toEqual([
			'a',
			'b',
		])
		expect(Object.keys(wrapper.vm.schemasByRegister).sort()).toEqual(['a', 'b'])
	})

	it('replaces, appends and removes entries without touching the bound array', () => {
		const entries = [{ title: 'a' }, { title: 'b' }]
		const wrapper = mountList({ modelValue: entries })
		wrapper.vm.replace(1, { title: 'B' })
		wrapper.vm.appendEntry({ title: 'c' })
		wrapper.vm.removeEntry(0)
		const emitted = wrapper.emitted('update:modelValue')
		expect(emitted[0][0]).toEqual([{ title: 'a' }, { title: 'B' }])
		expect(emitted[1][0]).toEqual([
			{ title: 'a' },
			{ title: 'b' },
			{ title: 'c' },
		])
		expect(emitted[2][0]).toEqual([{ title: 'b' }])
		expect(entries).toEqual([{ title: 'a' }, { title: 'b' }])
	})

	it('writes a text key of an entry and deletes it when the value is empty', () => {
		const wrapper = mountList({ modelValue: [{ title: 'a', fkField: 'x' }] })
		wrapper.vm.updateField(0, 'title', 'New')
		wrapper.vm.updateField(0, 'fkField', '')
		const emitted = wrapper.emitted('update:modelValue')
		expect(emitted[0][0]).toEqual([{ fkField: 'x', title: 'New' }])
		expect(emitted[1][0]).toEqual([{ title: 'a' }])
	})

	it('routes a register pick and a schema pick to the builder own handlers', () => {
		const wrapper = mountList()
		wrapper.vm.onPick(2, { key: 'register', value: 'reg' })
		wrapper.vm.onPick(3, { key: 'schema', value: 'permit' })
		expect(updateRegister).toHaveBeenCalledWith(2, 'reg')
		expect(updateSchema).toHaveBeenCalledWith(3, 'permit')
		expect(updateRegister).toHaveBeenCalledTimes(1)
	})
})

describe('relationPickerMixin', () => {
	/**
	 * A schema editor made of the mixin.
	 *
	 * @param {string[]} schemaSlugs the targetable slugs.
	 * @return {object} the wrapper.
	 */
	function mountPicker(schemaSlugs) {
		const Editor = defineComponent({
			mixins: [relationPickerMixin],
			render: () => h('div'),
		})
		return mount(Editor, {
			props: schemaSlugs === undefined ? {} : { schemaSlugs },
			global: { mocks: { t: (_app, key) => key } },
		})
	}

	it('offers every targetable schema slug as an option, and none by default', () => {
		expect(mountPicker(['permit', 'case']).vm.schemaOptions).toEqual([
			{ value: 'permit', label: 'permit' },
			{ value: 'case', label: 'case' },
		])
		expect(mountPicker().vm.schemaOptions).toEqual([])
	})

	it('offers one and many as translated cardinalities', () => {
		expect(mountPicker().vm.cardinalityOptions).toEqual([
			{ value: 'one', label: 'One' },
			{ value: 'many', label: 'Many' },
		])
	})

	it('selects the option of a stored value, with null for an unknown schema and "one" for an unknown cardinality', () => {
		const vm = mountPicker(['permit']).vm
		expect(vm.schemaOption('permit')).toEqual({
			value: 'permit',
			label: 'permit',
		})
		expect(vm.schemaOption('nope')).toBeNull()
		expect(vm.cardinalityOption('many').value).toBe('many')
		expect(vm.cardinalityOption('weird').value).toBe('one')
		expect(vm.cardinalityOption(undefined).value).toBe('one')
	})
})

describe('pageEditorDatabaseMixin', () => {
	/**
	 * A page editor made of the mixin.
	 *
	 * @param {object} config the page config.
	 * @return {object} the wrapper.
	 */
	function mountEditor(config) {
		const Editor = defineComponent({
			mixins: [pageEditorDatabaseMixin],
			props: { config: { type: Object, default: () => ({}) } },
			emits: ['update:config'],
			computed: {
				writeActionKeys: () => ['showAdd', 'showEdit'],
			},
			render: () => h('div'),
		})
		return mount(Editor, { props: { config } })
	}

	it('reads the connected databases when the editor opens', async () => {
		fetchConnectedDatabases.mockResolvedValue([
			{ register: 'ext-db' },
			{ register: 'other' },
		])
		databaseWriteSetting.mockReturnValue({ database: false, writable: true })
		const wrapper = mountEditor({ register: 'plain' })
		await flushPromises()
		expect(fetchConnectedDatabases).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.databaseRegisters).toEqual(['ext-db', 'other'])
		expect(databaseWriteSetting).toHaveBeenCalledWith(
			[{ register: 'ext-db' }, { register: 'other' }],
			'plain',
		)
	})

	it('is read-only only for a connected database that takes no writes', async () => {
		fetchConnectedDatabases.mockResolvedValue([])
		databaseWriteSetting.mockReturnValue({ database: true, writable: true })
		expect(mountEditor({ register: 'ext-db' }).vm.databaseReadOnly).toBe(false)
		databaseWriteSetting.mockReturnValue({ database: false, writable: false })
		expect(mountEditor({ register: 'plain' }).vm.databaseReadOnly).toBe(false)
		databaseWriteSetting.mockReturnValue({ database: true, writable: false })
		expect(mountEditor({ register: 'ext-db' }).vm.databaseReadOnly).toBe(true)
	})

	it('switches off the write actions that are still on when the page binds a read-only database', async () => {
		fetchConnectedDatabases.mockResolvedValue([{ register: 'ext-db' }])
		// A database is known only once the read has finished, as in the app.
		databaseWriteSetting.mockImplementation((databases) =>
			databases.length > 0
				? { database: true, writable: false }
				: { database: false, writable: true },
		)
		const wrapper = mountEditor({
			register: 'ext-db',
			showEdit: false,
			title: 'T',
		})
		await flushPromises()
		await wrapper.vm.$nextTick()
		const emitted = wrapper.emitted('update:config')
		expect(emitted).toHaveLength(1)
		expect(emitted[0][0]).toEqual({
			register: 'ext-db',
			showEdit: false,
			title: 'T',
			showAdd: false,
		})
	})

	it('emits nothing when every write action is already off', async () => {
		fetchConnectedDatabases.mockResolvedValue([{ register: 'ext-db' }])
		databaseWriteSetting.mockImplementation((databases) =>
			databases.length > 0
				? { database: true, writable: false }
				: { database: false, writable: true },
		)
		const wrapper = mountEditor({
			register: 'ext-db',
			showAdd: false,
			showEdit: false,
		})
		await flushPromises()
		await wrapper.vm.$nextTick()
		expect(wrapper.emitted('update:config')).toBeUndefined()
	})

	it('shows a write action by leaving its key out and hides it by storing false', async () => {
		fetchConnectedDatabases.mockResolvedValue([])
		databaseWriteSetting.mockReturnValue({ database: false, writable: true })
		const wrapper = mountEditor({
			register: 'plain',
			showAdd: false,
			title: 'T',
		})
		await flushPromises()
		wrapper.vm.setWriteAction('showAdd', true)
		wrapper.vm.setWriteAction('showEdit', false)
		const emitted = wrapper.emitted('update:config')
		expect(emitted[0][0]).toEqual({ register: 'plain', title: 'T' })
		expect(emitted[1][0]).toEqual({
			register: 'plain',
			showAdd: false,
			title: 'T',
			showEdit: false,
		})
	})
})
