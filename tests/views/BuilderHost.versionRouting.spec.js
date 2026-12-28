/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for how BuilderHost.vue reads `?_version=` from the route
 * (version-routing REQ-OBVR-004, REQ-OBVR-008, REQ-OBVR-009): the version it
 * asks `useApplicationVersion` for, the manifest endpoint it points the nested
 * CnAppRoot at, and the version-not-found state on a 404.
 *
 * @spec version-routing#builderhostview-with-no-version-falls-back-to-most-upstream-non-production-version
 * @spec version-routing#builderhostview-with-no-version-falls-back-to-production-when-no-non-production-version-exists
 * @spec version-routing#cnapproot-shows-version-not-found-on-404
 * @spec version-routing#reload-of-a-versioned-builder-url-stays-on-the-same-version
 * @spec version-routing#in-app-navigation-between-builder-sub-sections-preserves-version
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { buildVersionedRoute } from '../../src/router/helpers.js'

const versionState = vi.hoisted(() => ({
	useApplicationVersion: vi.fn(),
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))
vi.mock('../../src/composables/useApplicationVersion.js', () => ({
	useApplicationVersion: versionState.useApplicationVersion,
}))
vi.mock('../../src/composables/useRegisterPicker.js', () => ({
	useRegisterPicker: () => ({
		fetchDataSources: vi.fn().mockResolvedValue({ registers: [] }),
	}),
	registerScope: () => ({}),
}))
vi.mock('../../src/store/schemas.js', () => ({
	registerSlugForApp: (slug) => `buildiq-${slug}`,
}))

const CnAppRootStub = {
	name: 'CnAppRoot',
	props: ['appId', 'bundledManifest', 'registry', 'options'],
	render() {
		return h('div', { class: 'cn-app-root-stub' })
	},
}

const BuilderHost = (await import('../../src/views/BuilderHost.vue')).default

/**
 * Make the composable resolve to the given version record or error.
 *
 * @param {object|null} version - the resolved ApplicationVersion, or null.
 * @param {Error|null} error - the error the composable reports.
 * @return {void}
 */
function resolveTo(version, error = null) {
	versionState.useApplicationVersion.mockImplementation(() => {
		// Loads first, like the real composable, then settles.
		const loading = ref(true)
		queueMicrotask(() => {
			loading.value = false
		})
		return {
			applicationVersion: ref(version),
			loading,
			error: ref(error),
			ready: Promise.resolve(),
		}
	})
}

/**
 * Mount the host on a route with the given query.
 *
 * @param {object} query - the `$route.query`.
 * @return {object} the wrapper.
 */
async function mountHost(query = {}) {
	const wrapper = mount(BuilderHost, {
		mocks: { $route: { params: { slug: 'hello-world' }, query } },
		stubs: { CnAppRoot: CnAppRootStub },
	})
	await new Promise((resolve) => setTimeout(resolve, 0))
	await wrapper.vm.$nextTick()
	return wrapper
}

describe('BuilderHost version routing', () => {
	beforeEach(() => {
		versionState.useApplicationVersion.mockReset()
		resolveTo({ slug: 'development', manifest: {} })
	})

	it('with no ?_version= it asks useApplicationVersion for the default version', async () => {
		await mountHost({})
		expect(versionState.useApplicationVersion).toHaveBeenCalledWith(
			'hello-world',
			undefined,
		)
	})

	it('with no ?_version= and only a production version it still asks for the default', async () => {
		resolveTo({ slug: 'production', manifest: {} })
		const wrapper = await mountHost({})
		expect(versionState.useApplicationVersion).toHaveBeenCalledWith(
			'hello-world',
			undefined,
		)
		expect(wrapper.vm.applicationVersion.slug).toBe('production')
		expect(wrapper.find('.cn-app-root-stub').exists()).toBe(true)
	})

	it('a reload of ?_version=staging asks for staging and keeps it on the manifest endpoint', async () => {
		const wrapper = await mountHost({ _version: 'staging' })
		expect(versionState.useApplicationVersion).toHaveBeenCalledWith(
			'hello-world',
			'staging',
		)
		expect(wrapper.findComponent(CnAppRootStub).props('options').endpoint).toBe(
			'/apps/buildiq/api/applications/hello-world/manifest?_version=staging',
		)
	})

	it('shows version-not-found, and no manifest, when the version 404s', async () => {
		resolveTo(null, new Error('Not Found'))
		const wrapper = await mountHost({ _version: 'nonexistent' })
		const notFound = wrapper.find('.buildiq-builder-host__version-not-found')
		expect(notFound.exists()).toBe(true)
		expect(notFound.text()).toBe('Version not found')
		expect(wrapper.findComponent(CnAppRootStub).exists()).toBe(false)
		expect(wrapper.text()).not.toMatch(/40[13]|stack|Error/)
	})
})

describe('buildVersionedRoute (in-app navigation)', () => {
	it('keeps ?_version=staging when moving from schemas to pages', async () => {
		const router = createRouter({
			history: createMemoryHistory(),
			routes: [
				{ path: '/builder/:slug/schemas', name: 'schemas', component: {} },
				{ path: '/builder/:slug/pages', name: 'pages', component: {} },
			],
		})
		await router.push('/builder/hello-world/schemas?_version=staging')

		await router.push(
			buildVersionedRoute(
				'pages',
				{ slug: 'hello-world' },
				router.currentRoute.value.query._version,
			),
		)

		expect(router.currentRoute.value.fullPath).toBe(
			'/builder/hello-world/pages?_version=staging',
		)
	})

	it('adds no query when there is no current version', () => {
		expect(buildVersionedRoute('pages', { slug: 'hello-world' })).toEqual({
			name: 'pages',
			params: { slug: 'hello-world' },
			query: {},
		})
	})
})
