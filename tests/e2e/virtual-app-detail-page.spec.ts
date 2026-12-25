/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Opening a row of a virtual app's index page lands on that app's detail page
 * for the same record. Runs on the seeded hello-world fixture.
 */

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL } from './support/baseUrl.ts'

const APP = `${E2E_BASE_URL}/apps/buildiq/builder/hello-world`
const DETAIL = /\/builder\/hello-world\/messages\/([0-9a-f-]{36})(\?|$)/

test.describe('Virtual app detail page', () => {
	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
	})

	// @e2e openbuild-runtime::a-detail-page-inside-a-virtual-app-resolves
	test('opening a row from the index page renders that record on the detail page', async ({
		page,
	}) => {
		await page.goto(APP, { waitUntil: 'domcontentloaded' })
		await dismissOverlays(page)

		const rows = page.locator('tbody tr')
		await expect(rows.first()).toBeVisible({ timeout: 45_000 })

		// The row's own title is the first cell with text; the detail page
		// must show the same record, not just any detail page.
		const rowIndex = (await rows.count()) - 1
		const row = rows.nth(rowIndex)
		const title = (await row.locator('td').nth(1).innerText()).trim()
		expect(title.length).toBeGreaterThan(0)

		await row.click()
		await expect(page).toHaveURL(DETAIL, { timeout: 30_000 })
		await expect(
			page.getByRole('heading', { name: title }).first(),
			'the detail page names the record that was opened',
		).toBeVisible({ timeout: 30_000 })

		// The same URL opened directly resolves to the same record.
		const id = DETAIL.exec(page.url())?.[1]
		await page.goto(`${APP}/messages/${id}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name: title }).first()).toBeVisible(
			{ timeout: 45_000 },
		)
	})
})
