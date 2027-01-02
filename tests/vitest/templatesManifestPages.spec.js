/*!
 * SPDX-FileCopyrightText: 2027 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = resolve(__dirname, '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'src/manifest.json'), 'utf8'))
const registry = readFileSync(resolve(root, 'src/registry.js'), 'utf8')
const pageById = (id) => manifest.pages.find((page) => page.id === id)

describe('the Marketplace pages in the manifest', () => {
	it('the Templates store page draws only its sections, with no catalogue search of its own', () => {
		const page = pageById('Templates')
		expect(page.type).toBe('store')
		// buildiq routes no /api/store/items, so the page must not ask it.
		expect(page.config.mainSearch).toBe(false)
		expect(page.config.sections.map((section) => section.id)).toEqual([
			'builtin',
			'catalogue',
			'github',
		])
	})

	it('the Forms page is a dashboard with the form library as its one full-width widget', () => {
		const page = pageById('TemplateForms')
		expect(page.type).toBe('dashboard')
		expect(page.component).toBeUndefined()
		expect(page.config.widgets).toEqual([
			{ id: 'form-library', type: 'form-library', title: 'Forms' },
		])
		expect(page.config.layout).toHaveLength(1)
		expect(page.config.layout[0]).toMatchObject({
			widgetId: 'form-library',
			gridX: 0,
			gridWidth: 12,
		})
	})

	it('the form-library widget is registered as a widget over the form library view', () => {
		expect(registry).toMatch(
			/'form-library': \{[\s\S]*?kind: 'widget',\s*component: TemplateFormsPageView,/,
		)
		expect(registry).not.toMatch(/TemplateFormsPage: page\(/)
	})

	it('the Marketplace adds no custom page beyond the one-template use page', () => {
		const custom = manifest.pages
			.filter((page) => page.type === 'custom' && page.route.startsWith('/templates'))
			.map((page) => page.id)
		expect(custom).toEqual(['TemplateUse'])
	})
})
