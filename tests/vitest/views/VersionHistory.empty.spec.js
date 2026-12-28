/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * VersionHistory empty state (openbuild-runtime, 'History panel is empty for
 * a never-published Application'): a draft app with no ApplicationVersion
 * rows shows the empty state, and the empty fetch logs no console error.
 */

import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosGetMock } = vi.hoisted(() => ({ axiosGetMock: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({
	default: { get: axiosGetMock },
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (match, key) => params[key] ?? match),
}))

import VersionHistory from '../../../src/views/VersionHistory.vue'

async function flushFetch(wrapper) {
	for (let i = 0; i < 3; i++) {
		await Promise.resolve()
		await wrapper.vm.$nextTick()
	}
}

describe('VersionHistory empty state', () => {
	let consoleError

	beforeEach(() => {
		axiosGetMock.mockReset()
		consoleError = vi.spyOn(console, 'error').mockImplementation(() => {})
	})

	afterEach(() => {
		consoleError.mockRestore()
	})

	// @spec openspec/specs/openbuild-runtime/spec.md#scenario-history-panel-is-empty-for-a-never-published-application
	it('shows the empty state for a draft app with no versions and logs no error', async () => {
		axiosGetMock.mockResolvedValueOnce({ data: { results: [] } })

		const wrapper = mount(VersionHistory, {
			propsData: { appSlug: 'fresh-draft', applicationUuid: 'app-uuid-1' },
		})
		await flushFetch(wrapper)

		expect(axiosGetMock).toHaveBeenCalledTimes(1)
		expect(wrapper.findAll('.version-history__row')).toHaveLength(0)
		expect(wrapper.find('.version-history__empty').text()).toContain(
			'No versions yet. Create a draft to start a new version.',
		)
		expect(consoleError).not.toHaveBeenCalled()
	})
})
