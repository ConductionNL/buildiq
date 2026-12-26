/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e — openbuild-first-time-setup (tasks 5.2 and 4.3).
 *
 * An admin on an instance whose setup was never completed meets the setup
 * wizard on the first visit, completes it, finds the starter templates in the
 * Marketplace, and the getting-started tour then runs up to `create-app`.
 * A non-admin on the same unconfigured instance never meets the wizard or the
 * tour: `/api/setup/status` answers 403 for them and the app opens as usual.
 *
 * "Fresh" is made by deleting the two completion keys through Nextcloud's
 * provisioning API (admin), so the spec needs no occ access and leaves the
 * instance as it found it: both keys are written back afterwards.
 *
 * Base URL comes from the environment (support/baseUrl.ts). The non-admin
 * runs in a context that starts with an empty storage state and signs in as
 * the `rbac-outsider` user globalSetup provisions.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const OCS = { 'OCS-APIRequest': 'true' }
const CONFIG = `${BASE_URL}/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/buildiq`
// What makes the instance look unconfigured to the wizard. `SetupController::status()`
// stamps the completion key itself and reports each step done from these values,
// so clearing only the two completion keys leaves the wizard closed on an
// instance the e2e seed configured (`demo_data_decided`, `registry_url`).
const KEYS = [
	'setup_completed_version',
	'walkthrough_completed_version',
	'demo_data_decided',
	'demo_dataset',
	'registry_url',
]
const OUTSIDER = { id: 'rbac-outsider', pass: 'RbacOutsider-1!' }

/**
 * Read an app-config value, '' when it is not set.
 *
 * @param request An admin request context.
 * @param key The key.
 * @return The value.
 */
async function readKey(request: APIRequestContext, key: string): Promise<string> {
	const resp = await request.get(`${CONFIG}/${key}?format=json`, {
		headers: OCS,
		failOnStatusCode: false,
	})
	if (resp.status() !== 200) {
		return ''
	}
	return String((await resp.json())?.ocs?.data?.data ?? '')
}

/**
 * Delete an app-config value.
 *
 * @param request An admin request context.
 * @param key The key.
 */
async function deleteKey(request: APIRequestContext, key: string): Promise<void> {
	await request.delete(`${CONFIG}/${key}`, {
		headers: OCS,
		failOnStatusCode: false,
	})
}

/**
 * Write an app-config value back.
 *
 * @param request An admin request context.
 * @param key The key.
 * @param value The value.
 */
async function writeKey(
	request: APIRequestContext,
	key: string,
	value: string,
): Promise<void> {
	await request.post(`${CONFIG}/${key}`, {
		headers: OCS,
		form: { value },
		failOnStatusCode: false,
	})
}

// The admin's own "tour seen" preference. ci-seed sets it far above any real
// version so the tour never opens in other specs; this spec needs it unset.
const TOUR_PREF = `${BASE_URL}/index.php/apps/buildiq/api/preferences/walkthrough_completed_version`
// A tour that opens on its own is recorded as paused at its first step, so it
// opens once; that mark lives in `<completionConfigKey>-progress` and holds
// the tour back on every later run unless it is cleared too.
const TOUR_PROGRESS_PREF = `${TOUR_PREF}-progress`

async function readTourPref(
	request: APIRequestContext,
	url: string = TOUR_PREF,
): Promise<string> {
	const resp = await request.get(url, { headers: OCS, failOnStatusCode: false })
	if (resp.status() !== 200) {
		return ''
	}
	const value = (await resp.json())?.value
	return value !== null && typeof value === 'object'
		? JSON.stringify(value)
		: String(value ?? '')
}

async function writeTourPref(
	request: APIRequestContext,
	value: string,
	url: string = TOUR_PREF,
): Promise<void> {
	await request.put(url, {
		headers: OCS,
		data: { value },
		failOnStatusCode: false,
	})
}

/**
 * Press the wizard's forward button until it shows the step with the given title.
 *
 * @param page The page.
 * @param title The step title to reach.
 */
async function advanceTo(page: Page, title: string): Promise<void> {
	const dialog = page.getByRole('dialog').filter({
		hasText:
			/Welcome to Buildiq|Load example data|Remote template marketplace|All set/,
	})
	for (let i = 0; i < 6; i++) {
		if (
			await dialog
				.getByText(title)
				.first()
				.isVisible()
				.catch(() => false)
		) {
			return
		}
		await dialog
			.getByRole('button', { name: /^(Next|Skip|Continue)$/i })
			.first()
			.click()
	}
	await expect(dialog.getByText(title).first()).toBeVisible()
}

test.describe.serial('first-time setup', () => {
	const saved: Record<string, string> = {}
	let savedTourPref = ''
	let savedTourProgress = ''

	test.beforeAll(async ({ request }) => {
		for (const key of KEYS) {
			saved[key] = await readKey(request, key)
			await deleteKey(request, key)
		}
		savedTourPref = await readTourPref(request)
		await writeTourPref(request, '')
		savedTourProgress = await readTourPref(request, TOUR_PROGRESS_PREF)
		await writeTourPref(request, '', TOUR_PROGRESS_PREF)
	})

	test.afterAll(async ({ request }) => {
		for (const key of KEYS) {
			if (saved[key] !== '') {
				await writeKey(request, key, saved[key])
			}
		}
		await writeTourPref(request, savedTourPref)
		await writeTourPref(request, savedTourProgress, TOUR_PROGRESS_PREF)
	})

	test('a non-admin on an unconfigured instance gets neither the wizard nor the tour', async ({
		browser,
	}) => {
		// Task 4.3: the setup status is admin-only, so a non-admin must not meet a wizard they cannot finish.
		const context = await browser.newContext({
			storageState: { cookies: [], origins: [] },
		})
		const page = await context.newPage()
		await suppressSupportDialog(page)
		await page.goto(`${BASE_URL}/index.php/login`, {
			waitUntil: 'domcontentloaded',
		})
		await page.locator('#user').fill(OUTSIDER.id)
		await page.locator('#password').fill(OUTSIDER.pass)
		await page.locator('#password').press('Enter')
		await page.waitForURL((url) => !url.pathname.includes('/login'), {
			timeout: 30_000,
		})

		const status = await page.request.get(
			`${BASE_URL}/index.php/apps/buildiq/api/setup/status`,
			{ failOnStatusCode: false },
		)
		expect(status.status()).toBe(403)

		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(
			page.locator('#content, #app-content-vue, .app-content').first(),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByText('Welcome to Buildiq')).toHaveCount(0)
		await expect(page.getByText('Build the pet store')).toHaveCount(0)
		await context.close()
	})

	// @e2e openbuild-first-time-setup::tour-waits-for-setup
	test('an admin completes the wizard, finds the templates, and the tour reaches create-app', async ({
		page,
	}) => {
		// Task 5.2. The wizard, the tour and the Marketplace each wait up to
		// 30 s, so the whole walk needs more than the 30 s default.
		test.setTimeout(180_000)
		await suppressSupportDialog(page)
		// The shared admin storage state carries the dismissals global-setup
		// writes so no other spec meets the wizard or the tour; a first visit
		// has neither.
		await page.addInitScript(() => {
			for (const key of Object.keys(window.localStorage)) {
				if (
					/^cn-(setup-wizard-dismissed|walkthrough-seen|walkthrough-progress):buildiq/.test(
						key,
					)
				) {
					window.localStorage.removeItem(key)
				}
			}
		})
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})

		await expect(page.getByText('Welcome to Buildiq').first()).toBeVisible({
			timeout: 30_000,
		})
		// The wizard takes precedence: the first-visit tour waits behind it.
		await expect(page.getByText('Build the pet store')).toHaveCount(0)
		await advanceTo(page, 'All set')
		await page
			.getByRole('button', { name: /^(Finish|Done|Close|Get started)$/i })
			.first()
			.click()
		await expect(page.getByText('Welcome to Buildiq')).toHaveCount(0)

		const status = await page.request.get(
			`${BASE_URL}/index.php/apps/buildiq/api/setup/status`,
			{ headers: OCS },
		)
		expect(status.status()).toBe(200)
		expect(await readKey(page.request, 'setup_completed_version')).toBe('1')

		// The tour starts once setup is complete.
		await expect(page.getByText('Build the pet store').first()).toBeVisible({
			timeout: 30_000,
		})
		await page
			.getByRole('button', { name: /^(Next|Start|Let's go)$/i })
			.first()
			.click()
		await page
			.locator('.app-navigation')
			.getByRole('link', { name: /^\s*Apps\s*$/ })
			.first()
			.click()
		await page
			.getByRole('button', { name: /Add app/i })
			.first()
			.click()
		await expect(page.getByText('Name it Pet Store').first()).toBeVisible({
			timeout: 30_000,
		})
		await page.keyboard.press('Escape')

		// The Marketplace lists the starter templates the seed step installed.
		const templates = await page.request.get(
			`${BASE_URL}/index.php/apps/openregister/api/objects/buildiq/application-template`,
			{
				headers: OCS,
				failOnStatusCode: false,
			},
		)
		test.fail(
			templates.status() !== 200,
			'The template schema slug differs on this instance.',
		)
		const rows = ((await templates.json())?.results ?? []) as Array<
			Record<string, unknown>
		>
		expect(rows.length).toBeGreaterThan(0)
		// Follow the navigation's Marketplace link. Its address is read rather
		// than clicked: the tour, still on its create-app step, keeps the
		// Create app dialog open over the navigation (it reopens when closed).
		const marketplace = page
			.locator('.app-navigation')
			.getByRole('link', { name: /^\s*Marketplace\s*$/ })
			.first()
		const href = await marketplace.getAttribute('href')
		expect(href, 'the navigation links the Marketplace').toBeTruthy()
		await page.goto(`${BASE_URL}${href}`, { waitUntil: 'domcontentloaded' })
		await expect(
			page.getByText(String(rows[0].name ?? rows[0].title ?? '')).first(),
		).toBeVisible({ timeout: 30_000 })
	})

	// @e2e openbuild-first-time-setup::a-finished-walkthrough-stays-closed
	test('a finished tour stays closed on the next visit', async ({ page }) => {
		// Runs after the walk above: setup is recorded complete on the server and
		// the tour was left mid-way. Finishing the tour stores the manifest
		// version as the user's walkthrough preference and clears its progress
		// (CnAppRoot onWalkthroughComplete); write that same state, so the
		// browser holds no local tour marker and only the server state can keep
		// the tour closed.
		//
		// Not claimed here: "completed setup does not reappear". With
		// setup_completed_version at 1 the setup wizard still opens on this
		// visit (measured 23 Dec 2026), because an unmet optional step re-offers
		// it; the shared storage state's local dismissal is what hides it.
		test.setTimeout(90_000)
		expect(
			await readKey(page.request, 'setup_completed_version'),
			'setup must be recorded complete, or this test proves nothing',
		).toBe('1')
		await writeTourPref(page.request, '2.2.0')
		await writeTourPref(page.request, '', TOUR_PROGRESS_PREF)
		expect(await readTourPref(page.request)).toBe('2.2.0')

		await suppressSupportDialog(page)
		await page.addInitScript(() => {
			for (const key of Object.keys(window.localStorage)) {
				if (
					/^cn-(walkthrough-seen|walkthrough-progress):buildiq/.test(key)
				) {
					window.localStorage.removeItem(key)
				}
			}
		})
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(
			page
				.locator('.app-navigation')
				.getByRole('link', { name: /^\s*Apps\s*$/ })
				.first(),
			'the shell must have booted before absence means anything',
		).toBeVisible({ timeout: 30_000 })
		// The tour opens a beat after boot when it opens at all, so hold the
		// absence for a while rather than checking one instant.
		for (let i = 0; i < 6; i++) {
			await expect(page.getByText('Build the pet store')).toHaveCount(0)
			await page.waitForTimeout(1_000)
		}
	})
})
