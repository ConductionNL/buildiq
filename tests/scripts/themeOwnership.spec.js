// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: a built app's NL Design theme is applied and removed by
 * CnAppRoot's own scoped-theme lifecycle. Buildiq ships no theme composable of
 * its own: no useAppTheme.js, no data-buildiq-theme attribute or style
 * element, and no apply() or teardown() of a theme of its own (the theme
 * picker only lists token sets and checks contrast).
 *
 * @spec openspec/specs/nldesign-theme-selection/spec.md#scenario-themed-app-renders-via-cnapproots-own-applier-no-buildiq-composable-involved
 * @spec openspec/specs/nldesign-theme-selection/spec.md#scenario-leaving-the-app-removes-the-injected-style-via-cnapproots-own-teardown
 */

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')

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
 * The source with its comments removed.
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

describe('theme ownership', () => {
	it('ships no theme composable and never applies or tears down a theme itself', () => {
		expect(existsSync(join(REPO_ROOT, 'src/composables/useAppTheme.js'))).toBe(
			false,
		)

		const offenders = sources(join(REPO_ROOT, 'src')).filter((file) => {
			const body = code(readFileSync(join(REPO_ROOT, file), 'utf8'))
			return (
				/data-buildiq-theme/.test(body)
				|| /useAppTheme/.test(body)
				|| /[Tt]heme\w*\s*\.\s*(apply|teardown)\s*\(/.test(body)
			)
		})
		expect(offenders).toEqual([])
	})
})
