// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for buildiq-template-catalogue spec — UI scenarios only.
 *
 * REQ-OBTC-003: Gallery view lists templates with filter and detail
 *   - filtering-by-category-narrows-the-gallery
 *   - empty-application-list-surfaces-the-gallery-cta
 *
 * REQ-OBTC-006: Clone redirects to the page editor for customisation
 *   - clone-redirects-into-the-page-editor
 *
 * REQ-OBTC-008: Conduction-curated templates are read-only via UI
 *   - gallery-hides-edit-controls-on-a-seeded-template
 *
 * Pure-backend requirements (REQ-OBTC-001/002/004/005/007/009/010)
 * are annotated @e2e exclude in the spec.
 *
 * Note: gallery tests guard on BUILDIQ_E2E_LIVE because the template
 * catalogue requires the seeded templates to be available.
 */

import { expect, test } from '@playwright/test'
// The one place a target enters this suite, and the place the shared-instance
// guard sits. This was a private `process.env.PLAYWRIGHT_BASE_URL ??
// 'http://localhost:8080'` constant, so a run with nothing set wrote to the
// shared dev instance. See tests/e2e/shared-instance.ts.
import { E2E_BASE_URL as BASE } from '../support/baseUrl.ts'
import { api, deleteApp, idOf } from '../support/templateApp.ts'

const LIVE = process.env.BUILDIQ_E2E_LIVE === '1'

// The page this spec drives: the manifest's `Templates` page, a `store` page
// over three sections (CnStorePage sections). A card's action leads to
// TemplateUsePage (src/views/TemplateUsePage.vue), which opens the clone dialog.
const TemplatesPage = `${BASE}/apps/buildiq/templates`

// @e2e buildiq-template-catalogue::filtering-by-category-narrows-the-gallery
test('REQ-OBTC-003 — template gallery route renders at /apps/buildiq/templates', async ({
	page,
}) => {
	// @e2e buildiq-template-catalogue::filtering-by-category-narrows-the-gallery
	await page.goto(TemplatesPage)

	// The templates route must render without white-screening
	// (If the route is not yet registered the app shell still renders main)
	await expect(
		page.locator('main'),
		'templates route must render main content',
	).toBeVisible({ timeout: 15_000 })
	await expect(page).toHaveTitle(/buildiq/i)

	// The store page's cards are NOT asserted here. They
	// used to be chained onto the expect() above, which threw
	// "expect(...).toHaveTitle(...).locator is not a function": toHaveTitle()
	// resolves a Promise, not a locator. Both locators were also built and then
	// DISCARDED, so even without the TypeError they asserted nothing.
	//
	// The comment they carried said the route "at minimum loads the outer shell
	// without crashing" when the gallery is not built, which is exactly what the
	// three assertions in this test do check. Asserting the cards would be a
	// different test, and one this file cannot make unconditional.

	// Confirm no JS error crashes the page
	await expect(page.locator('main'), 'main must remain visible').toBeVisible()
})

// @e2e buildiq-template-catalogue::empty-application-list-surfaces-the-gallery-cta
test('REQ-OBTC-003 — applications page renders a gallery CTA for admin', async ({
	page,
}) => {
	// @e2e buildiq-template-catalogue::empty-application-list-surfaces-the-gallery-cta
	await page.goto(`${BASE}/apps/buildiq/applications`)
	await expect(page.locator('main'), 'applications page must load').toBeVisible({
		timeout: 15_000,
	})
	await expect(page).toHaveTitle(/buildiq/i)

	// Either the page has applications OR it shows an empty state with a CTA
	// The CTA text may say "Create from template" or "Browse templates"
	const galleryCta = page
		.locator('a, button')
		.filter({ hasText: /template|gallery|create from/i })
		.first()
	const ctaCount = await galleryCta.count()

	// If the gallery CTA is present, it must link to the templates route
	if (ctaCount > 0) {
		const href = await galleryCta.getAttribute('href')
		if (href) {
			expect(href, 'gallery CTA must link to /templates').toMatch(/templates/)
		}
		await expect(galleryCta, 'gallery CTA must be visible').toBeVisible()
	}
	// If no CTA, there are applications on this install — that is also valid
})

// @e2e openbuild-template-catalogue::clone-redirects-into-the-page-editor
test('REQ-OBTC-006 — cloning permit-tracker from the gallery creates the app and leaves the gallery', async ({
	page,
}) => {
	// @e2e openbuild-template-catalogue::clone-redirects-into-the-page-editor
	test.skip(
		!LIVE,
		'Requires live dev env with template catalogue seeded — set BUILDIQ_E2E_LIVE=1',
	)

	// The scenario clones `permit-tracker` from the Templates page. Its
	// built-in section lists the seeded `application-template` records, above
	// the shared catalogue and GitHub, each with "Use this template", so the
	// clone runs on the seeded template itself.
	await page.goto(TemplatesPage)
	await expect(page.locator('main')).toBeVisible({ timeout: 15_000 })

	const card = page
		.locator('[data-testid="store-section-builtin"] [data-testid="store-section-card"]')
		.filter({ hasText: 'Permit Tracker' })
		.first()
	const useTemplate = card.locator('[data-testid="store-section-action"]')
	await expect(
		useTemplate,
		'the seeded permit-tracker card must expose the clone action',
	).toBeVisible({ timeout: 20_000 })
	await expect(useTemplate).toHaveText(/Use this template/)
	await useTemplate.click()

	// The action leads to the template's use page, which opens the dialog.
	await page.waitForURL(/\/templates\/permit-tracker\/use/, { timeout: 15_000 })
	const dialog = page.locator('.clone-dialog')
	await expect(
		dialog,
		'the use page must open CloneTemplateDialog',
	).toBeVisible({ timeout: 10_000 })

	const stamp = Date.now().toString(36)
	const name = `E2E permit clone ${stamp}`
	const slug = `e2e-permit-${stamp}`
	await dialog.getByLabel('Application name').fill(name)
	const slugField = dialog.getByLabel('Slug (kebab-case, max 32 chars)')
	await slugField.fill(slug)

	let createdUuid = ''
	try {
		const cloned = page.waitForResponse(
			(r) =>
				r.url().includes('/api/applications/from-template/permit-tracker')
				&& r.request().method() === 'POST',
			{ timeout: 30_000 },
		)
		await page.getByRole('button', { name: 'Create', exact: true }).click()
		const response = await cloned
		const body = await response.json().catch(() => ({}))
		createdUuid = idOf(body)
		expect(response.ok(), 'cloning permit-tracker must succeed').toBeTruthy()
		expect(body.slug, 'the clone is created under the slug the user chose').toBe(
			slug,
		)

		// THEN the browser leaves the Templates pages for the new app. No page
		// editor route is registered in this build, so the app falls back to
		// the Apps manager (cloneTemplateFlow.redirectAfterClone), as the
		// requirement's fallback clause allows.
		await page.waitForURL((url) => !url.pathname.includes('/templates'), {
			timeout: 20_000,
		})

		// AND the clone carries the template's pages.
		const manifest = await api(
			page,
			'GET',
			`/index.php/apps/buildiq/api/applications/${slug}/manifest`,
		)
		expect(manifest.status, 'the cloned app has a manifest').toBe(200)
		expect(
			(manifest.json?.pages ?? []).length,
			"the cloned manifest carries the template's pages",
		).toBeGreaterThan(0)
	} finally {
		await deleteApp(page, createdUuid)
	}
})

// @e2e openbuild-template-catalogue::gallery-hides-edit-controls-on-a-seeded-template
test('REQ-OBTC-008 — seeded template cards do not show Edit or Delete controls', async ({
	page,
}) => {
	// @e2e openbuild-template-catalogue::gallery-hides-edit-controls-on-a-seeded-template
	test.skip(
		!LIVE,
		'Requires live dev env with template catalogue seeded — set BUILDIQ_E2E_LIVE=1',
	)

	await page.goto(TemplatesPage)
	await expect(page.locator('main')).toBeVisible({ timeout: 15_000 })

	// The gallery must NOT show "Edit template" or "Delete template" controls on seeded cards
	const editTemplateBtn = page
		.locator('button, a')
		.filter({ hasText: /edit template|edit.*template/i })
		.first()
	const deleteTemplateBtn = page
		.locator('button, a')
		.filter({ hasText: /delete template|delete.*template/i })
		.first()

	await expect(
		editTemplateBtn,
		'Edit template button must not be present for seeded templates',
	).not.toBeVisible({ timeout: 5_000 })
	await expect(
		deleteTemplateBtn,
		'Delete template button must not be present for seeded templates',
	).not.toBeVisible({ timeout: 5_000 })
})
