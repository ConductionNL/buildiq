/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Dashboard page is manifest config over the shared widgets, not a custom
 * page: three counts, a recent-apps table, and a registered Create app action.
 *
 * @spec openspec/changes/declarative-pages/specs/declarative-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const read = (path) => readFileSync(resolve(__dirname, '../../', path), 'utf-8')
const manifest = JSON.parse(read('src/manifest.json'))
const dashboard = manifest.pages.find((page) => page.id === 'Dashboard')

describe('the Dashboard page', () => {
	it('opens an app from a recent-apps row through the by-id route that main.js registers', () => {
		const table = dashboard.config.widgets.find((w) => w.id === 'recent-apps')
		expect(table.content.rowRoute).toBe('VirtualAppOpenById')
		const main = read('src/main.js')
		expect(main).toContain("name: 'VirtualAppOpenById'")
		expect(main).toContain("params: { objectId: to.params.id }")
		expect(manifest.pages.find((p) => p.id === 'VirtualAppDetail').route).toBe('/applications/:objectId')
	})

	it('is a dashboard page at the app root, not a custom page', () => {
		expect(dashboard.route).toBe('/')
		expect(dashboard.type).toBe('dashboard')
		expect(dashboard.component).toBeUndefined()
	})

	it('counts apps, hybrid apps and published versions from OpenRegister', () => {
		const stat = (id) => dashboard.config.widgets.find((w) => w.id === id)
		expect(stat('apps').content.source).toMatchObject({ schema: 'built-app', metric: 'count', filter: {} })
		expect(stat('hybrid').content.source).toMatchObject({ schema: 'built-app', metric: 'count', filter: { appType: 'hybrid' } })
		expect(stat('versions').content.source).toMatchObject({ schema: 'applicationVersion', metric: 'count' })
	})

	it('lists the eight most recent apps and links to all of them', () => {
		const table = dashboard.config.widgets.find((w) => w.id === 'recent-apps')
		expect(table.type).toBe('object-table')
		expect(table.content).toMatchObject({ schema: 'built-app', limit: 8, sort: { field: 'created', dir: 'desc' } })
		expect(table.content.viewAllRoute).toEqual({ name: 'VirtualApps' })
	})

	it('places every widget in the layout once', () => {
		const ids = dashboard.config.widgets.map((w) => w.id).sort()
		const placed = dashboard.config.layout.map((cell) => cell.widgetId).sort()
		expect(placed).toEqual(ids)
	})

	it('offers Create app through a component the registry knows', () => {
		expect(dashboard.actionsComponent).toBe('CreateAppAction')
		expect(read('src/registry.js')).toMatch(/CreateAppAction: actions\(CreateAppAction\)/)
	})
})
