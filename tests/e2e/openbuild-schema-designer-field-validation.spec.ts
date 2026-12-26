/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-schema-designer, REQ-OBSD-003 and the
 * field-validation scenarios: required, length, pattern and range
 * set on a field persist on the stored schema.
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

const APP_SLUG = 'pw-sd-validation'
// A fresh slug per run, so the schema starts empty. Adding a required field is a breaking change, so the save is confirmed.
const SCHEMA_SLUG = `contact-${Date.now().toString(36)}`
const NAMESPACED_SLUG = `${APP_SLUG}-production-${SCHEMA_SLUG}`
const PATTERN = '^[1-9][0-9]{3} ?[A-Z]{2}$'

/**
 * ensureApp with a few retries: the wizard can lose a write to a briefly
 * locked database on a single-file SQLite instance.
 *
 * @param page Playwright page.
 */
async function ensureAppRetry(page: Page): Promise<void> {
	for (let attempt = 1; ; attempt++) {
		try {
			await ensureApp(page, APP_SLUG, 'PW SD Validation')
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

test.describe('openbuild-schema-designer: field validation settings', () => {
	test.use({ viewport: { width: 1600, height: 1400 } })
	test.describe.configure({ timeout: 150_000 })

	// @e2e openbuild-schema-designer::a-maker-sets-a-length-and-a-pattern-on-a-text-field
	// @e2e openbuild-schema-designer::a-maker-sets-a-range-on-a-number-field
	test('required, length, pattern and range persist on the stored schema', async ({
		page,
	}) => {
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
		await dialog.getByRole('textbox', { name: /^title$/i }).fill('Contact')
		await dialog.getByRole('button', { name: /^add schema$/i }).click()
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })
		await dismissOverlays(page)

		const postcode = await addField(page, 'postcode', 'Text')
		await postcode.getByText('Required', { exact: true }).click()
		await postcode.getByLabel('Max length').fill('7')
		await postcode.getByLabel('Pattern (regex, optional)').fill(PATTERN)

		const age = await addField(page, 'age', 'Number')
		await age.getByLabel('Minimum', { exact: true }).fill('0')
		await age.getByLabel('Maximum', { exact: true }).fill('120')

		await saveSchemaAndAwait(page, { confirmBreaking: true })

		const schema = await storedSchema(page)
		expect(schema.properties.postcode).toMatchObject({
			type: 'string',
			maxLength: 7,
			pattern: PATTERN,
		})
		expect(schema.properties.age).toMatchObject({
			type: 'number',
			minimum: 0,
			maximum: 120,
		})
		expect(schema.required).toContain('postcode')
		expect(schema.required).not.toContain('age')
	})
})
