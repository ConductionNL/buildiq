/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-005: tabs authored on
 * a detail page land in the saved manifest in the authored order.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-sidebar-tabs'
const MANIFEST = `/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`
const PAGE_ID = 'tabs-detail'

test.describe('openbuild-page-designer: sidebar tab list', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })
	test.describe.configure({ mode: 'serial' })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Sidebar Tabs')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::tab-list-overrides-the-built-in-sidebar-tabs
	test('three tabs added to a detail page are stored in the authored order', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()
		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('detail')
		await page.getByRole('button', { name: /^confirm$/i }).click()
		await expect(rows).toHaveCount(before + 1)
		await rows.nth(before).getByPlaceholder('page id').fill(PAGE_ID)

		const builder = page
			.locator('.detail-page-editor__fieldset', {
				hasText: 'sidebarProps.tabs',
			})
			.locator('.sidebar-tab-builder')
		for (const id of ['overview', 'audit', 'relations']) {
			await builder.locator('.sidebar-tab-builder__add').click()
			const row = builder.locator('.sidebar-tab-builder__row').last()
			await row.getByLabel('Tab id').fill(id)
			await row.getByLabel('Component (registry key)').fill(`Tab-${id}`)
		}
		await expect(builder.locator('.sidebar-tab-builder__row')).toHaveCount(3)

		const save = page
			.getByRole('button', { name: /save & open preview/i })
			.first()
		await expect(save).toBeEnabled({ timeout: 15_000 })
		await save.click()

		await expect
			.poll(
				async () => {
					const manifest = await page.evaluate(async (url) => {
						const resp = await fetch(url, {
							headers: { 'OCS-APIRequest': 'true' },
						})
						return resp.json()
					}, MANIFEST)
					const detail = (manifest.pages || []).find(
						(p: { id?: string }) => p.id === PAGE_ID,
					)
					return (detail?.config?.sidebarProps?.tabs || []).map(
						(t: { id?: string }) => t.id,
					)
				},
				{ timeout: 30_000 },
			)
			.toEqual(['overview', 'audit', 'relations'])
	})
})
