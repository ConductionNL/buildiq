/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Only an administrator is pointed to the catalogue setup on the Templates
 * store page.
 *
 * @spec openspec/changes/declarative-pages-own-gap/specs/template-catalogue-ui/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'
import { withCatalogueSetupNote } from '../../src/services/templatesStorePage.js'

function sectionsOf(m) {
	return m.pages.find((page) => page.id === 'Templates').config.sections
}

describe('withCatalogueSetupNote', () => {
	it('adds the setup note to the catalogue section for an admin only', () => {
		const result = withCatalogueSetupNote(manifest, true)
		const sections = sectionsOf(result)
		const catalogue = sections.find((section) => section.id === 'catalogue')
		expect(catalogue.setupNote).toEqual({
			text: 'Connect a shared template catalogue in the Buildiq setup.',
			linkLabel: 'Open the setup',
			linkRoute: '/templates?setup=store',
		})
		expect(catalogue.hideWhenEmpty).toBe(true)
		expect(
			sections.filter((section) => section.setupNote).map((s) => s.id),
		).toEqual(['catalogue'])
		expect(
			sectionsOf(manifest).find((s) => s.id === 'catalogue').setupNote,
		).toBeUndefined()
	})

	it('leaves the manifest as it is for anyone else', () => {
		expect(withCatalogueSetupNote(manifest, false)).toBe(manifest)
		expect(withCatalogueSetupNote(manifest, undefined)).toBe(manifest)
	})

	it('leaves a manifest without pages or sections alone', () => {
		expect(withCatalogueSetupNote({}, true)).toEqual({})
		const bare = { pages: [{ id: 'Templates', config: {} }, null] }
		expect(withCatalogueSetupNote(bare, true).pages).toEqual(bare.pages)
	})

	it('hides Install for a GitHub repository without a readable descriptor', () => {
		const github = sectionsOf(manifest).find((s) => s.id === 'github')
		expect(github.fields.available).toBe('installable')
		expect(github.unavailableLabel).toBe('Unreadable app descriptor')
	})
})
