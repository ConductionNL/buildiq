// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: every modal or dialog lives in its own file under src/modals/
 * or src/dialogs/. A component anywhere else renders one by importing that
 * file, never with inline NcModal, NcDialog or CnDialog markup.
 *
 * @spec openspec/specs/application-delta-layers-ui/spec.md#scenario-modals-are-isolated-files
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')
const SRC = join(REPO_ROOT, 'src')
const INLINE_MODAL = /<(NcModal|NcDialog|CnDialog)\b/

/**
 * Every .vue file under a directory, recursively.
 *
 * @param {string} dir Absolute directory.
 * @return {Array<string>} Absolute file paths.
 */
function vueFiles(dir) {
	return readdirSync(dir).flatMap((name) => {
		const path = join(dir, name)
		if (statSync(path).isDirectory()) {
			return vueFiles(path)
		}
		return name.endsWith('.vue') ? [path] : []
	})
}

describe('modal isolation', () => {
	it('renders no modal or dialog markup outside src/modals and src/dialogs', () => {
		const files = vueFiles(SRC).map((file) => relative(REPO_ROOT, file))
		const isolated = files.filter((file) =>
			/^src\/(modals|dialogs)\//.test(file),
		)
		expect(
			isolated.some((file) =>
				INLINE_MODAL.test(readFileSync(join(REPO_ROOT, file), 'utf8')),
			),
		).toBe(true)

		const inline = files
			.filter((file) => !isolated.includes(file))
			.filter((file) =>
				INLINE_MODAL.test(readFileSync(join(REPO_ROOT, file), 'utf8')),
			)
		expect(inline).toEqual([])
	})
})
