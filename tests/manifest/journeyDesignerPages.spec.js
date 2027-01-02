/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The journey pages in the manifest fragment: one designer route serves both
 * an existing journey and a new one, so no page of its own exists for /journeys/new.
 *
 * @spec openspec/specs/journey-designer/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const fragment = JSON.parse(
	readFileSync(
		resolve(__dirname, '../../src/manifest.d/84-journey-designer.json'),
		'utf8',
	),
)
const pages = fragment.pages

describe('journey designer pages', () => {
	it('has no separate page for a new journey', () => {
		expect(pages.find((page) => page.id === 'JourneyNew')).toBeUndefined()
		expect(pages.find((page) => page.route === '/journeys/new')).toBeUndefined()
	})

	it('serves existing and new journeys on the one designer route', () => {
		const designer = pages.find((page) => page.id === 'JourneyDesigner')

		expect(designer.route).toBe('/journeys/:id')
		expect(designer.component).toBe('JourneyDesignerView')
		expect(designer.permission).toBe('admin')
	})

	it('opens a row of the journeys list on the designer page', () => {
		const list = pages.find((page) => page.id === 'Journeys')

		expect(list.config.rowRoute).toBe('JourneyDesigner')
	})
})
