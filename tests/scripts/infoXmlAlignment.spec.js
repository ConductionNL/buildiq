// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: appinfo/info.xml agrees with the code it describes. Its
 * licence is the one composer.json and every lib/ SPDX header carry, and the
 * hard OpenRegister dependency from src/manifest.json is named in a comment
 * under <dependencies>, never as an <app> element the App Store rejects.
 *
 * @spec openspec/specs/beta-alignment/spec.md#scenario-license-mismatch-is-corrected
 * @spec openspec/specs/beta-alignment/spec.md#scenario-a-hard-runtime-dependency-is-declared
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')
const read = (path) => readFileSync(join(REPO_ROOT, path), 'utf8')

/**
 * Every .php file under a directory, recursively.
 *
 * @param {string} dir Absolute directory.
 * @return {Array<string>} Absolute file paths.
 */
function phpFiles(dir) {
	return readdirSync(dir).flatMap((name) => {
		const path = join(dir, name)
		if (statSync(path).isDirectory()) {
			return phpFiles(path)
		}
		return name.endsWith('.php') ? [path] : []
	})
}

describe('info.xml alignment', () => {
	it('declares the licence composer.json and every lib/ SPDX header carry', () => {
		const composerLicense = JSON.parse(read('composer.json')).license
		const licence = read('appinfo/info.xml').match(
			/<licence>\s*([^<]+?)\s*<\/licence>/,
		)[1]

		expect(composerLicense).toBe('EUPL-1.2')
		expect(licence).toBe(composerLicense)

		const headers = phpFiles(join(REPO_ROOT, 'lib'))
			.map((file) => [
				file,
				readFileSync(file, 'utf8').match(/SPDX-License-Identifier:\s*(\S+)/),
			])
			.filter(([, match]) => match !== null)
		expect(headers.length).toBeGreaterThan(0)
		const others = headers
			.filter(([, match]) => match[1] !== composerLicense)
			.map(([file]) => file)
		expect(others).toEqual([])
	})

	it('names the hard OpenRegister dependency in a comment, not as an app element', () => {
		expect(JSON.parse(read('src/manifest.json')).dependencies).toContain(
			'openregister',
		)

		const dependencies = read('appinfo/info.xml').match(
			/<dependencies>([\s\S]*?)<\/dependencies>/,
		)[1]
		const comments = (dependencies.match(/<!--[\s\S]*?-->/g) || []).join('\n')
		const elements = dependencies.replace(/<!--[\s\S]*?-->/g, '')

		expect(comments).toMatch(/openregister/i)
		expect(elements).not.toMatch(/<app\b/)
	})
})
