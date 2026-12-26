/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A registry-less instance keeps its built-in templates.
 *
 * With no shared template catalogue configured the Templates tab lists the
 * four seeded templates as its primary content, renders no shared catalogue
 * section and makes no outbound request from the browser.
 */

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL } from './support/baseUrl.ts'

const SEEDED = [
	'Permit Tracker',
	'Employee Onboarding',
	'Stakeholder Consultation',
	'Incident Reporter',
]

test.describe('Template gallery without a shared catalogue', () => {
	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
	})

	/**
	 * Open the gallery and collect every request the browser makes while it
	 * settles.
	 */
	async function openGallery(page): Promise<string[]> {
		const urls: string[] = []
		page.on('request', (req) => urls.push(req.url()))
		await page.goto(`${E2E_BASE_URL}/apps/buildiq/templates`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.locator('.template-gallery')).toBeVisible({
			timeout: 45_000,
		})
		await dismissOverlays(page)
		await expect(page.getByTestId('builtin-templates')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByTestId('builtin-template-card').first()).toBeVisible({
			timeout: 30_000,
		})
		return urls
	}

	// @e2e openbuild-remote-template-store::local-templates-render-with-no-registry-configured
	test('lists the seeded templates and makes no outbound request without a registry', async ({
		page,
	}) => {
		const storeResponse = page.waitForResponse(
			(res) => /\/apps\/buildiq\/api\/store\/templates/.test(res.url()),
			{ timeout: 60_000 },
		)
		const urls = await openGallery(page)

		const cards = page.getByTestId('builtin-template-card')
		for (const title of SEEDED) {
			await expect(
				cards.filter({ hasText: title }),
				`${title} is listed`,
			).toHaveCount(1)
		}

		// The marketplace section is not rendered, and the browser itself
		// reaches nothing outside this Nextcloud.
		await expect(page.getByTestId('shared-catalogue')).toHaveCount(0)
		await expect(page.getByTestId('catalogue-setup-note')).toBeVisible()
		await expect(cards).toHaveCount(SEEDED.length)
		// Buildiq's own endpoint answers that no catalogue is configured, so
		// nothing is asked of a registry.
		const body = await (await storeResponse).json()
		expect(body.outcome).toBe('not_configured')
		expect(body.cards ?? []).toEqual([])
		const origin = new URL(E2E_BASE_URL).origin
		const outbound = urls.filter(
			(u) => /^https?:/.test(u) && !u.startsWith(origin),
		)
		expect(outbound).toEqual([])
	})
})
