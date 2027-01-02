// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: the Dutch catalogue is at full parity with the English one.
 *
 * Runs tests/l10n/check-l10n-parity.js the way `npm run test:l10n:parity`
 * does (nl required) and expects it to pass with no missing keys and no
 * empty values.
 *
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-nljson-is-at-full-parity-today
 */

import { spawnSync } from 'node:child_process'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')

describe('l10n parity for nl', () => {
	it('reports no missing keys and no empty values for nl', () => {
		const run = spawnSync('node', ['tests/l10n/check-l10n-parity.js'], {
			cwd: REPO_ROOT,
			encoding: 'utf8',
			env: { ...process.env, L10N_REQUIRED_LOCALES: 'nl' },
		})
		expect(run.status, run.stdout + run.stderr).toBe(0)
		expect(run.stdout).toContain('every required locale is at full parity')
	})
})
