/*!
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The boot of the Nextcloud-dashboard entry, in its two halves.
 *
 * Importing `src/ncDashboard.js` on a page that has `OCA.Dashboard` only
 * registers every promoted descriptor from initial state: it boots nothing of
 * the library, because Nextcloud loads this entry on every Dashboard page. The
 * library (icons, widget catalog, translations) boots once, in
 * `src/ncDashboardWidgets.js`, when the Dashboard draws the first widget. A
 * translation registration that throws is logged and the widget still mounts.
 * A page without a dashboard registers nothing. A widgets module that fails to
 * load is logged with the widget id.
 *
 * @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md
 * @spec openspec/specs/nc-dashboard-widgets/spec.md#scenario-the-widgets-module-fails-to-load
 * @spec openspec/specs/nc-dashboard-widgets/spec.md#scenario-a-dashboard-without-a-buildiq-widget-on-the-layout
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const boot = vi.hoisted(() => ({
	registerIcons: vi.fn(),
	registerBuiltinDashboardWidgets: vi.fn(),
	registerTranslations: vi.fn(),
	loadState: vi.fn(),
}))

vi.mock('@conduction/nextcloud-vue', async (importOriginal) => ({
	...(await importOriginal()),
	registerIcons: boot.registerIcons,
	registerBuiltinDashboardWidgets: boot.registerBuiltinDashboardWidgets,
	registerTranslations: boot.registerTranslations,
}))

vi.mock('@nextcloud/initial-state', () => ({ loadState: boot.loadState }))

// A fresh import re-transforms the whole library stub graph, which takes
// longer than the default 5s when the full suite loads the runner.
const IMPORT_TIMEOUT = 30000

const DESCRIPTOR = {
	id: 'buildiq-app-open-cases',
	widgetKey: 'spec-tile',
	title: 'Open cases',
}

describe('ncDashboard entry boot', () => {
	beforeEach(() => {
		vi.resetModules()
		Object.values(boot).forEach((mock) => mock.mockReset())
		boot.loadState.mockReturnValue([
			DESCRIPTOR,
			{ id: '', widgetKey: 'spec-tile' },
		])
	})

	afterEach(() => {
		delete globalThis.OCA
		vi.restoreAllMocks()
	})

	it(
		'registers every promoted widget and boots none of the library',
		async () => {
			const register = vi.fn()
			globalThis.OCA = { Dashboard: { register } }

			await import('../../src/ncDashboard.js')

			expect(boot.loadState).toHaveBeenCalledWith(
				'buildiq',
				'ncDashboardWidgets',
				[],
			)
			expect(register.mock.calls.map((call) => call[0])).toEqual([
				'buildiq-app-open-cases',
			])
			expect(boot.registerIcons).not.toHaveBeenCalled()
			expect(boot.registerBuiltinDashboardWidgets).not.toHaveBeenCalled()
			expect(boot.registerTranslations).not.toHaveBeenCalled()
		},
		IMPORT_TIMEOUT,
	)

	it(
		'boots nothing on a page without a dashboard',
		async () => {
			globalThis.OCA = {}

			await import('../../src/ncDashboard.js')

			expect(boot.loadState).not.toHaveBeenCalled()
		},
		IMPORT_TIMEOUT,
	)

	it('imports nothing from the library, vue or a stylesheet', () => {
		const source = readFileSync(
			resolve(__dirname, '../../src/ncDashboard.js'),
			'utf8',
		)
		const imports = [
			...source.matchAll(/^import\s.*?from\s+'([^']+)'|^import\s+'([^']+)'/gm),
		].map((match) => match[1] || match[2])

		expect(imports).toEqual(['@nextcloud/initial-state'])
	})

	it(
		'loads the widgets module only when a widget is drawn, once, and mounts it',
		async () => {
			const { registerNcDashboardWidgets } =
				await import('../../src/ncDashboard.js')
			const register = vi.fn()
			const mountNcDashboardWidget = vi.fn()
			const load = vi.fn(() => Promise.resolve({ mountNcDashboardWidget }))

			registerNcDashboardWidgets([DESCRIPTOR], { register }, load)
			expect(load).not.toHaveBeenCalled()

			const el = {}
			await register.mock.calls[0][1](el)

			expect(load).toHaveBeenCalledTimes(1)
			expect(mountNcDashboardWidget).toHaveBeenCalledWith(el, DESCRIPTOR)
		},
		IMPORT_TIMEOUT,
	)

	it(
		'logs a widgets module that fails to load, naming the widget',
		async () => {
			const { registerNcDashboardWidgets } =
				await import('../../src/ncDashboard.js')
			const register = vi.fn()
			const failure = new Error('chunk 404')
			const error = vi.spyOn(console, 'error').mockImplementation(() => {})

			registerNcDashboardWidgets([DESCRIPTOR], { register }, () =>
				Promise.reject(failure),
			)
			await register.mock.calls[0][1]({})

			expect(error).toHaveBeenCalledWith(
				'[buildiq:ncDashboard] widget failed to load',
				'buildiq-app-open-cases',
				failure,
			)
		},
		IMPORT_TIMEOUT,
	)

	it(
		'shares one widgets module between widgets',
		async () => {
			const { loadWidgets } = await import('../../src/ncDashboard.js')

			expect(loadWidgets()).toBe(loadWidgets())
		},
		IMPORT_TIMEOUT,
	)
})

describe('ncDashboardWidgets library boot', () => {
	beforeEach(() => {
		vi.resetModules()
		Object.values(boot).forEach((mock) => mock.mockReset())
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it(
		'registers the library once, however many widgets mount',
		async () => {
			const { bootLibrary } = await import('../../src/ncDashboardWidgets.js')

			bootLibrary()
			bootLibrary()

			expect(boot.registerIcons).toHaveBeenCalledTimes(1)
			expect(boot.registerBuiltinDashboardWidgets).toHaveBeenCalledTimes(1)
			expect(boot.registerTranslations).toHaveBeenCalledTimes(1)
		},
		IMPORT_TIMEOUT,
	)

	it(
		'logs a translation registration that throws and still boots the widgets',
		async () => {
			const failure = new Error('no l10n bundle')
			boot.registerTranslations.mockImplementation(() => {
				throw failure
			})
			const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
			const { bootLibrary } = await import('../../src/ncDashboardWidgets.js')

			bootLibrary()

			expect(warn).toHaveBeenCalledWith(
				'[buildiq:ncDashboard] registerTranslations failed; lib strings fall back to English source',
				failure,
			)
			expect(boot.registerBuiltinDashboardWidgets).toHaveBeenCalledTimes(1)
		},
		IMPORT_TIMEOUT,
	)
})
