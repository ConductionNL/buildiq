/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A built page on a phone (platform-properties, REQ-PLAT-001).
 *
 * The maker designs one page and the shared renderer adapts it. On a 390 pixel
 * wide viewport the index page must fit without the page itself scrolling
 * sideways (a wide table may scroll inside its own box), and the app's
 * navigation must fold away behind Nextcloud's navigation toggle.
 */

import type { TemplateApp } from './support/templateApp.ts'

import { expect, test } from '@playwright/test'
import { suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import {
	adminPage,
	cloneTemplateApp,
	deleteApp,
	fixtureSlug,
	readManifest,
} from './support/templateApp.ts'

const ADMIN_STORAGE_STATE = 'tests/e2e/.auth/admin.json'

/** The fixture app, cloned in beforeAll. */
let app: TemplateApp | null = null

/** The route of its index page of cases. */
let pageRoute = ''

test.describe('platform-properties: an index page on a phone', () => {
	test.use({
		storageState: ADMIN_STORAGE_STATE,
		viewport: { width: 390, height: 844 },
	})

	test.beforeAll(async ({ browser }) => {
		const page = await adminPage(browser)
		try {
			await suppressSupportDialog(page)
			app = await cloneTemplateApp(
				page,
				fixtureSlug('phone'),
				'PW Phone Page',
			)
			const manifest = await readManifest(page, app.slug)
			const index = (manifest.pages || []).find(
				(p: Record<string, any>) =>
					p.type === 'index' && p.config?.schema === app!.schema,
			)
			expect(index, 'the template has an index page on its schema').toBeTruthy()
			pageRoute = String(index.route ?? `/${index.id}`).replace(/^\/+/, '')
		} finally {
			await page.close()
		}
	})

	test.afterAll(async ({ browser }) => {
		const page = await adminPage(browser)
		try {
			await deleteApp(page, app?.uuid ?? '')
		} finally {
			await page.close()
		}
	})

	test('the page fits the width and the navigation folds away', async ({
		page,
	}) => {
		// @e2e platform-properties::an-index-page-on-a-phone
		await suppressSupportDialog(page)
		expect(app, 'the fixture app was cloned').not.toBeNull()
		await page.goto(
			`${BASE_URL}/index.php/apps/buildiq/builder/${app!.slug}/${pageRoute}`,
			{ waitUntil: 'domcontentloaded' },
		)

		await expect(
			page.getByRole('heading', { level: 1 }).first(),
		).toBeVisible({ timeout: 30_000 })

		const widths = await page.evaluate(() => ({
			scroll: document.documentElement.scrollWidth,
			client: document.documentElement.clientWidth,
		}))
		expect(
			widths.scroll,
			`the page is ${widths.scroll}px wide in a ${widths.client}px viewport`,
		).toBeLessThanOrEqual(widths.client)

		// Folded away: the toggle offers to open the navigation, and the app's
		// navigation landmark is hidden. The toggle mounts with the navigation,
		// so wait for it first; on a desktop width it reads "Close navigation".
		await expect(
			page.getByRole('button', { name: /open navigation/i }).first(),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			page.getByRole('navigation', { name: 'Main navigation' }),
		).toBeHidden()
	})
})
