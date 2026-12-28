/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — application-detail-overview: the KPI grid, the default
 * insights window and the activity card, driven by a stubbed insights answer.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureVersionChain } from './support/versionChain.ts'

const SLUG = 'pw-detail-overview'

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

/** Answer every insights request with `body`, recording the windows asked for. */
async function stubInsights(
	page: Page,
	body: unknown,
	windows: string[],
): Promise<void> {
	await page.route(/\/versions\/[^/]+\/insights\?/, (route) => {
		windows.push(new URL(route.request().url()).searchParams.get('window') ?? '')
		return route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify(body),
		})
	})
}

test.describe('application-detail-overview — insights', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureVersionChain(page, SLUG, 'PW Detail Overview Fixture')
	})

	// @e2e application-detail-overview::default-window-is-7d
	// @e2e application-detail-overview::kpi-grid-renders-four-cards-with-values-from-the-insights-response
	test('the grid shows the insights values, requested for the default 7d window', async ({
		page,
	}) => {
		const windows: string[] = []
		await stubInsights(
			page,
			{
				kpis: {
					activeUsers: 12,
					objectCount: 487,
					filesCount: 89,
					auditEventCount: 1043,
				},
				activity: [],
			},
			windows,
		)
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		const cards = page.locator('.ob-detail-dashboard__kpi-link')
		await expect(cards).toHaveCount(4, { timeout: 30_000 })
		await expect(cards.filter({ hasText: 'Active users' })).toContainText('12')
		await expect(cards.filter({ hasText: 'Object count' })).toContainText('487')
		await expect(cards.filter({ hasText: 'Audit events' })).toContainText(
			'1,043',
		)
		await expect(
			page.locator('.ob-detail-dashboard__range button[aria-pressed="true"]'),
		).toHaveText('7d')
		expect(windows[0]).toBe('7d')
	})

	// @e2e application-detail-overview::activity-graph-renders-the-timeline
	test('a non-empty activity answer draws the timeline with its event total', async ({
		page,
	}) => {
		await stubInsights(
			page,
			{
				kpis: {
					activeUsers: 1,
					objectCount: 2,
					filesCount: 3,
					auditEventCount: 4,
				},
				activity: [
					{ bucket: '2026-12-01', eventCount: 3 },
					{ bucket: '2026-12-02', eventCount: 5 },
					{ bucket: '2026-12-03', eventCount: 2 },
				],
			},
			[],
		)
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		const card = page.locator('.ob-detail-dashboard__activity-card')
		await expect(card).toBeVisible({ timeout: 30_000 })
		await expect(
			card.locator('svg.ob-detail-dashboard__activity-chart polyline'),
		).toHaveCount(1)
		await expect(
			card.locator('.ob-detail-dashboard__activity-summary'),
		).toContainText('Events: 10, intervals: 3')
		await expect(
			page.locator('.ob-detail-dashboard__activity-empty'),
		).toHaveCount(0)
	})

	// @e2e application-detail-overview::empty-activity-renders-an-empty-state-message
	test('an empty activity answer shows the empty-state message and no chart', async ({
		page,
	}) => {
		await stubInsights(
			page,
			{
				kpis: {
					activeUsers: 0,
					objectCount: 0,
					filesCount: 0,
					auditEventCount: 0,
				},
				activity: [],
			},
			[],
		)
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		await expect(
			page.locator('.ob-detail-dashboard__activity-empty'),
		).toHaveText('No activity in the selected window', { timeout: 30_000 })
		await expect(
			page.locator('.ob-detail-dashboard__activity-chart'),
		).toHaveCount(0)
	})
})
