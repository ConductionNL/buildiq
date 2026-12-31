// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for the palette scenarios of `form-field-kinds` (REQ-BQFK-005):
 * a field type dragged between two fields lands in that place, and a field type
 * added with the keyboard lands at the end and takes focus.
 *
 * Runs as the app owner (the admin session): the designer edits the production
 * version, and only an owner may write that.
 */

import type { Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from '../support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from '../support/baseUrl.ts'
import { readStagedManifest } from '../support/stagedManifest.ts'

const ADMIN_STORAGE_STATE = 'tests/e2e/.auth/admin.json'
const APP_SLUG = 'pw-form-palette'
const FORM_PAGE_ID = 'inspectie'

/**
 * Replace the app's form page with these fields and open it in the designer.
 *
 * @param page   A logged-in page.
 * @param fields The form's fields.
 */
async function openFormPage(
	page: Page,
	fields: Array<Record<string, unknown>>,
): Promise<void> {
	const url = `${BASE_URL}/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`
	const owner = await request.newContext({ storageState: ADMIN_STORAGE_STATE })
	const read = await owner.get(url, { headers: { 'OCS-APIRequest': 'true' } })
	expect(read.ok(), 'GET manifest must succeed').toBeTruthy()
	const manifest = await read.json()
	const pages = (manifest.pages || []).filter(
		(p: { id: string }) => p.id !== FORM_PAGE_ID,
	)
	pages.push({
		id: FORM_PAGE_ID,
		type: 'form',
		route: `/${FORM_PAGE_ID}`,
		title: 'Inspectie',
		config: { mode: 'create', fields },
	})
	const write = await owner.put(url, {
		headers: { 'OCS-APIRequest': 'true' },
		data: { manifest: { ...manifest, pages } },
	})
	expect(
		write.ok(),
		`seeding the form page must succeed: ${write.status()}`,
	).toBeTruthy()
	await owner.dispose()

	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
		{ waitUntil: 'domcontentloaded' },
	)
	await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
	await dismissOverlays(page)
	const row = page.locator('.page-list-editor__row').nth(pages.length - 1)
	await row.scrollIntoViewIfNeeded()
	await row.dispatchEvent('click')
	await expect(page.locator('.form-page-editor')).toBeVisible({ timeout: 30_000 })
}

/**
 * The staged fields of the form page.
 *
 * @param page A page with the designer open.
 * @return The fields.
 */
async function stagedFields(page: Page): Promise<Array<Record<string, any>>> {
	const manifest = await readStagedManifest(page)
	return manifest.pages.find((p: { id: string }) => p.id === FORM_PAGE_ID).config
		.fields
}

test.describe('form-field-kinds: the palette', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Form Palette')
	})

	// @e2e form-field-kinds::a-date-field-dropped-between-two-fields
	test('a date field dragged from the palette lands between the two fields it was dropped between', async ({
		page,
	}) => {
		await openFormPage(page, [
			{ key: 'naam', label: 'Naam', type: 'string' },
			{ key: 'email', label: 'E-mailadres', type: 'string' },
		])
		await expect(page.locator('.form-field-builder__row')).toHaveCount(2)

		// Slot 1 is the drop target between row 0 and row 1.
		// The slot is a thin strip that only opens while a drag is running, so the
		// drag is played as the browser would send it: start, over, drop, end.
		const transfer = await page.evaluateHandle(() => new DataTransfer())
		const palette = page.getByTestId('palette-date')
		const slot = page.getByTestId('drop-slot-1')
		await palette.dispatchEvent('dragstart', { dataTransfer: transfer })
		await slot.dispatchEvent('dragover', { dataTransfer: transfer })
		await slot.dispatchEvent('drop', { dataTransfer: transfer })
		await palette.dispatchEvent('dragend', { dataTransfer: transfer })

		await expect(page.locator('.form-field-builder__row')).toHaveCount(3)
		const fields = await stagedFields(page)
		expect(fields.map((field) => field.type)).toEqual([
			'string',
			'date',
			'string',
		])
		expect(fields[0].key).toBe('naam')
		expect(fields[2].key).toBe('email')
		// The new field sits in the middle row on screen as well.
		await expect(
			page.locator('.form-field-builder__row').nth(0).getByLabel('Key'),
		).toHaveValue('naam')
		await expect(
			page.locator('.form-field-builder__row').nth(2).getByLabel('Key'),
		).toHaveValue('email')
	})

	// @e2e form-field-kinds::adding-a-field-without-a-mouse
	test('Enter on a palette type adds that field at the end of the form and focuses it', async ({
		page,
	}) => {
		await openFormPage(page, [
			{ key: 'naam', label: 'Naam', type: 'string' },
			{ key: 'email', label: 'E-mailadres', type: 'string' },
		])
		await page.getByTestId('palette-file').focus()
		await page.keyboard.press('Enter')

		const rows = page.locator('.form-field-builder__row')
		await expect(rows).toHaveCount(3)
		const fields = await stagedFields(page)
		expect(fields.map((field) => field.type)).toEqual([
			'string',
			'string',
			'file',
		])
		// Focus moved into the new last row, not left on the palette.
		await expect(rows.nth(2).locator('.form-field-builder__key')).toBeFocused()
	})
})
