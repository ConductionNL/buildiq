// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec for the source-map setting in webpack.config.js.
 *
 * A production build writes no source maps into js/, and a development build
 * keeps cheap, line-level maps. The config is loaded in a child process, the
 * way `npm run build` loads it, once per NODE_ENV.
 *
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-production-build-emits-no-source-maps
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-development-build-keeps-fast-source-maps
 */

import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')

/**
 * The devtool and plugin names of the real config under one NODE_ENV.
 *
 * @param {string} nodeEnv - the build mode.
 * @return {{devtool: (string|boolean), plugins: string[]}}
 */
function configFor(nodeEnv) {
	const script =
		'const c = require("./webpack.config.js");'
		+ 'process.stdout.write("\\nCFG=" + JSON.stringify({'
		+ 'devtool: c.devtool,'
		+ 'plugins: c.plugins.map((p) => p.constructor.name),'
		+ '}))'
	const out = execFileSync('node', ['-e', script], {
		cwd: REPO_ROOT,
		encoding: 'utf8',
		env: {
			...process.env,
			NODE_ENV: nodeEnv,
			npm_package_name: 'buildiq',
			npm_package_version: '0.0.0',
		},
	})
	return JSON.parse(out.slice(out.indexOf('CFG=') + 4))
}

describe('webpack.config.js source maps', () => {
	it('emits no source maps in a production build', () => {
		const config = configFor('production')
		expect(config.devtool).toBe(false)
		expect(config.plugins.filter((name) => /SourceMap/i.test(name))).toEqual([])
	})

	it('keeps cheap-source-map in a development build', () => {
		expect(configFor('development').devtool).toBe('cheap-source-map')
	})
})
