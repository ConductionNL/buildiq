/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A user with no role on any app sees why the Apps list is empty, in
 * English and Dutch, instead of a bare empty grid.
 *
 * @spec openspec/specs/openbuild-runtime/spec.md#scenario-empty-list-when-user-has-no-roles
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

function read(file) {
	return JSON.parse(readFileSync(resolve(__dirname, '../..', file), 'utf8'))
}
const COPY =
	'No apps you can open yet. Create one, or ask an app owner to give you access.'

describe('Apps list empty state', () => {
	const page = read('src/manifest.json').pages.find((p) => p.id === 'VirtualApps')

	it('explains the empty list on the Apps index page', () => {
		expect(page.type).toBe('index')
		expect(page.config.emptyText).toBe(COPY)
	})

	it('is translated for Dutch readers', () => {
		const nl = read('l10n/nl.json').translations[COPY]
		expect(typeof nl).toBe('string')
		expect(nl).not.toBe(COPY)
		expect(read('l10n/en.json').translations[COPY]).toBe(COPY)
	})
})
