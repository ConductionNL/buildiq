/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright coverage for the page list editor of openspec
 * `openbuild-page-designer` (REQ-OBPD-002, REQ-OBPD-003): choosing a page
 * type mounts the matching sub-editor, and a duplicate page id is marked and
 * reported.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-list'

test.describe('buildiq page list editor', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page List')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	/** Add a page of the given type through the add row; return its row. */
	async function addPage(page, type: string) {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()
		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption(type)
		await page.getByRole('button', { name: /^confirm$/i }).click()
		await expect(rows).toHaveCount(before + 1)
		return rows.nth(before)
	}

	// @e2e openbuild-page-designer::page-type-pick-mounts-the-matching-sub-editor
	test("picking a type mounts that type's sub-editor and appends the page", async ({
		page,
	}) => {
		const row = await addPage(page, 'form')
		await expect(row.locator('.page-list-editor__type-tag')).toHaveText('form')
		await expect(page.locator('.form-page-editor')).toBeVisible()
		await expect(page.locator('.dashboard-page-editor')).toHaveCount(0)

		const dashboard = await addPage(page, 'dashboard')
		await expect(dashboard.locator('.page-list-editor__type-tag')).toHaveText(
			'dashboard',
		)
		await expect(page.locator('.dashboard-page-editor')).toBeVisible()
		await expect(page.locator('.form-page-editor')).toHaveCount(0)

		const logs = await addPage(page, 'logs')
		await expect(logs.locator('.page-list-editor__type-tag')).toHaveText('logs')
		await expect(page.locator('.logs-page-editor')).toBeVisible()
	})

	// @e2e openbuild-page-designer::duplicate-id-blocks-save-with-a-marked-error
	test('a duplicate page id marks both rows and disables save', async ({
		page,
	}) => {
		const first = await addPage(page, 'index')
		await first.getByPlaceholder('page id').fill('dup-e2e')
		await first.getByPlaceholder('/route/:param').fill('/dup-one')
		const second = await addPage(page, 'index')
		await second.getByPlaceholder('page id').fill('dup-e2e')
		await second.getByPlaceholder('/route/:param').fill('/dup-two')

		await expect(first).toHaveClass(/page-list-editor__row--error/)
		await expect(second).toHaveClass(/page-list-editor__row--error/)
		await expect(page.locator('.page-list-editor__error').first()).toContainText(
			'dup-e2e',
		)
		await expect(
			page.getByRole('button', { name: /save & open preview/i }).first(),
		).toBeDisabled()

		// Fixing the id clears the marks and re-enables save.
		await second.getByPlaceholder('page id').fill('dup-e2e-2')
		await expect(first).not.toHaveClass(/page-list-editor__row--error/)
		await expect(second).not.toHaveClass(/page-list-editor__row--error/)
		await expect(
			page.getByRole('button', { name: /save & open preview/i }).first(),
		).toBeEnabled()
	})
})
