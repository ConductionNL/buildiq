/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright end-to-end test for the Buildiq Templates store page
 * (declarative-pages-own-gap, template-catalogue-ui).
 *
 * REWRITTEN 2027-01-02 for the store page. The old gallery (`.template-gallery`
 * with a Templates/Blocks tab strip) is gone: `/templates` is a manifest
 * `type: "store"` page drawn by nextcloud-vue's CnStorePage, with the sections
 * Built-in templates, Shared catalogue (left out when none is configured) and
 * Apps on GitHub. Blocks and Forms are their own pages. The category filter
 * over the built-in section is covered in spec-coverage/template-catalogue-ui.spec.ts.
 *
 * What it covers:
 *   - the page loads as a store page with its built-in and GitHub sections,
 *     and without a shared catalogue section on an instance that has none
 *   - the GitHub section searches through Buildiq's own endpoint (never
 *     github.com from the browser) and settles into a real state. Deliberately
 *     tolerant: this suite must not fail because GitHub is unreachable or
 *     rate-limiting anonymous browsing from CI.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from './support/appFixture.ts'
// PLAYWRIGHT_BASE_URL wins — see tests/e2e/support/baseUrl.ts.
import { E2E_BASE_URL as NEXTCLOUD_URL } from './support/baseUrl.ts'

const GITHUB = '[data-testid="store-section-github"]'

/**
 * Open the Templates store page and wait for it to render.
 *
 * @param page Playwright page.
 */
async function openStore(page: Page): Promise<void> {
	await page.goto(`${NEXTCLOUD_URL}/apps/buildiq/templates`, {
		waitUntil: 'domcontentloaded',
	})
	await expect(page.locator('[data-testid="store-page"]')).toBeVisible({
		timeout: 45_000,
	})
	await dismissOverlays(page)
}

test.describe('Buildiq Templates store page', () => {
	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
	})

	// @e2e template-catalogue-ui::the-page-loads-as-a-store-page
	// @e2e template-catalogue-ui::no-catalogue-configured
	test('the page is a store page with built-in and GitHub sections, and no catalogue section without a catalogue', async ({
		page,
	}) => {
		const storeResponse = page.waitForResponse(
			(res) => /\/apps\/buildiq\/api\/store\/templates/.test(res.url()),
			{ timeout: 60_000 },
		)
		await openStore(page)

		await expect(page.locator('[data-testid="store-section-builtin"]')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.locator(GITHUB)).toBeVisible({ timeout: 30_000 })
		// The old gallery shell and its tab strip are not drawn any more.
		await expect(page.locator('.template-gallery')).toHaveCount(0)

		// This instance has no shared catalogue, so its section is left out.
		const body = await (await storeResponse).json()
		expect(body.outcome).toBe('not_configured')
		await expect(page.locator('[data-testid="store-section-catalogue"]')).toHaveCount(0)
	})

	test('the GitHub section searches through Buildiq, not the browser, and settles into a real state', async ({
		page,
	}) => {
		await openStore(page)

		// The search is server-backed: the browser must never call github.com
		// itself (no token in the page, and CSP would block it).
		const searchRequest = page.waitForRequest(
			(req) =>
				/\/apps\/buildiq\/api\/shop\/github\/search/.test(req.url())
				&& /[?&]q=buildiq(&|$)/.test(req.url()),
			{ timeout: 30_000 },
		)
		await page.getByRole('textbox', { name: 'Search the marketplace' }).fill('buildiq')
		const req = await searchRequest
		expect(
			req.url(),
			"the query must be forwarded to Buildiq's own search endpoint",
		).toContain('q=buildiq')

		// Whatever GitHub answers, the section must reach a terminal state
		// rather than spin: cards, the "no matches" text, a note (rate limit,
		// unreachable) or a failed read. All are correct outcomes.
		const github = page.locator(GITHUB)
		const settled = github.locator(
			'[data-testid="store-section-card"], [data-testid="store-section-github-empty"], [data-testid="store-section-github-note"], [data-testid="store-section-github-failed"]',
		)
		await expect(settled.first()).toBeVisible({ timeout: 45_000 })
	})
})
