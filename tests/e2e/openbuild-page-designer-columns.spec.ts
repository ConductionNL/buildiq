/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-004: the index page's
 * column picker offers the @self.* metadata entries and a pick is stored as
 * the string shorthand. The test saves the page it adds, so it removes that
 * page from the stored manifest first.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-columns'
const MANIFEST_URL = `/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`
const PAGE_ID = 'cols-by-e2e'
const PAGE_ROUTE = '/cols-by-e2e'

const SELF_KEYS = [
	'@self.uuid',
	'@self.created',
	'@self.updated',
	'@self.owner',
	'@self.organisation',
	'@self.locked',
]

test.describe('openbuild-page-designer: column picker', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Columns')
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await page.evaluate(
			async ({ url, route }) => {
				const tok =
					window.OC?.requestToken
					|| document
						.querySelector('head')
						?.getAttribute('data-requesttoken')
					|| ''
				const headers = {
					requesttoken: tok,
					'OCS-APIRequest': 'true',
					'Content-Type': 'application/json',
				}
				const current = await (await fetch(url, { headers })).json()
				const pages = (current.pages || []).filter((p) => p.route !== route)
				await fetch(url, {
					method: 'PUT',
					headers,
					body: JSON.stringify({ manifest: { ...current, pages } }),
				})
			},
			{ url: MANIFEST_URL, route: PAGE_ROUTE },
		)
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::column-picker-offers-self-metadata-fields
	test('the column picker lists the six @self.* entries and a pick is stored as shorthand', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()
		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('index')
		await page.getByRole('button', { name: /^confirm$/i }).click()
		await expect(rows).toHaveCount(before + 1)
		const added = rows.nth(before)
		await added.getByPlaceholder('page id').fill(PAGE_ID)
		await added.getByPlaceholder('/route/:param').fill(PAGE_ROUTE)

		await expect(page.locator('.index-page-editor')).toBeVisible({
			timeout: 15_000,
		})
		await page.locator('.column-builder__add').click()
		const picker = page.locator('select.column-builder__key').first()
		const metadata = picker.locator('optgroup').filter({
			has: page.locator('option[value^="@self."]'),
		})
		await expect(metadata.locator('option')).toHaveCount(SELF_KEYS.length)
		for (const key of SELF_KEYS) {
			await expect(metadata.locator(`option[value="${key}"]`)).toHaveCount(1)
		}

		await picker.selectOption('@self.created')
		await page.getByRole('button', { name: /save pages/i }).click()
		await expect
			.poll(
				async () => {
					const stored = await page.evaluate(async (url) => {
						const resp = await fetch(url, {
							headers: { 'OCS-APIRequest': 'true' },
						})
						return resp.json()
					}, MANIFEST_URL)
					const saved = (stored.pages || []).find((p) => p.id === PAGE_ID)
					return saved?.config?.columns
				},
				{ timeout: 30_000 },
			)
			.toEqual(['@self.created'])
	})
})
