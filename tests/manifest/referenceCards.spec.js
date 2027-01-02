/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Links to Buildiq objects and pages show reference cards by declaration only:
 * a deep link, `references.picker` in the manifest and `x-openregister-card` on
 * the schema. Buildiq registers no reference provider of its own.
 *
 * @spec openspec/changes/reference-cards/specs/reference-cards/spec.md#requirement-links-to-built-apps-show-reference-cards
 */

import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = resolve(__dirname, '../../')
const readJson = (path) => JSON.parse(readFileSync(resolve(root, path), 'utf-8'))
const manifest = readJson('src/manifest.json')
const register = readJson('lib/Settings/openbuild_register.json')
const fragment = readJson('lib/Settings/register.d/89-reference-cards.json')
const application = register.components.schemas.Application
const card = fragment.components.schemas.Application.configuration['x-openregister-card']

const versionParts = (version) => version.split('.').map(Number)
function isNewer(a, b) {
	const [x, y] = [versionParts(a), versionParts(b)]
	for (let i = 0; i < 3; i++) {
		if (x[i] !== y[i]) {
			return x[i] > y[i]
		}
	}
	return false
}

describe('a built app link shows its card', () => {
	it('declares the deep link the card is resolved from', () => {
		const link = manifest.deepLinks.find((d) => d.schemaSlug === 'built-app')
		expect(link.registerSlug).toBe('buildiq')
		expect(link.urlTemplate).toBe('/apps/buildiq/applications/{uuid}')
		expect(manifest.pages.find((p) => p.id === 'VirtualAppDetail').route).toBe('/applications/:objectId')
	})

	it('draws the card from the Application schema properties that exist', () => {
		expect(application.slug).toBe('built-app')
		expect(Object.keys(application.properties)).toContain(card.titleProperty)
		expect(card.summary.length).toBeLessThanOrEqual(3)
		for (const property of card.summary) {
			expect(Object.keys(application.properties)).toContain(property)
		}
	})

	it('moves the schema to a version above every other fragment so an instance re-imports it', () => {
		const version = fragment.components.schemas.Application.version
		const dir = resolve(root, 'lib/Settings/register.d')
		const others = readdirSync(dir)
			.filter((file) => file.endsWith('.json') && file !== '89-reference-cards.json')
			.map((file) => JSON.parse(readFileSync(resolve(dir, file), 'utf-8')).components?.schemas?.Application?.version)
			.filter(Boolean)
		expect(others.length).toBeGreaterThan(0)
		for (const other of others) {
			expect(isNewer(version, other)).toBe(true)
		}
		expect(isNewer(version, application.version)).toBe(true)
	})
})

describe('picking from the Buildiq entry', () => {
	it('asks for a Smart Picker entry that searches built apps only', () => {
		expect(manifest.references.picker.schemas).toEqual(['built-app'])
	})
})

describe('a list page shows a page card', () => {
	it('excludes only pages that exist and leaves the list pages their card', () => {
		const ids = manifest.pages.map((p) => p.id)
		for (const id of manifest.references.excludePages) {
			expect(ids).toContain(id)
		}
		expect(manifest.references.excludePages).not.toContain('VirtualApps')
		expect(manifest.references.excludePages).not.toContain('VirtualAppDetail')
	})

	it('excludes every page whose route is a flow, a catch-all or a template wizard step', () => {
		const excluded = new Set(manifest.references.excludePages)
		for (const page of manifest.pages) {
			const helper = page.type === 'flow' || page.route.includes('pathMatch') || page.route.endsWith('/use')
			if (helper || page.id === 'FeaturesRoadmap' || page.id === 'Flows') {
				expect(excluded.has(page.id), page.id).toBe(true)
			}
		}
	})
})

describe('adoption is declaration only', () => {
	it('has no reference provider class in lib', () => {
		const found = []
		const walk = (dir) => {
			for (const entry of readdirSync(dir, { withFileTypes: true })) {
				const path = resolve(dir, entry.name)
				if (entry.isDirectory()) {
					walk(path)
				} else if (entry.name.endsWith('.php') && /IReferenceProvider|ADiscoverableReferenceProvider/.test(readFileSync(path, 'utf-8'))) {
					found.push(path)
				}
			}
		}
		if (existsSync(resolve(root, 'lib'))) {
			walk(resolve(root, 'lib'))
		}
		expect(found).toEqual([])
	})
})
