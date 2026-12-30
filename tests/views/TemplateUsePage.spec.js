/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The page a Templates store-section card leads to opens the clone dialog for
 * that template, from the section it came from, and goes back on close.
 *
 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock, showWarning, setError } = vi.hoisted(() => ({
	axiosMock: { get: vi.fn(), post: vi.fn() },
	showWarning: vi.fn(),
	setError: vi.fn(),
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path, params = {}) =>
		path.replace('{templateSlug}', params.templateSlug ?? ''),
}))
vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/dialogs', async (importOriginal) => ({
	...(await importOriginal()),
	showWarning,
}))
vi.mock('../../src/modals/CloneTemplateDialog.vue', () => ({
	default: {
		name: 'CloneTemplateDialog',
		props: ['open', 'template', 'github', 'githubRepo', 'remote', 'remoteSlug'],
		emits: ['close', 'submit', 'installed', 'stale'],
		methods: { setError },
		render() {
			return null
		},
	},
}))

const { default: TemplateUsePage } =
	await import('../../src/views/TemplateUsePage.vue')

function factory(params, query) {
	const push = vi.fn()
	const wrapper = mount(TemplateUsePage, {
		global: {
			mocks: {
				$route: { params, query },
				$router: {
					push,
					options: {
						routes: [{ name: 'Templates' }, { name: 'VirtualApps' }],
					},
				},
			},
		},
	})
	return { wrapper, push }
}

describe('TemplateUsePage', () => {
	beforeEach(() => {
		axiosMock.post.mockReset()
		showWarning.mockReset()
	})

	it('opens the dialog for a built-in template and clones it by slug', async () => {
		axiosMock.post.mockResolvedValue({
			data: {
				slug: 'my-intake',
				warnings: [{ message: 'Check the credential' }],
			},
		})
		const { wrapper, push } = factory(
			{ key: 'case-intake' },
			{ source: 'builtin', title: 'Case intake' },
		)
		const dialog = wrapper.findComponent({ name: 'CloneTemplateDialog' })
		expect(dialog.props()).toMatchObject({
			open: true,
			github: false,
			remote: false,
			template: { slug: 'case-intake', title: 'Case intake', description: '' },
		})
		dialog.vm.$emit('submit', { name: 'My intake', slug: 'my-intake' })
		await flushPromises()
		expect(axiosMock.post).toHaveBeenCalledWith(
			'/apps/buildiq/api/applications/from-template/case-intake',
			{ name: 'My intake', slug: 'my-intake' },
		)
		expect(showWarning).toHaveBeenCalledWith('Check the credential')
		expect(push).toHaveBeenCalledWith({
			name: 'VirtualApps',
			params: { slug: 'my-intake' },
		})
	})

	it('installs a catalogue template in store mode', () => {
		const { wrapper } = factory(
			{ key: 'room-booking' },
			{ source: 'catalogue', title: 'Room booking' },
		)
		const dialog = wrapper.findComponent({ name: 'CloneTemplateDialog' })
		expect(dialog.props()).toMatchObject({
			remote: true,
			remoteSlug: 'room-booking',
			github: false,
		})
	})

	it('installs a GitHub app with its repository', () => {
		const { wrapper } = factory(
			{ key: 'timesheets' },
			{ source: 'github', owner: 'acme', repo: 'timesheets-app' },
		)
		const dialog = wrapper.findComponent({ name: 'CloneTemplateDialog' })
		expect(dialog.props()).toMatchObject({
			github: true,
			githubRepo: { owner: 'acme', repo: 'timesheets-app' },
			template: { title: 'timesheets' },
		})
	})

	it('treats an unknown source as built-in and goes back to Templates on close', async () => {
		const { wrapper, push } = factory({ key: 'x' }, { source: 'elsewhere' })
		const dialog = wrapper.findComponent({ name: 'CloneTemplateDialog' })
		expect(dialog.props()).toMatchObject({
			github: false,
			remote: false,
			githubRepo: null,
		})
		dialog.vm.$emit('close')
		await flushPromises()
		expect(push).toHaveBeenCalledWith({ name: 'Templates' })
		expect(dialog.props('open')).toBe(false)
	})

	it('names a slug collision in the dialog', async () => {
		axiosMock.post.mockRejectedValue({
			response: {
				status: 409,
				data: { error: 'slug_collision', detail: 'taken' },
			},
		})
		const { wrapper } = factory({ key: 'case-intake' }, {})
		const dialog = wrapper.findComponent({ name: 'CloneTemplateDialog' })
		dialog.vm.$emit('submit', { name: 'A', slug: 'taken' })
		await flushPromises()
		expect(setError).toHaveBeenCalledWith(expect.stringContaining('slug'))
	})
})
