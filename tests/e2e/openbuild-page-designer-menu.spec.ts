/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-001: the menu tree
 * editor's action rule. Nothing is saved.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-menu'

test.describe('openbuild-page-designer: menu tree editor', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Menu')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::action-field-disables-route-and-href
	test('setting an action disables and clears route and href and shows the rule', async ({
		page,
	}) => {
		const entries = page.locator('.menu-tree-editor__entry')
		const before = await entries.count()
		await page.locator('.menu-tree-editor__add').click()
		await expect(entries).toHaveCount(before + 1)
		const entry = entries.nth(before)

		const route = entry.getByPlaceholder('route name')
		const href = entry.getByPlaceholder('href URL')
		await route.fill('some-route')
		await expect(route).toBeEnabled()
		await expect(entry.locator('.menu-tree-editor__note')).toHaveCount(0)

		await entry
			.locator('select:has(option[value="user-settings"])')
			.selectOption('user-settings')

		await expect(route).toBeDisabled()
		await expect(href).toBeDisabled()
		await expect(route).toHaveValue('')
		await expect(href).toHaveValue('')
		await expect(entry.locator('.menu-tree-editor__note')).toHaveText(
			'Route and href are ignored when an action is set.',
		)

		// Clearing the action hands the fields back.
		await entry
			.locator('select:has(option[value="user-settings"])')
			.selectOption('')
		await expect(route).toBeEnabled()
		await expect(href).toBeEnabled()
		await expect(entry.locator('.menu-tree-editor__note')).toHaveCount(0)
	})
})
