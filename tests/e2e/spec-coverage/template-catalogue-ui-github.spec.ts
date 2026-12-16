// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for the GitHub and shared-catalogue half of the
 * `template-catalogue-ui` spec: the degraded-GitHub hints, the category filter
 * over GitHub cards, the admin-only catalogue setup note and the remote
 * install, driven in a real browser at /apps/buildiq/templates.
 *
 * Neither GitHub nor a remote catalogue exists in CI, so the gallery's own
 * endpoints (`/api/shop/github/search`, `/api/store/templates`, the install
 * POST) and OpenRegister's credential list are answered with fixtures through
 * `page.route`. What is under test is what the gallery does with each answer.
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
const OR_CREDENTIALS = /\/apps\/openregister\/api\/(v1\/)?credentials/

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
 * Answer OpenRegister's credential list.
 *
 * @param page Playwright page.
 * @param credentials The credentials the user is allowed to see.
 */
async function serveCredentials(page: Page, credentials: unknown[]): Promise<void> {
	await page.route(OR_CREDENTIALS, (route) => route.fulfill({ json: credentials }))
}

/**
 * Answer the shared catalogue's probe.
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
 * Open the gallery and wait for it to render.
 *
 * @param page Playwright page.
 * @param query An optional query string including the leading `?`.
 */
async function openGallery(page: Page, query = ''): Promise<void> {
	await suppressSupportDialog(page)
	await page.goto(`${GALLERY}${query}`, { waitUntil: 'domcontentloaded' })
	await expect(page.locator('.template-gallery')).toBeVisible({ timeout: 45_000 })
	await dismissOverlays(page)
}

/**
 * Open a gallery in a context signed in as a stored fixture user.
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
	test('a rate-limited GitHub search shows a hint and leaves the Blocks tab working', async ({
		page,
	}) => {
		await serveCredentials(page, [])
		await serveGithub(page, {
			outcome: 'rate_limited',
			rateLimited: true,
			cards: [],
		})
		await openGallery(page)

		const hint = page.locator('.template-gallery__github-hint', {
			hasText: 'rate-limiting',
		})
		await expect(hint).toBeVisible({ timeout: 30_000 })
		await expect(hint).toContainText(
			'GitHub is rate-limiting anonymous browsing right now. Try again shortly.',
		)
		// The hint is explicit: the grid is not left empty and silent.
		await expect(page.locator('[data-testid="github-card"]')).toHaveCount(0)

		// The Blocks tab opens and settles regardless of GitHub.
		await page.getByRole('tab', { name: 'Blocks', exact: true }).click()
		await expect(
			page.getByRole('tab', { name: 'Blocks', exact: true }),
		).toHaveAttribute('aria-selected', 'true')
		await expect(
			page.getByRole('combobox', { name: 'Filter by category' }),
		).toBeVisible()
		await expect(page.locator('.template-gallery__loading')).toHaveCount(0, {
			timeout: 30_000,
		})
		await expect(
			page.locator('.template-gallery__github-hint', {
				hasText: 'rate-limiting',
			}),
		).toHaveCount(0)

		// Back on Templates the hint is still there and the page still works.
		await page.getByRole('tab', { name: 'Templates', exact: true }).click()
		await expect(hint).toBeVisible()
	})

	// @e2e template-catalogue-ui::a-credential-pointer-is-shown-when-it-would-help
	test('a rate-limited search points to adding a GitHub credential, unless one exists', async ({
		page,
	}) => {
		await serveCredentials(page, [])
		await serveGithub(page, {
			outcome: 'rate_limited',
			rateLimited: true,
			cards: [],
		})
		await openGallery(page)
		const hint = page.locator('.template-gallery__github-hint', {
			hasText: 'rate-limiting',
		})
		await expect(hint).toContainText(
			'Add a GitHub credential in your OpenRegister credentials settings to raise the rate limit and browse private repositories.',
			{ timeout: 30_000 },
		)
		// Anonymous browsing still works: the search box is there and accepts input.
		const search = page.getByLabel('Search GitHub')
		await search.fill('anon')
		await expect(search).toHaveValue('anon')

		// With an allowed github credential the pointer is not shown.
		const second = await page.context().newPage()
		await serveCredentials(second, [{ id: 'cred-1', provider: 'github' }])
		await serveGithub(second, {
			outcome: 'rate_limited',
			rateLimited: true,
			cards: [],
		})
		await openGallery(second)
		const hint2 = second.locator('.template-gallery__github-hint', {
			hasText: 'rate-limiting',
		})
		await expect(hint2).toBeVisible({ timeout: 30_000 })
		await expect(hint2).not.toContainText('Add a GitHub credential')
	})

	// @e2e template-catalogue-ui::a-maker-looks-for-field-work-templates
	test('picking Field work narrows the GitHub cards and puts the category in the address', async ({
		page,
	}) => {
		await serveCredentials(page, [])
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
		const cards = page.locator('[data-testid="github-card"]')
		await expect(cards).toHaveCount(4, { timeout: 30_000 })

		await page.getByRole('combobox', { name: 'Filter by category' }).click()
		await page
			.locator('.vs__dropdown-option', { hasText: 'Field work' })
			.first()
			.click()

		await expect(cards).toHaveCount(2)
		await expect(cards.nth(0)).toContainText('pw-field-one')
		await expect(cards.nth(1)).toContainText('pw-field-two')
		await expect(page).toHaveURL(/[?&]category=field-work(&|$)/)
	})

	// @e2e template-catalogue-ui::a-shared-link-opens-the-same-view
	test('a link ending in ?category=citizen-engagement opens the filtered view', async ({
		page,
	}) => {
		await serveCredentials(page, [])
		await serveGithub(page, {
			outcome: 'ok',
			rateLimited: false,
			cards: [
				ghCard('pw-field-one', 'field-work'),
				ghCard('pw-citizen', 'citizen-engagement'),
			],
		})
		await openGallery(page, '?category=citizen-engagement')
		const cards = page.locator('[data-testid="github-card"]')
		await expect(cards).toHaveCount(1, { timeout: 30_000 })
		await expect(cards.first()).toContainText('pw-citizen')
		await expect(
			page.locator('[data-testid="template-category-filter"]'),
		).toContainText('Citizen engagement')
		await expect(page).toHaveURL(/[?&]category=citizen-engagement/)
	})

	// @e2e template-catalogue-ui::an-admin-sees-the-setup-hint
	test('an admin without a catalogue sees the setup note, whose button opens the marketplace step', async ({
		page,
	}) => {
		await serveCredentials(page, [])
		await serveStore(page, { outcome: 'not_configured', cards: [] })
		await serveGithub(page, { outcome: 'ok', rateLimited: false, cards: [] })
		await openGallery(page)

		const note = page.locator('[data-testid="catalogue-setup-note"]')
		await expect(note).toBeVisible({ timeout: 30_000 })
		await expect(note).toContainText(
			'Connect a shared template catalogue in the Buildiq setup.',
		)
		// The note sits in the built-in section, not in a section of its own.
		await expect(
			page.locator(
				'[data-testid="builtin-templates"] [data-testid="catalogue-setup-note"]',
			),
		).toHaveCount(1)

		await note.getByRole('button', { name: 'Open the setup' }).click()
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
				page.locator('[data-testid="builtin-templates"]'),
			).toBeVisible({ timeout: 30_000 })
			await expect(
				page.locator('[data-testid="catalogue-setup-note"]'),
			).toHaveCount(0)
			await expect(
				page.getByText('Connect a shared template catalogue'),
			).toHaveCount(0)
		} finally {
			await page.context().close()
		}
	})

	// @e2e template-catalogue-ui::successful-remote-install-redirects
	test('installing a catalogue template posts name and slug to the store endpoint and leaves the gallery', async ({
		page,
	}) => {
		await serveCredentials(page, [])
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

		const card = page
			.locator('[data-testid="shared-catalogue-card"]')
			.filter({ hasText: 'Vergunningen volgen' })
		await expect(card).toBeVisible({ timeout: 30_000 })
		await card.getByRole('button', { name: 'Install' }).click()
		const dialog = page.locator('.clone-dialog')
		await expect(dialog).toBeVisible()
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

		// The dialog closes and the browser leaves the gallery.
		await expect(page.locator('.clone-dialog')).toHaveCount(0)
		await page.waitForURL((url) => !url.pathname.endsWith('/templates'), {
			timeout: 20_000,
		})
	})
})
