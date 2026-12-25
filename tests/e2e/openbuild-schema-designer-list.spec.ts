/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-schema-designer, REQ-OBSD-001/002: the schema
 * list shows the current virtual app's schemas only, with slug, title,
 * version and property count.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const LIST_APP = 'pw-sd-list'
const OTHER_APP = 'pw-sd-other'

/**
 * ensureApp with a few retries: the wizard can lose a write to a briefly
 * locked database on a single-file SQLite instance.
 *
 * @param page Playwright page.
 * @param slug Virtual app slug.
 * @param title Virtual app title.
 */
async function ensureAppRetry(
	page: Page,
	slug: string,
	title: string,
): Promise<void> {
	for (let attempt = 1; ; attempt++) {
		try {
			await ensureApp(page, slug, title)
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
 * Open an app's schema list and wait for the panel.
 *
 * @param page Playwright page.
 * @param slug Virtual app slug.
 */
async function openSchemas(page: Page, slug: string): Promise<void> {
	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${slug}/schemas?_version=production`,
		{ waitUntil: 'domcontentloaded' },
	)
	await expect(page.locator('.buildiq-schema-list')).toBeVisible({
		timeout: 45_000,
	})
	await dismissOverlays(page)
}

/**
 * Add a schema through the Add schema dialog and return to the list.
 *
 * @param page Playwright page.
 * @param slug Schema slug.
 * @param title Schema title.
 */
async function addSchema(page: Page, slug: string, title: string): Promise<void> {
	await page
		.getByRole('button', { name: /add schema/i })
		.first()
		.click()
	const dialog = page
		.locator('[role="dialog"]')
		.filter({ hasText: /add schema/i })
		.first()
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByRole('textbox', { name: /schema slug/i }).fill(slug)
	await dialog.getByRole('textbox', { name: /^title$/i }).fill(title)
	await dialog.getByRole('button', { name: /^add schema$/i }).click()
}

test.describe('openbuild-schema-designer: schema list', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })
	test.describe.configure({ timeout: 120_000, mode: 'serial' })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
	})

	// @e2e openbuild-schema-designer::designer-lists-the-schemas-of-the-current-virtual-app
	// @e2e openbuild-schema-designer::schemas-from-other-virtual-apps-are-not-listed
	test("the list shows this app's schema row and hides another app's schema", async ({
		page,
	}) => {
		await ensureAppRetry(page, LIST_APP, 'PW SD List')
		await ensureAppRetry(page, OTHER_APP, 'PW SD Other')

		await openSchemas(page, OTHER_APP)
		const otherRows = page.locator('.buildiq-schema-list__row')
		if (
			(await otherRows.filter({ hasText: 'pw-other-customer' }).count()) === 0
		) {
			await addSchema(page, 'pw-other-customer', 'Other Customer')
			await expect(
				page.getByRole('button', { name: /back to schemas/i }),
			).toBeVisible({ timeout: 45_000 })
		}

		await openSchemas(page, LIST_APP)
		const rows = page.locator('.buildiq-schema-list__row')
		if ((await rows.filter({ hasText: 'pw-list-listed' }).count()) === 0) {
			await addSchema(page, 'pw-list-listed', 'Listed Row')
			await expect(
				page.getByRole('button', { name: /back to schemas/i }),
			).toBeVisible({ timeout: 45_000 })
			await openSchemas(page, LIST_APP)
		}

		const row = rows.filter({ hasText: 'pw-list-listed' })
		await expect(row).toHaveCount(1)
		await expect(row.locator('.buildiq-schema-list__row-title')).toHaveText(
			'Listed Row',
		)
		const meta = row.locator('.buildiq-schema-list__row-meta')
		await expect(meta.locator('code')).toContainText(
			`${LIST_APP}-production-pw-list-listed`,
		)
		await expect(meta).toContainText(/v\S+/)
		await expect(meta).toContainText(/0 properties/)

		// The other app's schema is not in this app's namespace.
		await expect(rows.filter({ hasText: 'pw-other-customer' })).toHaveCount(0)
	})
})
