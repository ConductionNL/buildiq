/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-011: a validator error
 * on a sidebar tab is marked on its field and listed in the side panel. Nothing is saved.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-inline-mark'

test.describe('openbuild-page-designer: inline error marks', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Inline Mark')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::error-path-maps-to-inline-field-mark
	test('a tab without a component is marked on its field and listed in the side panel', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()
		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('detail')
		await page.getByRole('button', { name: /^confirm$/i }).click()
		await expect(rows).toHaveCount(before + 1)
		await expect(page.locator('.page-designer__ok')).toBeVisible()

		const fieldset = page.locator('.detail-page-editor__fieldset', {
			hasText: 'sidebarProps.tabs',
		})
		await expect(fieldset.locator('.inline-field-mark')).toHaveCount(0)

		await fieldset.locator('.sidebar-tab-builder__add').click()
		const row = fieldset.locator('.sidebar-tab-builder__row').last()
		await row.getByLabel('Tab id').fill('lonely')

		await expect(page.locator('.page-designer__error-row').first()).toBeVisible({
			timeout: 15_000,
		})
		await expect(page.locator('.page-designer__ok')).toHaveCount(0)
		await expect(fieldset.locator('.inline-field-mark')).toBeVisible()

		await row.getByLabel('Label (i18n key)').fill('Lonely')
		await row.getByLabel('Component (registry key)').fill('LonelyTab')
		await expect(fieldset.locator('.inline-field-mark')).toHaveCount(0, {
			timeout: 15_000,
		})
	})
})
