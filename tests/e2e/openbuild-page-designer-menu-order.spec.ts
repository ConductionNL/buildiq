/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-001: drag-reorder
 * renumbers `order`, and a child entry cannot be nested a third level.
 * The reorder test saves the menu it builds; it resets the menu first so a
 * re-run starts from the same baseline.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-menu-order'
const MANIFEST_URL = `/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`

test.describe('openbuild-page-designer: menu tree order and depth', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Menu Order')
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		// Reset to a menu with no entries so ids and order are known.
		await page.evaluate(async (url) => {
			const tok =
				window.OC?.requestToken
				|| document.querySelector('head')?.getAttribute('data-requesttoken')
				|| ''
			const headers = {
				requesttoken: tok,
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/json',
			}
			const current = await (await fetch(url, { headers })).json()
			await fetch(url, {
				method: 'PUT',
				headers,
				body: JSON.stringify({ manifest: { ...current, menu: [] } }),
			})
		}, MANIFEST_URL)
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::drag-reorder-updates-the-manifest-in-order
	test('dragging the third entry to the top renumbers order 0, 1, 2 in the saved manifest', async ({
		page,
	}) => {
		const entries = page.locator(
			'.menu-tree-editor__list > .menu-tree-editor__entry',
		)
		for (const id of ['first', 'second', 'third']) {
			await page.locator('.menu-tree-editor__add').click()
			const row = entries.last()
			await row.getByPlaceholder('id').first().fill(id)
			await row.getByPlaceholder('label').first().fill(id)
		}
		await expect(entries).toHaveCount(3)

		await entries
			.nth(2)
			.locator('.menu-tree-editor__drag-handle')
			.first()
			.dragTo(entries.nth(0).locator('.menu-tree-editor__drag-handle').first())

		await expect(entries.nth(0).getByPlaceholder('id').first()).toHaveValue(
			'third',
		)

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
					return (stored.menu || []).map((m) => `${m.id}:${m.order}`)
				},
				{ timeout: 30_000 },
			)
			.toEqual(['third:0', 'first:1', 'second:2'])
	})

	// @e2e openbuild-page-designer::child-nesting-blocks-third-level-adds
	test('a child entry offers no way to add a third level', async ({ page }) => {
		await page.locator('.menu-tree-editor__add').click()
		const entry = page.locator('.menu-tree-editor__entry').first()
		await entry.getByTitle('Add child').click()

		const child = entry.locator('.menu-tree-editor__row--child')
		await expect(child).toHaveCount(1)
		// The child row carries remove, but no add-child: depth stops at two.
		await expect(child.getByTitle('Add child')).toHaveCount(0)
		await expect(child.getByTitle('Remove child')).toHaveCount(1)
		await expect(page.locator('.menu-tree-editor__error')).toHaveCount(0)
		// Only the top-level row can add a child.
		await expect(entry.getByTitle('Add child')).toHaveCount(1)
	})
})
