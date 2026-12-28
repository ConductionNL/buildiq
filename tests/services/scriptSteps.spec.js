/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for src/services/scriptSteps.js (logic-script-step, REQ-BQSS-001).
 */

import { afterEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))
vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn() },
}))

import axios from '@nextcloud/axios'
import {
	CODE_NODE,
	DEFAULT_TIMEOUT,
	fetchCodeNodeAvailable,
	parseSampleItems,
	scriptStepDisabledReason,
	scriptStepIncomplete,
	scriptStepsAllowed,
	scriptStepToEditor,
	testScriptStep,
	toPersistedScriptStep,
} from '../../src/services/scriptSteps.js'

/**
 * Put an initial-state value on the page, as Nextcloud's template does.
 *
 * @param {string} key The state key.
 * @param {unknown} value The value.
 * @return {void}
 */
function provide(key, value) {
	const input = document.createElement('input')
	input.type = 'hidden'
	input.id = `initial-state-buildiq-${key}`
	input.value = btoa(JSON.stringify(value))
	document.body.appendChild(input)
}

describe('scriptSteps', () => {
	afterEach(() => {
		document.body.innerHTML = ''
		axios.get.mockReset()
	})

	it('reads the instance setting from the page, off when it is not there', () => {
		expect(scriptStepsAllowed()).toBe(false)
		provide('scriptStepsAllowed', true)
		expect(scriptStepsAllowed()).toBe(true)
	})

	it('finds the code step in the node catalogue, and answers false when the read fails', async () => {
		axios.get.mockResolvedValueOnce({
			data: {
				results: [{ id: 'openregister.object-write' }, { type: CODE_NODE }],
			},
		})
		expect(await fetchCodeNodeAvailable()).toBe(true)
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/openregister/api/flow/node-catalog',
		)

		axios.get.mockResolvedValueOnce({
			data: [{ id: 'openregister.object-write' }],
		})
		expect(await fetchCodeNodeAvailable()).toBe(false)

		axios.get.mockRejectedValueOnce(new Error('down'))
		expect(await fetchCodeNodeAvailable()).toBe(false)
	})

	it('names the setting before the runner, and nothing when both are there', () => {
		expect(
			scriptStepDisabledReason({ allowed: false, runnerAvailable: false }),
		).toBe('Script steps are turned off for this instance.')
		expect(
			scriptStepDisabledReason({ allowed: true, runnerAvailable: false }),
		).toBe('The code runner is not installed, so scripts cannot run.')
		expect(
			scriptStepDisabledReason({ allowed: true, runnerAvailable: true }),
		).toBe('')
	})

	it('REQ-BQSS-002: refuses a caller who does not own the app, after the instance reasons', () => {
		expect(
			scriptStepDisabledReason({
				allowed: true,
				runnerAvailable: true,
				owner: false,
			}),
		).toBe('Only app owners can change a script step.')
		expect(
			scriptStepDisabledReason({
				allowed: true,
				runnerAvailable: true,
				owner: true,
			}),
		).toBe('')
		expect(
			scriptStepDisabledReason({
				allowed: false,
				runnerAvailable: true,
				owner: false,
			}),
		).toBe('Script steps are turned off for this instance.')
	})

	it('reads a stored step into the editor with the default time limit', () => {
		expect(
			scriptStepToEditor({
				type: 'script-step',
				code: 'return items',
				timeoutSeconds: 5,
				note: 'n',
			}),
		).toEqual({ code: 'return items', timeoutSeconds: 5, note: 'n' })
		expect(scriptStepToEditor({ type: 'webhook' })).toEqual({
			code: '',
			timeoutSeconds: DEFAULT_TIMEOUT,
			note: '',
		})
		expect(scriptStepToEditor(null)).toEqual({
			code: '',
			timeoutSeconds: DEFAULT_TIMEOUT,
			note: '',
		})
	})

	it('refuses an empty script and a time limit outside 1 to 30 whole seconds', () => {
		expect(scriptStepIncomplete({ code: ' ' })).toBe(
			'Write the script before saving.',
		)
		expect(
			scriptStepIncomplete({ code: 'return items', timeoutSeconds: 0 }),
		).toBe('A script may run between 1 and 30 seconds.')
		expect(
			scriptStepIncomplete({ code: 'return items', timeoutSeconds: 31 }),
		).toBe('A script may run between 1 and 30 seconds.')
		expect(
			scriptStepIncomplete({ code: 'return items', timeoutSeconds: 2.5 }),
		).toBe('A script may run between 1 and 30 seconds.')
		expect(
			scriptStepIncomplete({ code: 'return items', timeoutSeconds: '' }),
		).toBe('')
		expect(
			scriptStepIncomplete({ code: 'return items', timeoutSeconds: 30 }),
		).toBe('')
	})

	it('stores the code and time limit, and the note only when there is one', () => {
		expect(
			toPersistedScriptStep({
				type: 'script-step',
				code: 'return items',
				timeoutSeconds: 3,
				note: '  Uppercases postcode ',
			}),
		).toEqual({
			type: 'script-step',
			code: 'return items',
			timeoutSeconds: 3,
			note: 'Uppercases postcode',
		})
		expect(
			toPersistedScriptStep({
				code: 'return items',
				timeoutSeconds: '',
				note: '',
			}),
		).toEqual({
			type: 'script-step',
			code: 'return items',
			timeoutSeconds: DEFAULT_TIMEOUT,
		})
	})
})

describe('parseSampleItems (REQ-BQSS-004)', () => {
	it('takes one object or a list of objects', () => {
		expect(parseSampleItems('{"postcode": "1234ab"}')).toEqual({
			items: [{ postcode: '1234ab' }],
			error: '',
		})
		expect(parseSampleItems('[{"a": 1}, {"a": 2}]')).toEqual({
			items: [{ a: 1 }, { a: 2 }],
			error: '',
		})
	})

	it.each([
		['', 'Enter at least one sample item.'],
		['{nope', 'The sample items are not valid JSON.'],
		['[]', 'Sample items are an object, or a list of objects.'],
		['[1, 2]', 'Sample items are an object, or a list of objects.'],
		['[[1]]', 'Sample items are an object, or a list of objects.'],
		['null', 'Sample items are an object, or a list of objects.'],
		[
			JSON.stringify(Array.from({ length: 51 }, () => ({ a: 1 }))),
			'Test with at most 50 sample items.',
		],
	])('refuses %j', (text, error) => {
		expect(parseSampleItems(text)).toEqual({ items: [], error })
	})
})

describe('testScriptStep (REQ-BQSS-004)', () => {
	afterEach(() => {
		axios.post.mockReset()
	})

	it('runs the script on all items at once within its time limit, through OpenRegister', async () => {
		axios.post.mockResolvedValue({
			data: { items: [{ postcode: '1234AB' }], logs: ['ok'], durationMs: 3 },
		})

		const answer = await testScriptStep(
			{ code: 'return items', timeoutSeconds: 7 },
			[{ postcode: '1234ab' }],
		)

		expect(axios.post).toHaveBeenCalledWith(
			'/apps/openregister/api/flow-code/test',
			{
				source: 'return items',
				mode: 'allItems',
				timeoutMs: 7000,
				items: [{ postcode: '1234ab' }],
			},
		)
		expect(answer).toEqual({
			items: [{ postcode: '1234AB' }],
			logs: ['ok'],
			error: '',
		})
	})

	it('uses the default time limit when none is stored', async () => {
		axios.post.mockResolvedValue({ data: {} })

		const answer = await testScriptStep({ code: 'return items' }, [])

		expect(axios.post.mock.calls[0][1].timeoutMs).toBe(DEFAULT_TIMEOUT * 1000)
		expect(answer).toEqual({ items: [], logs: [], error: '' })
	})

	it('hands back the refusal and the runner logs when the script fails', async () => {
		axios.post.mockRejectedValue({
			response: {
				status: 422,
				data: { error: 'boom', logs: ['before boom'] },
			},
		})

		expect(await testScriptStep({ code: 'x' }, [{}])).toEqual({
			items: [],
			logs: ['before boom'],
			error: 'boom',
		})
	})

	it('says the script could not be tested when OpenRegister gives no reason', async () => {
		axios.post.mockRejectedValue(new Error('network'))

		expect(await testScriptStep({ code: 'x' }, [{}])).toEqual({
			items: [],
			logs: [],
			error: 'The script could not be tested.',
		})
	})
})
