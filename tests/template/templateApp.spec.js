// SPDX-FileCopyrightText: 2026 Conduction B.V.
// SPDX-License-Identifier: EUPL-1.2
//
// The exported app hands its manifest to the shell and routes to its pages.
// (tests/vitest/setup.js stubs CnAppRoot, so the shell's own rendering is the
// library's to test; this checks the app's half of the contract.)
//
// @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#T07
import { CnPageRenderer } from '@conduction/nextcloud-vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import App from '../../lib/Resources/template/src/App.vue'
import { routesFromManifest } from '../../lib/Resources/template/src/routes.js'

const manifest = {
	id: 'greeter',
	name: 'Greeter',
	version: '1.0.0',
	menu: [
		{
			id: 'MessagesMenu',
			label: 'Messages',
			icon: 'MessageTextOutline',
			route: 'Messages',
			order: 10,
		},
	],
	pages: [
		{
			id: 'Messages',
			route: '/',
			type: 'index',
			title: 'Messages',
			config: { register: 'greeter', schema: 'message' },
		},
		{
			id: 'MessageDetail',
			route: '/messages/:id',
			type: 'detail',
			title: 'Message',
			config: { register: 'greeter', schema: 'message' },
		},
	],
}

describe('exported app shell', () => {
	it('gives CnAppRoot the manifest, its id as the app id and the page types', () => {
		const pageTypes = { index: {}, detail: {} }
		const wrapper = mount(App, { props: { manifest, pageTypes } })
		const root = wrapper.findComponent({ name: 'CnAppRoot' })

		expect(root.exists()).toBe(true)
		const attrs = root.vm.$attrs
		expect(attrs['app-id']).toBe('greeter')
		expect(attrs.manifest).toStrictEqual(manifest)
		expect(attrs['page-types']).toStrictEqual(pageTypes)
	})

	it('routes the menu entry and a detail URL to their pages', async () => {
		const router = createRouter({
			history: createMemoryHistory(),
			routes: routesFromManifest(manifest, CnPageRenderer),
		})

		await router.push({ name: manifest.menu[0].route })
		expect(router.currentRoute.value.path).toBe('/')

		await router.push('/messages/abc')
		expect(router.currentRoute.value.name).toBe('MessageDetail')
		expect(router.currentRoute.value.params.id).toBe('abc')

		await router.push('/no/such/page')
		expect(router.currentRoute.value.name).toBe('Messages')
	})
})
