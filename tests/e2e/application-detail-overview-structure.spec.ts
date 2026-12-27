/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — application-detail-overview: the Pages and Menu cards
 * deep-link into the page designer, and the window toggle reloads only the
 * windowed insight values.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureVersionChain } from './support/versionChain.ts'

const SLUG = 'pw-detail-structure'

const MANIFEST = {
	version: '1.0.0',
	menu: [{ id: 'home', label: 'Home', route: '/', order: 1 }],
	pages: [
		{
			id: 'customers-list',
			route: '/customers',
			type: 'index',
			title: 'Customers',
		},
	],
}

async function appUuid(page: Page): Promise<string> {
	return page.evaluate(async (slug) => {
		const r = await fetch('/index.php/apps/buildiq/api/applications', {
			headers: { 'OCS-APIRequest': 'true' },
		})
		const d = await r.json()
		const rows = Array.isArray(d) ? d : (d?.results ?? [])
		const app = rows.find((x: Record<string, unknown>) => x?.slug === slug)
		return (app?.['@self']?.id ?? app?.id ?? '') as string
	}, SLUG)
}

/** Put a manifest with one page and one menu entry on the production version. */
async function seedManifest(page: Page): Promise<void> {
	const result = await page.evaluate(
		async ({ slug, manifest }) => {
			const tok =
				(window as unknown as { OC?: { requestToken?: string } }).OC
					?.requestToken
				|| document.querySelector('head')?.getAttribute('data-requesttoken')
				|| ''
			const resp = await fetch(
				`/index.php/apps/buildiq/api/applications/${slug}/versions/production`,
				{
					method: 'PUT',
					headers: {
						requesttoken: tok,
						'OCS-APIRequest': 'true',
						'Content-Type': 'application/json',
					},
					body: JSON.stringify({ manifest }),
				},
			)
			return resp.ok
				? 'ok'
				: `PUT ${resp.status} ${(await resp.text()).slice(0, 200)}`
		},
		{ slug: SLUG, manifest: MANIFEST },
	)
	expect(result, 'seeding the production manifest').toBe('ok')
}

test.describe('application-detail-overview — structure cards and window', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureVersionChain(page, SLUG, 'PW Detail Structure Fixture')
		await seedManifest(page)
	})

	// @e2e application-detail-overview::row-click-deep-links-to-the-page-designer-focused-on-the-page
	test('clicking a Pages row opens the page designer on that page', async ({
		page,
	}) => {
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		const row = page.locator('.ob-pages-widget__row', {
			hasText: 'customers-list',
		})
		await expect(row).toBeVisible({ timeout: 30_000 })
		await expect(row).toContainText('/customers')
		await row.click()
		await expect(page).toHaveURL(
			new RegExp(`/builder/${SLUG}/pages\\?.*pageId=customers-list`),
			{ timeout: 30_000 },
		)
		expect(page.url()).toContain('_version=production')
	})

	// @e2e application-detail-overview::row-click-deep-links-to-the-page-designer-with-menu-focus
	test('clicking a Menu row opens the page designer focused on the menu', async ({
		page,
	}) => {
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		const row = page.locator('.ob-menu-widget__row', { hasText: 'Home' })
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.click()
		await expect(page).toHaveURL(
			new RegExp(`/builder/${SLUG}/pages\\?.*focus=menu`),
			{ timeout: 30_000 },
		)
		expect(page.url()).toContain('_version=production')
	})

	// @e2e application-detail-overview::changing-the-window-reloads-windowed-values-only
	test('switching to 30d re-asks the insights and moves only the windowed KPIs', async ({
		page,
	}) => {
		const windows: string[] = []
		await page.route(/\/versions\/[^/]+\/insights\?/, (route) => {
			const w = new URL(route.request().url()).searchParams.get('window') ?? ''
			windows.push(w)
			const windowed = w === '30d'
			return route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({
					kpis: {
						activeUsers: windowed ? 40 : 12,
						objectCount: 487,
						filesCount: 89,
						auditEventCount: windowed ? 4000 : 1043,
					},
					activity: [],
				}),
			})
		})
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		const cards = page.locator('.ob-detail-dashboard__kpi-link')
		await expect(cards.filter({ hasText: 'Active users' })).toContainText('12', {
			timeout: 30_000,
		})
		await page
			.locator('.ob-detail-dashboard__range button', { hasText: '30d' })
			.click()
		await expect(cards.filter({ hasText: 'Active users' })).toContainText('40', {
			timeout: 30_000,
		})
		await expect(cards.filter({ hasText: 'Audit events' })).toContainText(
			'4,000',
		)
		await expect(cards.filter({ hasText: 'Object count' })).toContainText('487')
		await expect(cards.filter({ hasText: 'Object count' })).not.toContainText(
			'40',
		)
		expect(windows).toContain('30d')
		await expect(
			page.locator('.ob-detail-dashboard__range button[aria-pressed="true"]'),
		).toHaveText('30d')
	})
})
