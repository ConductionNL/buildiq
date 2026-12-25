/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-schema-designer: REQ-OBSD-008 (a field is
 * removed only after a confirmation click) and REQ-OBSD-009 (an automatic
 * number is written as x-openregister-generated, and a format without a
 * counter is refused).
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { saveSchemaAndAwait } from './support/schemaSave.ts'

const APP_SLUG = 'pw-sd-removal'
// A fresh slug per run, so the schema starts empty.
const SCHEMA_SLUG = `factuur-${Date.now().toString(36)}`
const NAMESPACED_SLUG = `${APP_SLUG}-production-${SCHEMA_SLUG}`

/**
 * ensureApp with a few retries: the wizard can lose a write to a briefly
 * locked database on a single-file SQLite instance.
 *
 * @param page Playwright page.
 */
async function ensureAppRetry(page: Page): Promise<void> {
	for (let attempt = 1; ; attempt++) {
		try {
			await ensureApp(page, APP_SLUG, 'PW SD Removal')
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
 * The stored schema, read by slug from OpenRegister.
 *
 * @param page A signed-in page.
 * @return The schema JSON.
 */
async function storedSchema(page: Page): Promise<any> {
	return page.evaluate(async (slug) => {
		const resp = await fetch(
			`/index.php/apps/openregister/api/schemas/${slug}`,
			{ headers: { 'OCS-APIRequest': 'true' } },
		)
		return resp.json()
	}, NAMESPACED_SLUG)
}

/**
 * Add a field: name it and pick its named type.
 *
 * @param page Page with the designer open.
 * @param name Property name.
 * @param type Named type label as the picker shows it.
 * @return The new row.
 */
async function addField(page: Page, name: string, type: string): Promise<Locator> {
	const rows = page.locator('.buildiq-field-editor__row')
	const index = await rows.count()
	await page.getByRole('button', { name: /add field/i }).click()
	const row = rows.nth(index)
	await row.getByLabel('Name', { exact: false }).first().fill(name)
	await row.getByLabel('Type', { exact: true }).click()
	await page
		.getByRole('option', { name: new RegExp(`^${type}$`) })
		.first()
		.click()
	return row
}

/**
 * Create the empty schema and open it in the designer.
 *
 * @param page Playwright page.
 */
async function openNewSchema(page: Page): Promise<void> {
	await suppressSupportDialog(page)
	await ensureAppRetry(page)
	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/schemas?_version=production`,
		{ waitUntil: 'domcontentloaded' },
	)
	await expect(page.locator('.buildiq-schema-list')).toBeVisible({
		timeout: 45_000,
	})
	await dismissOverlays(page)

	await page
		.getByRole('button', { name: /add schema/i })
		.first()
		.click()
	const dialog = page
		.locator('[role="dialog"]')
		.filter({ hasText: /add schema/i })
		.first()
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByRole('textbox', { name: /schema slug/i }).fill(SCHEMA_SLUG)
	await dialog.getByRole('textbox', { name: /^title$/i }).fill('Factuur')
	await dialog.getByRole('button', { name: /^add schema$/i }).click()
	await expect(page.getByRole('button', { name: /back to schemas/i })).toBeVisible(
		{ timeout: 45_000 },
	)
	await dismissOverlays(page)
}

test.describe('openbuild-schema-designer: removing a field and automatic numbers', () => {
	test.use({ viewport: { width: 1600, height: 1400 } })
	test.describe.configure({ mode: 'serial', timeout: 150_000 })

	let page: Page

	test.beforeAll(async ({ browser }) => {
		page = await (
			await browser.newContext({ viewport: { width: 1600, height: 1400 } })
		).newPage()
	})

	test.afterAll(async () => {
		await page.context().close()
	})

	// @e2e openbuild-schema-designer::delete-field-requires-a-confirmation-click
	test('a field is removed only after the confirmation click', async ({
		browser,
	}) => {
		void browser
		await openNewSchema(page)
		const rows = page.locator('.buildiq-field-editor__row')
		const field = await addField(page, 'notitie', 'Text')
		await expect(rows).toHaveCount(1)

		// WHEN the maker clicks the remove action, THEN a confirmation dialog renders
		await field.getByRole('button', { name: /remove field/i }).click()
		const dialog = page
			.locator('[role="dialog"]')
			.filter({ hasText: /about to remove the property notitie/i })
			.first()
		await expect(dialog).toBeVisible({ timeout: 15_000 })

		// AND the property is still staged until the dialog is confirmed
		await expect(rows).toHaveCount(1)
		await dialog.getByRole('button', { name: /^cancel$/i }).click()
		await expect(dialog).toBeHidden()
		await expect(rows).toHaveCount(1)

		// Confirming removes it.
		await field.getByRole('button', { name: /remove field/i }).click()
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await dialog.getByRole('button', { name: /^delete property$/i }).click()
		await expect(rows).toHaveCount(0)
	})

	// @e2e openbuild-schema-designer::a-format-without-a-counter
	test('a format without a counter is refused with a message and no example', async () => {
		const field = await addField(page, 'nummer', 'Text')
		await field.getByText('Automatic number', { exact: true }).click()
		const format = field.getByLabel('Number format')
		await format.fill('INV-{year}')

		// THEN the designer says the format needs a counter ...
		await expect(
			field.getByText(/format needs a counter such as \{seq:4\}/i),
		).toBeVisible()
		// ... and shows no example number for it.
		await expect(field.getByText(/^Next number:/)).toHaveCount(0)
	})

	// @e2e openbuild-schema-designer::invoice-numbers
	test('an automatic number is stored as x-openregister-generated with its example', async () => {
		const field = page.locator('.buildiq-field-editor__row').first()
		await field.getByLabel('Counter name').fill(SCHEMA_SLUG)
		await field.getByLabel('Number format').fill('INV-{year}-{seq:4}')
		await field
			.getByText('Restart the counter each year', { exact: true })
			.click()

		// THEN the designer shows the example for the first number of this year
		const year = new Date().getFullYear()
		await expect(field.getByText(`Next number: INV-${year}-0001`)).toBeVisible()

		// AND the saved property carries the keyword
		await saveSchemaAndAwait(page)
		const schema = await storedSchema(page)
		expect(schema.properties.nummer['x-openregister-generated']).toMatchObject({
			sequence: SCHEMA_SLUG,
			format: 'INV-{year}-{seq:4}',
			resetOn: 'year',
		})
	})
})
