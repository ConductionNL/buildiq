/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — version-lifecycle-ui: the "Open app" split button on the
 * application detail page (primary opens production, the "Open a version"
 * chevron lists the versions, archived versions are hidden).
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureVersionChain } from './support/versionChain.ts'

const SLUG = 'pw-open-app'

async function openDetail(page: Page): Promise<void> {
	const uuid = await page.evaluate(async (slug) => {
		const r = await fetch('/index.php/apps/buildiq/api/applications', {
			headers: { 'OCS-APIRequest': 'true' },
		})
		const d = await r.json()
		const rows = Array.isArray(d) ? d : (d?.results ?? [])
		const app = rows.find((x: Record<string, unknown>) => x?.slug === slug)
		return (app?.['@self']?.id ?? app?.id ?? '') as string
	}, SLUG)
	await page.goto(`${BASE_URL}/apps/buildiq/applications/${uuid}`, {
		waitUntil: 'domcontentloaded',
	})
	await expect(
		page.getByRole('link', { name: 'Open app', exact: true }),
	).toBeVisible({ timeout: 30_000 })
}

test.describe('version-lifecycle-ui — Open app split button', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureVersionChain(page, SLUG, 'PW Open App Fixture')
	})

	// @e2e version-lifecycle-ui::primary-open-app-opens-production
	test('the primary Open app button targets the production builder URL', async ({
		page,
	}) => {
		await openDetail(page)
		const href = await page
			.getByRole('link', { name: 'Open app', exact: true })
			.getAttribute('href')
		expect(href).toMatch(new RegExp(`/apps/buildiq/builder/${SLUG}$`))
		expect(href).not.toContain('_version')
	})

	// @e2e version-lifecycle-ui::chevron-lists-versions-with-view-and-edit
	// @e2e version-lifecycle-ui::chevron-view-opens-the-version-in-the-builder
	test('the chevron lists every version with an Open entry scoped to it and an Edit entry', async ({
		page,
	}) => {
		await openDetail(page)
		await page.getByRole('button', { name: 'Open a version' }).click()
		const menu = page.getByRole('menu')
		for (const v of ['development', 'staging', 'production']) {
			await expect(
				menu.getByRole('menuitem', { name: new RegExp(v) }).first(),
			).toBeVisible()
		}
		const staging = menu.getByRole('menuitem', { name: /^staging/ }).first()
		await expect(staging).toHaveAttribute(
			'href',
			new RegExp(`/apps/buildiq/builder/${SLUG}\\?_version=staging$`),
		)
		await expect(
			menu.getByRole('menuitem', { name: /Edit staging/ }),
		).toBeVisible()
		await expect(
			menu.getByRole('menuitem', { name: /Edit development/ }),
		).toBeVisible()
	})

	// @e2e version-lifecycle-ui::archived-versions-are-hidden-by-default
	test('an archived version is not listed in the chevron', async ({ page }) => {
		// A version can only be archived by being released over: release one
		// draft, then another, and the first goes from published to archived.
		const tag = Date.now().toString(36)
		const archivedSlug = `arch-${tag}`
		const statuses = await page.evaluate(
			async ({ slug, first, second }) => {
				const tok =
					(window as unknown as { OC?: { requestToken?: string } }).OC
						?.requestToken || ''
				const headers = {
					requesttoken: tok,
					'OCS-APIRequest': 'true',
					'Content-Type': 'application/json',
				}
				const base = `/index.php/apps/buildiq/api/applications/${slug}/versions`
				const manifest = { version: '1.0.0', menu: [], pages: [] }
				for (const v of [first, second]) {
					const c = await fetch(base, {
						method: 'POST',
						headers,
						body: JSON.stringify({
							slug: v,
							name: v,
							semver: '0.9.0',
							status: 'draft',
							manifest,
						}),
					})
					if (c.status >= 300) throw new Error(`create ${v}: ${c.status}`)
					const r = await fetch(`${base}/${v}/release`, {
						method: 'POST',
						headers,
						body: '{}',
					})
					if (r.status >= 300) throw new Error(`release ${v}: ${r.status}`)
				}
				const list = await (await fetch(base, { headers })).json()
				const rows = Array.isArray(list) ? list : (list?.results ?? [])
				return rows.map(
					(x: Record<string, unknown>) => `${x.slug}:${x.status}`,
				)
			},
			{ slug: SLUG, first: archivedSlug, second: `live-${tag}` },
		)
		expect(statuses).toContain(`${archivedSlug}:archived`)
		await openDetail(page)
		await page.getByRole('button', { name: 'Open a version' }).click()
		const menu = page.getByRole('menu')
		await expect(
			menu.getByRole('menuitem', { name: new RegExp(`live-${tag}`) }).first(),
		).toBeVisible()
		await expect(
			menu.getByRole('menuitem', { name: new RegExp(archivedSlug) }),
		).toHaveCount(0)
	})
})
