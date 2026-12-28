/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — application-detail-overview: the version pill strip (chain
 * order, production star, Promote affordance and its dialog) and the Groups card.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureVersionChain } from './support/versionChain.ts'

const SLUG = 'pw-detail-pills'
const API = '/index.php/apps/openregister/api/objects/buildiq/built-app'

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

/** Replace the permissions of the fixture application (OR PUT is whole-record). */
async function setPermissions(
	page: Page,
	permissions: Record<string, string[]>,
): Promise<void> {
	const result = await page.evaluate(
		async ({ api, slug, permissions }) => {
			const tok =
				(window as unknown as { OC?: { requestToken?: string } }).OC
					?.requestToken
				|| document.querySelector('head')?.getAttribute('data-requesttoken')
				|| ''
			const headers = {
				requesttoken: tok,
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/json',
			}
			const listed = await (
				await fetch(`${api}?_limit=200`, { headers })
			).json()
			const rows = Array.isArray(listed) ? listed : (listed?.results ?? [])
			const app = rows.find((r: Record<string, unknown>) => r?.slug === slug)
			if (!app) return `application ${slug} not found`
			const uuid = app['@self']?.id ?? app.id
			const next = { ...app, permissions, organisationScope: 'all' }
			delete next['@self']
			const resp = await fetch(`${api}/${encodeURIComponent(String(uuid))}`, {
				method: 'PUT',
				headers,
				body: JSON.stringify(next),
			})
			return resp.ok
				? 'ok'
				: `PUT ${resp.status} ${(await resp.text()).slice(0, 200)}`
		},
		{ api: API, slug: SLUG, permissions },
	)
	expect(result, 'setting the fixture permissions').toBe('ok')
}

test.describe('application-detail-overview — pills and groups', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureVersionChain(page, SLUG, 'PW Detail Pills Fixture')
		// Earlier tests rewrite the permissions: start each one with the admin as owner.
		await setPermissions(page, {
			owners: ['user:admin'],
			editors: [],
			viewers: [],
		})
	})

	// @e2e application-detail-overview::pill-strip-renders-chain-order
	test('the pill strip lists development, staging and the starred production in chain order', async ({
		page,
	}) => {
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		const pills = page.locator('.ob-detail-header__pill')
		await expect(pills).toHaveCount(3, { timeout: 30_000 })
		await expect(pills.nth(0)).toHaveText('development')
		await expect(pills.nth(1)).toHaveText('staging')
		await expect(pills.nth(2)).toHaveText('* production')
		await expect(page.locator('.ob-detail-header__pill-star')).toHaveCount(1)
		await expect(
			pills.nth(2).locator('.ob-detail-header__pill-star'),
		).toHaveCount(1)
	})

	// @e2e application-detail-overview::promote-button-renders-on-non-terminal-pills
	test('development and staging carry a Promote affordance, the terminal production pill does not', async ({
		page,
	}) => {
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		const groups = page.locator('.ob-detail-header__pill-group')
		await expect(groups).toHaveCount(3, { timeout: 30_000 })
		await expect(
			groups.nth(0).locator('.ob-detail-header__pill-promote'),
		).toHaveCount(1)
		await expect(
			groups.nth(1).locator('.ob-detail-header__pill-promote'),
		).toHaveCount(1)
		await expect(
			groups.nth(2).locator('.ob-detail-header__pill-promote'),
		).toHaveCount(0)
		await expect(page.locator('.ob-detail-header__pill-promote')).toHaveCount(2)
	})

	// @e2e application-detail-overview::promote-click-invokes-the-registered-dialog
	test('clicking Promote on staging opens the promotion dialog aimed at staging', async ({
		page,
	}) => {
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		await expect(page.locator('.promote-dialog')).toHaveCount(0)
		await page.getByRole('button', { name: 'Promote staging' }).click()
		const dialog = page.locator('.promote-dialog')
		await expect(dialog).toBeVisible({ timeout: 30_000 })
		await expect(dialog.locator('.promote-dialog__header h3')).toContainText(
			'staging',
		)
		await expect(dialog.locator('.promote-dialog__header h3')).toContainText(
			'production',
		)
	})

	// @e2e application-detail-overview::groups-card-lists-permissions-entries-with-role-badges
	test('the Groups card lists each permissions entry with its role badge', async ({
		page,
	}) => {
		await setPermissions(page, {
			owners: ['group:admin'],
			editors: ['user:alice', 'group:devs'],
			viewers: ['group:everyone'],
		})
		await page.goto(
			`${BASE_URL}/apps/buildiq/applications/${await appUuid(page)}`,
			{ waitUntil: 'domcontentloaded' },
		)
		const rows = page.locator('.ob-groups-widget__row')
		await expect(rows).toHaveCount(4, { timeout: 30_000 })
		await expect(rows.nth(0)).toContainText('admin')
		await expect(
			rows.nth(0).locator('.ob-groups-widget__row-role--owners'),
		).toHaveText('Owner')
		await expect(rows.nth(1)).toContainText('alice')
		await expect(
			rows.nth(1).locator('.ob-groups-widget__row-role--editors'),
		).toHaveText('Editor')
		await expect(rows.nth(2)).toContainText('devs')
		await expect(
			rows.nth(2).locator('.ob-groups-widget__row-role--editors'),
		).toHaveText('Editor')
		await expect(rows.nth(3)).toContainText('everyone')
		await expect(
			rows.nth(3).locator('.ob-groups-widget__row-role--viewers'),
		).toHaveText('Viewer')
	})

	// @e2e application-detail-overview::non-authorised-version-is-hidden-from-the-strip
	test('a viewer sees only the production pill, an editor sees the whole chain', async ({
		page,
		browser,
	}) => {
		await setPermissions(page, {
			owners: ['user:admin'],
			editors: ['user:rbac-editor'],
			viewers: ['user:rbac-viewer'],
		})
		const uuid = await appUuid(page)
		const pillsFor = async (user: string): Promise<string[]> => {
			const context = await browser.newContext({
				storageState: `tests/e2e/.auth/${user}.json`,
				baseURL: BASE_URL,
			})
			try {
				const p = await context.newPage()
				await suppressSupportDialog(p)
				await suppressSetupWizard(p)
				await p.goto(`${BASE_URL}/apps/buildiq/applications/${uuid}`, {
					waitUntil: 'domcontentloaded',
				})
				await expect(
					p.locator('.ob-detail-header__pill').first(),
				).toBeVisible({ timeout: 30_000 })
				return (
					await p.locator('.ob-detail-header__pill').allTextContents()
				).map((t) => t.trim())
			} finally {
				await context.close()
			}
		}
		expect(await pillsFor('rbac-viewer')).toEqual(['* production'])
		expect(await pillsFor('rbac-editor')).toEqual([
			'development',
			'staging',
			'* production',
		])
	})
})
