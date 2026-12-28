/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for `schemas.js` store helpers.
 *
 * Covers spec `buildiq-version-routing` REQ-OBVR-007 and tasks.md §6.5:
 *  - `registerSlugForApp(appSlug)` → `buildiq-{appSlug}` (legacy, no versionSlug)
 *  - `registerSlugForApp(appSlug, versionSlug)` → `buildiq-{appSlug}-{versionSlug}` (per-version register)
 *  - `useSchemasStore` registers to the correct per-version register namespace
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

describe('registerSlugForApp — register slug construction (REQ-OBVR-007)', () => {
	let registerSlugForApp

	beforeEach(async () => {
		vi.resetModules()

		// Mock createObjectStore so we can import the module without Pinia setup
		vi.doMock('@conduction/nextcloud-vue', () => ({
			createObjectStore: vi.fn(() =>
				vi.fn(() => ({
					objectTypeRegistry: {},
					registerObjectType: vi.fn(),
				})),
			),
		}))

		const mod = await import('../../src/store/schemas.js')
		registerSlugForApp = mod.registerSlugForApp
	})

	it('returns buildiq-{appSlug} when no versionSlug is provided (legacy)', () => {
		expect(registerSlugForApp('hello-world')).toBe('openbuild-hello-world')
	})

	it('returns buildiq-{appSlug} when versionSlug is undefined', () => {
		expect(registerSlugForApp('hello-world', undefined)).toBe(
			'openbuild-hello-world',
		)
	})

	it('returns buildiq-{appSlug} when versionSlug is empty string', () => {
		expect(registerSlugForApp('hello-world', '')).toBe('openbuild-hello-world')
	})

	it('returns buildiq-{appSlug}-{versionSlug} when versionSlug is provided (spec C)', () => {
		expect(registerSlugForApp('hello-world', 'staging')).toBe(
			'openbuild-hello-world-staging',
		)
	})

	it('handles multi-segment slugs correctly', () => {
		expect(registerSlugForApp('my-complex-app', 'v2-beta')).toBe(
			'openbuild-my-complex-app-v2-beta',
		)
	})

	it('handles production version slug', () => {
		expect(registerSlugForApp('my-app', 'production')).toBe(
			'openbuild-my-app-production',
		)
	})
})

describe('useSchemasStore — re-registers when register changes', () => {
	it('registers to the versioned register when versionSlug is provided', async () => {
		vi.resetModules()

		const registerObjectType = vi.fn()
		const fakeStore = {
			objectTypeRegistry: {},
			registerObjectType,
		}

		vi.doMock('@conduction/nextcloud-vue', () => ({
			createObjectStore: vi.fn(() => vi.fn(() => fakeStore)),
		}))

		const { useSchemasStore } = await import('../../src/store/schemas.js')

		useSchemasStore('hello-world', 'staging')

		expect(registerObjectType).toHaveBeenCalledWith('schema', 'schemas', 'api', {
			registerSlug: 'openbuild-hello-world-staging',
		})
	})

	it('registers to the legacy register when versionSlug is absent', async () => {
		vi.resetModules()

		const registerObjectType = vi.fn()
		const fakeStore = {
			objectTypeRegistry: {},
			registerObjectType,
		}

		vi.doMock('@conduction/nextcloud-vue', () => ({
			createObjectStore: vi.fn(() => vi.fn(() => fakeStore)),
		}))

		const { useSchemasStore } = await import('../../src/store/schemas.js')

		useSchemasStore('hello-world')

		expect(registerObjectType).toHaveBeenCalledWith('schema', 'schemas', 'api', {
			registerSlug: 'openbuild-hello-world',
		})
	})

	it('re-registers when called again with a different register', async () => {
		vi.resetModules()

		const registerObjectType = vi.fn()
		const fakeStore = {
			objectTypeRegistry: {},
			registerObjectType,
		}

		vi.doMock('@conduction/nextcloud-vue', () => ({
			createObjectStore: vi.fn(() => vi.fn(() => fakeStore)),
		}))

		const { useSchemasStore } = await import('../../src/store/schemas.js')

		// First call — registers to staging
		useSchemasStore('hello-world', 'staging')
		expect(registerObjectType).toHaveBeenCalledTimes(1)
		expect(registerObjectType).toHaveBeenLastCalledWith(
			'schema',
			'schemas',
			'api',
			{ registerSlug: 'openbuild-hello-world-staging' },
		)

		// Simulate version change — objectTypeRegistry now has the old register
		// recorded, in the shape the library's registerObjectType writes.
		fakeStore.objectTypeRegistry.schema = {
			schema: 'schemas',
			register: 'api',
			registerSlug: 'openbuild-hello-world-staging',
			schemaSlug: null,
		}

		// Second call with different version — should re-register
		useSchemasStore('hello-world', 'production')
		expect(registerObjectType).toHaveBeenCalledTimes(2)
		expect(registerObjectType).toHaveBeenLastCalledWith(
			'schema',
			'schemas',
			'api',
			{ registerSlug: 'openbuild-hello-world-production' },
		)
	})

	it('does not re-register for the same register, so a failed save keeps its error', async () => {
		vi.resetModules()

		// The library's registerObjectType: top-level registerSlug, and the
		// type's errors reset to null.
		const fakeStore = {
			objectTypeRegistry: {},
			errors: {},
			registerObjectType: vi.fn(function (
				slug,
				schemaId,
				registerId,
				slugs = {},
			) {
				this.objectTypeRegistry = {
					...this.objectTypeRegistry,
					[slug]: {
						schema: schemaId,
						register: registerId,
						registerSlug: slugs.registerSlug ?? null,
						schemaSlug: null,
					},
				}
				this.errors = { ...this.errors, [slug]: null }
			}),
		}

		vi.doMock('@conduction/nextcloud-vue', () => ({
			createObjectStore: vi.fn(() => vi.fn(() => fakeStore)),
		}))

		const { useSchemasStore } = await import('../../src/store/schemas.js')

		useSchemasStore('hello-world', 'staging')
		const refusal = {
			status: 409,
			details:
				'Schema change classified breaking; acknowledgeBreaking required.',
		}
		fakeStore.errors = { ...fakeStore.errors, schema: refusal }

		const store = useSchemasStore('hello-world', 'staging')
		expect(fakeStore.registerObjectType).toHaveBeenCalledTimes(1)
		expect(store.errors.schema).toBe(refusal)
	})

	it('reads a register slug nested under slugs (older library shape)', async () => {
		vi.resetModules()

		const registerObjectType = vi.fn()
		const fakeStore = {
			objectTypeRegistry: {
				schema: { slugs: { registerSlug: 'openbuild-hello-world' } },
			},
			registerObjectType,
		}

		vi.doMock('@conduction/nextcloud-vue', () => ({
			createObjectStore: vi.fn(() => vi.fn(() => fakeStore)),
		}))

		const { useSchemasStore } = await import('../../src/store/schemas.js')

		useSchemasStore('hello-world')
		expect(registerObjectType).not.toHaveBeenCalled()
	})
})
