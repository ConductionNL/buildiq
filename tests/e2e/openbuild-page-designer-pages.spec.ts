/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-002: the page list
 * editor's add-by-type flow and its duplicate-id marks. Nothing is saved, so
 * the fixture app stays as ensureApp() left it.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-pages'

test.describe('openbuild-page-designer: page list editor', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Pages')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::page-type-pick-mounts-the-matching-sub-editor
	test('picking type form appends a form page and mounts the form sub-editor', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()

		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('form')
		await page.getByRole('button', { name: /^confirm$/i }).click()

		await expect(rows).toHaveCount(before + 1)
		const added = rows.nth(before)
		await expect(added.locator('.page-list-editor__type-tag')).toHaveText('form')
		// A placeholder id and route were minted for the author to replace.
		await expect(added.getByPlaceholder('page id')).not.toHaveValue('')
		await expect(added.getByPlaceholder('/route/:param')).not.toHaveValue('')
		// The centre pane now shows the form sub-editor.
		await expect(page.locator('.form-page-editor')).toBeVisible({
			timeout: 15_000,
		})
	})

	// @e2e openbuild-page-designer::duplicate-id-blocks-save-with-a-marked-error
	test('two pages with the same id are both marked and the duplicate is named', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		for (const type of ['index', 'dashboard']) {
			await page.locator('.page-list-editor__add').click()
			await page.locator('.page-list-editor__select').selectOption(type)
			await page.getByRole('button', { name: /^confirm$/i }).click()
		}
		const count = await rows.count()
		expect(count).toBeGreaterThanOrEqual(2)
		await expect(page.locator('.page-list-editor__error')).toHaveCount(0)

		const a = rows.nth(count - 2)
		const b = rows.nth(count - 1)
		await a.getByPlaceholder('page id').fill('dup-id')
		await b.getByPlaceholder('page id').fill('dup-id')

		await expect(a).toHaveClass(/page-list-editor__row--error/)
		await expect(b).toHaveClass(/page-list-editor__row--error/)
		await expect(
			page.locator('.page-list-editor__error', {
				hasText: 'Duplicate page ids:',
			}),
		).toContainText('dup-id')

		// Fixing one id clears both marks.
		await b.getByPlaceholder('page id').fill('dup-id-two')
		await expect(a).not.toHaveClass(/page-list-editor__row--error/)
		await expect(b).not.toHaveClass(/page-list-editor__row--error/)
		await expect(
			page.locator('.page-list-editor__error', {
				hasText: 'Duplicate page ids:',
			}),
		).toHaveCount(0)
	})
})
