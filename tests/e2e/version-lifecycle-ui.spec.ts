/*
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — version-lifecycle-ui: the version list in the app detail
 * sidebar (rows, production marker, Open links, Release failure).
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureVersionChain } from './support/versionChain.ts'

const SLUG = 'pw-lifecycle'

async function appUuid(page: Page): Promise<string> {
	return page.evaluate(async (slug) => {
		const r = await fetch('/index.php/apps/buildiq/api/applications', {
			headers: { 'OCS-APIRequest': 'true' },
		})
		const d = await r.json()
		const rows = Array.isArray(d) ? d : (d?.results ?? [])
		const app = rows.find((x: Record<string, unknown>) => x?.slug === slug)
		return (app?.['@self']?.id ?? app?.id ?? '') as string
	}, SLUG)
}

async function openHistory(page: Page): Promise<void> {
	await page.goto(`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`, {
		waitUntil: 'domcontentloaded',
	})
	const tab = page.getByRole('tab', { name: /version history/i }).first()
	const openSidebar = page.getByRole('button', {
		name: 'Open sidebar',
		exact: true,
	})
	await expect(async () => {
		if (!(await tab.isVisible().catch(() => false))) {
			await openSidebar.click({ timeout: 10_000 })
		}
		await tab.click({ timeout: 10_000 })
		await expect(tab).toHaveAttribute('aria-selected', 'true', {
			timeout: 5_000,
		})
		await expect(page.locator('.version-history__row').first()).toBeVisible({
			timeout: 5_000,
		})
	}).toPass({ timeout: 60_000, intervals: [500, 1_000, 2_000] })
}

test.describe('version-lifecycle-ui', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureVersionChain(page, SLUG, 'PW Lifecycle Fixture')
	})

	// @e2e version-lifecycle-ui::versions-render-for-an-app-with-at-least-one-version
	// @e2e version-lifecycle-ui::slug-is-passed-to-the-version-list
	test('the list calls the slug-based endpoint and renders one row per version', async ({
		page,
	}) => {
		const called = page.waitForRequest(
			(r) =>
				r.url().includes(`/api/applications/${SLUG}/versions`)
				&& r.method() === 'GET',
			{ timeout: 60_000 },
		)
		await openHistory(page)
		await called
		await expect(page.locator('.version-history__row')).toHaveCount(3)
		await expect(page.locator('.version-history__empty')).toHaveCount(0)
	})

	// @e2e version-lifecycle-ui::production-version-is-marked
	test('only the production row carries the production marker', async ({
		page,
	}) => {
		await openHistory(page)
		const marked = page.locator('.version-history__badge--production')
		await expect(marked).toHaveCount(1)
		const prodRow = page.locator('.version-history__row--current')
		await expect(prodRow).toHaveCount(1)
		await expect(prodRow).toContainText('production')
		await expect(
			prodRow.locator('.version-history__badge--production'),
		).toBeVisible()
	})

	// @e2e version-lifecycle-ui::click-a-non-production-version-opens-it-scoped
	// @e2e version-lifecycle-ui::click-the-production-version-opens-the-canonical-url
	test('Open targets ?_version= for drafts and the canonical URL for production', async ({
		page,
	}) => {
		await openHistory(page)
		const staging = page
			.locator('.version-history__row', { hasText: 'staging' })
			.first()
		await expect(
			staging.locator('a.version-history__btn', { hasText: 'Open' }),
		).toHaveAttribute(
			'href',
			new RegExp(`/apps/buildiq/builder/${SLUG}\\?_version=staging$`),
		)
		const prod = page.locator('.version-history__row--current')
		const href = await prod
			.locator('a.version-history__btn', { hasText: 'Open' })
			.getAttribute('href')
		expect(href).toMatch(new RegExp(`/apps/buildiq/builder/${SLUG}$`))
		expect(href).not.toContain('_version')
	})

	// @e2e version-lifecycle-ui::release-failure-surfaces-an-error-and-does-not-silently-double-produce
	test('a failed release shows an error and keeps the production marker', async ({
		page,
	}) => {
		await openHistory(page)
		await page.route('**/versions/*/release', (route) =>
			route.fulfill({
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify({ message: 'boom' }),
			}),
		)
		const draft = page
			.locator('.version-history__row', { hasText: 'staging' })
			.first()
		await draft.getByRole('button', { name: 'Release' }).click()
		await expect(page.getByText(/Release failed/).first()).toBeVisible({
			timeout: 15_000,
		})
		await expect(page.locator('.version-history__row--current')).toContainText(
			'production',
		)
		await expect(
			page.locator('.version-history__badge--production'),
		).toHaveCount(1)
	})
})
