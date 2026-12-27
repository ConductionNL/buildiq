/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for `src/views/VersionHistory.vue` — the version-history
 * sibling panel rendering ApplicationVersion rows + the rollback flow.
 *
 * Covers four scenarios called out in REQ-OBR-008 (version-history panel)
 * and REQ-OBR-009 (rollback action):
 *   - lists rows fetched from the app's versions endpoint (newest first,
 *     rows whose `application` relation names another app dropped)
 *   - clicking "Roll back" opens the RollbackConfirmModal seeded with the row
 *   - Cancel inside the modal closes it and emits nothing
 *   - Confirm emits `rollback` with the chosen version blob
 *
 * The RollbackConfirmModal is rendered as a stub (declared inline via
 * vi.mock) so we can probe its open prop + buttons without dragging in
 * @nextcloud/vue.
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

// Mock axios so the component never hits the network. The fn is allocated
// inside vi.hoisted so it's available when vi.mock's factory runs (vi.mock
// is hoisted above the import statements by vitest).
const { axiosGetMock } = vi.hoisted(() => ({ axiosGetMock: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({
	default: { get: axiosGetMock },
}))

vi.mock('@nextcloud/router', () => ({
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (match, key) => params[key] ?? match),
}))

// RollbackConfirmModal — replace with a transparent stub so we can read
// :open and click the inner buttons by class. The stub re-emits the parent
// contract verbatim.
//
// Vue 3 render-function contract, which differs from Vue 2 on three points
// this stub used to rely on:
//   - `h` is no longer passed as the render argument; it is imported from
//     `vue`. The import happens inside the factory because vitest hoists
//     `vi.mock` above the file's own imports.
//   - vnode data is flat: `attrs: { 'data-open': … }` becomes a top-level
//     key, otherwise it renders a literal `attrs` attribute and
//     `attributes('data-open')` reads undefined.
//   - listeners are `onClick`, not `on: { click }`.
vi.mock('../../../src/modals/RollbackConfirmModal.vue', async () => {
	const { h } = await import('vue')
	return {
		default: {
			name: 'RollbackConfirmModal',
			props: ['open', 'version'],
			emits: ['confirm', 'cancel', 'update:open'],
			render() {
				return h(
					'div',
					{
						class: 'rollback-confirm-modal-stub',
						'data-open': this.open ? 'true' : 'false',
					},
					[
						h(
							'button',
							{
								class: 'rollback-confirm-modal-stub__confirm',
								onClick: () => this.$emit('confirm', this.version),
							},
							'Confirm',
						),
						h(
							'button',
							{
								class: 'rollback-confirm-modal-stub__cancel',
								onClick: () => this.$emit('cancel'),
							},
							'Cancel',
						),
					],
				)
			},
		},
	}
})

import VersionHistory from '../../../src/views/VersionHistory.vue'

/**
 * Wait one micro-tick + Vue render cycle so the async fetch resolves.
 *
 * @param wrapper The vue-test-utils mount wrapper.
 * @return Promise<void>
 */
async function flushFetch(wrapper) {
	await Promise.resolve()
	await wrapper.vm.$nextTick()
	await Promise.resolve()
	await wrapper.vm.$nextTick()
}

describe('VersionHistory — REQ-OBR-008 / REQ-OBR-009', () => {
	const APP_UUID = 'app-uuid-1'

	beforeEach(() => {
		axiosGetMock.mockReset()
	})

	it('lists versions newest-first and renders one row per ApplicationVersion', async () => {
		axiosGetMock.mockResolvedValueOnce({
			data: {
				results: [
					{
						'@self': { id: 'snap-old' },
						application: APP_UUID,
						version: '1.0.0',
						publishedAt: '2026-05-01T10:00:00Z',
						publishedBy: 'alice',
						manifest: { v: 1 },
					},
					{
						'@self': { id: 'snap-new' },
						application: APP_UUID,
						version: '1.1.0',
						publishedAt: '2026-05-05T10:00:00Z',
						publishedBy: 'bob',
						manifest: { v: 2 },
					},
					// A snapshot for a DIFFERENT application — must be filtered
					// out client-side per the IDOR defence-in-depth.
					{
						'@self': { id: 'snap-foreign' },
						application: 'app-uuid-2',
						version: '9.9.9',
						publishedAt: '2026-06-01T10:00:00Z',
						manifest: { leaked: true },
					},
				],
			},
		})

		const wrapper = mount(VersionHistory, {
			propsData: {
				appSlug: 'hello-world',
				applicationUuid: APP_UUID,
				currentVersionUuid: 'snap-new',
			},
		})
		await flushFetch(wrapper)

		const rows = wrapper.findAll('.version-history__row')
		expect(rows.length).toBe(2)
		// Newest first.
		expect(rows.at(0).text()).toContain('1.1.0')
		expect(rows.at(1).text()).toContain('1.0.0')
		// Foreign snapshot must not appear.
		expect(wrapper.text()).not.toContain('9.9.9')
		expect(wrapper.text()).not.toContain('leaked')
	})

	it('clicking Roll back opens the RollbackConfirmModal seeded with the row', async () => {
		axiosGetMock.mockResolvedValueOnce({
			data: {
				results: [
					{
						'@self': { id: 'snap-1' },
						application: APP_UUID,
						version: '1.0.0',
						publishedAt: '2026-05-01T10:00:00Z',
						publishedBy: 'alice',
						manifest: { v: 1 },
					},
				],
			},
		})

		const wrapper = mount(VersionHistory, {
			propsData: { appSlug: 'hello-world', applicationUuid: APP_UUID },
		})
		await flushFetch(wrapper)

		// Initially closed.
		const modal = wrapper.find('.rollback-confirm-modal-stub')
		expect(modal.exists()).toBe(true)
		expect(modal.attributes('data-open')).toBe('false')

		// Find the danger button (Rollback) by class.
		const rollbackBtn = wrapper.find('.version-history__btn--danger')
		expect(rollbackBtn.exists()).toBe(true)
		await rollbackBtn.trigger('click')
		await wrapper.vm.$nextTick()

		expect(
			wrapper.find('.rollback-confirm-modal-stub').attributes('data-open'),
		).toBe('true')
		// rollbackTarget is seeded with the row's blob.
		expect(wrapper.vm.rollbackTarget).toMatchObject({
			uuid: 'snap-1',
			version: '1.0.0',
			manifest: { v: 1 },
		})
	})

	it("Cancel inside the modal dismisses it and emits no 'rollback'", async () => {
		axiosGetMock.mockResolvedValueOnce({
			data: {
				results: [
					{
						'@self': { id: 'snap-1' },
						application: APP_UUID,
						version: '1.0.0',
						publishedAt: '2026-05-01T10:00:00Z',
						manifest: { v: 1 },
					},
				],
			},
		})

		const wrapper = mount(VersionHistory, {
			propsData: { appSlug: 'hello-world', applicationUuid: APP_UUID },
		})
		await flushFetch(wrapper)

		await wrapper.find('.version-history__btn--danger').trigger('click')
		await wrapper.vm.$nextTick()
		expect(
			wrapper.find('.rollback-confirm-modal-stub').attributes('data-open'),
		).toBe('true')

		await wrapper.find('.rollback-confirm-modal-stub__cancel').trigger('click')
		await wrapper.vm.$nextTick()
		expect(
			wrapper.find('.rollback-confirm-modal-stub').attributes('data-open'),
		).toBe('false')
		// No `rollback` event emitted on cancel.
		expect(wrapper.emitted('rollback')).toBeFalsy()
		// Target cleared so the next open isn't pre-seeded with the prior pick.
		expect(wrapper.vm.rollbackTarget).toBeNull()
	})

	it("Confirm emits 'rollback' with the chosen version blob (PUT-rollback contract)", async () => {
		axiosGetMock.mockResolvedValueOnce({
			data: {
				results: [
					{
						'@self': { id: 'snap-1' },
						application: APP_UUID,
						version: '1.0.0',
						publishedAt: '2026-05-01T10:00:00Z',
						manifest: { v: 1, pages: [] },
					},
				],
			},
		})

		const wrapper = mount(VersionHistory, {
			propsData: { appSlug: 'hello-world', applicationUuid: APP_UUID },
		})
		await flushFetch(wrapper)

		await wrapper.find('.version-history__btn--danger').trigger('click')
		await wrapper.vm.$nextTick()

		await wrapper.find('.rollback-confirm-modal-stub__confirm').trigger('click')
		await wrapper.vm.$nextTick()

		// `rollback` emitted with the seeded target — the parent component is
		// responsible for issuing the PUT-to-rollback-endpoint side-effect.
		expect(wrapper.emitted('rollback')).toBeTruthy()
		const payload = wrapper.emitted('rollback')[0][0]
		expect(payload).toMatchObject({
			uuid: 'snap-1',
			version: '1.0.0',
			manifest: { v: 1, pages: [] },
		})
		// Modal closed after confirm.
		expect(
			wrapper.find('.rollback-confirm-modal-stub').attributes('data-open'),
		).toBe('false')
	})

	it('loads rows from the slug endpoint only and never filters on applicationUuid', async () => {
		// Rows carry no `applicationUuid`; filtering on it would hide all of them.
		axiosGetMock.mockResolvedValueOnce({
			data: [
				{
					uuid: 'v-1',
					name: 'Alpha',
					slug: 'alpha',
					semver: '1.0.0',
					status: 'draft',
				},
				{
					uuid: 'v-2',
					name: 'Beta',
					slug: 'beta',
					semver: '1.1.0',
					status: 'production',
				},
			],
		})

		const wrapper = mount(VersionHistory, {
			propsData: {
				appSlug: 'hello-world',
				applicationUuid: 'some-other-uuid',
			},
		})
		await flushFetch(wrapper)

		expect(axiosGetMock).toHaveBeenCalledTimes(1)
		const urls = axiosGetMock.mock.calls.map((call) => String(call[0]))
		expect(urls).toEqual(['/apps/buildiq/api/applications/hello-world/versions'])
		expect(urls.join(' ')).not.toContain(
			'/apps/openregister/api/objects/buildiq/application-version',
		)
		expect(wrapper.findAll('.version-history__row').length).toBe(2)
	})
})
