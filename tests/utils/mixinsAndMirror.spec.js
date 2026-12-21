/*
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for mirrorVersionLoad, the application picker mixin, the
 * schema list cache mixin and the global directive registration.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref, watch } from 'vue'

const { axiosGet } = vi.hoisted(() => ({ axiosGet: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get: axiosGet } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
vi.mock('floating-vue', () => ({ VTooltip: { name: 'tooltip-directive' } }))
vi.mock('floating-vue/dist/style.css', () => ({}))

import { applicationPickerMixin } from '../../src/mixins/applicationPicker.js'
import { schemaListCacheMixin } from '../../src/mixins/schemaListCache.js'
import { registerDirectives } from '../../src/registerDirectives.js'
import { mirrorVersionLoad } from '../../src/utils/mirrorVersionLoad.js'

beforeEach(() => {
	axiosGet.mockReset()
})

/**
 * A stand-in component instance whose `$watch` is Vue's own watch, and which
 * counts the watchers still running.
 *
 * @return {object} the instance.
 */
function fakeVm() {
	const vm = {
		applicationVersion: null,
		versionLoading: true,
		versionError: null,
		active: 0,
		$watch(source, callback) {
			vm.active += 1
			const stop = watch(source, callback)
			return () => {
				vm.active -= 1
				stop()
			}
		},
	}
	return vm
}

describe('mirrorVersionLoad', () => {
	it('follows the resolved version and the loading flag while the fetch runs', async () => {
		const vm = fakeVm()
		const version = {
			applicationVersion: ref(null),
			loading: ref(true),
			error: ref(null),
		}
		mirrorVersionLoad(vm, version)

		version.applicationVersion.value = { slug: 'v1' }
		await nextTick()

		expect(vm.applicationVersion).toEqual({ slug: 'v1' })
		expect(vm.versionLoading).toBe(true)
		expect(vm.versionError).toBeNull()
		expect(vm.active).toBe(2)
	})

	it('copies the error once loading ends and leaves no watcher behind', async () => {
		const vm = fakeVm()
		const version = {
			applicationVersion: ref(null),
			loading: ref(true),
			error: ref(null),
		}
		mirrorVersionLoad(vm, version)

		version.error.value = new Error('gone')
		version.loading.value = false
		await nextTick()

		expect(vm.versionLoading).toBe(false)
		expect(vm.versionError).toBe(version.error.value)
		expect(vm.active).toBe(0)

		version.applicationVersion.value = { slug: 'late' }
		version.error.value = new Error('later')
		await nextTick()
		expect(vm.applicationVersion).toBeNull()
		expect(vm.versionError.message).toBe('gone')
	})
})

describe('applicationPickerMixin', () => {
	const context = () => ({
		...applicationPickerMixin.data(),
		errorMessage: 'old',
	})

	it('starts with no applications and nothing loading', () => {
		expect(applicationPickerMixin.data()).toEqual({
			loadingApplications: false,
			applications: [],
		})
	})

	it('loads the caller applications from an envelope or a bare list and clears the error', async () => {
		const vm = context()
		axiosGet.mockResolvedValueOnce({ data: { results: [{ slug: 'a' }] } })
		const pending = applicationPickerMixin.methods.fetchApplications.call(vm)
		expect(vm.loadingApplications).toBe(true)
		expect(vm.errorMessage).toBe('')
		await pending
		expect(vm.applications).toEqual([{ slug: 'a' }])
		expect(vm.loadingApplications).toBe(false)
		expect(axiosGet).toHaveBeenCalledWith('/apps/buildiq/api/applications')

		axiosGet.mockResolvedValueOnce({ data: [{ slug: 'b' }] })
		await applicationPickerMixin.methods.fetchApplications.call(vm)
		expect(vm.applications).toEqual([{ slug: 'b' }])
	})

	it('names the failure and stops loading when the read fails', async () => {
		const vm = context()
		axiosGet.mockRejectedValueOnce(new Error('500'))
		await applicationPickerMixin.methods.fetchApplications.call(vm)
		expect(vm.errorMessage).toBe('Could not load applications.')
		expect(vm.loadingApplications).toBe(false)
		expect(vm.applications).toEqual([])
	})
})

describe('schemaListCacheMixin', () => {
	const { loadSchemas, schemasOf, fieldsOf } = schemaListCacheMixin.methods

	/**
	 * A builder instance over the mixin's methods and data.
	 *
	 * @param {?object} picker the register picker.
	 * @return {object} the instance.
	 */
	function builder(picker) {
		const vm = { picker, ...schemaListCacheMixin.data() }
		vm.loadSchemas = loadSchemas
		vm.schemasOf = schemasOf
		vm.fieldsOf = fieldsOf
		return vm
	}

	it('fetches the schemas of a register once, however many rows ask', async () => {
		const fetchSchemas = vi
			.fn()
			.mockResolvedValue([{ slug: 'permit', properties: { a: {} } }])
		const vm = builder({ fetchSchemas })
		await Promise.all([vm.loadSchemas('reg'), vm.loadSchemas('reg')])
		await vm.loadSchemas('reg')
		expect(fetchSchemas).toHaveBeenCalledTimes(1)
		expect(vm.schemasOf('reg')).toHaveLength(1)
	})

	it('does nothing for an empty register', async () => {
		const fetchSchemas = vi.fn()
		const vm = builder({ fetchSchemas })
		await vm.loadSchemas('')
		await vm.loadSchemas(undefined)
		expect(fetchSchemas).not.toHaveBeenCalled()
		expect(vm.schemasByRegister).toEqual({})
	})

	it('caches an empty list when there is no picker, a failed fetch or a non-list answer', async () => {
		const noPicker = builder(null)
		await noPicker.loadSchemas('a')
		expect(noPicker.schemasOf('a')).toEqual([])
		expect('a' in noPicker.schemasByRegister).toBe(true)

		const failing = builder({
			fetchSchemas: vi.fn().mockRejectedValue(new Error('x')),
		})
		await failing.loadSchemas('b')
		expect(failing.schemasOf('b')).toEqual([])

		const odd = builder({
			fetchSchemas: vi.fn().mockResolvedValue({ not: 'a list' }),
		})
		await odd.loadSchemas('c')
		expect(odd.schemasOf('c')).toEqual([])

		const noFetch = builder({})
		await noFetch.loadSchemas('d')
		expect(noFetch.schemasOf('d')).toEqual([])
	})

	it('lists the property names of a schema found by slug or id, in declaration order', async () => {
		const vm = builder({
			fetchSchemas: vi
				.fn()
				.mockResolvedValue([
					null,
					{
						slug: 'permit',
						id: 12,
						properties: { title: {}, status: {}, owner: {} },
					},
					{ slug: 'empty', id: 13 },
				]),
		})
		await vm.loadSchemas('reg')
		expect(vm.fieldsOf('reg', 'permit')).toEqual(['title', 'status', 'owner'])
		expect(vm.fieldsOf('reg', 12)).toEqual(['title', 'status', 'owner'])
		expect(vm.fieldsOf('reg', 'empty')).toEqual([])
		expect(vm.fieldsOf('reg', 'unknown')).toEqual([])
		expect(vm.fieldsOf('reg', '')).toEqual([])
		expect(vm.fieldsOf('other', 'permit')).toEqual([])
	})
})

describe('registerDirectives', () => {
	it('installs the tooltip directive on the given app', () => {
		const app = { directive: vi.fn() }
		registerDirectives(app)
		expect(app.directive).toHaveBeenCalledTimes(1)
		expect(app.directive).toHaveBeenCalledWith('tooltip', {
			name: 'tooltip-directive',
		})
	})
})
