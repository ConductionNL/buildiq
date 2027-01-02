/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * The version list of an app: the production row is marked, Edit opens the
 * designer scoped to the version and is hidden from viewers, and a failed
 * release shows an error and leaves production where it was.
 *
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-edit-a-version-opens-the-designer-with-the-version-param
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-edit-is-hidden-for-viewers
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-production-version-is-marked
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-release-failure-surfaces-an-error-and-does-not-silently-double-produce
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock, dialogs } = vi.hoisted(() => ({
	axiosMock: { get: vi.fn(), post: vi.fn() },
	dialogs: { showError: vi.fn(), showSuccess: vi.fn() },
}))
vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/dialogs', () => dialogs)
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (_, k) => params[k]),
}))

import VersionHistory from '../../../src/views/VersionHistory.vue'

const ROWS = [
	{
		id: 'v1',
		slug: 'production',
		application: 'app-1',
		semver: '1.0.0',
		status: 'published',
	},
	{
		id: 'v2',
		slug: 'draft-2',
		application: 'app-1',
		semver: '1.1.0',
		status: 'draft',
	},
]

/** A router link that keeps the location it was given as a data attribute. */
const RouterLinkStub = {
	props: ['to'],
	template: '<a class="rl" :data-to="JSON.stringify(to)"><slot /></a>',
}

/**
 * Mount the version list of the app `permits`.
 *
 * @param {object} role `{ canEdit, canRelease }` as the versions tab passes them.
 * @return {Promise<object>} The wrapper, once both rows are listed.
 */
async function listFor(role) {
	axiosMock.get.mockResolvedValue({ data: ROWS })
	const wrapper = mount(VersionHistory, {
		propsData: {
			appSlug: 'permits',
			applicationUuid: 'app-1',
			currentVersionUuid: 'v1',
			...role,
		},
		global: { stubs: { RouterLink: RouterLinkStub } },
	})
	await vi.waitFor(() => expect(wrapper.vm.versions).toHaveLength(2))
	await wrapper.vm.$nextTick()
	return wrapper
}

describe('version-lifecycle-ui: version list scenarios', () => {
	beforeEach(() => {
		axiosMock.get.mockReset()
		axiosMock.post.mockReset()
		dialogs.showError.mockReset()
		dialogs.showSuccess.mockReset()
	})

	it('Edit on draft-2 opens the designer with the version param', async () => {
		const wrapper = await listFor({ canEdit: true, canRelease: false })

		const targets = wrapper
			.findAll('a.rl')
			.map((a) => JSON.parse(a.attributes('data-to')))
		const draft = targets.find(
			(to) => to.query && to.query._version === 'draft-2',
		)

		expect(draft).toBeDefined()
		expect(draft.params).toEqual({ slug: 'permits' })
		// Production is edited at its canonical route, with no version param.
		expect(targets.some((to) => !to.query || !to.query._version)).toBe(true)
	})

	it('shows no Edit link to a viewer', async () => {
		const wrapper = await listFor({ canEdit: false, canRelease: false })

		expect(wrapper.findAll('a.rl')).toHaveLength(0)
		expect(
			wrapper.findAll('button').filter((b) => b.text() === 'Edit'),
		).toHaveLength(0)
	})

	it('marks only the production row as Production', async () => {
		const wrapper = await listFor({ canEdit: false, canRelease: false })

		const marked = wrapper.findAll('.version-history__badge--production')
		expect(marked).toHaveLength(1)
		expect(marked[0].text()).toBe('Production')
		expect(wrapper.vm.isProduction(ROWS[0])).toBe(true)
		expect(wrapper.vm.isProduction(ROWS[1])).toBe(false)
	})

	it('a failed release shows an error and leaves the production marker', async () => {
		axiosMock.post.mockRejectedValue(new Error('release refused'))
		const wrapper = await listFor({ canEdit: true, canRelease: true })

		const release = wrapper
			.findAll('button')
			.filter((b) => b.text() === 'Release')
		expect(release).toHaveLength(1)
		await release[0].trigger('click')
		await vi.waitFor(() => expect(dialogs.showError).toHaveBeenCalledTimes(1))

		expect(dialogs.showSuccess).not.toHaveBeenCalled()
		expect(wrapper.emitted('released')).toBeUndefined()
		const marked = wrapper.findAll('.version-history__badge--production')
		expect(marked).toHaveLength(1)
		expect(wrapper.vm.isProduction(ROWS[0])).toBe(true)
	})
})
