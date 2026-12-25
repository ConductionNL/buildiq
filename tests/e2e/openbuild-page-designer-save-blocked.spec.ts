/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-009: the Save
 * button is disabled while the validator reports an open error, and the
 * side panel names the error. Nothing is saved, so the fixture app stays
 * as ensureApp() left it.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-save-blocked'

test.describe('openbuild-page-designer: save is gated by the validator', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Save Blocked')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::save-is-blocked-when-validator-reports-errors
	test('a duplicate page id disables Save and lists the error until it is fixed', async ({
		page,
	}) => {
		const save = page
			.getByRole('button', { name: /save & open preview/i })
			.first()
		const rows = page.locator('.page-list-editor__row')
		await expect(page.locator('.page-designer__ok')).toBeVisible()
		await expect(save).toBeEnabled()

		for (const type of ['index', 'dashboard']) {
			await page.locator('.page-list-editor__add').click()
			await page.locator('.page-list-editor__select').selectOption(type)
			await page.getByRole('button', { name: /^confirm$/i }).click()
		}
		const count = await rows.count()
		await rows
			.nth(count - 2)
			.getByPlaceholder('page id')
			.fill('blocked-dup')
		await rows
			.nth(count - 1)
			.getByPlaceholder('page id')
			.fill('blocked-dup')

		await expect(page.locator('.page-designer__error-row').first()).toBeVisible({
			timeout: 15_000,
		})
		await expect(page.locator('.page-designer__ok')).toHaveCount(0)
		await expect(save).toBeDisabled()

		await rows
			.nth(count - 1)
			.getByPlaceholder('page id')
			.fill('blocked-dup-two')
		await expect(page.locator('.page-designer__error-row')).toHaveCount(0, {
			timeout: 15_000,
		})
		await expect(save).toBeEnabled()
	})
})
