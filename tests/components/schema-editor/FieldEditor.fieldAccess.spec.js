/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Who may see and change a field: the field editor shows CnPropertyAccessEditor
 * per field and saves the property's `authorization` block, carrying it
 * through untouched when the author does not edit it.
 *
 * @spec openspec/specs/field-access/spec.md
 * @spec openspec/specs/field-access/spec.md#scenario-a-conditional-rule-survives-a-save
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FieldAccessSection, {
	groupOptionsOf,
} from '../../../src/components/schema-editor/FieldAccessSection.vue'
import FieldEditor, {
	fieldsToSchema,
	schemaToFields,
} from '../../../src/components/schema-editor/FieldEditor.vue'

const accessStub = {
	name: 'CnPropertyAccessEditor',
	props: ['modelValue', 'groups', 'required', 'schemaAuthorization', 'disabled'],
	emits: ['update:modelValue'],
	template: '<div class="access-stub" />',
}

const stubs = {
	NcButton: {
		name: 'NcButton',
		template: '<button><slot name="icon" /><slot /></button>',
	},
	NcTextField: {
		name: 'NcTextField',
		props: ['modelValue', 'label'],
		template: '<input />',
	},
	NcSelect: {
		name: 'NcSelect',
		props: ['inputLabel', 'modelValue', 'options'],
		template: '<div />',
	},
	NcCheckboxRadioSwitch: {
		name: 'NcCheckboxRadioSwitch',
		template: '<label><slot /></label>',
	},
	DeleteFieldDialog: { name: 'DeleteFieldDialog', template: '<div />' },
	CnPropertyAccessEditor: accessStub,
}

const mocks = { t: (_app, key) => key }

const SALARY = {
	read: ['hr', 'payroll', { group: 'team', match: { region: 'north' } }],
	update: ['payroll'],
}

describe('field access: load and save', () => {
	it('round-trips a property authorization block, conditional rules included', () => {
		const schema = {
			properties: { salary: { type: 'number', authorization: SALARY } },
		}
		const fields = schemaToFields(schema)
		expect(fields[0].authorization).toEqual(SALARY)

		// The author changes another setting of the field and saves.
		fields[0] = { ...fields[0], description: 'Gross monthly salary' }
		const { properties } = fieldsToSchema(fields)
		expect(properties.salary.authorization).toEqual(SALARY)
		expect(properties.salary.description).toBe('Gross monthly salary')
	})

	it('does not share the loaded block with the row', () => {
		const prop = { type: 'number', authorization: { read: ['hr'] } }
		const fields = schemaToFields({ properties: { salary: prop } })
		fields[0].authorization.read.push('payroll')
		expect(prop.authorization.read).toEqual(['hr'])
	})

	it('writes the block the author set', () => {
		const fields = schemaToFields({ properties: { salary: { type: 'number' } } })
		expect(Object.hasOwn(fields[0], 'authorization')).toBe(false)
		fields[0] = {
			...fields[0],
			authorization: { read: ['hr', 'payroll'], update: ['payroll'] },
		}
		const { properties } = fieldsToSchema(fields)
		expect(properties.salary.authorization).toEqual({
			read: ['hr', 'payroll'],
			update: ['payroll'],
		})
	})

	it('removes the key when the author clears every rule', () => {
		const fields = schemaToFields({
			properties: { salary: { type: 'number', authorization: SALARY } },
		})
		fields[0] = { ...fields[0], authorization: null }
		const { properties } = fieldsToSchema(fields)
		expect(Object.hasOwn(properties.salary, 'authorization')).toBe(false)
	})

	it('leaves the block alone on a row without the slot', () => {
		const fields = schemaToFields({
			properties: { salary: { type: 'number', authorization: SALARY } },
		})
		const row = { ...fields[0] }
		delete row.authorization
		const { properties } = fieldsToSchema([row])
		expect(properties.salary.authorization).toEqual(SALARY)
	})
})

describe('field access: the section in the field editor', () => {
	/**
	 * Mount the editor over one field.
	 *
	 * @param {object} prop The property.
	 * @return {object} The wrapper.
	 */
	function mountWith(prop) {
		return mount(FieldEditor, {
			props: {
				fields: schemaToFields({
					properties: { salary: prop },
					required: ['salary'],
				}),
				availableGroups: ['hr', 'payroll'],
				schemaAuthorization: { create: ['hr'] },
			},
			global: { stubs, mocks },
		})
	}

	it('passes the field, its groups, required flag and the schema block to the editor', () => {
		const wrapper = mountWith({
			type: 'number',
			authorization: { read: ['hr'] },
		})
		const editor = wrapper.findComponent({ name: 'CnPropertyAccessEditor' })
		expect(editor.exists()).toBe(true)
		expect(editor.props('modelValue')).toEqual({ read: ['hr'] })
		expect(editor.props('groups')).toEqual([
			{ id: 'hr', name: 'hr' },
			{ id: 'payroll', name: 'payroll' },
		])
		expect(editor.props('required')).toBe(true)
		expect(editor.props('schemaAuthorization')).toEqual({ create: ['hr'] })
	})

	it('ticking Read for a group writes authorization.read', async () => {
		const wrapper = mountWith({ type: 'number' })
		await wrapper
			.findComponent({ name: 'CnPropertyAccessEditor' })
			.vm.$emit('update:modelValue', { read: ['hr'] })
		const emitted = wrapper.emitted('update:fields')
		const fields = emitted[emitted.length - 1][0]
		expect(fieldsToSchema(fields).properties.salary.authorization).toEqual({
			read: ['hr'],
		})
	})

	it('clearing every rule removes the key', async () => {
		const wrapper = mountWith({
			type: 'number',
			authorization: { read: ['hr'] },
		})
		await wrapper
			.findComponent({ name: 'CnPropertyAccessEditor' })
			.vm.$emit('update:modelValue', null)
		const emitted = wrapper.emitted('update:fields')
		const fields = emitted[emitted.length - 1][0]
		expect(
			Object.hasOwn(fieldsToSchema(fields).properties.salary, 'authorization'),
		).toBe(false)
	})
})

describe('field access: the section on its own', () => {
	it('re-emits the editor block as update:authorization', async () => {
		const wrapper = mount(FieldAccessSection, {
			props: { fieldName: 'salary', groups: ['hr'] },
			global: { stubs: { CnPropertyAccessEditor: accessStub }, mocks },
		})
		await wrapper
			.findComponent({ name: 'CnPropertyAccessEditor' })
			.vm.$emit('update:modelValue', { update: ['hr'] })
		expect(wrapper.emitted('update:authorization')).toEqual([
			[{ update: ['hr'] }],
		])
		expect(wrapper.find('[data-testid="field-access-salary"]').exists()).toBe(
			true,
		)
	})

	it('turns group ids and objects into options, each id once', () => {
		expect(
			groupOptionsOf([
				'hr',
				{ id: 'payroll', displayname: 'Payroll' },
				'hr',
				'',
				null,
			]),
		).toEqual([
			{ id: 'hr', name: 'hr' },
			{ id: 'payroll', name: 'Payroll' },
		])
		expect(groupOptionsOf(undefined)).toEqual([])
	})
})
