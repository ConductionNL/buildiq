/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * E2E coverage for the admin page in tabs (admin-settings-tabs, hydra fleet
 * change row 15): General (version card, Configuration) | Starter templates.
 *
 *   @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-3.1
 *
 * The admin settings page is admin-only, so this spec uses the admin session
 * the project's storage state carries. It changes nothing: it never presses
 * Install templates.
 */

import { expect, test } from '@playwright/test'
/** The admin page, relative to the configured base URL. */
const PAGE = '/index.php/settings/admin/buildiq'

test.describe('Admin page in tabs', () => {
	test('the page opens on General with Configuration and no install action', async ({
		page,
	}) => {
		// @e2e settings-and-observability::the-page-opens-on-general
		await page.goto(PAGE)
		const strip = page.getByTestId('cn-admin-settings-tabs')
		await expect(strip).toBeVisible({ timeout: 30_000 })
		const tabs = strip.getByRole('tab')
		await expect(tabs).toHaveCount(2)
		await expect(tabs.first()).toHaveAttribute('aria-selected', 'true')
		await expect(page.locator('#register')).toBeVisible()
		// The Starter templates panel is not mounted.
		await expect(
			page.getByRole('button', { name: 'Install templates' }),
		).toHaveCount(0)
	})

	test('a link opens the Starter templates tab', async ({ page }) => {
		// @e2e settings-and-observability::a-link-opens-the-starter-templates-tab
		await page.goto(`${PAGE}#templates`)
		const strip = page.getByTestId('cn-admin-settings-tabs')
		await expect(strip).toBeVisible({ timeout: 30_000 })
		await expect(strip.getByRole('tab').nth(1)).toHaveAttribute(
			'aria-selected',
			'true',
		)
		await expect(
			page.getByRole('button', { name: 'Install templates' }),
		).toBeVisible()
		await expect(page.locator('#register')).toHaveCount(0)
	})

	test('opening a tab puts it in the address and a reload keeps it', async ({
		page,
	}) => {
		await page.goto(PAGE)
		const strip = page.getByTestId('cn-admin-settings-tabs')
		await expect(strip).toBeVisible({ timeout: 30_000 })
		await strip.getByRole('tab').nth(1).click()
		await expect(
			page.getByRole('button', { name: 'Install templates' }),
		).toBeVisible()
		await expect(page).toHaveURL(/#templates$/)
		await page.reload()
		await expect(
			page.getByRole('button', { name: 'Install templates' }),
		).toBeVisible({ timeout: 30_000 })
	})

	test('the store anchor of the Integrations page still lands on General', async ({
		page,
	}) => {
		// @e2e settings-and-observability::an-anchor-that-names-no-tab-opens-general
		// lib/Settings/connections.json links the Template store row to
		// `#section-store`; a fragment that names no tab opens the first one.
		await page.goto(`${PAGE}#section-store`)
		await expect(page.getByTestId('cn-admin-settings-tabs')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.locator('#section-store')).toBeVisible()
	})
})
