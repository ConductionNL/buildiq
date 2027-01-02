/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The two custom-chain scenarios of the creation wizard that walk a maker through
 * step 3: composing a three-version chain with the add and move buttons, and
 * typing a reserved slug.
 *
 * @spec openspec/specs/application-creation-wizard/spec.md#scenario-admin-composes-a-3-version-chain-by-adding-rows
 * @spec openspec/specs/application-creation-wizard/spec.md#scenario-leading-underscore-slug-is-rejected
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Step3Custom from '../../../src/dialogs/CreateApplicationWizard/Step3Custom.vue'

/** Mount step 3 on the default custom preset: one row named Production. */
function mountCustom() {
	return mount(Step3Custom, {
		propsData: { payload: { preset: 'custom', versions: [] } },
	})
}

/** The latest 'update:payload' emit. */
function lastEmit(wrapper) {
	const emitted = wrapper.emitted('update:payload')
	return emitted[emitted.length - 1][0]
}

describe('Step3Custom.vue — scenarios', () => {
	it('a maker composes Development, Staging, Production by adding rows and moving rows', async () => {
		const wrapper = mountCustom()
		const rows = () => wrapper.findAll('li.wizard-step3__row')
		expect(wrapper.vm.localVersions.map((r) => r.name)).toEqual(['Production'])

		await wrapper.find('.wizard-step3__add-btn').trigger('click')
		await wrapper.find('#wizard-version-name-1').setValue('Staging')
		await wrapper.find('.wizard-step3__add-btn').trigger('click')
		await wrapper.find('#wizard-version-name-2').setValue('Development')
		expect(wrapper.vm.localVersions.map((r) => r.name)).toEqual([
			'Production',
			'Staging',
			'Development',
		])

		// The ↑ button is the first action button of a row; Development starts last.
		await rows()[2]
			.findAll('.wizard-step3__row-actions button')[0]
			.trigger('click')
		await rows()[1]
			.findAll('.wizard-step3__row-actions button')[0]
			.trigger('click')
		expect(wrapper.vm.localVersions.map((r) => r.name)).toEqual([
			'Development',
			'Production',
			'Staging',
		])

		// The ↓ button is the second one; Production moves below Staging.
		await rows()[1]
			.findAll('.wizard-step3__row-actions button')[1]
			.trigger('click')

		expect(wrapper.vm.localVersions.map((r) => r.name)).toEqual([
			'Development',
			'Staging',
			'Production',
		])
		expect(wrapper.vm.localVersions.map((r) => r.slug)).toEqual([
			'development',
			'staging',
			'production',
		])
		expect(lastEmit(wrapper).versions.map((v) => v.slug)).toEqual([
			'development',
			'staging',
			'production',
		])
		expect(lastEmit(wrapper)._step3Valid).toBe(true)
	})

	it('a version slug starting with an underscore is refused with the reserved-name message', async () => {
		const wrapper = mountCustom()
		await wrapper.find('.wizard-step3__advanced-toggle').trigger('click')
		await wrapper.find('#wizard-version-slug-0').setValue('_internal')

		const row = wrapper.find('li.wizard-step3__row')
		expect(row.find('[role="alert"]').text()).toContain(
			'Version slugs cannot start with `_` (reserved for buildiq system use).',
		)
		expect(row.find('code').classes()).toContain(
			'wizard-step3__slug-chip--error',
		)
		expect(wrapper.vm.isValid).toBe(false)
		expect(lastEmit(wrapper)._step3Valid).toBe(false)
	})
})
