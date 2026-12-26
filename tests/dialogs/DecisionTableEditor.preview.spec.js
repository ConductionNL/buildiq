/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * DecisionTableEditor live preview (business-rules-engine REQ-BRE-012,
 * 'Hit-policy preview shows overlaps'): the unsaved table and the sample
 * values go to POST /api/rules/preview, and the answer names the winning rule.
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), put: vi.fn(), post: vi.fn() },
}))

import axios from '@nextcloud/axios'
import DecisionTableEditor from '../../src/dialogs/DecisionTableEditor.vue'

const ruleSet = {
	hitPolicy: 'first',
	inputColumns: [
		{ name: 'age', type: 'number', expressionPath: 'applicant.age' },
		{ name: 'income', type: 'number', expressionPath: 'applicant.income' },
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
		{ conditions: {}, values: { decision: 'review' } },
	],
}

describe('DecisionTableEditor preview', () => {
	const setupT = globalThis.t
	beforeEach(() => {
		globalThis.t = (_app, key, vars = {}) =>
			key.replace(/\{(\w+)\}/g, (_, name) => vars[name])
		axios.post.mockReset()
	})
	afterEach(() => {
		globalThis.t = setupT
	})

	// @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
	it('posts the unsaved table with the sample payload and names the winning rule', async () => {
		axios.post.mockResolvedValue({
			data: {
				outcome: {
					outputColumns: { decision: 'approve' },
					triggeredRuleId: 'rule-0',
					matches: [0],
				},
				issues: [],
			},
		})
		const wrapper = shallowMount(DecisionTableEditor, { props: { ruleSet } })
		wrapper.vm.samples.age = '25'
		wrapper.vm.samples.income = '3000'
		await wrapper.vm.runPreview()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledTimes(1)
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toMatch(/\/apps\/buildiq\/api\/rules\/preview$/)
		expect(body.payload).toEqual({ applicant: { age: 25, income: 3000 } })
		expect(body.table.hitPolicy).toBe('first')
		expect(body.table.rules).toHaveLength(3)
		expect(body.table.outputColumns).toEqual([
			{ name: 'decision', type: 'string' },
		])
		expect(wrapper.vm.previewText).toBe(
			'Rule 1 matches (highest priority). Output: approve',
		)
	})

	it('drops "(highest priority)" under a policy that is not first or priority', async () => {
		axios.post.mockResolvedValue({
			data: {
				outcome: { outputColumns: { decision: 'fast-track' }, matches: [1] },
			},
		})
		const wrapper = shallowMount(DecisionTableEditor, {
			props: { ruleSet: { ...ruleSet, hitPolicy: 'unique' } },
		})
		await wrapper.vm.runPreview()
		expect(wrapper.vm.previewText).toBe('Rule 2 matches. Output: fast-track')
	})

	it('lists every rule under collect and says when nothing matched', async () => {
		axios.post.mockResolvedValueOnce({
			data: {
				outcome: { outputColumns: { decision: 'approve' }, matches: [0, 1] },
			},
		})
		const wrapper = shallowMount(DecisionTableEditor, {
			props: { ruleSet: { ...ruleSet, hitPolicy: 'collect' } },
		})
		await wrapper.vm.runPreview()
		expect(wrapper.vm.previewText).toBe('Rules 1, 2 match. Output: approve')

		axios.post.mockResolvedValueOnce({
			data: { outcome: { outputColumns: { decision: null }, matches: [] } },
		})
		await wrapper.vm.runPreview()
		expect(wrapper.vm.previewText).toBe('No rule matches. Output: none')
	})

	it('reports a refused preview instead of a stale answer', async () => {
		axios.post.mockResolvedValueOnce({
			data: {
				outcome: { outputColumns: { decision: 'approve' }, matches: [0] },
			},
		})
		const wrapper = shallowMount(DecisionTableEditor, { props: { ruleSet } })
		await wrapper.vm.runPreview()
		axios.post.mockRejectedValueOnce(new Error('422'))
		await wrapper.vm.runPreview()
		expect(wrapper.vm.previewFailed).toBe(true)
		expect(wrapper.vm.previewText).toBe('Could not preview the decision table.')
		expect(wrapper.vm.previewing).toBe(false)
	})
})
