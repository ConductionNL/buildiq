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
			return this.$slots.extraActions?.()
		},
	},
}))
vi.mock('../../src/components/store/TemplateCardManage.vue', () => ({
	default: {
		name: 'TemplateCardManage',
		props: ['template', 'categoryOptions'],
		emits: ['updated', 'deleted'],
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
		axiosMock.get.mockReset()
		axiosMock.get.mockResolvedValue({ data: { results: [] } })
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

	it('stays on the new app when the dialog closes right after an install', async () => {
		const { wrapper, push } = factory({ key: 'x' }, { source: 'catalogue' })
		const dialog = wrapper.findComponent({ name: 'CloneTemplateDialog' })
		dialog.vm.$emit('installed', { slug: 'new-app' })
		dialog.vm.$emit('close')
		await flushPromises()
		expect(push).toHaveBeenCalledTimes(1)
		expect(push).not.toHaveBeenCalledWith({ name: 'Templates' })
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

	it('offers the manage actions for the record of a built-in template', async () => {
		const record = { id: 'r1', slug: 'permit-pack', isSeeded: false, owner: 'a' }
		axiosMock.get.mockResolvedValue({
			data: { results: [{ id: 'r0', slug: 'other' }, record] },
		})
		const { wrapper, push } = factory(
			{ key: 'permit-pack' },
			{ source: 'builtin' },
		)
		await flushPromises()
		expect(axiosMock.get).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/buildiq/application-template',
			{ params: { slug: 'permit-pack', _limit: 1 } },
		)
		const manage = wrapper.findComponent({ name: 'TemplateCardManage' })
		expect(manage.props('template')).toEqual(record)
		expect(manage.props('categoryOptions').map((o) => o.id)).toEqual([
			'government-services',
			'internal-operations',
			'citizen-engagement',
			'field-work',
		])
		manage.vm.$emit('updated', { ...record, title: 'Renamed' })
		await flushPromises()
		expect(
			wrapper.findComponent({ name: 'TemplateCardManage' }).props('template')
				.title,
		).toBe('Renamed')
		manage.vm.$emit('deleted', 'r1')
		await flushPromises()
		expect(push).toHaveBeenCalledWith({ name: 'Templates' })
	})

	it('leaves the manage actions out without a matching record or for other sources', async () => {
		axiosMock.get.mockResolvedValue({ data: { results: [{ slug: 'other' }] } })
		const builtin = factory({ key: 'permit-pack' }, { source: 'builtin' })
		await flushPromises()
		expect(
			builtin.wrapper.findComponent({ name: 'TemplateCardManage' }).exists(),
		).toBe(false)

		axiosMock.get.mockReset()
		const github = factory({ key: 'x' }, { source: 'github', owner: 'o' })
		await flushPromises()
		expect(axiosMock.get).not.toHaveBeenCalled()
		expect(
			github.wrapper.findComponent({ name: 'TemplateCardManage' }).exists(),
		).toBe(false)
	})

	it('leaves the manage actions out when the record cannot be read', async () => {
		axiosMock.get.mockRejectedValue(new Error('offline'))
		const { wrapper } = factory({ key: 'permit-pack' }, { source: 'builtin' })
		await flushPromises()
		expect(wrapper.findComponent({ name: 'TemplateCardManage' }).exists()).toBe(
			false,
		)
	})
})
