/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A registry-less instance keeps its built-in templates.
 *
 * With no shared template catalogue configured, the Templates store page lists
 * the four seeded templates in its Built-in templates section, draws no shared
 * catalogue section and makes no request from the browser to a host outside
 * this Nextcloud.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL } from './support/baseUrl.ts'

const SEEDED = [
	'Permit Tracker',
	'Employee Onboarding',
	'Stakeholder Consultation',
	'Incident Reporter',
]
const BUILTIN = '[data-testid="store-section-builtin"]'
const BUILTIN_CARD = `${BUILTIN} [data-testid="store-section-card"]`

test.describe('Templates store page without a shared catalogue', () => {
	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
	})

	/**
	 * Open the Templates store page and collect every request the browser makes
	 * while it settles.
	 *
	 * @param page Playwright page.
	 * @return The URLs the browser requested.
	 */
	async function openStore(page: Page): Promise<string[]> {
		const urls: string[] = []
		page.on('request', (req) => urls.push(req.url()))
		await page.goto(`${E2E_BASE_URL}/apps/buildiq/templates`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.locator('[data-testid="store-page"]')).toBeVisible({
			timeout: 45_000,
		})
		await dismissOverlays(page)
		await expect(page.locator(BUILTIN)).toBeVisible({ timeout: 30_000 })
		await expect(page.locator(BUILTIN_CARD).first()).toBeVisible({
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
		const urls = await openStore(page)

		const cards = page.locator(BUILTIN_CARD)
		for (const title of SEEDED) {
			await expect(
				cards.filter({ hasText: title }),
				`${title} is listed`,
			).toHaveCount(1)
		}

		// Buildiq's own endpoint answers that no catalogue is configured, so the
		// shared catalogue section is left out and nothing is asked of a registry.
		const body = await (await storeResponse).json()
		expect(body.outcome).toBe('not_configured')
		expect(body.cards ?? []).toEqual([])
		await expect(page.locator('[data-testid="store-section-catalogue"]')).toHaveCount(0)

		// The browser itself reaches nothing outside this Nextcloud.
		const origin = new URL(E2E_BASE_URL).origin
		const outbound = urls.filter(
			(u) => /^https?:/.test(u) && !u.startsWith(origin),
		)
		expect(outbound).toEqual([])
	})
})
