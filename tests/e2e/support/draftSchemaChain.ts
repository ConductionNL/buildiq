/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * Shared e2e fixture: an application whose staging version has its OWN register
 * and its own copy of a schema, beside production's.
 *
 * `support/versionChain.ts` mints versions only. Those versions inherit
 * production's register (manifest-only versioning, REQ-OBV-107), so the
 * designer shows the same schema on every version and a staging edit IS a
 * production edit. The data-scopes scenarios (REQ-OBDSA-004/006/007) need two
 * distinct schemas: an editable one on a draft version and the production one
 * beside it. This fixture provisions
 *
 *     production -> register `openbuild-{slug}` (made by the wizard)
 *                   schema   `{slug}-production-{schema}`
 *     staging    -> register `openbuild-{slug}-staging` (explicit `register`)
 *                   schema   `{slug}-staging-{schema}`
 *
 * following the `{app}-{version}-{schema}` slug convention the designer reads.
 * Idempotent: everything that exists is left as it is.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 */

import type { Page } from '@playwright/test'

import { ensureApp } from './appFixture.ts'

export interface DraftSchemaChain {
	/** Slug of the schema on the production version. */
	productionSchema: string
	/** Slug of the schema on the staging version. */
	stagingSchema: string
}

/**
 * Ensure `slug` carries a production and a staging version, each with its own
 * register holding its own copy of `schema`.
 *
 * @param page   Playwright page, authenticated as admin.
 * @param slug   The app slug (lower-kebab).
 * @param name   The app display name.
 * @param schema The schema's base slug.
 * @return {Promise<DraftSchemaChain>}
 */
export async function ensureDraftSchemaChain(
	page: Page,
	slug: string,
	name: string,
	schema = 'hello',
): Promise<DraftSchemaChain> {
	await ensureApp(page, slug, name)

	const result = await page.evaluate(
		async ({ slug, schema }) => {
			const tok =
				(window as unknown as { OC?: { requestToken?: string } }).OC
					?.requestToken
				|| document.querySelector('head')?.getAttribute('data-requesttoken')
				|| ''
			const headers = {
				requesttoken: tok,
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/json',
			}
			const or = '/index.php/apps/openregister/api'
			const versionsUrl = `/index.php/apps/buildiq/api/applications/${slug}/versions`
			const fail = async (what: string, resp: Response) =>
				`${what}: ${resp.status} ${(await resp.text()).slice(0, 200)}`

			const listVersions = async () => {
				const resp = await fetch(versionsUrl, { headers })
				const data = await resp.json().catch(() => null)
				return (Array.isArray(data) ? data : (data?.results ?? [])) as Array<
					Record<string, unknown>
				>
			}

			// A register by slug, created when absent.
			const ensureRegister = async (regSlug: string) => {
				const got = await fetch(`${or}/registers/${regSlug}`, { headers })
				if (got.ok) {
					return got.json()
				}
				const made = await fetch(`${or}/registers`, {
					method: 'POST',
					headers,
					body: JSON.stringify({ slug: regSlug, title: regSlug }),
				})
				return made.ok ? made.json() : fail(`register ${regSlug}`, made)
			}

			// A schema by slug, created when absent and attached to the register.
			// The register PATCH resolves by numeric id only.
			const ensureSchemaIn = async (
				register: Record<string, unknown>,
				schemaSlug: string,
			) => {
				let found = await fetch(`${or}/schemas/${schemaSlug}`, { headers })
				let body = found.ok ? await found.json() : null
				if (!body || !body.id) {
					found = await fetch(`${or}/schemas`, {
						method: 'POST',
						headers,
						body: JSON.stringify({
							slug: schemaSlug,
							title: schemaSlug,
							properties: {
								message: { type: 'string', title: 'Message' },
							},
						}),
					})
					if (!found.ok) {
						return fail(`schema ${schemaSlug}`, found)
					}
					body = await found.json()
				}
				const existing = Array.isArray(register.schemas)
					? (register.schemas as unknown[])
					: []
				if (!existing.some((id) => String(id) === String(body.id))) {
					const patched = await fetch(`${or}/registers/${register.id}`, {
						method: 'PATCH',
						headers,
						body: JSON.stringify({ schemas: [...existing, body.id] }),
					})
					if (!patched.ok) {
						return fail(`attach ${schemaSlug}`, patched)
					}
				}
				return 'ok'
			}

			const production = (await listVersions()).find(
				(v) => v?.slug === 'production',
			)
			if (!production || !production.register) {
				return `production version of ${slug} has no register`
			}
			const prodRegister = await ensureRegister(String(production.register))
			if (typeof prodRegister === 'string') {
				return prodRegister
			}
			const prodSchema = await ensureSchemaIn(
				prodRegister,
				`${slug}-production-${schema}`,
			)
			if (prodSchema !== 'ok') {
				return prodSchema
			}

			// Version registers must match `^openbuild-...`; production's already does.
			const stagingRegisterSlug = `${String(production.register)}-staging`
			const stagingRegister = await ensureRegister(stagingRegisterSlug)
			if (typeof stagingRegister === 'string') {
				return stagingRegister
			}
			const stagingSchema = await ensureSchemaIn(
				stagingRegister,
				`${slug}-staging-${schema}`,
			)
			if (stagingSchema !== 'ok') {
				return stagingSchema
			}

			if (!(await listVersions()).some((v) => v?.slug === 'staging')) {
				const made = await fetch(versionsUrl, {
					method: 'POST',
					headers,
					body: JSON.stringify({
						slug: 'staging',
						name: 'staging',
						semver: '0.2.0',
						status: 'draft',
						register: stagingRegisterSlug,
						manifest: { version: '1.0.0', menu: [], pages: [] },
						promotesTo: production.id ?? production.uuid,
					}),
				})
				if (!made.ok) {
					return fail('staging version', made)
				}
			}

			// Read back before claiming it exists (read-after-write lag).
			for (let attempt = 0; attempt < 10; attempt++) {
				const staging = (await listVersions()).find(
					(v) => v?.slug === 'staging',
				)
				if (staging) {
					return staging.register === stagingRegisterSlug
						? 'ok'
						: `staging version carries register ${String(staging.register)}, not ${stagingRegisterSlug}`
				}
				await new Promise((resolve) => setTimeout(resolve, 100))
			}
			return 'staging version not listed after create'
		},
		{ slug, schema },
	)

	if (result !== 'ok') {
		throw new Error(`ensureDraftSchemaChain(${slug}) failed — ${result}`)
	}
	return {
		productionSchema: `${slug}-production-${schema}`,
		stagingSchema: `${slug}-staging-${schema}`,
	}
}
