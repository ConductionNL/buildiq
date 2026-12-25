/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer: a page that declares a larger
 * slotColumns value lets a placement span that many columns, and a page
 * without it keeps the default.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-slot-columns'
const MANIFEST_URL = `/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`
const PREFIX = 'pw-slotcols'

/**
 * A dashboard page with one six-column body placement.
 *
 * @param id The manifest page id.
 * @param config The page config.
 */
function dashboardPage(id: string, config: Record<string, unknown>) {
	return {
		id,
		route: `/${id}`,
		type: 'dashboard',
		title: 'Slot columns fixture',
		config,
		widgets: [
			{
				id: 'wide',
				widgetKey: 'text',
				slot: 'body',
				gridX: 0,
				gridY: 0,
				gridWidth: 6,
				gridHeight: 3,
			},
		],
	}
}

test.describe('openbuild-page-designer: slot columns', () => {
	test.use({ viewport: { width: 1600, height: 1400 } })
	test.describe.configure({ mode: 'serial' })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Slot Columns')
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await page.evaluate(
			async ({ url, pages }) => {
				const tok =
					window.OC?.requestToken
					|| document
						.querySelector('head')
						?.getAttribute('data-requesttoken')
					|| ''
				const headers = {
					requesttoken: tok,
					'OCS-APIRequest': 'true',
					'Content-Type': 'application/json',
				}
				const current = await (await fetch(url, { headers })).json()
				await fetch(url, {
					method: 'PUT',
					headers,
					body: JSON.stringify({ manifest: { ...current, pages } }),
				})
			},
			{
				url: MANIFEST_URL,
				pages: [
					dashboardPage(`${PREFIX}-wide`, { slotColumns: { body: 16 } }),
					dashboardPage(`${PREFIX}-default`, {}),
				],
			},
		)
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::a-widened-slot-allows-a-wider-placement
	test('a declared slotColumns of 16 lets a placement span 16, the default stops at 12', async ({
		page,
	}) => {
		const width = page.locator('[data-testid="placement-grid-width"]')

		await page.locator('.page-list-editor__row').nth(0).click()
		await expect(page.locator('.widget-placement-panel')).toBeVisible({
			timeout: 30_000,
		})
		await expect(width).toHaveAttribute('max', '16')
		await width.fill('16')
		await expect(width).toHaveValue('16')

		await page.locator('.page-list-editor__row').nth(1).click()
		await expect(width).toHaveAttribute('max', '12')
		await width.fill('16')
		await expect(width).toHaveValue('12')
	})
})
