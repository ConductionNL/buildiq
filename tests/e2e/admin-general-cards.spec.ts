/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * E2E coverage for the General tab in the board's cards (admin-general-board-cards):
 * Register, Template registry, Features, Health and Language model, each settings
 * card saving only its own keys.
 *
 *   @spec openspec/changes/admin-general-board-cards/tasks.md#task-2.1
 *
 * The admin settings page is admin-only, so this spec uses the admin session the
 * project's storage state carries. It saves the Features card with the switches
 * as they were, so it changes no setting.
 */

import { expect, test } from '@playwright/test'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
/** The admin page, relative to the configured base URL. */
const PAGE = '/index.php/settings/admin/buildiq'

test.describe('General tab in the board cards', () => {
	test('the General tab shows the five cards in the board order', async ({
		page,
	}) => {
		// @e2e settings-and-observability::the-page-opens-on-general
		await page.goto(PAGE)
		await expect(page.getByTestId('cn-admin-settings-tabs')).toBeVisible({
			timeout: 30_000,
		})
		// Match on the accessible name: the section heading renders its text with a
		// trailing space, so an anchored regex on the raw text content never matches.
		for (const name of [
			'Register',
			'Template registry',
			'Features',
			'Health',
			'Language model',
		]) {
			await expect(
				page.getByRole('heading', { level: 2, name, exact: true }),
			).toBeVisible()
		}
		await expect(page.locator('#register')).toBeVisible()
		await expect(page.locator('#section-store')).toBeVisible()
	})

	test('the Features card saves only its own settings', async ({ page }) => {
		// @e2e settings-and-observability::a-card-saves-only-its-own-settings
		await page.goto(PAGE)
		const features = page.locator('#section-features')
		await expect(features).toBeVisible({ timeout: 30_000 })
		const saved = page.waitForRequest(
			(request) =>
				request.method() === 'POST'
				&& request.url().includes('/apps/buildiq/api/settings'),
		)
		await features.getByRole('button', { name: 'Save' }).click()
		const body = (await saved).postDataJSON()
		expect(Object.keys(body).sort()).toEqual([
			'allow_offline_apps',
			'allow_page_code',
			'allow_script_steps',
		])
		await expect(features.getByRole('status')).toHaveText(
			'Settings saved successfully',
		)
		await expect(page.locator('#section-store').getByRole('status')).toHaveCount(
			0,
		)
	})

	test('Health and Language model read what buildiq needs', async ({ page }) => {
		// @e2e settings-and-observability::health-shows-what-buildiq-needs
		// @e2e settings-and-observability::language-model-says-whether-a-text-model-answers
		await page.goto(PAGE)
		await expect(page.getByTestId('cn-admin-settings-tabs')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByText('installed and reachable')).toBeVisible()
		await expect(page.getByText('Background jobs')).toBeVisible()
		await expect(page.getByText(/Task Processing/).last()).not.toHaveText(
			'Checking Task Processing…',
		)
	})

	test('a user who is not an administrator never learns when the background jobs ran', async ({
		browser,
	}) => {
		// @e2e settings-and-observability::only-an-administrator-learns-when-the-background-jobs-ran
		const context = await browser.newContext({
			storageState: 'tests/e2e/.auth/rbac-editor.json',
		})
		try {
			const response = await context.request.get(
				`${BASE_URL}/apps/buildiq/api/settings`,
				{
					headers: {
						'OCS-APIRequest': 'true',
						Accept: 'application/json',
					},
				},
			)
			// A refusal also keeps it from them; an answer must carry 0.
			if (response.ok()) {
				expect((await response.json()).last_cron).toBe(0)
			} else {
				expect([401, 403]).toContain(response.status())
			}
		} finally {
			await context.close()
		}
	})
})
