/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * VersionHistory as the maintainer cockpit (version-lifecycle-ui): Edit is
 * for editors only, Release is for owners only and only on a draft, a release
 * that fails shows the error and leaves the production marker where it was,
 * and archived versions stay out of the list.
 *
 * The server side of Release (which row holds the production role after it)
 * is not tested here; the panel is tested for what it posts, emits and shows.
 *
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-edit-is-hidden-for-viewers
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-release-is-owner-only-in-the-ui
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-release-failure-surfaces-an-error-and-does-not-silently-double-produce
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-archived-versions-are-hidden-by-default
 */

import { shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock, showErrorMock, showSuccessMock } = vi.hoisted(() => ({
	axiosMock: { get: vi.fn(), post: vi.fn() },
	showErrorMock: vi.fn(),
	showSuccessMock: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: showErrorMock,
	showSuccess: showSuccessMock,
}))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (_, k) => params[k]),
}))

import VersionHistory from '../../../src/views/VersionHistory.vue'

const ROWS = [
	{ id: 'v-old', slug: 'v1', name: 'Version 1', status: 'published' },
	{ id: 'v-new', slug: 'v2', name: 'Version 2', status: 'draft' },
	{ id: 'v-gone', slug: 'v0', name: 'Version 0', status: 'archived' },
]

/**
 * Mount the panel with the rows loaded.
 *
 * @param {object} props Role props: canEdit and canRelease.
 * @return {Promise<object>} The wrapper.
 */
async function mountPanel(props = {}) {
	axiosMock.get.mockResolvedValue({ data: ROWS })
	const wrapper = shallowMount(VersionHistory, {
		props: { appSlug: 'permits', currentVersionUuid: 'v-old', ...props },
		global: { stubs: { 'router-link': true } },
	})
	await wrapper.vm.refresh()
	return wrapper
}

/**
 * Every Release button in the list.
 *
 * @param {object} wrapper The mounted panel.
 * @return {Array<object>} The button wrappers.
 */
function releaseButtons(wrapper) {
	return wrapper.findAll('button').filter((b) => b.text() === 'Release')
}

describe('VersionHistory lifecycle', () => {
	beforeEach(() => {
		axiosMock.get.mockReset()
		axiosMock.post.mockReset()
		showErrorMock.mockReset()
		showSuccessMock.mockReset()
	})

	it('shows no Edit affordance to a viewer', async () => {
		const wrapper = await mountPanel({ canEdit: false })

		expect(wrapper.findAll('router-link-stub')).toHaveLength(0)
		expect(wrapper.findAll('.version-history__row')).toHaveLength(2)
	})

	it('shows an Edit link on every row to an editor', async () => {
		const wrapper = await mountPanel({ canEdit: true })

		expect(wrapper.findAll('router-link-stub')).toHaveLength(2)
	})

	it('hides Release from an editor who is not an owner', async () => {
		const wrapper = await mountPanel({ canEdit: true, canRelease: false })

		expect(releaseButtons(wrapper)).toHaveLength(0)
	})

	it('shows Release to an owner on the draft only, not on the published production row', async () => {
		const wrapper = await mountPanel({ canEdit: true, canRelease: true })
		const rows = wrapper.findAll('.version-history__row')

		expect(releaseButtons(wrapper)).toHaveLength(1)
		expect(rows[0].text()).not.toContain('Release')
		expect(rows[1].text()).toContain('Release')
	})

	it('posts the release for the draft, emits released and reloads the list', async () => {
		const wrapper = await mountPanel({ canEdit: true, canRelease: true })
		axiosMock.post.mockResolvedValue({ data: {} })
		const loadsBefore = axiosMock.get.mock.calls.length
		await releaseButtons(wrapper)[0].trigger('click')
		await vi.waitFor(() => expect(wrapper.emitted('released')).toHaveLength(1))

		expect(axiosMock.post).toHaveBeenCalledWith(
			'/apps/buildiq/api/applications/permits/versions/v2/release',
			{},
		)
		expect(showSuccessMock).toHaveBeenCalledTimes(1)
		expect(axiosMock.get.mock.calls.length).toBe(loadsBefore + 1)
	})

	it('shows the error and keeps the prior production row when the release fails', async () => {
		const wrapper = await mountPanel({ canEdit: true, canRelease: true })
		axiosMock.post.mockRejectedValue({
			response: { status: 500, data: { detail: 'boom' } },
			message: 'x',
		})
		await releaseButtons(wrapper)[0].trigger('click')
		await vi.waitFor(() => expect(showErrorMock).toHaveBeenCalledTimes(1))

		expect(showErrorMock.mock.calls[0][0]).toContain('boom')
		expect(wrapper.emitted('released')).toBeUndefined()
		expect(showSuccessMock).not.toHaveBeenCalled()
		const production = wrapper.findAll('.version-history__row--current')
		expect(production).toHaveLength(1)
		expect(production[0].text()).toContain('Version 1')
	})

	it('leaves an archived version out of the list', async () => {
		const wrapper = await mountPanel({ canEdit: true })
		const text = wrapper.find('.version-history__list').text()

		expect(text).toContain('Version 1')
		expect(text).toContain('Version 2')
		expect(text).not.toContain('Version 0')
	})
})
