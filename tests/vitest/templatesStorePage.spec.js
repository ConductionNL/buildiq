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

	// The rule nextcloud-vue's CnStoreSection applies to `notes` and `badges`:
	// the value at `when` equals `equals`, or is truthy without it, and the
	// value at `unless` is not truthy.
	const holds = (source, rule) =>
		('equals' in rule ? source[rule.when] === rule.equals : Boolean(source[rule.when]))
		&& !(rule.unless && source[rule.unless])
	const notesFor = (id, body) =>
		sectionsOf(manifest).find((s) => s.id === id).notes.filter((note) => holds(body, note)).map((note) => note.text)

	it('warns when the catalogue is down, and stays silent without a catalogue', () => {
		const down = 'The shared catalogue could not be reached. Try again later.'
		expect(notesFor('catalogue', { outcome: 'store_unreachable', cards: [] })).toEqual([down])
		expect(notesFor('catalogue', { outcome: 'store_invalid_response', cards: [] })).toEqual([down])
		expect(notesFor('catalogue', { outcome: 'not_configured', cards: [] })).toEqual([])
		expect(notesFor('catalogue', { outcome: 'ok', cards: [{}] })).toEqual([])
	})

	it('hints at a rate-limited or unreachable GitHub search', () => {
		expect(notesFor('github', { outcome: 'github_rate_limited', rateLimited: true })).toEqual([
			'GitHub is rate-limiting anonymous browsing right now. Try again shortly.',
			'Add a GitHub credential in your OpenRegister credentials settings to raise the rate limit and browse private repositories.',
		])
		expect(notesFor('github', { outcome: 'github_rate_limited', rateLimited: true, brokerUsed: true })).toEqual([
			'GitHub is rate-limiting anonymous browsing right now. Try again shortly.',
		])
		expect(notesFor('github', { outcome: 'github_unreachable', rateLimited: false })).toEqual([
			'GitHub could not be reached right now. Try again shortly.',
		])
		expect(notesFor('github', { outcome: 'ok', rateLimited: false })).toEqual([])
	})

	it('badges organisation templates, and only those', () => {
		const [badge] = sectionsOf(manifest).find((s) => s.id === 'builtin').badges
		expect(badge.label).toBe('Organisation template')
		expect(holds({ isSeeded: false }, badge)).toBe(true)
		expect(holds({ isSeeded: true }, badge)).toBe(false)
	})

	it('says when GitHub rate-limits or cannot be reached', () => {
		const github = sectionsOf(manifest).find((s) => s.id === 'github')
		const notes = github.notes
		const rateLimit = notes.find((note) => note.when === 'rateLimited' && note.unless === undefined)
		expect(rateLimit.text).toContain('rate-limiting anonymous browsing')
		expect(rateLimit.type).toBe('warning')
		const credential = notes.find((note) => note.unless === 'brokerUsed')
		expect(credential.when).toBe('rateLimited')
		expect(credential.text).toContain('GitHub credential')
		const unreachable = notes.find((note) => note.when === 'outcome')
		expect(unreachable.equals).toBe('github_unreachable')
		expect(unreachable.text).toContain('could not be reached')
	})
})
