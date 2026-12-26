// SPDX-License-Identifier: EUPL-1.2
/**
 * journeyValidation — the author-time checks of the Journey Designer
 * (journey-designer, ADR-085 §6).
 *
 * A journey is `{ id, title, steps[] }`. A `form` step REFERENCES a form
 * object by `formId` and never carries field definitions of its own; a step
 * may carry `branch: [{ when, goto }]` (the `visibleWhen` predicates
 * `CnJourney` evaluates) and `writes: [{ as, register, schema, mapping }]`.
 *
 * The checks here need no server: step references, branch rules and the
 * order of `{ $write: <as> }` references. Whether each write's mapping fits
 * its destination schema is asked of the server (`checkJourneyWrites`), which
 * hands every write to OpenRegister's form destination validator, the same
 * one the run path uses (decision 179). No rule of that validator lives here.
 *
 * Every finding is `{ step, code, ...params }`: the editor translates the
 * code, so no sentence is fixed here.
 *
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md
 */
import manifestSchema from '@conduction/nextcloud-vue/src/schemas/app-manifest-v2.schema.json'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * The step types the designer authors.
 *
 * @type {ReadonlyArray<string>}
 */
export const JOURNEY_STEP_TYPES = Object.freeze(['form', 'review', 'confirmation'])

/**
 * The operators a branch rule may use: read from the canonical schema's
 * `visibleWhen.op`, so the editor cannot offer an operator the renderer
 * does not know, nor miss one it gains.
 *
 * @type {ReadonlyArray<string>}
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-branch-rules-must-be-authored-only-from-the-shared-operator-set
 */
export const BRANCH_OPERATORS = Object.freeze([
	...manifestSchema.$defs.visibleWhen.properties.op.enum,
])

/**
 * The steps with the one at `from` moved to `to`; every step is the same
 * object, so only the order changes.
 *
 * @param {Array<object>} steps - the steps.
 * @param {number} from - the index of the step to move.
 * @param {number} to - the index it moves to.
 * @return {Array<object>} A new array in the new order.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
 */
export function moveStep(steps, from, to) {
	const out = [...steps]
	if (from < 0 || from >= out.length || to < 0 || to >= out.length) {
		return out
	}
	const [moved] = out.splice(from, 1)
	out.splice(to, 0, moved)
	return out
}

/**
 * A form step as it is stored: its id, title, the form it references and
 * its branch and writes. A pasted `form` with fields is dropped, so no field
 * definition is copied into the journey.
 *
 * @param {object} step - the step as edited.
 * @return {object} The step to store.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
 */
export function storedFormStep(step) {
	const stored = { ...step, type: 'form', formId: String(step.formId || '') }
	delete stored.form
	delete stored.fields
	return stored
}

/**
 * The field keys a form object asks, from its `fields` and from the fields
 * of its own `steps[]`.
 *
 * @param {object|undefined} form - the form object.
 * @return {Array<string>} The keys.
 */
function fieldKeysOf(form) {
	if (!form) {
		return []
	}
	const keys = []
	const collect = (fields) => {
		for (const field of Array.isArray(fields) ? fields : []) {
			if (field && (field.key || field.name)) {
				keys.push(String(field.key || field.name))
			}
		}
	}
	collect(form.fields)
	for (const sub of Array.isArray(form.steps) ? form.steps : []) {
		collect(sub && sub.fields)
	}
	return keys
}

/**
 * The field keys a branch on the step at `index` may read: those of that
 * form step and of every form step before it, first asked first. The branch
 * editor offers these and no other field.
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @param {number} index - the position of the step the branch is on.
 * @return {Array<string>} The keys, each once.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-branch-rules-must-be-authored-only-from-the-shared-operator-set
 */
export function fieldsAskedBy(journey, forms, index) {
	const keys = []
	journeySteps(journey)
		.slice(0, index + 1)
		.forEach((step) => {
			if (step.type !== 'form') {
				return
			}
			for (const key of fieldKeysOf(
				forms && forms[String(step.formId || '')],
			)) {
				if (!keys.includes(key)) {
					keys.push(key)
				}
			}
		})
	return keys
}

/**
 * The list answers asked by the step at `index` and every step before it, each
 * with the keys of its item fields: what a write may repeat over and what its
 * mapping may read as `item.<key>` (forms-multi-product-request D1, D4).
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @param {number} index - the position of the write's step.
 * @return {Array<{key: string, columns: Array<string>}>} The list answers, each once.
 * @spec openspec/changes/archive/2026-11-24-forms-multi-product-request/specs/journey-designer/spec.md#requirement-a-write-can-repeat-per-list-item-req-bqmp-001
 */
export function listFieldsAskedBy(journey, forms, index) {
	const lists = []
	journeySteps(journey)
		.slice(0, index + 1)
		.forEach((step) => {
			if (step.type !== 'form') {
				return
			}
			for (const field of fieldsOf(
				forms && forms[String(step.formId || '')],
			)) {
				const entry = listEntry(field)
				if (
					entry !== null
					&& !lists.some((list) => list.key === entry.key)
				) {
					lists.push(entry)
				}
			}
		})
	return lists
}

/**
 * The list answer a field defines, with the keys of its item fields.
 *
 * @param {object} field - the form field.
 * @return {{key: string, columns: Array<string>}|null} The entry, or null when the field is no list.
 */
function listEntry(field) {
	const key = String(field.key || field.name || '')
	if (key === '' || !isListField(field)) {
		return null
	}
	return { key, columns: listColumns(field) }
}

/**
 * The keys of a list field's item fields: its columns, or else its item properties.
 *
 * @param {object} field - the list field.
 * @return {Array<string>} The column keys.
 */
function listColumns(field) {
	if (!Array.isArray(field.columns)) {
		return Object.keys((field.items && field.items.properties) || {})
	}
	return field.columns.map(columnKey).filter((col) => col !== '')
}

/**
 * The key of one list column, empty when it has none.
 *
 * @param {object|null} col - the column.
 * @return {string} The key.
 */
function columnKey(col) {
	return String((col && (col.key || col.name)) || '')
}

/**
 * Findings on the steps themselves: an unknown type, a form step without a
 * form, one whose form no longer exists, and one that carries its own field
 * definitions instead of a reference.
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {Array<object>} The findings.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
 */
export function stepFindings(journey, forms) {
	const findings = []
	const seen = new Set()
	for (const step of journeySteps(journey)) {
		const id = String(step.id || '')
		if (id === '' || seen.has(id)) {
			findings.push({
				step: id,
				code: id === '' ? 'step-id-missing' : 'step-id-duplicate',
			})
		}
		seen.add(id)
		if (!JOURNEY_STEP_TYPES.includes(step.type)) {
			findings.push({
				step: id,
				code: 'step-type-unknown',
				type: String(step.type),
			})
		} else if (step.type === 'form') {
			findings.push(...formStepFindings(step, forms))
		}
	}
	return findings
}

/**
 * Findings on one form step: copied fields, a missing form, a form that is gone.
 *
 * @param {object} step - the form step.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {Array<object>} The findings.
 */
function formStepFindings(step, forms) {
	const id = String(step.id || '')
	const findings = []
	if (copiesFields(step)) {
		findings.push({ step: id, code: 'step-copies-fields' })
	}
	const missing = formReferenceFinding(String(step.formId || ''), forms)
	if (missing !== null) {
		findings.push({ step: id, ...missing })
	}
	return findings
}

/**
 * Whether a form step carries its own field definitions instead of a reference.
 *
 * @param {object} step - the form step.
 * @return {boolean} True when it copies fields.
 */
function copiesFields(step) {
	return Boolean(step.form || step.fields)
}

/**
 * The finding on a form step's reference: no form named, or a form that no longer exists.
 *
 * @param {string} formId - the referenced form id.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {object|null} The finding without its step, or null when the form exists.
 */
function formReferenceFinding(formId, forms) {
	if (formId === '') {
		return { code: 'step-form-missing' }
	}
	if (!forms || !forms[formId]) {
		return { code: 'step-form-gone', form: formId }
	}
	return null
}

/**
 * The fields a condition reads and the operators it uses, through `all`
 * and `any` compositions.
 *
 * @param {object} cond - the condition.
 * @param {Array<{field: string|null, op: string}>} out - collects the parts.
 * @return {Array<{field: string|null, op: string}>} The parts.
 */
function conditionParts(cond, out = []) {
	if (!cond || typeof cond !== 'object') {
		return out
	}
	const parts = Array.isArray(cond.all)
		? cond.all
		: Array.isArray(cond.any)
			? cond.any
			: null
	if (parts !== null) {
		parts.forEach((part) => conditionParts(part, out))
		return out
	}
	out.push({
		field: cond.field ? String(cond.field).split('.')[0] : null,
		op: cond.op === undefined ? 'eq' : String(cond.op),
	})
	return out
}

/**
 * Findings on the branch rules: a target that is no step, an operator the
 * canonical set does not hold, and a field that is not asked by then. A
 * branch on a step runs once that step is answered, so it may read that
 * step's fields and the fields of every step before it.
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {Array<object>} The findings.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-branch-rules-must-be-authored-only-from-the-shared-operator-set
 */
export function branchFindings(journey, forms) {
	const steps = journeySteps(journey)
	const firstAsked = firstAskedIndexes(steps, forms)
	const ids = new Set(steps.map((step) => String(step.id || '')))
	const findings = []
	steps.forEach((step, index) => {
		const id = String(step.id || '')
		for (const rule of Array.isArray(step.branch) ? step.branch : []) {
			findings.push(
				...ruleFindings(rule, { id, steps, index, firstAsked, ids }),
			)
		}
	})
	return findings
}

/**
 * The index of the first form step asking each field key.
 *
 * @param {Array<object>} steps - the journey steps.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {{[key: string]: number}} The first step index per field key.
 */
function firstAskedIndexes(steps, forms) {
	const firstAsked = {}
	steps.forEach((step, index) => {
		if (step.type !== 'form') {
			return
		}
		for (const key of fieldKeysOf(forms && forms[String(step.formId || '')])) {
			if (firstAsked[key] === undefined) {
				firstAsked[key] = index
			}
		}
	})
	return firstAsked
}

/**
 * Findings on one branch rule: an unknown target, and per condition part an
 * unknown operator or a field that is unknown or asked later.
 *
 * @param {object} rule - the branch rule.
 * @param {{id: string, steps: Array<object>, index: number, firstAsked: object, ids: Set<string>}} ctx - the step id and position, the steps, where each field is first asked and the known step ids.
 * @return {Array<object>} The findings.
 */
function ruleFindings(rule, ctx) {
	const findings = []
	const goto = branchTarget(rule)
	if (!ctx.ids.has(goto)) {
		findings.push({ step: ctx.id, code: 'branch-target-unknown', goto })
	}
	for (const part of conditionParts(rule && rule.when)) {
		findings.push(...partFindings(part, ctx))
	}
	return findings
}

/**
 * The step a branch rule goes to, empty when it names none.
 *
 * @param {object|null} rule - the branch rule.
 * @return {string} The target step id.
 */
function branchTarget(rule) {
	return String((rule && rule.goto) || '')
}

/**
 * Findings on one condition part of a branch rule.
 *
 * @param {{op: string, field: string|null}} part - the condition part.
 * @param {object} ctx - the rule's context, as for ruleFindings.
 * @return {Array<object>} The findings.
 */
function partFindings(part, ctx) {
	const findings = []
	if (!BRANCH_OPERATORS.includes(part.op)) {
		findings.push({
			step: ctx.id,
			code: 'branch-operator-unknown',
			operator: part.op,
		})
	}
	const field = part.field === null ? null : fieldFinding(part.field, ctx)
	if (field !== null) {
		findings.push({ step: ctx.id, ...field })
	}
	return findings
}

/**
 * The finding on a field a condition reads: unknown, or asked after this step.
 *
 * @param {string} field - the field key.
 * @param {object} ctx - the rule's context, as for ruleFindings.
 * @return {object|null} The finding without its step, or null when the field is asked before.
 */
function fieldFinding(field, ctx) {
	const asked = ctx.firstAsked[field]
	if (asked === undefined) {
		return { code: 'branch-field-unknown', field }
	}
	if (asked > ctx.index) {
		return {
			code: 'branch-field-later',
			field,
			askedAt: String(ctx.steps[asked].id),
		}
	}
	return null
}

/**
 * Findings on the order of the writes: every `as` is unique, and a
 * `{ $write: <as> }` value names a write made before it, in this step or an
 * earlier one. Whether each mapping fits its destination is the server's
 * question (`checkJourneyWrites`).
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @return {Array<object>} The findings.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
 */
export function writeOrderFindings(journey) {
	const made = new Set()
	const findings = []
	for (const step of journeySteps(journey)) {
		const id = String(step.id || '')
		for (const write of Array.isArray(step.writes) ? step.writes : []) {
			findings.push(...writeFindings(write, { step: id, made }))
			const as = String((write && write.as) || '')
			if (as !== '') {
				made.add(as)
			}
		}
	}
	return findings
}

/**
 * Findings on one write: references to writes not made yet, and an `as` name used twice.
 *
 * @param {object} write - the write.
 * @param {{step: string, made: Set<string>}} at - the step id and the `as` names of earlier writes.
 * @return {Array<object>} The findings.
 */
function writeFindings(write, at) {
	const findings = unknownWriteFindings(write, at)
	const as = String((write && write.as) || '')
	if (as !== '' && at.made.has(as)) {
		findings.push({ step: at.step, code: 'write-as-duplicate', write: as })
	}
	return findings
}

/**
 * Findings for fixed values of a write that reference a write not made yet.
 *
 * @param {object} write - the write.
 * @param {{step: string, made: Set<string>}} at - the step id and the `as` names of earlier writes.
 * @return {Array<object>} The findings.
 */
function unknownWriteFindings(write, at) {
	const fixed = (write && write.mapping && write.mapping.fixed) || {}
	return Object.entries(fixed)
		.filter(([, value]) => {
			const ref = writeReference(value)
			return ref !== null && !at.made.has(ref)
		})
		.map(([property, value]) => ({
			step: at.step,
			code: 'write-unknown',
			write: value.$write,
			property,
		}))
}

/**
 * The write a fixed value references through `$write`, or null when it references none.
 *
 * @param {unknown} value - the fixed value.
 * @return {string|null} The referenced write's `as` name.
 */
function writeReference(value) {
	if (value && typeof value === 'object' && typeof value.$write === 'string') {
		return value.$write
	}
	return null
}

/**
 * The fields a form asks, its sub-steps included.
 *
 * @param {object|undefined} form - the form object.
 * @return {Array<object>} The field definitions.
 */
function fieldsOf(form) {
	if (!form) {
		return []
	}
	const fields = Array.isArray(form.fields) ? [...form.fields] : []
	for (const sub of Array.isArray(form.steps) ? form.steps : []) {
		fields.push(...(sub && Array.isArray(sub.fields) ? sub.fields : []))
	}
	return fields.filter((field) => field && typeof field === 'object')
}

/**
 * Whether a field collects a list of items: an array, or the sub-objects widget
 * of the product list (forms-multi-product-request D4).
 *
 * @param {object} field - the field definition.
 * @return {boolean}
 */
function isListField(field) {
	return field.type === 'array' || field.widget === 'sub-objects'
}

/**
 * The values an item field of a list field can hold, or null when the list does
 * not say: the enum of its item schema, or the options of its column.
 *
 * @param {object} field - the list field.
 * @param {string} itemField - the item field, usually `product`.
 * @return {Array<string>|null} The values.
 */
function itemValuesOf(field, itemField) {
	const property =
		field.items && field.items.properties && field.items.properties[itemField]
	if (property && Array.isArray(property.enum)) {
		return property.enum.map(String)
	}
	const column = (Array.isArray(field.columns) ? field.columns : []).find(
		(col) => col && (col.key || col.name) === itemField,
	)
	if (column && Array.isArray(column.options)) {
		return column.options.map((option) =>
			String(
				option && typeof option === 'object'
					? (option.value ?? option.id)
					: option,
			),
		)
	}
	return null
}

/**
 * Findings on the writes that repeat per list item (forms-multi-product-request):
 * `forEach` names a list answer asked at or before the write's step, `targetBy`
 * and `targets` only on a repeating write, every value the list can hold has a
 * target, and a bundle is written once. Whether the mapping fits every target
 * schema is the server's question (`checkJourneyWrites`).
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {Array<object>} The findings.
 * @spec openspec/changes/archive/2026-11-24-forms-multi-product-request/specs/journey-designer/spec.md#requirement-a-write-can-repeat-per-list-item-req-bqmp-001
 * @spec openspec/changes/archive/2026-11-24-forms-multi-product-request/specs/journey-designer/spec.md#requirement-each-item-goes-to-its-products-target-req-bqmp-002
 */
export function repeatFindings(journey, forms) {
	const steps = journeySteps(journey)
	const askedAt = firstAskedAt(steps, forms)
	const findings = []
	steps.forEach((step, index) => {
		const id = String(step.id || '')
		for (const write of objectWrites(step)) {
			findings.push(...writeRepeatFindings(write, { id, index, askedAt }))
		}
	})
	return findings
}

/**
 * The writes of a step that are objects.
 *
 * @param {object} step - the journey step.
 * @return {Array<object>} The writes.
 */
function objectWrites(step) {
	const writes = Array.isArray(step.writes) ? step.writes : []
	return writes.filter((write) => write && typeof write === 'object')
}

/**
 * The first step that asks each answer key, with the field that asks it.
 *
 * @param {Array<object>} steps - the journey steps.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {Map<string, {index: number, field: object}>} The asking step per answer key.
 */
function firstAskedAt(steps, forms) {
	const askedAt = new Map()
	steps.forEach((step, index) => {
		const form =
			step.type === 'form' && forms ? forms[String(step.formId || '')] : null
		for (const field of fieldsOf(form)) {
			const key = String(field.key || field.name || '')
			if (key !== '' && !askedAt.has(key)) {
				askedAt.set(key, { index, field })
			}
		}
	})
	return askedAt
}

/**
 * @typedef {(code: string, extra?: object) => object} FindingBuilder Builds a finding of one write from a code and extras.
 */

/**
 * The repeat findings of one write.
 *
 * @param {object} write - the write of a step.
 * @param {{id: string, index: number, askedAt: Map<string, object>}} ctx - the step and the asking steps.
 * @return {Array<object>} The findings of the write.
 */
function writeRepeatFindings(write, ctx) {
	const as = String(write.as || '')
	const found = (code, extra) => ({ step: ctx.id, write: as, code, ...extra })
	const forEach = forEachAnswer(write)
	if (forEach === '') {
		return unrepeatedFindings(write, found)
	}
	const findings = write.bundle === true ? [found('write-bundle-repeats')] : []
	return [...findings, ...forEachFindings(write, { ctx, forEach, found })]
}

/**
 * The answer a write repeats over, empty when it does not repeat.
 *
 * @param {object} write - the write.
 * @return {string} The answer key.
 */
function forEachAnswer(write) {
	return typeof write.forEach === 'string' ? write.forEach.trim() : ''
}

/**
 * Findings on a write that does not repeat: it may not name targets.
 *
 * @param {object} write - the write.
 * @param {FindingBuilder} found - builds a finding for this write.
 * @return {Array<object>} The findings.
 */
function unrepeatedFindings(write, found) {
	const hasTargets = write.targets !== undefined || write.targetBy !== undefined
	return hasTargets ? [found('write-targets-without-foreach')] : []
}

/**
 * Findings on the answer a write repeats over: unknown, asked later, not a list, and its targets.
 *
 * @param {object} write - the write.
 * @param {{ctx: object, forEach: string, found: FindingBuilder}} rep - the step context, the answer key and the finding builder.
 * @return {Array<object>} The findings.
 */
function forEachFindings(write, rep) {
	const answer = { answer: rep.forEach }
	const asked = rep.ctx.askedAt.get(rep.forEach)
	if (!asked) {
		return [rep.found('write-foreach-unknown', answer)]
	}
	const later = asked.index > rep.ctx.index
	const use = { field: asked.field, found: rep.found, answer }
	return [
		...(later ? [rep.found('write-foreach-later', answer)] : []),
		...listFindings(write, use),
	]
}

/**
 * Findings on the list a write repeats over: it must be a list field, and its targets must cover the items.
 *
 * @param {object} write - the write.
 * @param {{field: object, found: FindingBuilder, answer: object}} use - the answered field, the finding builder and the answer extra.
 * @return {Array<object>} The findings.
 */
function listFindings(write, use) {
	if (!isListField(use.field)) {
		return [use.found('write-foreach-not-list', use.answer)]
	}
	return targetFindings(write, use)
}

/**
 * The findings on how a repeated write picks its target.
 *
 * @param {object} write - the write of a step.
 * @param {{field: object, found: FindingBuilder}} use - the list field and the finding builder.
 * @return {Array<object>} The findings.
 */
function targetFindings(write, use) {
	if (write.targets === undefined) {
		return []
	}
	const targetBy = String(write.targetBy || '')
	if (targetBy === '') {
		return [use.found('write-target-by-missing')]
	}
	const targets = targetMap(write.targets)
	return (itemValuesOf(use.field, targetBy) || [])
		.filter((value) => !targets[value])
		.map((value) => use.found('write-target-missing', { product: value }))
}

/**
 * A write's targets as a map, empty when they are not one.
 *
 * @param {unknown} targets - the write's targets.
 * @return {object} The targets by item value.
 */
function targetMap(targets) {
	if (targets && typeof targets === 'object' && !Array.isArray(targets)) {
		return targets
	}
	return {}
}

/**
 * Every finding the designer can make without the server.
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @param {{[id: string]: object}} forms - the form objects by id.
 * @return {Array<object>} The findings; empty when the journey may be checked further.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md
 */
export function journeyFindings(journey, forms) {
	return [
		...stepFindings(journey, forms),
		...branchFindings(journey, forms),
		...writeOrderFindings(journey),
		...repeatFindings(journey, forms),
	]
}

/**
 * Ask buildiq whether every write of the journey fits its destination.
 * Only someone allowed to author journeys may ask.
 *
 * @param {object} journey - the journey.
 * @param {object} [client] - axios-compatible client (tests inject one).
 * @return {Promise<{accepted: boolean, findings: Array<object>}>} The answer.
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
 */
export async function checkJourneyWrites(journey, client = axios) {
	const { data } = await client.post(
		generateUrl('/apps/buildiq/api/journeys/check'),
		{ journey },
	)
	const findings = data && Array.isArray(data.findings) ? data.findings : []
	return { accepted: findings.length === 0, findings }
}

/**
 * The journey's steps, or none.
 *
 * @param {{steps?: Array<object>}} journey - the journey.
 * @return {Array<object>} The steps.
 */
function journeySteps(journey) {
	return Array.isArray(journey && journey.steps)
		? journey.steps.filter((step) => step && typeof step === 'object')
		: []
}
