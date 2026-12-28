/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for the mixins every page-type sub-editor is built from
 * (pageEditorBase) and the one the attachment dialogs share.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { attachmentDialogMixin } from '../../src/mixins/attachmentDialog.js'
import {
	pageEditorBaseMixin,
	pageEditorPickerMixin,
	pageEditorSchemaBoundMixin,
} from '../../src/mixins/pageEditorBase.js'

describe('pageEditorBaseMixin', () => {
	const mountEditor = (config) =>
		mount(
			defineComponent({
				mixins: [pageEditorBaseMixin],
				render: () => h('div'),
			}),
			{ props: { config } },
		)

	it('defaults to an empty config, no parent route and no app slug', () => {
		const wrapper = mountEditor(undefined)
		expect(wrapper.vm.config).toEqual({})
		expect(wrapper.vm.parentRoute).toBe('')
		expect(wrapper.vm.appSlug).toBe('')
	})

	it('writes one key and keeps every other key, without touching the bound config', () => {
		const config = { title: 'T', unknown: { a: 1 } }
		const wrapper = mountEditor(config)
		wrapper.vm.update('submitLabel', 'Send')
		expect(wrapper.emitted('update:config')[0][0]).toEqual({
			title: 'T',
			unknown: { a: 1 },
			submitLabel: 'Send',
		})
		expect(config).toEqual({ title: 'T', unknown: { a: 1 } })
	})

	it('deletes the key for an empty string, null or empty list, but keeps false, zero and a filled list', () => {
		const wrapper = mountEditor({ a: 1, b: 2, c: 3, d: 4, e: 5, f: 6 })
		wrapper.vm.update('a', '')
		wrapper.vm.update('b', null)
		wrapper.vm.update('c', [])
		wrapper.vm.update('d', false)
		wrapper.vm.update('e', 0)
		wrapper.vm.update('f', ['x'])
		const emitted = wrapper.emitted('update:config').map(([next]) => next)
		expect('a' in emitted[0]).toBe(false)
		expect('b' in emitted[1]).toBe(false)
		expect('c' in emitted[2]).toBe(false)
		expect(emitted[3].d).toBe(false)
		expect(emitted[4].e).toBe(0)
		expect(emitted[5].f).toEqual(['x'])
	})
})

describe('pageEditorSchemaBoundMixin', () => {
	/**
	 * A schema-bound editor over a recording picker.
	 *
	 * @param {object} config the page config.
	 * @param {object} picker the picker to load through.
	 * @return {object} the wrapper.
	 */
	function mountBound(config, picker) {
		const Editor = defineComponent({
			mixins: [pageEditorBaseMixin, pageEditorSchemaBoundMixin],
			props: { picker: { type: Object, default: () => picker } },
			render: () => h('div'),
		})
		return mount(Editor, { props: { config, picker } })
	}

	const makePicker = () => ({
		fetchRegisters: vi.fn().mockResolvedValue([{ slug: 'permits' }]),
		fetchSchemas: vi.fn().mockResolvedValue([{ slug: 'permit' }]),
		fetchSchemaProperties: vi.fn().mockResolvedValue({ title: {} }),
	})

	it('loads the registers once on mount and exposes the register props with defaults', async () => {
		const picker = makePicker()
		const wrapper = mountBound({}, picker)
		await flushPromises()
		expect(picker.fetchRegisters).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.registers).toEqual([{ slug: 'permits' }])
		expect(wrapper.vm.appRegister).toBe('')
		expect(wrapper.vm.dataRegisters).toEqual([])
	})

	it('loads the schemas and their properties of an already bound page on mount', async () => {
		const picker = makePicker()
		const wrapper = mountBound({ register: 'permits', schema: 'permit' }, picker)
		await flushPromises()
		expect(picker.fetchSchemas).toHaveBeenCalledWith('permits')
		expect(picker.fetchSchemaProperties).toHaveBeenCalledWith(
			'permits',
			'permit',
		)
		expect(wrapper.vm.schemas).toEqual([{ slug: 'permit' }])
		expect(wrapper.vm.schemaProperties).toEqual({ title: {} })
	})

	it('loads no properties for a schema without a register, and empties both lists when unbound', async () => {
		const picker = makePicker()
		const wrapper = mountBound({ schema: 'permit' }, picker)
		await flushPromises()
		expect(picker.fetchSchemaProperties).not.toHaveBeenCalled()
		expect(wrapper.vm.schemaProperties).toEqual({})
		expect(wrapper.vm.schemas).toEqual([])
	})

	it('reloads the schemas when the register changes and empties them when it is cleared', async () => {
		const picker = makePicker()
		const wrapper = mountBound({ register: 'permits' }, picker)
		await flushPromises()
		await wrapper.setProps({ config: { register: 'cases' } })
		await flushPromises()
		expect(picker.fetchSchemas).toHaveBeenLastCalledWith('cases')
		await wrapper.setProps({ config: {} })
		await flushPromises()
		expect(wrapper.vm.schemas).toEqual([])
	})

	it('clears the schema properties when the schema is cleared', async () => {
		const picker = makePicker()
		const wrapper = mountBound({ register: 'permits', schema: 'permit' }, picker)
		await flushPromises()
		expect(wrapper.vm.schemaProperties).toEqual({ title: {} })
		await wrapper.setProps({ config: { register: 'permits' } })
		await flushPromises()
		expect(wrapper.vm.schemaProperties).toEqual({})
	})

	it('fetches through the picker on request', async () => {
		const picker = makePicker()
		const wrapper = mount(
			defineComponent({
				mixins: [pageEditorPickerMixin],
				props: { picker: { type: Object, default: () => picker } },
				render: () => h('div'),
			}),
			{ props: { picker } },
		)
		await flushPromises()
		await wrapper.vm.fetchSchemas('cases')
		await wrapper.vm.fetchSchemaProperties('cases', 'case')
		expect(picker.fetchSchemas).toHaveBeenCalledWith('cases')
		expect(picker.fetchSchemaProperties).toHaveBeenCalledWith('cases', 'case')
	})
})

describe('attachmentDialogMixin', () => {
	const mountDialog = (props = {}, schemaOption = { slug: 'permit' }) =>
		mount(
			defineComponent({
				mixins: [attachmentDialogMixin],
				emits: ['update:open'],
				computed: { schemaOption: () => schemaOption },
				render: () => h('div'),
			}),
			{ props },
		)

	it('starts closed, with no schemas and no attachment, so it is adding', () => {
		const wrapper = mountDialog()
		expect(wrapper.vm.open).toBe(false)
		expect(wrapper.vm.schemas).toEqual([])
		expect(wrapper.vm.attachment).toBeNull()
		expect(wrapper.vm.editing).toBe(false)
	})

	it('is editing once an attachment is given', () => {
		expect(mountDialog({ attachment: { id: 'doc-1' } }).vm.editing).toBe(true)
	})

	it('keeps the id of the attachment being edited', () => {
		expect(mountDialog({ attachment: { id: 'doc-1' } }).vm.entryId('doc')).toBe(
			'doc-1',
		)
	})

	it('gives a new entry a prefix, schema and time id', () => {
		const now = vi.spyOn(Date, 'now').mockReturnValue(1234)
		try {
			expect(mountDialog().vm.entryId('doc')).toBe('doc-permit-1234')
			expect(
				mountDialog({ attachment: { title: 'no id' } }).vm.entryId('wf'),
			).toBe('wf-permit-1234')
		} finally {
			now.mockRestore()
		}
	})

	it('asks to close with update:open false', () => {
		const wrapper = mountDialog({ open: true })
		wrapper.vm.onClose()
		expect(wrapper.emitted('update:open')).toEqual([[false]])
	})
})
