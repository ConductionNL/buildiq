/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for relation fields in the schema designer
 * (capability-requirements-backfill T03, REQ-BQCV-003): a maker gives a
 * field the relation type, picks the target schema and the cardinality; the
 * saved property carries `x-openregister-relation` with that target and
 * cardinality, a many relation is stored as a list, and the Relations section
 * lists every relation field with its target and cardinality.
 *
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-schema-designer/spec.md#requirement-a-maker-links-one-object-type-to-another-req-bqcv-003
 *
 * @spec openspec/specs/openbuild-schema-designer/spec.md#scenario-a-request-points-at-the-person-who-made-it
 */

import { mount, shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FieldEditor, {
	fieldsToSchema,
	schemaToFields,
} from '../../src/components/schema-editor/FieldEditor.vue'
import RelationEditor, {
	relationsFromFields,
} from '../../src/components/schema-editor/RelationEditor.vue'

const t = (app, text) => text

/**
 * Mount the field editor with one new row, make it a relation through the
 * editor's own handlers, and return the rows it emits.
 *
 * @param {string} name The field name.
 * @param {string} target The target schema.
 * @param {string} cardinality `one` or `many`.
 * @return {Promise<Array<object>>} The rows.
 */
async function relationField(name, target, cardinality) {
	const wrapper = shallowMount(FieldEditor, {
		props: { fields: [], schemaSlugs: ['person', 'request', 'project'] },
		global: { mocks: { t } },
	})
	const apply = async (fn) => {
		fn(wrapper.vm)
		await wrapper.setProps({
			fields: wrapper.emitted('update:fields').at(-1)[0],
		})
	}
	await apply((vm) => vm.addField())
	await apply((vm) => vm.updateField(0, 'name', name))
	await apply((vm) => vm.updateField(0, 'type', 'relation'))
	await apply((vm) => vm.updateValidation(0, 'target', target))
	await apply((vm) => vm.updateValidation(0, 'cardinality', cardinality))
	return wrapper.props('fields')
}

describe('REQ-BQCV-003 relation fields', () => {
	it('a request points at the person who made it: applicant is a relation to person with cardinality one', async () => {
		const fields = await relationField('applicant', 'person', 'one')
		const saved = fieldsToSchema(fields, 'request').properties.applicant

		expect(saved.type).toBe('string')
		expect(saved).not.toHaveProperty('items')
		expect(saved.$ref).toBe('person')
		expect(saved['x-openregister-relation']).toEqual({
			label: 'applicant',
			target: 'person',
			cardinality: 'one',
		})
	})

	it('the Relations section lists applicant with target person', async () => {
		const fields = await relationField('applicant', 'person', 'one')
		expect(relationsFromFields(fields)).toEqual([
			{ name: 'applicant', target: 'person', cardinality: 'one' },
		])

		const section = mount(RelationEditor, {
			props: {
				relations: [],
				fieldRelations: relationsFromFields(fields),
				schemaSlugs: ['person'],
			},
			global: { mocks: { t } },
		})
		const rows = section.findAll(
			'[data-testid="relation-editor-field-relation"]',
		)
		expect(rows).toHaveLength(1)
		expect(rows[0].text()).toContain('applicant')
		expect(rows[0].text()).toContain('person')
		expect(rows[0].text()).toContain('One')
		expect(section.text()).not.toContain('No relations yet.')
	})

	it('a many relation keeps a list: members is stored as a list of person references', async () => {
		const fields = await relationField('members', 'person', 'many')
		const saved = fieldsToSchema(fields, 'project').properties.members

		expect(saved.type).toBe('array')
		expect(saved.items).toEqual({ type: 'string', $ref: 'person' })
		expect(saved).not.toHaveProperty('$ref')
		expect(saved['x-openregister-relation']).toEqual({
			label: 'members',
			target: 'person',
			cardinality: 'many',
		})
		expect(relationsFromFields(fields)).toEqual([
			{ name: 'members', target: 'person', cardinality: 'many' },
		])
	})

	it('a saved many relation loads back as a relation row and saves the same', () => {
		const stored = {
			properties: {
				members: {
					type: 'array',
					items: { type: 'string', $ref: 'person' },
					'x-openregister-relation': {
						label: 'Members',
						target: 'person',
						cardinality: 'many',
					},
				},
			},
		}
		const fields = schemaToFields(stored)
		expect(fields[0].type).toBe('relation')
		expect(fields[0].validation).toMatchObject({
			target: 'person',
			cardinality: 'many',
		})
		expect(fieldsToSchema(fields).properties.members).toEqual(
			stored.properties.members,
		)
	})

	it('turning a many relation back into one stores a single reference again', () => {
		const fields = schemaToFields({
			properties: {
				members: {
					type: 'array',
					items: { type: 'string' },
					'x-openregister-relation': {
						target: 'person',
						cardinality: 'many',
					},
				},
			},
		})
		fields[0].validation = { ...fields[0].validation, cardinality: 'one' }
		const saved = fieldsToSchema(fields).properties.members
		expect(saved.type).toBe('string')
		expect(saved).not.toHaveProperty('items')
		expect(saved.$ref).toBe('person')
	})

	it('a relation names itself the way OpenRegister accepts: a kept label or type, else the title, else the name', () => {
		const saved = (property) =>
			fieldsToSchema(schemaToFields({ properties: { owner: property } }))
				.properties.owner['x-openregister-relation']
		const relation = { target: 'person', cardinality: 'one' }

		expect(
			saved({
				type: 'string',
				'x-openregister-relation': {
					...relation,
					label: { nl: 'Eigenaar' },
				},
			}).label,
		).toEqual({ nl: 'Eigenaar' })
		expect(
			saved({
				type: 'string',
				'x-openregister-relation': { ...relation, type: 'owns' },
			}),
		).not.toHaveProperty('label')
		expect(
			saved({
				type: 'string',
				title: 'Owner',
				'x-openregister-relation': relation,
			}).label,
		).toBe('Owner')
		expect(
			saved({ type: 'string', 'x-openregister-relation': relation }).label,
		).toBe('owner')
	})

	it('a relation without a target writes no reference, and a field that stops being a relation drops it', () => {
		const untargeted = schemaToFields({
			properties: {
				owner: {
					type: 'string',
					'x-openregister-relation': { cardinality: 'one' },
				},
			},
		})
		expect(fieldsToSchema(untargeted).properties.owner).not.toHaveProperty(
			'$ref',
		)

		const fields = schemaToFields({
			properties: {
				owner: {
					type: 'string',
					$ref: 'person',
					'x-openregister-relation': {
						label: 'Owner',
						target: 'person',
						cardinality: 'one',
					},
				},
			},
		})
		fields[0].type = 'string'
		const saved = fieldsToSchema(fields).properties.owner
		expect(saved).not.toHaveProperty('$ref')
		expect(saved).not.toHaveProperty('x-openregister-relation')
	})

	it('the Relations section shows no field rows when the schema has no relation field', () => {
		expect(
			relationsFromFields([{ name: 'title', type: 'text', validation: {} }]),
		).toEqual([])
		const section = mount(RelationEditor, {
			props: { relations: [] },
			global: { mocks: { t } },
		})
		expect(
			section.find('[data-testid="relation-editor-field-relations"]').exists(),
		).toBe(false)
		expect(section.text()).toContain('No relations yet.')
	})
})
