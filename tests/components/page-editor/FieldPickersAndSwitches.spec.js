/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest spec for the small controls the page editors are built from:
 * FieldSelect, RegisterSchemaPicker and WriteActionSwitches.
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FieldSelect from '../../../src/components/page-editor/fields/FieldSelect.vue'
import RegisterSchemaPicker from '../../../src/components/page-editor/fields/RegisterSchemaPicker.vue'
import WriteActionSwitches from '../../../src/components/page-editor/fields/WriteActionSwitches.vue'

describe('FieldSelect', () => {
	const mountSelect = (props = {}) =>
		mount(FieldSelect, { props: { label: 'Link field', ...props } })

	it('shows its label, an empty option with the given text and one option per field', () => {
		const wrapper = mountSelect({
			fields: ['title', 'status'],
			emptyText: 'None',
		})
		expect(wrapper.text()).toContain('Link field')
		const options = wrapper.findAll('option')
		expect(options.map((o) => o.text())).toEqual(['None', 'title', 'status'])
		expect(options.map((o) => o.element.value)).toEqual(['', 'title', 'status'])
	})

	it('selects the picked field, and the empty option for none', () => {
		expect(
			mountSelect({ fields: ['title'], value: 'title' }).find('select').element
				.value,
		).toBe('title')
		expect(mountSelect({ fields: ['title'] }).find('select').element.value).toBe(
			'',
		)
	})

	it('emits the picked field, and an empty string when the empty option is picked', async () => {
		const wrapper = mountSelect({ fields: ['title', 'status'], value: 'title' })
		await wrapper.find('select').setValue('status')
		await wrapper.find('select').setValue('')
		expect(wrapper.emitted('change')).toEqual([['status'], ['']])
	})

	it('can be disabled and marked invalid for assistive technology', () => {
		const plain = mountSelect().find('select')
		expect(plain.attributes('disabled')).toBeUndefined()
		expect(plain.attributes('aria-invalid')).toBeUndefined()
		const flagged = mountSelect({ disabled: true, invalid: true }).find('select')
		expect(flagged.attributes('disabled')).toBeDefined()
		expect(flagged.attributes('aria-invalid')).toBe('true')
	})
})

describe('RegisterSchemaPicker', () => {
	const registers = [{ slug: 'permits', title: 'Permits' }, { slug: 'cases' }]
	const schemas = [{ slug: 'permit', title: 'Permit' }, { slug: 'note' }]
	const mountPicker = (props = {}) =>
		mount(RegisterSchemaPicker, { props: { registers, schemas, ...props } })

	it('lists the registers and schemas by title, falling back to the slug', () => {
		const [register, schema] = mountPicker({
			entry: { register: 'permits' },
		}).findAll('select')
		expect(register.findAll('option').map((o) => o.text())).toEqual([
			'Select a register',
			'Permits',
			'cases',
		])
		expect(schema.findAll('option').map((o) => o.text())).toEqual([
			'Select a schema',
			'Permit',
			'note',
		])
	})

	it('waits for a register before the schema can be picked', () => {
		const empty = mountPicker().findAll('select')
		expect(empty[1].attributes('disabled')).toBeDefined()
		const bound = mountPicker({ entry: { register: 'permits' } }).findAll(
			'select',
		)
		expect(bound[1].attributes('disabled')).toBeUndefined()
	})

	it('marks each select invalid while its value is empty', () => {
		const empty = mountPicker().findAll('select')
		expect(empty.map((s) => s.attributes('aria-invalid'))).toEqual([
			'true',
			'true',
		])
		const registerOnly = mountPicker({ entry: { register: 'permits' } }).findAll(
			'select',
		)
		expect(registerOnly.map((s) => s.attributes('aria-invalid'))).toEqual([
			'false',
			'true',
		])
		const both = mountPicker({
			entry: { register: 'permits', schema: 'permit' },
		}).findAll('select')
		expect(both.map((s) => s.attributes('aria-invalid'))).toEqual([
			'false',
			'false',
		])
	})

	it('shows the entry register and schema as selected', () => {
		const [register, schema] = mountPicker({
			entry: { register: 'permits', schema: 'permit' },
		}).findAll('select')
		expect(register.element.value).toBe('permits')
		expect(schema.element.value).toBe('permit')
	})

	it('emits a pick naming which select changed, and leaves the clearing to the builder', async () => {
		const wrapper = mountPicker({ entry: { register: 'permits' } })
		const [register, schema] = wrapper.findAll('select')
		await register.setValue('cases')
		await schema.setValue('note')
		expect(wrapper.emitted('pick')).toEqual([
			[{ key: 'register', value: 'cases' }],
			[{ key: 'schema', value: 'note' }],
		])
	})
})

describe('WriteActionSwitches', () => {
	const actions = [
		{ key: 'showAdd', label: 'Add' },
		{ key: 'showEdit', label: 'Edit' },
		{ key: 'showDelete', label: 'Delete' },
	]
	const mountSwitches = (props = {}) =>
		mount(WriteActionSwitches, { props: { actions, ...props } })
	const box = (wrapper, key) => wrapper.find(`[data-test="write-action-${key}"]`)

	it('shows every action as on unless its key is stored as false', () => {
		const wrapper = mountSwitches({
			config: { showEdit: false, showDelete: true },
		})
		expect(box(wrapper, 'showAdd').element.checked).toBe(true)
		expect(box(wrapper, 'showEdit').element.checked).toBe(false)
		expect(box(wrapper, 'showDelete').element.checked).toBe(true)
		expect(wrapper.text()).toContain('Add')
		expect(wrapper.text()).toContain('Delete')
	})

	it('emits the config key and whether the action now shows', async () => {
		const wrapper = mountSwitches({ config: { showEdit: false } })
		await box(wrapper, 'showAdd').setValue(false)
		await box(wrapper, 'showEdit').setValue(true)
		expect(wrapper.emitted('set')).toEqual([
			['showAdd', false],
			['showEdit', true],
		])
	})

	it('locks every switch and explains why while the bound database is read only', () => {
		const locked = mountSwitches({ readOnly: true })
		actions.forEach(({ key }) =>
			expect(box(locked, key).attributes('disabled')).toBeDefined(),
		)
		expect(
			locked.find('[data-test="write-actions-read-only"]').text(),
		).toContain('read only')
	})

	it('leaves the switches open and shows no note for a writable page', () => {
		const open = mountSwitches()
		actions.forEach(({ key }) =>
			expect(box(open, key).attributes('disabled')).toBeUndefined(),
		)
		expect(open.find('[data-test="write-actions-read-only"]').exists()).toBe(
			false,
		)
	})
})
