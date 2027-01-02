/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for `useRegisterPicker` composable.
 *
 * Covers REQ-OBFFUI-001 (retrofit-2026-05-26-frontend-foundation):
 *  - resolveAppRegister: returns the register the caller read off the
 *    app's version, never one rebuilt from the slug.
 *  - fetchRegisters: returns array of registers; per-app register sorted first.
 *  - fetchRegisters: returns [] on HTTP error or network failure.
 *  - fetchSchemas: returns schemas for a given register.
 *  - fetchSchemas: returns [] when register is empty / request fails.
 *  - fetchSchemaProperties: returns properties map for a register+schema pair.
 *  - fetchSchemaProperties: returns {} when params empty / request fails.
 *
 * @spec openspec/specs/page-designer-ui/spec.md#scenario-a-bound-data-register-is-labelled-in-the-picker
 * @spec openspec/specs/page-designer-ui/spec.md#scenario-a-bound-data-register-without-a-label-falls-back-to-its-slug
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

// Stub @nextcloud/router and @nextcloud/auth before importing the composable.
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => `/index.php${path}`,
}))

vi.mock('@nextcloud/auth', () => ({
	getRequestToken: () => 'test-token',
}))

// We patch global.fetch per test so the composable's raw fetch calls are
// intercepted without spinning up a server.
import { useRegisterPicker } from '../../src/composables/useRegisterPicker.js'

describe('useRegisterPicker — REQ-OBFFUI-001', () => {
	let originalFetch

	beforeEach(() => {
		originalFetch = global.fetch
	})

	afterEach(() => {
		global.fetch = originalFetch
	})

	// ------------------------------------------------------------------ //
	// resolveAppRegister                                                    //
	// ------------------------------------------------------------------ //

	describe('resolveAppRegister', () => {
		it('never rebuilds the register from the slug alone', () => {
			// Regression: `openbuild-{slug}` is not a register for apps made by
			// the creation wizard (theirs are `openbuild-{slug}-{version}`), so
			// every request built on it 404'd.
			const { resolveAppRegister } = useRegisterPicker({ appSlug: 'my-app' })
			expect(resolveAppRegister()).toBe('')
		})

		it('returns the register handed in by the caller', () => {
			const { resolveAppRegister } = useRegisterPicker({
				appSlug: 'my-app',
				appRegister: 'openbuild-my-app-development',
			})
			expect(resolveAppRegister()).toBe('openbuild-my-app-development')
		})

		it('reads a register getter at call time', () => {
			let register = ''
			const { resolveAppRegister } = useRegisterPicker({
				appSlug: 'my-app',
				appRegister: () => register,
			})
			expect(resolveAppRegister()).toBe('')
			register = 'openbuild-my-app-production'
			expect(resolveAppRegister()).toBe('openbuild-my-app-production')
		})

		it("returns '' when appSlug is not provided", () => {
			const { resolveAppRegister } = useRegisterPicker()
			expect(resolveAppRegister()).toBe('')
		})

		it("returns '' when appSlug is an empty string", () => {
			const { resolveAppRegister } = useRegisterPicker({ appSlug: '' })
			expect(resolveAppRegister()).toBe('')
		})
	})

	// ------------------------------------------------------------------ //
	// fetchRegisters                                                        //
	// ------------------------------------------------------------------ //

	describe('fetchRegisters', () => {
		it('returns the registers list when the request succeeds', async () => {
			const registers = [
				{ id: 'r1', slug: 'common' },
				{ id: 'r2', slug: 'other' },
			]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker()
			const result = await fetchRegisters()
			expect(result).toEqual(registers)
		})

		it('hoists the per-app register to the first position', async () => {
			const registers = [
				{ id: 'r1', slug: 'other' },
				{ id: 'r2', slug: 'openbuild-my-app' },
			]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker({
				appSlug: 'my-app',
				appRegister: 'openbuild-my-app',
			})
			const result = await fetchRegisters()
			expect(result[0].slug).toBe('openbuild-my-app')
		})

		it('returns [] when the response is not ok', async () => {
			global.fetch = vi.fn().mockResolvedValue({ ok: false })

			const { fetchRegisters } = useRegisterPicker()
			const result = await fetchRegisters()
			expect(result).toEqual([])
		})

		it('returns [] on network failure', async () => {
			global.fetch = vi.fn().mockRejectedValue(new Error('network error'))

			const { fetchRegisters } = useRegisterPicker()
			const result = await fetchRegisters()
			expect(result).toEqual([])
		})

		it('handles a bare array response (not wrapped in results)', async () => {
			const registers = [{ id: 'r1', slug: 'bare' }]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => registers,
			})

			const { fetchRegisters } = useRegisterPicker()
			const result = await fetchRegisters()
			expect(result).toEqual(registers)
		})
	})

	// ------------------------------------------------------------------ //
	// fetchRegisters — dataRegisters labelling/hoisting                     //
	// (data-registers-runtime REQ: page-designer-ui)                       //
	// ------------------------------------------------------------------ //

	describe('fetchRegisters — dataRegisters', () => {
		it('labels a matching entry with binding.label when set', async () => {
			const registers = [
				{ id: 'r1', slug: 'spectr' },
				{ id: 'r2', slug: 'other' },
			]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker({
				dataRegisters: [
					{ register: 'spectr', label: 'Spectr market intelligence data' },
				],
			})
			const result = await fetchRegisters()
			const spectr = result.find((r) => r.slug === 'spectr')
			expect(spectr.label).toBe('Spectr market intelligence data')
		})

		it('falls back to the raw slug when binding.label is absent', async () => {
			const registers = [{ id: 'r1', slug: 'spectr' }]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker({
				dataRegisters: [{ register: 'spectr' }],
			})
			const result = await fetchRegisters()
			expect(result[0].label).toBe('spectr')
		})

		it('hoists in order: per-app register, then dataRegisters bindings (declaration order), then the rest', async () => {
			const registers = [
				{ id: 'r1', slug: 'zzz-unrelated' },
				{ id: 'r2', slug: 'bag-adressen' },
				{ id: 'r3', slug: 'openbuild-my-app' },
				{ id: 'r4', slug: 'brp-personen' },
			]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker({
				appSlug: 'my-app',
				appRegister: 'openbuild-my-app',
				dataRegisters: [
					{ register: 'brp-personen', label: 'BRP personen' },
					{ register: 'bag-adressen', label: 'BAG adressen' },
				],
			})
			const result = await fetchRegisters()
			expect(result.map((r) => r.slug)).toEqual([
				'openbuild-my-app',
				'brp-personen',
				'bag-adressen',
				'zzz-unrelated',
			])
		})

		it('does not label or reorder entries when dataRegisters is not passed (regression)', async () => {
			const registers = [
				{ id: 'r1', slug: 'other' },
				{ id: 'r2', slug: 'openbuild-my-app' },
			]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker({
				appSlug: 'my-app',
				appRegister: 'openbuild-my-app',
			})
			const result = await fetchRegisters()
			expect(result).toEqual([
				{ id: 'r2', slug: 'openbuild-my-app' },
				{ id: 'r1', slug: 'other' },
			])
			expect(result.every((r) => !('label' in r))).toBe(true)
		})

		it('does not label or reorder entries when dataRegisters is an empty array (regression)', async () => {
			const registers = [{ id: 'r1', slug: 'other' }]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: registers }),
			})

			const { fetchRegisters } = useRegisterPicker({ dataRegisters: [] })
			const result = await fetchRegisters()
			expect(result).toEqual(registers)
		})
	})

	// ------------------------------------------------------------------ //
	// fetchSchemas                                                          //
	// ------------------------------------------------------------------ //

	describe('fetchSchemas', () => {
		it('returns schemas for a given register', async () => {
			const schemas = [{ id: 's1', slug: 'person' }]
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: schemas }),
			})

			const { fetchSchemas } = useRegisterPicker()
			const result = await fetchSchemas('my-register')
			expect(result).toEqual(schemas)
		})

		it('returns [] when register is empty', async () => {
			global.fetch = vi.fn()

			const { fetchSchemas } = useRegisterPicker()
			const result = await fetchSchemas('')
			expect(result).toEqual([])
			expect(global.fetch).not.toHaveBeenCalled()
		})

		it('returns [] on HTTP error', async () => {
			global.fetch = vi.fn().mockResolvedValue({ ok: false })

			const { fetchSchemas } = useRegisterPicker()
			const result = await fetchSchemas('r')
			expect(result).toEqual([])
		})

		it('returns [] on network failure', async () => {
			global.fetch = vi.fn().mockRejectedValue(new Error('timeout'))

			const { fetchSchemas } = useRegisterPicker()
			const result = await fetchSchemas('r')
			expect(result).toEqual([])
		})
	})

	// ------------------------------------------------------------------ //
	// fetchSchemaProperties                                                 //
	// ------------------------------------------------------------------ //

	describe('fetchSchemaProperties', () => {
		// Resolved from the register's schema LIST. The previous implementation
		// GET'd `/api/registers/{register}/schemas/{schema}`, a route
		// OpenRegister does not have — it 404s for slugs and numeric ids alike,
		// and the 404 was swallowed, so every field-mapping dropdown was empty
		// in the real app while these tests passed against a hand-rolled
		// response shape. Assert the URL now, so a regression to a non-existent
		// route fails here instead of silently in the UI.
		it('resolves the properties map from the register schema list', async () => {
			const properties = { name: { type: 'string' } }
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({
					results: [{ id: 7, slug: 'person', properties }],
				}),
			})

			const { fetchSchemaProperties } = useRegisterPicker()
			const result = await fetchSchemaProperties('my-register', 'person')
			expect(result).toEqual(properties)
			expect(global.fetch).toHaveBeenCalledTimes(1)
			expect(global.fetch.mock.calls[0][0]).toContain(
				'/apps/openregister/api/registers/my-register/schemas',
			)
			expect(global.fetch.mock.calls[0][0]).not.toMatch(/\/schemas\/person$/)
		})

		it('matches a schema by numeric id as well as by slug', async () => {
			const properties = { age: { type: 'integer' } }
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({
					results: [{ id: 42, slug: 'person', properties }],
				}),
			})

			const { fetchSchemaProperties } = useRegisterPicker()
			expect(await fetchSchemaProperties('r', 42)).toEqual(properties)
		})

		it('returns {} when register or schema is empty', async () => {
			global.fetch = vi.fn()

			const { fetchSchemaProperties } = useRegisterPicker()
			expect(await fetchSchemaProperties('', 'person')).toEqual({})
			expect(await fetchSchemaProperties('r', '')).toEqual({})
			expect(global.fetch).not.toHaveBeenCalled()
		})

		it('returns {} when the register holds no matching schema', async () => {
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({
					results: [{ id: 1, slug: 'other', properties: { x: {} } }],
				}),
			})

			const { fetchSchemaProperties } = useRegisterPicker()
			expect(await fetchSchemaProperties('r', 'person')).toEqual({})
		})

		it('returns {} when the matched schema declares no properties', async () => {
			global.fetch = vi.fn().mockResolvedValue({
				ok: true,
				json: async () => ({ results: [{ id: 1, slug: 'person' }] }),
			})

			const { fetchSchemaProperties } = useRegisterPicker()
			expect(await fetchSchemaProperties('r', 'person')).toEqual({})
		})

		it('returns {} on HTTP error', async () => {
			global.fetch = vi.fn().mockResolvedValue({ ok: false })

			const { fetchSchemaProperties } = useRegisterPicker()
			const result = await fetchSchemaProperties('r', 's')
			expect(result).toEqual({})
		})

		it('returns {} on network failure', async () => {
			global.fetch = vi.fn().mockRejectedValue(new Error('offline'))

			const { fetchSchemaProperties } = useRegisterPicker()
			const result = await fetchSchemaProperties('r', 's')
			expect(result).toEqual({})
		})
	})
})
