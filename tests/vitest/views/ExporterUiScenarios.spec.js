/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * The three exporter-ui scenarios, end to end over the real components:
 * the dialog queues a job with the chosen options and closes, the list
 * polls a running job until its status label reads finished, and a job
 * queued from the dialog appears in the list and is polled.
 *
 * @spec openspec/specs/exporter-ui/spec.md#scenario-submit-an-export
 * @spec openspec/specs/exporter-ui/spec.md#scenario-poll-a-running-job
 * @spec openspec/specs/exporter-ui/spec.md#scenario-reflect-a-new-job
 */

import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const axiosPost = vi.fn()
const axiosGet = vi.fn()
vi.mock('@nextcloud/axios', () => ({
	default: {
		post: (...args) => axiosPost(...args),
		get: (...args) => axiosGet(...args),
	},
}))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))

import ExportDialog from '../../../src/dialogs/ExportDialog.vue'
import ExportJobsList from '../../../src/views/ExportJobsList.vue'

const dialogStubs = {
	CnDialog: {
		emits: ['closing'],
		template: '<div><slot /><slot name="actions" /></div>',
	},
	NcSelect: {
		props: ['options', 'modelValue', 'inputLabel'],
		emits: ['update:modelValue'],
		template:
			'<select :data-label="inputLabel" @change="$emit(\'update:modelValue\', options.find((o) => String(o.value) === $event.target.value))"><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select>',
	},
	NcCheckboxRadioSwitch: {
		props: ['modelValue'],
		template: '<label class="switch"><slot /></label>',
	},
	NcTextField: {
		props: ['modelValue', 'label'],
		emits: ['update:modelValue'],
		template:
			'<input :data-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
	},
}

/**
 * A fetch answer carrying these export jobs.
 *
 * @param {Array<object>} results The jobs.
 * @return {object} The response double.
 */
function answer(results) {
	return { ok: true, json: async () => ({ results }) }
}

/**
 * Let pending promises and the renders after them settle.
 *
 * @param {object} wrapper The mounted wrapper.
 * @return {Promise<void>}
 */
async function settle(wrapper) {
	for (let i = 0; i < 6; i++) {
		await Promise.resolve()
		await wrapper.vm.$nextTick()
	}
}

/**
 * The status cell of the first job row.
 *
 * @param {object} wrapper The mounted list.
 * @return {string} The cell text.
 */
function firstStatus(wrapper) {
	return wrapper.findAll('tbody tr')[0].findAll('td')[2].text()
}

beforeEach(() => {
	axiosPost.mockReset()
	axiosGet.mockReset()
	vi.stubGlobal('fetch', vi.fn())
})

afterEach(() => {
	vi.useRealTimers()
	vi.unstubAllGlobals()
})

describe('exporter-ui: submit an export', () => {
	it('queues a job with the chosen target, visibility, license and version, then closes', async () => {
		axiosGet.mockImplementation((url) => {
			if (url.endsWith('/credentials')) {
				return Promise.resolve({
					data: {
						results: [
							{ id: 'cred-1', name: 'My GitHub', provider: 'github' },
						],
					},
				})
			}
			if (url.endsWith('/versions')) {
				return Promise.resolve({
					data: [
						{
							slug: 'development',
							name: 'Development',
							semver: '1.1.0',
						},
						{ slug: 'production', name: 'Production', semver: '1.0.0' },
					],
				})
			}
			return Promise.resolve({ data: {} })
		})
		axiosPost.mockResolvedValue({ data: { uuid: 'job-9' } })
		const wrapper = mount(ExportDialog, {
			props: { applicationSlug: 'permits' },
			global: { stubs: dialogStubs },
		})
		await settle(wrapper)

		await wrapper.find('[data-label="Target"]').setValue('github')
		await wrapper.find('[data-label="Version"]').setValue('1.0.0')
		await wrapper.find('[data-label="License"]').setValue('MIT')
		await wrapper.find('[data-label="Visibility"]').setValue('public')
		await wrapper.find('[data-label="GitHub organisation"]').setValue('gemeente')
		await wrapper.find('[data-label="Repository name"]').setValue('permits')

		await wrapper.vm.submit()

		const [url, payload] = axiosPost.mock.calls[0]
		expect(url).toBe('/apps/buildiq/api/applications/permits/exports')
		expect(payload).toMatchObject({
			target: 'github',
			applicationVersion: '1.0.0',
			applicationVersionSlug: 'production',
			license: 'MIT',
			githubVisibility: 'public',
			githubOrg: 'gemeente',
			githubRepo: 'permits',
			githubCredentialId: 'cred-1',
		})
		expect(wrapper.emitted('queued')).toEqual([['job-9']])
		expect(wrapper.emitted('close')).toHaveLength(1)
	})
})

describe('exporter-ui: the jobs list', () => {
	const props = { applicationSlug: 'permits', applicationUuid: 'app-1' }

	it('polls a running job and updates its status label until it finishes', async () => {
		vi.useFakeTimers()
		fetch
			.mockResolvedValueOnce(answer([{ status: 'running', target: 'zip' }]))
			.mockResolvedValueOnce(answer([{ status: 'running', target: 'zip' }]))
			.mockResolvedValueOnce(answer([{ status: 'succeeded', target: 'zip' }]))
		const wrapper = mount(ExportJobsList, {
			props,
			global: { stubs: { ExportDialog: true } },
		})
		await settle(wrapper)
		expect(firstStatus(wrapper)).toBe('Running')

		await vi.advanceTimersByTimeAsync(5000)
		await settle(wrapper)
		expect(firstStatus(wrapper)).toBe('Running')

		await vi.advanceTimersByTimeAsync(5000)
		await settle(wrapper)
		expect(firstStatus(wrapper)).toBe('Succeeded')

		await vi.advanceTimersByTimeAsync(30000)
		expect(fetch).toHaveBeenCalledTimes(3)
		wrapper.unmount()
	})

	it('adds a job queued from the dialog and begins polling it', async () => {
		vi.useFakeTimers()
		fetch
			.mockResolvedValueOnce(answer([]))
			.mockResolvedValueOnce(
				answer([
					{ status: 'queued', target: 'zip', applicationVersion: '1.0.0' },
				]),
			)
			.mockResolvedValue(
				answer([
					{
						status: 'running',
						target: 'zip',
						applicationVersion: '1.0.0',
					},
				]),
			)
		const wrapper = mount(ExportJobsList, {
			props,
			global: { stubs: { ExportDialog: true } },
		})
		await settle(wrapper)
		expect(wrapper.findAll('tbody tr')).toHaveLength(0)
		expect(wrapper.vm.poller).toBeNull()

		wrapper.vm.openDialog()
		await wrapper.vm.$nextTick()
		wrapper.findComponent({ name: 'ExportDialog' }).vm.$emit('queued', 'job-9')
		await settle(wrapper)

		expect(wrapper.findAll('tbody tr')).toHaveLength(1)
		expect(firstStatus(wrapper)).toBe('Queued')
		expect(wrapper.vm.poller).not.toBeNull()

		await vi.advanceTimersByTimeAsync(5000)
		await settle(wrapper)
		expect(firstStatus(wrapper)).toBe('Running')
		wrapper.unmount()
	})
})
