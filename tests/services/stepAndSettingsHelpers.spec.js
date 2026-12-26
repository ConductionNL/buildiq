/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for the helpers behind the automation composer's step
 * pickers and the dialogs that write templates and promote versions: the
 * required step fields, the integriq / rule-set option lists, the settings
 * page values, the template record url and the promotion default.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosGet } = vi.hoisted(() => ({ axiosGet: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get: axiosGet } }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (match, key) => params[key] ?? match),
}))

import { missingStepField } from '../../src/dialogs/automationStepRequirements.js'
import { defaultStrategyFor } from '../../src/dialogs/promoteVersionDefaults.js'
import {
	OR_TEMPLATES,
	templateCategoryOptions,
	templateRecordUrl,
} from '../../src/dialogs/templateRecords.js'
import {
	fetchDecisionRuleSets,
	fetchIntegriqMailboxes,
	fetchIntegriqSources,
} from '../../src/services/automationStepSources.js'
import {
	fetchPageSettings,
	pageSettingsUrl,
} from '../../src/services/pageSettings.js'

beforeEach(() => {
	axiosGet.mockReset()
})

describe('missingStepField', () => {
	it('asks a webhook for its source, and a blank or spaces-only source does not count', () => {
		expect(missingStepField({ type: 'webhook' })).toBe(
			'Pick a source for this webhook.',
		)
		expect(missingStepField({ type: 'webhook', source: '   ' })).toBe(
			'Pick a source for this webhook.',
		)
		expect(missingStepField({ type: 'webhook', source: 'crm' })).toBe('')
	})

	it('asks a rule decision for both its rule set and its output field', () => {
		const refusal = 'Pick a rule set and the field its decision is written to.'
		expect(
			missingStepField({ type: 'rule-decision', ruleSetSlug: 'loan' }),
		).toBe(refusal)
		expect(
			missingStepField({ type: 'rule-decision', outputField: 'decision' }),
		).toBe(refusal)
		expect(
			missingStepField({
				type: 'rule-decision',
				ruleSetSlug: 'loan',
				outputField: 'decision',
			}),
		).toBe('')
	})

	it('asks "run another automation" for the automation it runs', () => {
		expect(missingStepField({ type: 'run-automation' })).toBe(
			'Pick the automation this step runs.',
		)
		expect(missingStepField({ type: 'run-automation', automation: 'a-1' })).toBe(
			'',
		)
	})

	it('has no requirement for other step types, inherited names or a missing action', () => {
		expect(missingStepField({ type: 'notify' })).toBe('')
		expect(missingStepField({ type: 'toString' })).toBe('')
		expect(missingStepField({ type: 'constructor' })).toBe('')
		expect(missingStepField(null)).toBe('')
		expect(missingStepField(undefined)).toBe('')
	})
})

describe('promoteVersionDefaults', () => {
	it('migrates the existing data only when the target is the production version', () => {
		expect(
			defaultStrategyFor({ productionVersion: 'v-1' }, { uuid: 'v-1' }),
		).toBe('migrate-existing-data')
		expect(defaultStrategyFor({ productionVersion: 'v-1' }, { id: 'v-1' })).toBe(
			'migrate-existing-data',
		)
		expect(
			defaultStrategyFor({ productionVersion: 'v-1' }, { uuid: 'v-2' }),
		).toBe('start-with-source-data')
	})

	it('never starts empty, and an unknown production or target falls back to the source data', () => {
		expect(defaultStrategyFor({}, { uuid: 'v-1' })).toBe(
			'start-with-source-data',
		)
		expect(defaultStrategyFor({ productionVersion: 'v-1' }, {})).toBe(
			'start-with-source-data',
		)
		expect(defaultStrategyFor(null, null)).toBe('start-with-source-data')
		expect(defaultStrategyFor({ productionVersion: '' }, { uuid: '' })).toBe(
			'start-with-source-data',
		)
	})
})

describe('automationStepSources', () => {
	it('lists integriq sources by slug, then uuid, then id, labelled by name, title or reference', async () => {
		axiosGet.mockResolvedValueOnce({
			data: {
				results: [
					{ slug: 'crm', uuid: 'u-1', name: 'CRM' },
					{ uuid: 'u-2', title: 'Mailbox' },
					{ id: 'i-3' },
					{ '@self': { id: 's-4' } },
					{ name: 'No reference' },
				],
			},
		})

		const options = await fetchIntegriqSources()

		expect(options).toEqual([
			{ id: 'crm', label: 'CRM' },
			{ id: 'u-2', label: 'Mailbox' },
			{ id: 'i-3', label: 'i-3' },
			{ id: 's-4', label: 's-4' },
		])
		expect(axiosGet).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/integriq/source',
			{
				params: { _limit: 500 },
			},
		)
	})

	it('offers only decision-table rule sets that have a slug, and reads a bare list too', async () => {
		axiosGet.mockResolvedValueOnce({
			data: [
				{ ruleType: 'decision-table', slug: 'loan', name: 'Loan rules' },
				{ ruleType: 'decision-table', slug: 'plain' },
				{ ruleType: 'condition-action', slug: 'workflow' },
				{ ruleType: 'decision-table', slug: '' },
				{ ruleType: 'decision-table' },
				null,
			],
		})

		expect(await fetchDecisionRuleSets()).toEqual([
			{ id: 'loan', label: 'Loan rules' },
			{ id: 'plain', label: 'plain' },
		])
		expect(axiosGet.mock.calls[0][0]).toBe(
			'/apps/openregister/api/objects/buildiq/rule-set',
		)
	})

	it('lists only mailbox sources, by uuid, and asks the server for that type', async () => {
		axiosGet.mockResolvedValueOnce({
			data: {
				results: [
					{ type: 'mailbox', uuid: 'm-1', name: 'Inbox' },
					{ type: 'api', uuid: 'a-1', name: 'REST' },
					{ type: 'mailbox', '@self': { id: 'm-2' } },
					{ type: 'mailbox' },
				],
			},
		})

		expect(await fetchIntegriqMailboxes()).toEqual([
			{ id: 'm-1', label: 'Inbox' },
			{ id: 'm-2', label: 'm-2' },
		])
		expect(axiosGet.mock.calls[0][1]).toEqual({
			params: { _limit: 500, type: 'mailbox' },
		})
	})

	it('answers an empty list for a response that carries no list', async () => {
		axiosGet.mockResolvedValueOnce({ data: { count: 0 } })
		expect(await fetchDecisionRuleSets()).toEqual([])
	})
})

describe('pageSettings', () => {
	it('addresses one settings page of one app', () => {
		expect(pageSettingsUrl('permits', 'prefs')).toBe(
			'/apps/buildiq/api/applications/permits/page-settings/prefs',
		)
	})

	it('returns the saved values and whether the user may save', async () => {
		axiosGet.mockResolvedValueOnce({
			data: { values: { theme: 'dark' }, canSave: true },
		})
		expect(await fetchPageSettings('permits', 'prefs')).toEqual({
			values: { theme: 'dark' },
			canSave: true,
		})
	})

	it('treats a values list or a missing body as no values, and a missing canSave as no save', async () => {
		axiosGet.mockResolvedValueOnce({ data: { values: ['a'] } })
		expect(await fetchPageSettings('permits', 'prefs')).toEqual({
			values: {},
			canSave: false,
		})
		axiosGet.mockResolvedValueOnce({ data: null })
		expect(await fetchPageSettings('permits', 'prefs')).toEqual({
			values: {},
			canSave: false,
		})
	})

	it('never lets a user save over values they could not read: a failed read answers no save', async () => {
		axiosGet.mockRejectedValueOnce(new Error('403'))
		expect(await fetchPageSettings('permits', 'prefs')).toEqual({
			values: {},
			canSave: false,
		})
	})
})

describe('templateRecords', () => {
	it('offers the four template categories with readable labels, in enum order', () => {
		expect(templateCategoryOptions()).toEqual([
			{ id: 'government-services', label: 'Government services' },
			{ id: 'internal-operations', label: 'Internal operations' },
			{ id: 'citizen-engagement', label: 'Citizen engagement' },
			{ id: 'field-work', label: 'Field work' },
		])
	})

	it('addresses a record by @self.id, then uuid, then id, and escapes the key', () => {
		expect(
			templateRecordUrl({ '@self': { id: 's-1' }, uuid: 'u-1', id: 'i-1' }),
		).toBe(`${OR_TEMPLATES}/s-1`)
		expect(templateRecordUrl({ uuid: 'u-1', id: 'i-1' })).toBe(
			`${OR_TEMPLATES}/u-1`,
		)
		expect(templateRecordUrl({ id: 'i-1' })).toBe(`${OR_TEMPLATES}/i-1`)
		expect(templateRecordUrl({ uuid: 'a/b c' })).toBe(
			`${OR_TEMPLATES}/a%2Fb%20c`,
		)
	})
})
