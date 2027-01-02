// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: a Procest (dossiq) case page is linked only through
 * buildProcestCaseUrl in src/services/procestLinks.js. No other source file
 * builds a `cases/` frontend URL of its own.
 *
 * @spec openspec/specs/procest-workflow-attachments/spec.md#scenario-no-inline-deep-link-construction
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')
const HELPER = 'src/services/procestLinks.js'
const CASE_PAGE = /[`'"/]cases\//

/**
 * Every .js and .vue file under a directory, recursively.
 *
 * @param {string} dir Absolute directory.
 * @return {Array<string>} Paths relative to the repository root.
 */
function sources(dir) {
	return readdirSync(dir).flatMap((name) => {
		const path = join(dir, name)
		if (statSync(path).isDirectory()) {
			return sources(path)
		}
		return /\.(js|vue)$/.test(name) ? [relative(REPO_ROOT, path)] : []
	})
}

/**
 * The source with its comments removed, so a sentence about a URL is no URL.
 *
 * @param {string} text Source text.
 * @return {string} The code alone.
 */
function code(text) {
	return text
		.replace(/\/\*[\s\S]*?\*\//g, '')
		.replace(/<!--[\s\S]*?-->/g, '')
		.replace(/^\s*\/\/.*$/gm, '')
}

describe('Procest deep links', () => {
	it('builds a case URL only in the helper', () => {
		const files = sources(join(REPO_ROOT, 'src'))
		expect(files).toContain(HELPER)
		expect(
			CASE_PAGE.test(code(readFileSync(join(REPO_ROOT, HELPER), 'utf8'))),
		).toBe(true)

		const inline = files
			.filter((file) => file !== HELPER)
			.filter((file) =>
				CASE_PAGE.test(code(readFileSync(join(REPO_ROOT, file), 'utf8'))),
			)
		expect(inline).toEqual([])
	})
})
