/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The shell merges its bundled manifest with every manifest.d fragment through
 * `@conduction/nextcloud-vue`'s `buildManifest()`, and no src file redefines
 * that merge locally.
 *
 * @spec frontend-foundation#manifest-build-delegates-to-the-shared-util
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const SRC = resolve(__dirname, '../../src')

/**
 * List every source file under a directory.
 *
 * @param {string} dir - the directory to walk.
 * @return {string[]} absolute file paths.
 */
function walk(dir) {
	return readdirSync(dir).flatMap((name) => {
		const path = join(dir, name)
		return statSync(path).isDirectory() ? walk(path) : [path]
	})
}

describe('manifest build delegation', () => {
	it('main.js merges base, fragments and menu layout with the shared buildManifest', () => {
		const main = readFileSync(join(SRC, 'main.js'), 'utf8')

		expect(main).toMatch(
			/import\s*\{[^}]*\bbuildManifest\b[^}]*\}\s*from\s*'@conduction\/nextcloud-vue'/,
		)
		expect(main).toContain(
			'buildManifest(bundledManifest, manifestFragments, menuLayout)',
		)
	})

	it('no source file defines its own manifest merge', () => {
		const definitions = walk(SRC)
			.filter((path) => /\.(js|vue)$/.test(path))
			.filter((path) =>
				/(function\s+buildManifest\b|(const|let)\s+buildManifest\s*=)/.test(
					readFileSync(path, 'utf8'),
				),
			)

		expect(definitions).toEqual([])
	})
})
