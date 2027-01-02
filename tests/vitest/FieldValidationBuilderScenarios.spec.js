/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for the validation builder of the form field editor
 * (REQ-OBFEL-003). The builder is a controlled component: it emits the
 * structured `validation` object on `update:modelValue`, prefills from the
 * legacy flat `required` / `pattern` keys when no object exists yet, and
 * never emits a pattern that does not compile.
 *
 * Not covered here: removing the migrated flat keys from the field and
 * leaving other fields' flat keys alone, which the field row (the host of
 * this builder) does.
 *
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-authoring-validation-writes-the-structured-object
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-legacy-flat-keys-prefill-and-normalise-on-first-edit
 * @spec openspec/specs/form-editor-logic/spec.md#scenario-a-non-compiling-pattern-is-rejected-inline
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FieldValidationBuilder from '../../src/components/page-editor/fields/FieldValidationBuilder.vue'

/**
 * Mount the builder.
 *
 * @param {object} props - the props to pass.
 * @return {object} The wrapper.
 */
function mountBuilder(props = {}) {
	return mount(FieldValidationBuilder, { props })
}

/**
 * The last payload emitted on update:modelValue.
 *
 * @param {object} wrapper - the mounted wrapper.
 * @return {*} The payload.
 */
function lastEmit(wrapper) {
	const events = wrapper.emitted('update:modelValue')
	return events[events.length - 1][0]
}

/**
 * Apply one edit and feed the emitted object back in as the model, like the host does.
 *
 * @param {object} wrapper - the mounted wrapper.
 * @param {Function} edit - the edit to run.
 * @return {Promise<void>}
 */
async function applyEdit(wrapper, edit) {
	await edit()
	await wrapper.setProps({ modelValue: lastEmit(wrapper) })
}

describe('FieldValidationBuilder: authoring validation writes the structured object', () => {
	it('writes required, min, max, pattern and message together', async () => {
		const wrapper = mountBuilder()

		await applyEdit(wrapper, () =>
			wrapper.find('input[type="checkbox"]').setValue(true),
		)
		await applyEdit(wrapper, () =>
			wrapper.find('input[aria-label="Minimum"]').setValue('5'),
		)
		await applyEdit(wrapper, () =>
			wrapper.find('input[aria-label="Maximum"]').setValue('254'),
		)
		await applyEdit(wrapper, () =>
			wrapper.find('input[aria-label="Pattern"]').setValue('^[^@]+@[^@]+$'),
		)
		await applyEdit(wrapper, () =>
			wrapper
				.find('input[aria-label="Message"]')
				.setValue('i18n.email-invalid'),
		)

		expect(lastEmit(wrapper)).toStrictEqual({
			required: true,
			min: 5,
			max: 254,
			pattern: '^[^@]+@[^@]+$',
			message: 'i18n.email-invalid',
		})
	})

	it('emits null once every rule is cleared, so the validation key can be dropped', async () => {
		const wrapper = mountBuilder({ modelValue: { required: true } })
		await wrapper.find('input[type="checkbox"]').setValue(false)

		expect(lastEmit(wrapper)).toBeNull()
	})
})

describe('FieldValidationBuilder: legacy flat keys prefill and normalise on first edit', () => {
	it('opens with required on and the legacy pattern shown', () => {
		const wrapper = mountBuilder({
			legacyRequired: true,
			legacyPattern: '^\\d+$',
		})

		expect(wrapper.find('input[type="checkbox"]').element.checked).toBe(true)
		expect(wrapper.find('input[aria-label="Pattern"]').element.value).toBe(
			'^\\d+$',
		)
	})

	it('carries the legacy values inside the written validation object on the first edit', async () => {
		const wrapper = mountBuilder({
			legacyRequired: true,
			legacyPattern: '^\\d+$',
		})
		await wrapper.find('input[aria-label="Maximum"]').setValue('9')

		expect(lastEmit(wrapper)).toStrictEqual({
			required: true,
			max: 9,
			pattern: '^\\d+$',
		})
	})
})

describe('FieldValidationBuilder: a non-compiling pattern is rejected inline', () => {
	it('marks the pattern input invalid with an alert and writes nothing', async () => {
		const wrapper = mountBuilder()
		await wrapper.find('input[aria-label="Pattern"]').setValue('[a-')

		expect(
			wrapper.find('input[aria-label="Pattern"]').attributes('aria-invalid'),
		).toBe('true')
		expect(wrapper.find('[role="alert"]').exists()).toBe(true)
		const written = wrapper.emitted('update:modelValue') || []
		expect(written.some(([value]) => value && value.pattern === '[a-')).toBe(
			false,
		)
	})

	it('shows no alert for a pattern that compiles', async () => {
		const wrapper = mountBuilder()
		await wrapper.find('input[aria-label="Pattern"]').setValue('^[a-z]+$')

		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
		expect(lastEmit(wrapper)).toStrictEqual({ pattern: '^[a-z]+$' })
	})
})
