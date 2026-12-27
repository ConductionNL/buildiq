// SPDX-FileCopyrightText: 2026 Conduction B.V.
// SPDX-License-Identifier: EUPL-1.2
//
// The exported app's router is built from its manifest alone.
//
// @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#T07
import { describe, expect, it } from 'vitest'
import {
	routerBase,
	routesFromManifest,
} from '../../lib/Resources/template/src/routes.js'

const renderer = Object.freeze({ name: 'CnPageRenderer' })

describe('exported app routes', () => {
	it('gives every page one route named by its id, params as props, home as the catch-all', () => {
		const routes = routesFromManifest(
			{
				pages: [
					{ id: 'Overview', route: '/' },
					{ id: 'Items', route: '/items' },
					{ id: 'ItemDetail', route: '/items/:id' },
					{ id: 'Broken' },
				],
			},
			renderer,
		)

		expect(routes.map((r) => r.name)).toEqual([
			'Overview',
			'Items',
			'ItemDetail',
			undefined,
		])
		expect(routes[2].props).toBe(true)
		expect(routes[1].props).toBe(false)
		expect(routes[0].component).not.toBe(renderer)
		expect(routes[0].component.name).toBe('CnPageRenderer')
		expect(routes[3]).toEqual({ path: '/:pathMatch(.*)*', redirect: '/' })
	})

	it('sends unknown URLs to the first page, and to / when there are no pages', () => {
		expect(
			routesFromManifest(
				{ pages: [{ id: 'Items', route: '/items' }] },
				renderer,
			).at(-1).redirect,
		).toBe('/items')
		expect(
			routesFromManifest(
				{ pages: [{ id: 'Item', route: '/items/:id' }] },
				renderer,
			).at(-1).redirect,
		).toBe('/')
		expect(routesFromManifest({}, renderer)).toEqual([
			{ path: '/:pathMatch(.*)*', redirect: '/' },
		])
	})

	it('takes the router base from the URL the visitor arrived on', () => {
		expect(
			routerBase('/index.php/apps/my-app/items', 'my-app', '/apps/my-app'),
		).toBe('/index.php/apps/my-app')
		expect(routerBase('/apps/my-app', 'my-app', '/index.php/apps/my-app')).toBe(
			'/apps/my-app',
		)
		expect(routerBase('/apps/my-appx/items', 'my-app', '/apps/my-app')).toBe(
			'/apps/my-app',
		)
		expect(routerBase('/settings', 'my-app', '/apps/my-app')).toBe(
			'/apps/my-app',
		)
	})
})
