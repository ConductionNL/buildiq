// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for the local (built-in template) half of the
 * `template-catalogue-ui` spec: the manifest's `Templates` store page (its
 * built-in and GitHub sections), `src/views/TemplateUsePage.vue` and
 * `src/modals/CloneTemplateDialog.vue`, driven in a real browser at
 * /apps/buildiq/templates.
 *
 * The seeded templates come from the instance itself. Two scenarios need a
 * register state the shared instance must not be put into (no template at all,
 * seeded and organisation templates side by side), so those answer the
 * gallery's single read of the application-template objects with a fixture via
 * `page.route`; what is under test is what the gallery does with the answer.
 * The GitHub search endpoint is answered the same way for the one scenario that
 * needs a GitHub card.
 *
 * Not here: the GitHub-tab, remote-install and catalogue scenarios, which need
 * a GitHub account or a remote catalogue.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from '../support/appFixture.ts'
import { E2E_BASE_URL as BASE } from '../support/baseUrl.ts'
import { api, deleteApp, idOf } from '../support/templateApp.ts'

const GALLERY = `${BASE}/apps/buildiq/templates`
const BUILTIN = '[data-testid="store-section-builtin"]'
const BUILTIN_CARD = `${BUILTIN} [data-testid="store-section-card"]`
const GITHUB_CARD = '[data-testid="store-section-github"] [data-testid="store-section-card"]'
// A card's category is its first pill; badges are pills with a test id.
const CATEGORY = '.cn-store-section__pill:not([data-testid])'
const TEMPLATE_READ =
	/\/apps\/openregister\/api\/(v1\/)?objects\/buildiq\/application-template/

const FIXTURE_TEMPLATES = [
	{
		id: 'o1',
		slug: 'zz-org-template',
		title: 'ZZ Org Template',
		category: 'government-services',
		isSeeded: false,
		useCase: 'Own use',
		description: 'Made by the organisation',
	},
	{
		id: 's1',
		slug: 'aa-seeded-template',
		title: 'AA Seeded Template',
		category: 'government-services',
		isSeeded: true,
		useCase: 'Shipped use',
		description: 'Ships with Buildiq',
	},
]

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
 * Answer the gallery's read of the application templates with a fixture.
 *
 * @param page Playwright page.
 * @param results The template records to serve.
 */
async function serveTemplates(page: Page, results: unknown[]): Promise<void> {
	await page.route(TEMPLATE_READ, async (route) => {
		if (route.request().method() !== 'GET') {
			await route.continue()
			return
		}
		await route.fulfill({ json: { results } })
	})
}

/**
 * Open the clone dialog on the Permit Tracker card: its action leads to the
 * template's use page, which opens the dialog.
 *
 * @param page Playwright page.
 * @return The dialog locator.
 */
async function openPermitClone(page: Page) {
	const card = page
		.locator(BUILTIN_CARD)
		.filter({ hasText: 'Permit Tracker' })
		.first()
	await expect(card).toBeVisible({ timeout: 30_000 })
	await card.getByRole('button', { name: 'Use this template' }).click()
	await page.waitForURL(/\/templates\/permit-tracker\/use/, { timeout: 15_000 })
	const dialog = page.locator('.clone-dialog')
	await expect(dialog).toBeVisible({ timeout: 10_000 })
	return dialog
}

test.describe('template-catalogue-ui: built-in templates', () => {
	// @e2e template-catalogue-ui::the-page-loads-as-a-store-page
	test('the Templates tab lists the built-in templates above the GitHub search', async ({
		page,
	}) => {
		await openGallery(page)
		const section = page.locator(BUILTIN)
		await expect(
			section.getByRole('heading', { name: 'Built-in templates' }),
		).toBeVisible({ timeout: 30_000 })
		for (const title of [
			'Permit Tracker',
			'Stakeholder Consultation',
			'Employee Onboarding',
			'Incident Reporter',
		]) {
			const card = section
				.locator(BUILTIN_CARD)
				.filter({ hasText: title })
			await expect(card).toHaveCount(1)
			await expect(card.locator(CATEGORY)).not.toHaveText('')
			await expect(
				card.getByRole('button', { name: 'Use this template' }),
			).toBeVisible()
		}
		// The GitHub section renders below the built-in section.
		const github = page.locator('[data-testid="store-section-github"]')
		await expect(github).toBeVisible()
		const sectionBox = await section.boundingBox()
		const githubBox = await github.boundingBox()
		expect(githubBox!.y).toBeGreaterThan(sectionBox!.y + sectionBox!.height - 1)
	})

	// @e2e template-catalogue-ui::seeded-templates-come-before-organisation-templates
	test('seeded templates are listed before organisation templates, which carry a badge', async ({
		page,
	}) => {
		await serveTemplates(page, FIXTURE_TEMPLATES)
		await openGallery(page)
		const cards = page.locator(BUILTIN_CARD)
		await expect(cards).toHaveCount(2, { timeout: 30_000 })
		await expect(cards.nth(0)).toContainText('AA Seeded Template')
		await expect(cards.nth(1)).toContainText('ZZ Org Template')
		await expect(cards.nth(1).locator('[data-testid="store-section-badge"]')).toHaveText(
			'Organisation template',
		)
		await expect(cards.nth(0).locator('[data-testid="store-section-badge"]')).toHaveCount(0)
	})

	// @e2e template-catalogue-ui::no-built-in-template-is-seeded
	test('with no application template the section says so instead of an empty grid', async ({
		page,
	}) => {
		await serveTemplates(page, [])
		await openGallery(page)
		const section = page.locator(BUILTIN)
		await expect(
			section.locator('[data-testid="store-section-builtin-empty"]'),
		).toHaveText('No templates yet', { timeout: 30_000 })
		await expect(page.locator(BUILTIN_CARD)).toHaveCount(0)
		await expect(section.locator('.cn-store-section__grid')).toHaveCount(0)
	})

	// @e2e template-catalogue-ui::filter-by-category
	test('selecting a category narrows the visible templates to it', async ({
		page,
	}) => {
		await openGallery(page)
		const cards = page.locator(BUILTIN_CARD)
		await expect(cards.first()).toBeVisible({ timeout: 30_000 })
		const before = await cards.count()
		expect(before).toBeGreaterThan(1)

		// The category of the Permit Tracker card is the one to filter on.
		const permit = cards.filter({ hasText: 'Permit Tracker' })
		const category = (
			await permit.locator(CATEGORY).innerText()
		).trim()
		await page.getByRole('combobox', { name: 'Filter by category' }).click()
		await page
			.locator('.vs__dropdown-option', { hasText: category })
			.first()
			.click()

		await expect(cards.filter({ hasText: 'Permit Tracker' })).toHaveCount(1)
		const labels = await cards
			.locator(CATEGORY)
			.allInnerTexts()
		expect(labels.length).toBeGreaterThan(0)
		for (const label of labels) {
			expect(label.trim()).toBe(category)
		}
		expect(labels.length).toBeLessThan(before)
	})

	// @e2e template-catalogue-ui::open-clone
	// @e2e template-catalogue-ui::a-function-of-the-old-page-is-still-reachable
	test('Use this template opens the clone dialog seeded with that template', async ({
		page,
	}) => {
		await openGallery(page)
		const dialog = await openPermitClone(page)
		await expect(dialog.locator('.clone-dialog__summary')).toContainText(
			'Permit Tracker',
		)
		await expect(dialog.getByLabel('Application name')).toHaveValue(
			'Permit Tracker',
		)
		await expect(
			dialog.getByLabel('Slug (kebab-case, max 32 chars)'),
		).toHaveValue('permit-tracker')
	})

	// @e2e template-catalogue-ui::reject-an-empty-target
	test('the clone dialog blocks submission until name and slug are valid', async ({
		page,
	}) => {
		await openGallery(page)
		const dialog = await openPermitClone(page)
		const create = page.getByRole('button', { name: 'Create', exact: true })
		// Seeded with the template's own name and slug, so a valid target.
		await expect(create).toBeEnabled()
		await dialog.getByLabel('Application name').fill('')
		await expect(create).toBeDisabled()
		await dialog.getByLabel('Application name').fill('Some name')
		await expect(create).toBeEnabled()

		// A slug that is not kebab-case blocks again.
		await dialog.getByLabel('Slug (kebab-case, max 32 chars)').fill('Not A Slug')
		await expect(create).toBeDisabled()
		await dialog
			.getByLabel('Slug (kebab-case, max 32 chars)')
			.fill('a-valid-slug')
		await expect(create).toBeEnabled()
		await dialog.getByLabel('Application name').fill('')
		await expect(create).toBeDisabled()
	})

	// @e2e template-catalogue-ui::the-slug-follows-the-name-until-edited
	test('the slug follows the name until the user edits the slug', async ({
		page,
	}) => {
		await openGallery(page)
		const dialog = await openPermitClone(page)
		const name = dialog.getByLabel('Application name')
		const slug = dialog.getByLabel('Slug (kebab-case, max 32 chars)')
		await name.fill('Bouwvergunningen Noord')
		await expect(slug).toHaveValue('bouwvergunningen-noord')
		await slug.fill('permits-north')
		await name.fill('Bouwvergunningen Zuid')
		await expect(slug).toHaveValue('permits-north')
	})

	// @e2e template-catalogue-ui::description-is-offered-for-a-built-in-template-only
	test('a built-in template offers a Description field, a GitHub app does not', async ({
		page,
	}) => {
		await page.route(
			/\/apps\/buildiq\/api\/shop\/github\/search/,
			async (route) => {
				await route.fulfill({
					json: {
						outcome: 'ok',
						rateLimited: false,
						cards: [
							{
								owner: 'conduction-e2e',
								repo: 'pw-gh-app',
								name: 'PW GitHub App',
								slug: 'pw-gh-app',
								description: 'A fixture app',
								category: 'government-services',
								installable: true,
								unparseable: false,
							},
						],
					},
				})
			},
		)
		await openGallery(page)
		const dialog = await openPermitClone(page)
		await expect(dialog.getByLabel('Description (optional)')).toBeVisible()
		await page.getByRole('button', { name: 'Cancel' }).click()
		await expect(page.locator('.clone-dialog')).toHaveCount(0)

		await page.goto(GALLERY, { waitUntil: 'domcontentloaded' })
		await page.locator('[data-testid="store-search"]').first().fill('pw')
		const ghCard = page.locator(GITHUB_CARD).first()
		await expect(ghCard).toBeVisible({ timeout: 15_000 })
		await ghCard.getByRole('button', { name: 'Install' }).click()
		await page.waitForURL(/\/templates\/pw-gh-app\/use\?source=github/, { timeout: 15_000 })
		const ghDialog = page.locator('.clone-dialog')
		await expect(ghDialog).toBeVisible()
		await expect(ghDialog.getByLabel('Application name')).toBeVisible()
		await expect(ghDialog.getByLabel('Description (optional)')).toHaveCount(0)
	})

	// @e2e template-catalogue-ui::use-this-template-creates-a-draft-application
	// @e2e template-catalogue-ui::redirect-after-clone
	test('Use this template posts name, slug and description, creates a draft app and leaves the gallery', async ({
		page,
	}) => {
		const stamp = Date.now().toString(36)
		const appName = `PW My permits ${stamp}`
		const expectedSlug = `pw-my-permits-${stamp}`
		let uuid = ''
		try {
			await openGallery(page)
			const dialog = await openPermitClone(page)
			await dialog.getByLabel('Application name').fill(appName)
			await expect(
				dialog.getByLabel('Slug (kebab-case, max 32 chars)'),
			).toHaveValue(expectedSlug)
			await dialog
				.getByLabel('Description (optional)')
				.fill('Permits for the north')

			const posted = page.waitForRequest(
				(r) =>
					r.method() === 'POST'
					&& r
						.url()
						.includes('/api/applications/from-template/permit-tracker'),
			)
			const answered = page.waitForResponse(
				(r) =>
					r.request().method() === 'POST'
					&& r
						.url()
						.includes('/api/applications/from-template/permit-tracker'),
			)
			await page.getByRole('button', { name: 'Create', exact: true }).click()
			const body = (await posted).postDataJSON()
			expect(body).toEqual({
				name: appName,
				slug: expectedSlug,
				description: 'Permits for the north',
			})
			const response = await answered
			expect(response.ok()).toBeTruthy()
			uuid = idOf(await response.json())

			// The dialog closes and the browser leaves the Templates pages.
			await expect(page.locator('.clone-dialog')).toHaveCount(0)
			await page.waitForURL((url) => !url.pathname.includes('/templates'), {
				timeout: 20_000,
			})

			// The new application is a draft carrying the typed description.
			const list = await api(
				page,
				'GET',
				'/index.php/apps/buildiq/api/applications?_limit=200',
			)
			expect(list.status).toBe(200)
			const app = (
				Array.isArray(list.json) ? list.json : (list.json?.results ?? [])
			).find((a: any) => a.slug === expectedSlug)
			expect(app, 'the clone is listed under the typed slug').toBeTruthy()
			expect(app.status).toBe('draft')
			expect(app.description).toBe('Permits for the north')
		} finally {
			await deleteApp(page, uuid)
		}
	})
})
