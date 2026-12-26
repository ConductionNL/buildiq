// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: the parity gate fails when an English key has no Dutch value.
 *
 * Runs tests/l10n/check-l10n-parity.js in a scratch app whose en.json holds
 * one key that nl.json lacks, the way a PR that adds a new `t()` string
 * without its Dutch translation would look.
 *
 * @spec frontend-foundation#new-english-string-ships-without-its-dutch-translation
 */

import { spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { afterEach, describe, expect, it } from 'vitest'

const SCRIPT = resolve(__dirname, 'check-l10n-parity.js')
let scratch

/**
 * Write a scratch app with the given catalogues and run the gate in it.
 *
 * @param {object} en - the English translations.
 * @param {object} nl - the Dutch translations.
 * @return {object} the finished process.
 */
function runGate(en, nl) {
	scratch = mkdtempSync(join(tmpdir(), 'parity-'))
	mkdirSync(join(scratch, 'l10n'))
	writeFileSync(join(scratch, 'package.json'), '{"name":"buildiq"}')
	writeFileSync(
		join(scratch, 'l10n', 'en.json'),
		JSON.stringify({ translations: en }),
	)
	writeFileSync(
		join(scratch, 'l10n', 'nl.json'),
		JSON.stringify({ translations: nl }),
	)
	return spawnSync('node', [SCRIPT], {
		cwd: scratch,
		encoding: 'utf8',
		env: { ...process.env, L10N_REQUIRED_LOCALES: 'nl' },
	})
}

describe('l10n parity gate', () => {
	afterEach(() => {
		rmSync(scratch, { recursive: true, force: true })
	})

	it('fails when a new English key has no Dutch value', () => {
		const run = runGate(
			{ Save: 'Save', 'Brand new string': 'Brand new string' },
			{ Save: 'Opslaan' },
		)

		expect(run.status).toBe(1)
		expect(run.stdout + run.stderr).toContain('Brand new string')
	})

	it('passes once the Dutch value is added', () => {
		const run = runGate(
			{ Save: 'Save', 'Brand new string': 'Brand new string' },
			{ Save: 'Opslaan', 'Brand new string': 'Gloednieuwe tekst' },
		)

		expect(run.status).toBe(0)
	})
})
