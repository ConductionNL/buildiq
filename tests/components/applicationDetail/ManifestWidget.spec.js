// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/*
 * Vitest unit tests for ManifestWidget.vue (layered-versioned-app-deltas).
 *
 * The widget surfaces the three manifest customization layers (Base / Admin /
 * Your delta) and the per-user create/edit/reset affordances. These tests
 * verify: the three layers render; the "Create override" affordance shows only
 * when the app allows user overrides and the caller has none yet; Edit + Reset
 * show once a user delta exists; and "View versions" emits open-detail.
 *
 * axios + router are mocked so the component never hits the network.
 *
 * @spec openspec/specs/application-delta-layers-ui/spec.md#scenario-widget-shows-admin-and-user-layers
 * @spec openspec/specs/application-delta-layers-ui/spec.md#scenario-create-override-affordance-when-none-exists
 * @spec openspec/specs/application-delta-layers-ui/spec.md#scenario-user-layer-hidden-when-overrides-disabled
 * @spec openspec/specs/application-delta-layers-ui/spec.md#scenario-create-override-modal-writes-an-empty-user-delta
 */

import { shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosGetMock, axiosPutMock, axiosDeleteMock } = vi.hoisted(() => ({
	axiosGetMock: vi.fn(),
	axiosPutMock: vi.fn(),
	axiosDeleteMock: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({
	default: { get: axiosGetMock, put: axiosPutMock, delete: axiosDeleteMock },
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path, params) => {
		let out = path
		Object.entries(params || {}).forEach(([k, v]) => {
			out = out.replace(`{${k}}`, v)
		})
		return out
	},
}))

import ManifestWidget from '../../../src/components/applicationDetail/widgets/ManifestWidget.vue'

const stubs = {
	NcButton: {
		template:
			'<button class="ncbtn" @click="$emit(\'click\')"><slot /></button>',
	},
	NcLoadingIcon: { template: '<span class="ncloading" />' },
}

/*
 * Drain the pending async work AND the render that follows it.
 *
 * Vue 2 flushed its watcher queue from the same microtask that `nextTick()`
 * resolved on, so `await Promise.resolve(); await $nextTick()` was enough to
 * see the DOM produced by a fetch that settled during `mounted()`. Vue 3's
 * scheduler chains an extra promise hop (`currentFlushPromise = p.then(flushJobs)`),
 * so the component state was already updated while the DOM still showed the
 * loading branch — the assertions read a one-frame-stale render.
 *
 * A macrotask boundary drains the whole microtask queue regardless of how
 * many hops the scheduler takes, so this is stable rather than tick-counted.
 */
async function flush(wrapper) {
	await new Promise((resolve) => setTimeout(resolve, 0))
	await wrapper.vm.$nextTick()
}

describe('ManifestWidget', () => {
	beforeEach(() => {
		axiosGetMock.mockReset()
		axiosPutMock.mockReset()
		axiosDeleteMock.mockReset()
		axiosGetMock.mockResolvedValue({
			data: { allowed: false, exists: false, versionUuid: null },
		})
	})

	it('renders the three customization layers', async () => {
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: false,
			},
			stubs,
		})
		await flush(wrapper)
		const text = wrapper.text()
		expect(text).toContain('Base')
		expect(text).toContain('Admin delta')
		expect(text).toContain('Your delta')
	})

	it('shows "Create override" only when allowed and no user delta exists', async () => {
		axiosGetMock.mockResolvedValue({
			data: { allowed: true, exists: false, versionUuid: null },
		})
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: true,
			},
			stubs,
		})
		await flush(wrapper)
		expect(wrapper.text()).toContain('Create override')
		expect(wrapper.text()).not.toContain('Reset')
	})

	it('shows Edit + Reset once a user delta exists', async () => {
		axiosGetMock.mockResolvedValue({
			data: { allowed: true, exists: true, versionUuid: 'u1' },
		})
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: true,
			},
			stubs,
		})
		await flush(wrapper)
		expect(wrapper.text()).toContain('Edit')
		expect(wrapper.text()).toContain('Reset')
		expect(wrapper.text()).not.toContain('Create override')
	})

	it('shows a Disabled badge when the app does not allow user overrides', async () => {
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'intake-tracker',
				isHybrid: false,
				allowUserOverrides: false,
			},
			stubs,
		})
		await flush(wrapper)
		expect(wrapper.text()).toContain('Disabled')
		expect(wrapper.text()).not.toContain('Create override')
	})

	it('emits open-detail when "View versions" is clicked', async () => {
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: false,
			},
			stubs,
		})
		await flush(wrapper)
		await wrapper.find('.ob-manifest-widget__view-all').trigger('click')
		expect(wrapper.emitted('open-detail')).toBeTruthy()
	})

	it('PUTs an empty delta and refetches on "Create override"', async () => {
		axiosGetMock.mockResolvedValue({
			data: { allowed: true, exists: false, versionUuid: null },
		})
		axiosPutMock.mockResolvedValue({ data: { versionUuid: 'new' } })
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: true,
			},
			stubs,
		})
		await flush(wrapper)
		await wrapper.vm.createOverride()
		expect(axiosPutMock).toHaveBeenCalledWith(
			'/apps/buildiq/api/app-overrides/opencatalogi/user',
			{},
		)
		expect(wrapper.emitted('changed')).toBeTruthy()
	})

	it('reads the override count from user-deltas, and hides it on a failure', async () => {
		axiosGetMock.mockImplementation((url) =>
			Promise.resolve({
				data: url.endsWith('/user-deltas')
					? { total: 4 }
					: { allowed: true, exists: true, versionUuid: 'v1' },
			}),
		)
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: true,
			},
			stubs,
		})
		await flush(wrapper)
		expect(axiosGetMock).toHaveBeenCalledWith(
			'/apps/buildiq/api/app-overrides/opencatalogi/user-deltas',
		)
		expect(wrapper.vm.userOverrideCount).toBe(4)
		expect(wrapper.vm.userDelta).toEqual({
			allowed: true,
			exists: true,
			versionUuid: 'v1',
		})

		axiosGetMock.mockResolvedValue({ data: { total: 'x' } })
		await wrapper.vm.loadOverrideCount()
		expect(wrapper.vm.userOverrideCount).toBe(0)

		axiosGetMock.mockRejectedValue(new Error('403'))
		await wrapper.vm.loadOverrideCount()
		expect(wrapper.vm.userOverrideCount).toBe(null)
		await wrapper.vm.loadUserDelta()
		expect(wrapper.vm.userDelta).toEqual({
			allowed: false,
			exists: false,
			versionUuid: null,
		})
		expect(wrapper.vm.userLoading).toBe(false)
	})

	it('DELETEs the delta on reset, and reports a failed create or reset', async () => {
		axiosGetMock.mockResolvedValue({
			data: { allowed: true, exists: true, versionUuid: 'v1' },
		})
		axiosDeleteMock.mockResolvedValueOnce({ data: {} })
		const wrapper = shallowMount(ManifestWidget, {
			propsData: {
				appSlug: 'opencatalogi',
				isHybrid: true,
				allowUserOverrides: true,
			},
			stubs,
		})
		await flush(wrapper)
		await wrapper.vm.resetOverride()
		expect(axiosDeleteMock).toHaveBeenCalledWith(
			'/apps/buildiq/api/app-overrides/opencatalogi/user',
		)
		expect(wrapper.emitted('changed')).toHaveLength(1)

		axiosDeleteMock.mockRejectedValueOnce({
			response: { data: { detail: 'locked' } },
		})
		await wrapper.vm.resetOverride()
		expect(wrapper.vm.error).toBe('Could not reset your override: locked')

		axiosPutMock.mockRejectedValueOnce(new Error('nope'))
		await wrapper.vm.createOverride()
		expect(wrapper.vm.error).toBe('Could not create your override')
		expect(wrapper.vm.creating).toBe(false)
		expect(wrapper.emitted('changed')).toHaveLength(1)
	})
})
