// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: every string the version-lifecycle UI wraps (New draft, Release,
 * version markers, toasts, the Open-app menu) has a Dutch value in the `buildiq`
 * nl catalogue, and its key is the English source string, not Dutch.
 *
 * @spec openspec/specs/version-lifecycle-ui/spec.md#requirement-release-and-new-draft-ui-strings-are-translated-en-nl
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')

// The components that carry the version-lifecycle UI (each cites version-lifecycle-ui).
const FILES = [
	'src/components/ApplicationDetailActions.vue',
	'src/components/applicationDetail/ApplicationDetailHeader.vue',
	'src/views/ManifestLayersDetail.vue',
	'src/views/VersionHistory.vue',
]

// Dutch words a Dutch-language key would carry; none is an English word.
const DUTCH_WORDS = /\b(de|het|een|en|niet|versie|versies|concept|vrijgeven|openen|nieuwe?|opslaan|annuleren|verwijderen|toepassing|wijziging|wijzigingen|terugzetten)\b/i

/**
 * The first-argument keys of every t('buildiq', '...') call in a source file.
 *
 * @param {string} file Repo-relative path.
 * @return {string[]} The keys, unescaped.
 */
function keysOf(file) {
	const code = readFileSync(resolve(REPO_ROOT, file), 'utf8')
	const keys = []
	const pattern = /\bt\(\s*'buildiq'\s*,\s*'((?:[^'\\]|\\.)*)'/g
	let match
	while ((match = pattern.exec(code)) !== null) {
		keys.push(match[1].replace(/\\(.)/g, '$1'))
	}
	return keys
}

const nl = JSON.parse(readFileSync(resolve(REPO_ROOT, 'l10n/nl.json'), 'utf8')).translations
const nlValues = new Set(Object.values(nl).filter((value) => typeof value === 'string'))
const keys = [...new Set(FILES.flatMap(keysOf))]

describe('version-lifecycle-ui strings in the nl catalogue', () => {
	it('finds the capability\'s labels in its components', () => {
		expect(keys.length).toBeGreaterThan(50)
		for (const label of ['New draft', 'Release', 'Open app']) {
			expect(keys.some((key) => key === label || key.startsWith(label)), label).toBe(true)
		}
	})

	it('gives every new label a Dutch value in the buildiq nl catalogue', () => {
		const missing = keys.filter((key) => typeof nl[key] !== 'string' || nl[key].trim() === '')
		expect(missing).toEqual([])
	})

	it('uses no Dutch string as a translation key', () => {
		const dutch = keys.filter((key) => (nlValues.has(key) && nl[key] !== key) || DUTCH_WORDS.test(key))
		expect(dutch).toEqual([])
	})
})
