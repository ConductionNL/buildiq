/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * DecisionTableEditor overlap warning (business-rules-engine REQ-BRE-012):
 * under the unique hit policy it names every pair of rules that can match
 * one input; under other policies it stays quiet.
 */

import { shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), put: vi.fn(), post: vi.fn() },
}))

import DecisionTableEditor from '../../src/dialogs/DecisionTableEditor.vue'

const ruleSet = {
	inputColumns: [
		{ name: 'age', type: 'number', expressionPath: 'age' },
		{ name: 'income', type: 'number', expressionPath: 'income' },
	],
	rules: [
		{
			conditions: { age: '>= 18', income: '>= 2000' },
			values: { decision: 'approve' },
		},
		{
			conditions: { age: '>= 21', income: '>= 1500' },
			values: { decision: 'fast-track' },
		},
	],
}

describe('DecisionTableEditor overlap warning', () => {
	const setupT = globalThis.t
	beforeEach(() => {
		globalThis.t = (_app, key, vars = {}) =>
			key.replace(/\{(\w+)\}/g, (_, name) => vars[name])
	})
	afterEach(() => {
		globalThis.t = setupT
	})

	// @spec openspec/specs/business-rules-engine/spec.md#scenario-overlap-warning
	it('warns under unique which rules overlap and where', () => {
		const wrapper = shallowMount(DecisionTableEditor, {
			props: { ruleSet: { ...ruleSet, hitPolicy: 'unique' } },
		})
		expect(wrapper.vm.warnings).toEqual([
			'Rules 1 and 2 overlap for age ≥ 21 with income ≥ 2000',
		])
	})

	it('stays quiet under first, where an overlap is allowed', () => {
		const wrapper = shallowMount(DecisionTableEditor, {
			props: { ruleSet: { ...ruleSet, hitPolicy: 'first' } },
		})
		expect(wrapper.vm.warnings).toEqual([])
	})

	it('says every input when the overlapping rules constrain nothing', () => {
		const wrapper = shallowMount(DecisionTableEditor, {
			props: {
				ruleSet: {
					...ruleSet,
					hitPolicy: 'unique',
					rules: [
						{ conditions: { age: '-' }, values: { decision: 'a' } },
						{ conditions: { income: '' }, values: { decision: 'b' } },
					],
				},
			},
		})
		expect(wrapper.vm.overlapWarnings).toEqual([
			'Rules 1 and 2 overlap for every input',
		])
	})
})
