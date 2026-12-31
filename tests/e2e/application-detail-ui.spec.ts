/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — application-detail-ui: version pills, insights window and
 * the application card on the index.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureVersionChain } from './support/versionChain.ts'

const SLUG = 'pw-detailui'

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

test.describe('application-detail-ui', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureVersionChain(page, SLUG, 'PW Detail UI Fixture')
	})

	// @e2e application-detail-ui::select-a-version-pill
	test('selecting a non-production pill switches the active version and re-fetches its insights', async ({
		page,
	}) => {
		const uuid = await appUuid(page)
		await page.goto(`${BASE_URL}/apps/buildiq/applications/${uuid}`, {
			waitUntil: 'domcontentloaded',
		})
		const staging = page.locator('.ob-detail-header__pill', {
			hasText: 'staging',
		})
		await expect(staging).toBeVisible({ timeout: 30_000 })
		await expect(staging).toHaveAttribute('aria-selected', 'false')
		const insights = page.waitForRequest(
			(r) => /\/versions\/[^/]+\/insights\?/.test(r.url()),
			{ timeout: 30_000 },
		)
		await staging.click()
		await insights
		await expect(staging).toHaveAttribute('aria-selected', 'true')
		await expect(
			page.locator('.ob-detail-header__pill', { hasText: 'production' }),
		).toHaveAttribute('aria-selected', 'false')
		expect(page.url()).toContain('_version=staging')
	})

	// @e2e application-detail-ui::refresh-insights-window
	test('changing the window re-fetches the version-scoped insights', async ({
		page,
	}) => {
		const uuid = await appUuid(page)
		await page.goto(`${BASE_URL}/apps/buildiq/applications/${uuid}`, {
			waitUntil: 'domcontentloaded',
		})
		const buttons = page.locator('.ob-detail-dashboard__range button')
		await expect(buttons.first()).toBeVisible({ timeout: 30_000 })
		const req = page.waitForRequest(
			/\/versions\/[^/]+\/insights\?.*window=90d/,
			{ timeout: 15_000 },
		)
		await buttons.nth(2).click()
		await req
		await expect(
			page.locator('.ob-detail-dashboard__range button[aria-pressed="true"]'),
		).toHaveText('90d')
	})

	// @e2e application-detail-ui::add-a-schema-inline
	test('"+ Add schema" opens the schema designer for this application', async ({
		page,
	}) => {
		const uuid = await appUuid(page)
		await page.goto(`${BASE_URL}/apps/buildiq/applications/${uuid}`, {
			waitUntil: 'domcontentloaded',
		})
		const add = page.getByRole('button', { name: '+ Add schema' })
		await expect(add).toBeVisible({ timeout: 30_000 })
		await add.click()
		await expect(page).toHaveURL(new RegExp(`/builder/${SLUG}/schemas`), {
			timeout: 30_000,
		})
		await expect(page.locator('.buildiq-schema-list')).toBeVisible({
			timeout: 45_000,
		})
	})

	// @e2e application-detail-ui::open-the-register
	test('"Open in OpenRegister" navigates to the application register', async ({
		page,
	}) => {
		const uuid = await appUuid(page)
		await page.goto(`${BASE_URL}/apps/buildiq/applications/${uuid}`, {
			waitUntil: 'domcontentloaded',
		})
		const link = page.getByRole('link', { name: 'Open in OpenRegister' })
		await expect(link).toBeVisible({ timeout: 30_000 })
		await expect(link).toHaveAttribute(
			'href',
			/\/apps\/openregister\/registers\/[^/?]+/,
		)
		const slug = await page.locator('.ob-register-widget__slug code').innerText()
		expect(slug.length).toBeGreaterThan(0)
		await link.click()
		await expect(page).toHaveURL(
			new RegExp(`/apps/openregister/registers/${slug}`),
			{ timeout: 30_000 },
		)
	})
})
