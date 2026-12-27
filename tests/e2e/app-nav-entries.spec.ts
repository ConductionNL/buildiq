/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — app-nav-entries: a published virtual app gets its own entry
 * in the Nextcloud top bar, gated by status and by the Application's RBAC block.
 */

import type { Browser, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { ensureApp } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const SLUG = 'pw-nav-entry'
const NAME = 'PW Nav Entry Fixture'
const API = '/index.php/apps/openregister/api/objects/buildiq/built-app'

/** Replace the status and permissions (organisation scope is opened so RBAC alone decides visibility) of the fixture application (OR PUT is whole-record). */
async function configure(
	page: Page,
	status: string,
	permissions: Record<string, string[]>,
): Promise<void> {
	const result = await page.evaluate(
		async ({ api, slug, status, permissions }) => {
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
			const next = { ...app, status, permissions, organisationScope: 'all' }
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
		{ api: API, slug: SLUG, status, permissions },
	)
	expect(result, 'configuring the fixture application').toBe('ok')
}

/** The apps-menu link of the fixture app as the given stored session sees it, or null. */
async function topBarHref(browser: Browser, user: string): Promise<string | null> {
	const context = await browser.newContext({
		storageState: `tests/e2e/.auth/${user}.json`,
		baseURL: BASE_URL,
	})
	try {
		const page = await context.newPage()
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/files/`, { waitUntil: 'domcontentloaded' })
		await page
			.getByRole('button', { name: 'Open apps menu' })
			.first()
			.click({ timeout: 30_000 })
		// Buildiq's own static entry proves the menu rendered, so an absent fixture entry is a real absence.
		await expect(
			page.locator('a.app-item[href$="/apps/buildiq/"]'),
		).toBeAttached({ timeout: 30_000 })
		const link = page
			.locator(`a.app-item[href*="/apps/buildiq/builder/${SLUG}"]`)
			.first()
		return (await link.count()) > 0 ? await link.getAttribute('href') : null
	} finally {
		await context.close()
	}
}

const ADMIN_ONLY = { owners: ['user:admin'] }

test.describe('app-nav-entries', () => {
	test.describe.configure({ timeout: 150_000 })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await ensureApp(page, SLUG, NAME)
	})

	// @e2e app-nav-entries::published-app-appears-in-the-nextcloud-top-bar
	// @e2e app-nav-entries::nav-entry-href-omits-the-front-controller-on-a-rewrite-enabled-instance
	test('a published app appears in the apps menu with a front-controller-free href', async ({
		page,
		browser,
	}) => {
		await configure(page, 'published', ADMIN_ONLY)
		const href = await topBarHref(browser, 'admin')
		expect(href).not.toBeNull()
		expect(href).toContain(`/apps/buildiq/builder/${SLUG}`)
		expect(href).not.toContain('index.php')
	})

	// @e2e app-nav-entries::draft-app-does-not-appear-in-the-top-bar
	test('a draft app is absent from the apps menu', async ({ page, browser }) => {
		await configure(page, 'draft', ADMIN_ONLY)
		expect(await topBarHref(browser, 'admin')).toBeNull()
	})

	// @e2e app-nav-entries::archived-app-does-not-appear-in-the-top-bar
	test('an archived app is absent from the apps menu', async ({
		page,
		browser,
	}) => {
		await configure(page, 'archived', ADMIN_ONLY)
		expect(await topBarHref(browser, 'admin')).toBeNull()
	})

	// @e2e app-nav-entries::owner-role-user-sees-the-nav-entry
	// @e2e app-nav-entries::non-member-cannot-see-the-nav-entry
	test('an owner sees the entry and a non-member does not', async ({
		page,
		browser,
	}) => {
		await configure(page, 'published', {
			owners: ['user:admin', 'user:rbac-owner'],
		})
		expect(await topBarHref(browser, 'rbac-owner')).not.toBeNull()
		expect(await topBarHref(browser, 'rbac-outsider')).toBeNull()
	})

	// @e2e app-nav-entries::group-eligible-viewer-sees-the-nav-entry
	test('a member of a viewer group sees the entry', async ({ page, browser }) => {
		await configure(page, 'published', {
			owners: ['user:admin'],
			viewers: ['group:rbac-viewers'],
		})
		expect(await topBarHref(browser, 'rbac-viewer')).not.toBeNull()
	})

	// @e2e app-nav-entries::nextcloud-admin-always-sees-the-nav-entry
	test('an admin sees a published app with empty permissions', async ({
		page,
		browser,
	}) => {
		await configure(page, 'published', { owners: [], editors: [], viewers: [] })
		expect(await topBarHref(browser, 'admin')).not.toBeNull()
		expect(await topBarHref(browser, 'rbac-outsider')).toBeNull()
	})

	// @e2e app-nav-entries::group-in-owners-makes-entry-universally-visible
	test('group:* in owners shows the entry to a user without groups', async ({
		page,
		browser,
	}) => {
		await configure(page, 'published', { owners: ['group:*'] })
		expect(await topBarHref(browser, 'rbac-outsider')).not.toBeNull()
	})

	// @e2e app-nav-entries::group-in-viewers-makes-entry-universally-visible
	test('group:* in viewers shows the entry to a user without groups', async ({
		page,
		browser,
	}) => {
		await configure(page, 'published', {
			owners: ['user:admin'],
			viewers: ['group:*'],
		})
		expect(await topBarHref(browser, 'rbac-outsider')).not.toBeNull()
	})

	// @e2e app-nav-entries::transitioning-an-application-to-published-adds-its-nav-entry
	// @e2e app-nav-entries::transitioning-an-application-to-archived-removes-its-nav-entry
	test('moving an app draft to published to archived adds then removes its entry', async ({
		page,
		browser,
	}) => {
		await configure(page, 'draft', ADMIN_ONLY)
		expect(await topBarHref(browser, 'admin')).toBeNull()
		await configure(page, 'published', ADMIN_ONLY)
		expect(await topBarHref(browser, 'admin')).not.toBeNull()
		await configure(page, 'archived', ADMIN_ONLY)
		expect(await topBarHref(browser, 'admin')).toBeNull()
	})
})
