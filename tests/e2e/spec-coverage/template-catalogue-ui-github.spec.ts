// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for the GitHub and shared-catalogue half of the
 * `template-catalogue-ui` spec on the Templates store page: the degraded-GitHub
 * notes, the category filter over GitHub cards, the admin-only catalogue setup
 * note and the remote install, driven in a real browser at
 * /apps/buildiq/templates.
 *
 * Rewritten 2027-01-02 for the store page (declarative-pages-own-gap): the
 * sections are nextcloud-vue's CnStoreSection (`store-section-<id>` test ids),
 * the notes come from the manifest's `notes` conditions on the search answer,
 * and a card action leads to `/templates/{key}/use`, which opens the clone
 * dialog.
 *
 * Neither GitHub nor a remote catalogue exists in CI, so Buildiq's own
 * endpoints (`/api/shop/github/search`, `/api/store/templates`, the install
 * POST) are answered with fixtures through `page.route`. What is under test is
 * what the page does with each answer.
 *
 * The built-in half lives in template-catalogue-ui.spec.ts next to this file.
 */

import type { Browser, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from '../support/appFixture.ts'
import { E2E_BASE_URL as BASE } from '../support/baseUrl.ts'

const GALLERY = `${BASE}/apps/buildiq/templates`
const GITHUB_SEARCH = /\/apps\/buildiq\/api\/shop\/github\/search/
const STORE_TEMPLATES = /\/apps\/buildiq\/api\/store\/templates(\?|$)/
const STORE_INSTALL = /\/apps\/buildiq\/api\/store\/templates\/[^/]+\/install(\?|$)/
const GITHUB = '[data-testid="store-section-github"]'
const GITHUB_CARD = `${GITHUB} [data-testid="store-section-card"]`
const GITHUB_NOTE = '[data-testid="store-section-github-note"]'
const CATALOGUE_CARD = '[data-testid="store-section-catalogue"] [data-testid="store-section-card"]'
const SETUP_NOTE = '[data-testid="store-section-catalogue-setup"]'
const RATE_LIMIT_TEXT = 'GitHub is rate-limiting anonymous browsing right now. Try again shortly.'
const CREDENTIAL_TEXT = 'Add a GitHub credential in your OpenRegister credentials settings to raise the rate limit and browse private repositories.'

/**
 * A GitHub search card as the search endpoint returns it.
 *
 * @param name The repository name, also the card title.
 * @param category The category id the descriptor carries.
 * @return The card fixture.
 */
function ghCard(name: string, category: string) {
	return {
		owner: 'conduction-e2e',
		repo: name,
		name,
		slug: name,
		description: `Fixture app ${name}`,
		category,
		installable: true,
		unparseable: false,
	}
}

/**
 * Answer the GitHub search with a fixed outcome.
 *
 * @param page Playwright page.
 * @param body The search answer.
 */
async function serveGithub(
	page: Page,
	body: Record<string, unknown>,
): Promise<void> {
	await page.route(GITHUB_SEARCH, (route) => route.fulfill({ json: body }))
}

/**
 * Answer the shared catalogue's read.
 *
 * @param page Playwright page.
 * @param body The catalogue answer.
 */
async function serveStore(page: Page, body: Record<string, unknown>): Promise<void> {
	await page.route(STORE_TEMPLATES, (route) => {
		if (route.request().method() !== 'GET') {
			return route.continue()
		}
		return route.fulfill({ json: body })
	})
}

/**
 * Open the Templates store page and wait for it to render.
 *
 * @param page Playwright page.
 */
async function openGallery(page: Page): Promise<void> {
	await suppressSupportDialog(page)
	await page.goto(GALLERY, { waitUntil: 'domcontentloaded' })
	await expect(page.locator('[data-testid="store-page"]')).toBeVisible({ timeout: 45_000 })
	await dismissOverlays(page)
}

/**
 * Open the store page in a context signed in as a stored fixture user.
 *
 * @param browser Playwright browser.
 * @param user The fixture user id (a session exists under tests/e2e/.auth).
 * @return The page, with the catalogue answering `not_configured`.
 */
async function openAs(browser: Browser, user: string): Promise<Page> {
	const context = await browser.newContext({
		storageState: `tests/e2e/.auth/${user}.json`,
		baseURL: BASE,
	})
	const page = await context.newPage()
	await serveStore(page, { outcome: 'not_configured', cards: [] })
	await serveGithub(page, { outcome: 'ok', rateLimited: false, cards: [] })
	await openGallery(page)
	return page
}

test.describe('template-catalogue-ui: GitHub and shared catalogue', () => {
	// @e2e template-catalogue-ui::rate-limited-github-search-shows-a-hint-the-blocks-tab-unaffected
	test('a rate-limited GitHub search shows a note and leaves the Blocks page working', async ({
		page,
	}) => {
		await serveGithub(page, {
			outcome: 'rate_limited',
			rateLimited: true,
			brokerUsed: false,
			cards: [],
		})
		await openGallery(page)

		const note = page.locator(GITHUB_NOTE, { hasText: 'rate-limiting' })
		await expect(note).toBeVisible({ timeout: 30_000 })
		await expect(note).toContainText(RATE_LIMIT_TEXT)
		// The note is explicit: the section is not left empty and silent.
		await expect(page.locator(GITHUB_CARD)).toHaveCount(0)

		// Blocks is its own page now, and it opens regardless of GitHub.
		await page.goto(`${GALLERY}/blocks`, { waitUntil: 'domcontentloaded' })
		await expect(page.locator(GITHUB_NOTE)).toHaveCount(0)
		await expect(page.getByText(RATE_LIMIT_TEXT)).toHaveCount(0)
		await expect(page).toHaveURL(/\/templates\/blocks/)
	})

	// @e2e template-catalogue-ui::a-credential-pointer-is-shown-when-it-would-help
	test('a rate-limited search points to adding a GitHub credential, unless one was used', async ({
		page,
	}) => {
		await serveGithub(page, {
			outcome: 'rate_limited',
			rateLimited: true,
			brokerUsed: false,
			cards: [],
		})
		await openGallery(page)
		await expect(
			page.locator(GITHUB_NOTE, { hasText: 'Add a GitHub credential' }),
		).toContainText(CREDENTIAL_TEXT, { timeout: 30_000 })
		// Anonymous browsing still works: the search box is there and accepts input.
		const search = page.getByRole('textbox', { name: 'Search the marketplace' })
		await search.fill('anon')
		await expect(search).toHaveValue('anon')

		// When the search ran with the reader's own credential the pointer is not shown.
		const second = await page.context().newPage()
		await serveGithub(second, {
			outcome: 'rate_limited',
			rateLimited: true,
			brokerUsed: true,
			cards: [],
		})
		await openGallery(second)
		await expect(
			second.locator(GITHUB_NOTE, { hasText: 'rate-limiting' }),
		).toBeVisible({ timeout: 30_000 })
		await expect(
			second.locator(GITHUB_NOTE, { hasText: 'Add a GitHub credential' }),
		).toHaveCount(0)
	})

	// @e2e template-catalogue-ui::a-maker-looks-for-field-work-templates
	test('picking field-work in the category filter narrows the GitHub cards', async ({
		page,
	}) => {
		await serveGithub(page, {
			outcome: 'ok',
			rateLimited: false,
			cards: [
				ghCard('pw-field-one', 'field-work'),
				ghCard('pw-field-two', 'field-work'),
				ghCard('pw-citizen', 'citizen-engagement'),
				ghCard('pw-permits', 'government-services'),
			],
		})
		await openGallery(page)
		const cards = page.locator(GITHUB_CARD)
		await expect(cards).toHaveCount(4, { timeout: 30_000 })

		await page.getByRole('combobox', { name: 'Filter by category' }).click()
		await page
			.locator('.vs__dropdown-option', { hasText: 'field-work' })
			.first()
			.click()

		await expect(cards).toHaveCount(2)
		await expect(cards.nth(0)).toContainText('pw-field-one')
		await expect(cards.nth(1)).toContainText('pw-field-two')
	})

	// @e2e template-catalogue-ui::an-admin-sees-the-setup-hint
	test('an admin without a catalogue sees the setup note, whose button opens the marketplace step', async ({
		page,
	}) => {
		await serveStore(page, { outcome: 'not_configured', cards: [] })
		await serveGithub(page, { outcome: 'ok', rateLimited: false, cards: [] })
		await openGallery(page)

		const note = page.locator(SETUP_NOTE)
		await expect(note).toBeVisible({ timeout: 30_000 })
		await expect(note).toContainText(
			'Connect a shared template catalogue in the Buildiq setup.',
		)
		// The note takes the place of the left-out catalogue section.
		await expect(page.locator('[data-testid="store-section-catalogue"]')).toHaveCount(0)

		await page.locator('[data-testid="store-section-catalogue-setup-open"]').click()
		await expect(page).toHaveURL(/[?&]setup=store(&|$)/)
		await expect(
			page.getByText('Remote template marketplace').first(),
		).toBeVisible({ timeout: 20_000 })
	})

	// @e2e template-catalogue-ui::a-maker-does-not-see-the-setup-hint
	test('a maker who is not an admin sees no setup note', async ({ browser }) => {
		const page = await openAs(browser, 'rbac-viewer')
		try {
			// The user really is not an admin, or the absence below proves nothing.
			expect(
				await page.evaluate(() => (window as any).OC?.isUserAdmin?.()),
			).toBe(false)
			await expect(
				page.locator('[data-testid="store-section-builtin"]'),
			).toBeVisible({ timeout: 30_000 })
			await expect(page.locator(SETUP_NOTE)).toHaveCount(0)
			await expect(
				page.getByText('Connect a shared template catalogue'),
			).toHaveCount(0)
		} finally {
			await page.context().close()
		}
	})

	// @e2e template-catalogue-ui::successful-remote-install-redirects
	test('installing a catalogue template posts name and slug to the store endpoint and leaves the store page', async ({
		page,
	}) => {
		await serveGithub(page, { outcome: 'ok', rateLimited: false, cards: [] })
		await serveStore(page, {
			outcome: 'ok',
			source: 'store.example.nl',
			cards: [
				{
					slug: 'vergunningen-volgen',
					title: 'Vergunningen volgen',
					category: 'government-services',
					useCase: 'Track permits',
					description: 'Follow every permit',
					version: '1.0.0',
				},
			],
		})
		let installBody: unknown = null
		await page.route(STORE_INSTALL, async (route) => {
			installBody = route.request().postDataJSON()
			await route.fulfill({
				status: 201,
				json: {
					slug: 'vergunningen-zuiddrecht',
					name: 'Vergunningen Zuiddrecht',
				},
			})
		})
		await openGallery(page)

		const card = page.locator(CATALOGUE_CARD).filter({ hasText: 'Vergunningen volgen' })
		await expect(card).toBeVisible({ timeout: 30_000 })
		await card.getByRole('button', { name: 'Install' }).click()
		await page.waitForURL(/\/templates\/vergunningen-volgen\/use/, { timeout: 15_000 })
		const dialog = page.locator('.clone-dialog')
		await expect(dialog).toBeVisible({ timeout: 10_000 })
		await dialog.getByLabel('Application name').fill('Vergunningen Zuiddrecht')
		await expect(
			dialog.getByLabel('Slug (kebab-case, max 32 chars)'),
		).toHaveValue('vergunningen-zuiddrecht')

		const posted = page.waitForRequest(
			(r) => r.method() === 'POST' && STORE_INSTALL.test(r.url()),
		)
		await page
			.getByRole('dialog')
			.getByRole('button', { name: 'Install', exact: true })
			.click()
		const request = await posted
		expect(request.url()).toContain(
			'/api/store/templates/vergunningen-volgen/install',
		)
		expect(installBody).toMatchObject({
			name: 'Vergunningen Zuiddrecht',
			slug: 'vergunningen-zuiddrecht',
		})

		// The dialog closes and the browser leaves the store page.
		await expect(page.locator('.clone-dialog')).toHaveCount(0)
		await page.waitForURL((url) => !/\/templates(\/|$)/.test(url.pathname), {
			timeout: 20_000,
		})
	})
})
