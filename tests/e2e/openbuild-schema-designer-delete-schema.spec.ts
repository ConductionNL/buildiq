/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-schema-designer, REQ-OBSD-008: deleting a
 * schema asks the maker to type its slug, and cancelling keeps the schema.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-sd-delete'
// A fresh slug per run, so the row is ours alone.
const SCHEMA_SLUG = `weg-${Date.now().toString(36)}`

/**
 * ensureApp with a few retries: the wizard can lose a write to a briefly
 * locked database on a single-file SQLite instance.
 *
 * @param page Playwright page.
 */
async function ensureAppRetry(page: Page): Promise<void> {
	for (let attempt = 1; ; attempt++) {
		try {
			await ensureApp(page, APP_SLUG, 'PW SD Delete')
			return
		} catch (err) {
			if (attempt >= 4) {
				throw err
			}
			await page.waitForTimeout(2_000)
		}
	}
}

/**
 * Open the schema list of the test app.
 *
 * @param page Playwright page.
 */
async function openSchemas(page: Page): Promise<void> {
	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/schemas?_version=production`,
		{ waitUntil: 'domcontentloaded' },
	)
	await expect(page.locator('.buildiq-schema-list')).toBeVisible({
		timeout: 45_000,
	})
	await dismissOverlays(page)
}

test.describe('openbuild-schema-designer: deleting a schema', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })
	test.describe.configure({ timeout: 150_000 })

	// @e2e openbuild-schema-designer::delete-schema-requires-typing-the-slug
	test('the Delete button waits for the typed slug and cancelling keeps the schema', async ({
		page,
	}) => {
		await suppressSupportDialog(page)
		await ensureAppRetry(page)
		await openSchemas(page)

		await page
			.getByRole('button', { name: /add schema/i })
			.first()
			.click()
		const add = page
			.locator('[role="dialog"]')
			.filter({ hasText: /add schema/i })
			.first()
		await expect(add).toBeVisible({ timeout: 15_000 })
		await add.getByRole('textbox', { name: /schema slug/i }).fill(SCHEMA_SLUG)
		await add.getByRole('textbox', { name: /^title$/i }).fill('Weg ermee')
		await add.getByRole('button', { name: /^add schema$/i }).click()
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })
		await openSchemas(page)

		const row = page
			.locator('.buildiq-schema-list__row')
			.filter({ hasText: SCHEMA_SLUG })
		await expect(row).toHaveCount(1)

		// WHEN the maker clicks the delete action on the schema row
		await row.getByRole('button', { name: /actions/i }).click()
		await page.getByRole('menuitem', { name: /^delete$/i }).click()
		const dialog = page
			.locator('[role="dialog"]')
			.filter({ hasText: /about to delete the schema/i })
			.first()
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		const confirm = dialog.getByRole('button', { name: /^delete schema$/i })
		const slugField = dialog.getByLabel('Type the slug to confirm')
		const slug = (await slugField.getAttribute('placeholder')) || ''
		expect(slug).toContain(SCHEMA_SLUG)

		// THEN Delete stays disabled until the slug is typed exactly
		await expect(confirm).toBeDisabled()
		await slugField.fill(slug.slice(0, -1))
		await expect(confirm).toBeDisabled()
		await slugField.fill(slug)
		await expect(confirm).toBeEnabled()

		// AND cancelling leaves the schema in the list
		await dialog.getByRole('button', { name: /^cancel$/i }).click()
		await expect(dialog).toBeHidden()
		await expect(row).toHaveCount(1)
	})
})
