/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The first-time setup block of the manifest: where completion is recorded, the
 * steps in order, and which of them an admin may skip.
 *
 * @spec openspec/specs/openbuild-first-time-setup/spec.md#scenario-setup-block-is-present-and-schema-valid
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
)
const setup = manifest.setup

describe('manifest first-time setup block', () => {
	it('is enabled, versioned and records completion under setup_completed_version', () => {
		expect(setup.enabled).toBe(true)
		expect(Number.isInteger(setup.version)).toBe(true)
		expect(setup.version).toBeGreaterThanOrEqual(1)
		expect(setup.completionConfigKey).toBe('setup_completed_version')
	})

	it('declares the introduction, the example data, the marketplace and the summary in that order', () => {
		expect(setup.steps.map((s) => [s.id, s.type])).toEqual([
			['welcome', 'info'],
			['demo-data', 'choice'],
			['store', 'config-fields'],
			['done', 'summary'],
		])
	})

	it('lets an admin skip the example data and the marketplace', () => {
		const byId = Object.fromEntries(setup.steps.map((s) => [s.id, s]))
		expect(byId['demo-data'].required).toBe(false)
		expect(byId.store.required).not.toBe(true)
		expect(byId.store.schema.required ?? []).toEqual([])
	})

	it('asks for the marketplace address, register and a write-only token', () => {
		const props = setup.steps.find((s) => s.id === 'store').schema.properties
		expect(Object.keys(props)).toEqual([
			'registry_url',
			'registry_register',
			'registry_token',
		])
		expect(props.registry_token.format).toBe('password')
	})

	it('ends on a summary that reads the health checks', () => {
		expect(setup.steps.at(-1).healthCheck).toBe(true)
	})
})
