// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: every runtime dependency in package.json is used.
 *
 * A dependency counts as used when a file under src/ (or webpack.config.js)
 * imports it, or when it is listed in SUPPLIED_FOR below with the reason
 * another package needs Buildiq to provide it.
 *
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-no-unused-runtime-dependency-ships-in-packagejson
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')

/**
 * Dependencies no Buildiq source imports, each with the reason it ships.
 */
const SUPPLIED_FOR = {
	// Peer dependencies of @conduction/nextcloud-vue, which Buildiq must provide.
	'@vueuse/core': 'peer dependency of @conduction/nextcloud-vue',
	dexie: 'peer dependency of @conduction/nextcloud-vue (one copy: scripts/check-single-dexie.js)',
	marked: 'peer dependency of @conduction/nextcloud-vue',
	// Imported by @conduction/nextcloud-vue/src/composables/useAppInstaller.js, which Buildiq bundles from source.
	'@nextcloud/password-confirmation':
		'imported by the nextcloud-vue source Buildiq bundles',
	// Required by @nextcloud/webpack-vue-config, which webpack.config.js extends.
	'node-polyfill-webpack-plugin': 'required by @nextcloud/webpack-vue-config',
}

/**
 * Every .js, .ts and .vue file under a directory.
 *
 * @param {string} dir - the directory.
 * @return {string[]}
 */
function sourceFiles(dir) {
	return readdirSync(dir).flatMap((name) => {
		const path = join(dir, name)
		if (statSync(path).isDirectory()) {
			return sourceFiles(path)
		}
		return /\.(js|ts|vue|mjs)$/.test(name) ? [path] : []
	})
}

/**
 * Whether a source imports or requires the package (or a path inside it).
 *
 * @param {string} source - the file content.
 * @param {string} name - the package name.
 * @return {boolean}
 */
function imports(source, name) {
	return [`'${name}'`, `'${name}/`, `"${name}"`, `"${name}/`].some((quoted) =>
		source.includes(quoted),
	)
}

describe('package.json runtime dependencies', () => {
	const pkg = JSON.parse(readFileSync(join(REPO_ROOT, 'package.json'), 'utf8'))
	const sources = [
		...sourceFiles(join(REPO_ROOT, 'src')),
		join(REPO_ROOT, 'webpack.config.js'),
	].map((file) => readFileSync(file, 'utf8'))

	it('lists no dependency that nothing imports and nothing explains', () => {
		const unused = Object.keys(pkg.dependencies ?? {}).filter(
			(name) =>
				!(name in SUPPLIED_FOR)
				&& !sources.some((source) => imports(source, name)),
		)
		expect(unused).toEqual([])
	})

	it('keeps no explanation for a dependency that is gone', () => {
		expect(
			Object.keys(SUPPLIED_FOR).filter(
				(name) => !(name in (pkg.dependencies ?? {})),
			),
		).toEqual([])
	})
})
