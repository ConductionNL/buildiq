// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: the parity check refuses a new English string without its Dutch
 * translation, so the CI step that runs it blocks the merge.
 *
 * Runs tests/l10n/check-l10n-parity.js against a scratch app whose en.json has
 * one key nl.json lacks, and against the same app once nl.json catches up.
 *
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-new-english-string-ships-without-its-dutch-translation
 */

import { spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { afterEach, describe, expect, it } from 'vitest'

const SCRIPT = resolve(__dirname, 'check-l10n-parity.js')

const dirs = []

function appWith(en, nl) {
	const dir = mkdtempSync(join(tmpdir(), 'buildiq-l10n-'))
	dirs.push(dir)
	mkdirSync(join(dir, 'l10n'))
	writeFileSync(join(dir, 'package.json'), JSON.stringify({ name: 'buildiq' }))
	writeFileSync(join(dir, 'l10n', 'en.json'), JSON.stringify({ translations: en }))
	writeFileSync(join(dir, 'l10n', 'nl.json'), JSON.stringify({ translations: nl }))
	return dir
}

function parity(cwd) {
	return spawnSync('node', [SCRIPT], {
		cwd,
		encoding: 'utf8',
		env: { ...process.env, L10N_REQUIRED_LOCALES: 'nl' },
	})
}

afterEach(() => {
	for (const dir of dirs.splice(0)) {
		rmSync(dir, { recursive: true, force: true })
	}
})

describe('l10n parity refuses a missing Dutch translation', () => {
	it('fails naming the new English key that nl.json lacks', () => {
		const run = parity(
			appWith(
				{ Save: 'Save', 'Publish version': 'Publish version' },
				{ Save: 'Opslaan' },
			),
		)

		expect(run.status).toBe(1)
		expect(run.stderr).toContain('nl: 1 missing key(s)')
		expect(run.stderr).toContain('missing: "Publish version"')
	})

	it('passes once nl.json carries the key', () => {
		const run = parity(
			appWith(
				{ Save: 'Save', 'Publish version': 'Publish version' },
				{ Save: 'Opslaan', 'Publish version': 'Versie publiceren' },
			),
		)

		expect(run.status, run.stdout + run.stderr).toBe(0)
	})
})
