/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright end-to-end coverage for openspec change `buildiq-page-editor`.
 *
 * Implements task 7.5 (add-page → save → render).
 *
 * Requirements covered: REQ-OBPD-002, REQ-OBPD-003, REQ-OBPD-009.
 *
 * NOTE: Playwright binaries are NOT installed by `npm install`. Run
 * `npm run test:e2e:install` once before invoking `npm run test:e2e`.
 *
 * UN-QUARANTINED AND REWRITTEN 2026-07-31. The file blamed buildiq#41, but it
 * was written against a surface that does not exist and never did on this
 * branch:
 *
 *   - it navigated to `/apps/buildiq/applications/hello-world/design`. There
 *     is no `/design` route — src/manifest.json declares the designer at
 *     `/builder/:slug/pages` (PageDesignerHost);
 *   - it asserted `.application-editor__tab--active`,
 *     `.application-editor__textarea` and `.application-editor__dirty`. No
 *     `application-editor__*` class exists anywhere in src/.
 *
 * The add-page → save → render journey below is now driven against the real
 * designer. The file's second scenario ("edits survive a Design ↔ Raw JSON tab
 * switch") is deliberately NOT rewritten: that tab pair is spec drift — the app
 * never shipped a Design/Raw-JSON toggle in the page designer, and the raw
 * manifest editor is a sidebar tab on the app DETAIL page
 * (ApplicationManifestTab). Rewriting it here would invent coverage for a
 * surface that does not exist; the same drift is recorded at the matching skip
 * in tests/e2e/spec-coverage/buildiq-runtime.spec.ts, whose REQ-OBR-005 test
 * covers the real manifest round-trip.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
// PLAYWRIGHT_BASE_URL wins — see tests/e2e/support/baseUrl.ts.
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer'
const NEW_ROUTE = '/added-by-e2e'

test.describe('buildiq page designer', () => {
	// The designer is a three-pane desktop surface; at the default 1280x720 the
	// page-list rows land below the fold, where a click never settles.
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		// The first-open support dialog mounts a mask over the designer and
		// swallows every click; suppress it before the first navigation.
		await suppressSupportDialog(page)
		// A dedicated fixture app: this scenario adds and SAVES a page, which must
		// not accumulate on the shared hello-world seed other suites assert on.
		await ensureApp(page, APP_SLUG, 'PW Page Designer')
	})

	test('REQ-OBPD-002 + REQ-OBPD-003 + REQ-OBPD-009: add page → save → renders in builder', async ({
		page,
	}) => {
		// Reset to a known baseline so the run is idempotent: this test saves the
		// page it adds, so a second run would otherwise stack duplicate routes.
		const manifestUrl = `/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		await page.evaluate(
			async ({ manifestUrl, route }) => {
				const tok =
					window.OC?.requestToken
					|| document
						.querySelector('head')
						?.getAttribute('data-requesttoken')
					|| ''
				const headers = {
					requesttoken: tok,
					'OCS-APIRequest': 'true',
					'Content-Type': 'application/json',
				}
				const current = await (await fetch(manifestUrl, { headers })).json()
				const pages = (current.pages || []).filter((p) => p.route !== route)
				await fetch(manifestUrl, {
					method: 'PUT',
					headers,
					body: JSON.stringify({ manifest: { ...current, pages } }),
				})
			},
			{ manifestUrl, route: NEW_ROUTE },
		)

		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{
				waitUntil: 'domcontentloaded',
			},
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)

		const rows = page.locator('.page-list-editor__row')
		const initialPageCount = await rows.count()

		// REQ-OBPD-002 — adding a page prompts for the `type` from the canonical
		// closed enum: the add row offers the type picker (plus optional title
		// and slug), and Confirm stays disabled until a type is chosen.
		await page.locator('.page-list-editor__add').click()
		const confirm = page.getByRole('button', { name: /^confirm$/i })
		await expect(
			confirm,
			'Confirm is gated on choosing a page type first',
		).toBeDisabled()
		await page.locator('.page-list-editor__select').selectOption('index')
		await expect(confirm).toBeEnabled()
		await confirm.click()

		await expect(rows).toHaveCount(initialPageCount + 1)

		// Give the new page a known id + route. Each row renders both as bare
		// inputs, distinguished by placeholder.
		const newRow = rows.nth(initialPageCount)
		await newRow.getByPlaceholder('page id').fill('added-by-e2e')
		await newRow.getByPlaceholder('/route/:param').fill(NEW_ROUTE)

		// REQ-OBPD-009 — save the draft.
		await page.getByRole('button', { name: /save pages/i }).click()

		// The save must reach the STORED manifest, not just the editor buffer.
		await expect
			.poll(
				async () => {
					const stored = await page.evaluate(async (url) => {
						const resp = await fetch(url, {
							headers: { 'OCS-APIRequest': 'true' },
						})
						return resp.json()
					}, manifestUrl)
					return (stored.pages || []).some((p) => p.route === NEW_ROUTE)
				},
				{
					timeout: 30_000,
					message: 'the added page must be persisted to the manifest',
				},
			)
			.toBe(true)

		// REQ-OBPD-003 — the newly-added route renders in the built virtual app.
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}${NEW_ROUTE}?_version=production`,
			{
				waitUntil: 'domcontentloaded',
			},
		)
		await expect(
			page
				.locator('#buildiq-builder, .cn-app-root, .cn-page-renderer')
				.first(),
			'the saved route must render inside the builder host',
		).toBeVisible({ timeout: 45_000 })
	})

	/*
	 * The add row is a five-control flex row inside a ~284px pane. It had no
	 * `flex-wrap`, so the controls overflowed to the RIGHT, out of the pane and
	 * under the centre panel, which paints over them. Cancel was the last child
	 * and took the worst of it: measured at 1280x900 it sat at x=684 while the
	 * row ended at x=639, so a click on it hit `.page-designer__empty` instead.
	 * Escape does not close the row either, which left reloading the designer as
	 * the only way out of an accidental "Add page".
	 *
	 * This asserts the geometry rather than a screenshot, because the failure is
	 * geometric: a control whose box leaves its own row cannot be clicked, and
	 * that is true at any theme, font or zoom.
	 */
	test('the add-page row keeps every control inside the pane, and Cancel closes it', async ({
		page,
	}) => {
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)

		await page.locator('.page-list-editor__add').click()
		const row = page.locator('.page-list-editor__add-row')
		await expect(row).toBeVisible()

		// Every control must land inside its own row's box. `escaped` names the
		// offenders so a regression says WHICH control left the pane.
		const escaped = await row.evaluate((el) => {
			const rowBox = el.getBoundingClientRect()
			return [...el.children]
				.map((child) => {
					const box = child.getBoundingClientRect()
					return {
						control:
							(child.textContent || '').trim()
							|| child.getAttribute('aria-label')
							|| child.tagName,
						right: Math.round(box.right),
						rowRight: Math.round(rowBox.right),
					}
				})
				.filter((c) => c.right > c.rowRight + 1)
		})
		expect(
			escaped,
			'no add-row control may overflow the pane it lives in',
		).toEqual([])

		// The hit test is the point: a button can be visible and still be
		// unclickable because a sibling panel is painted over it.
		const cancel = row.getByRole('button', { name: /^cancel$/i })
		const blockedBy = await cancel.evaluate((el) => {
			const box = el.getBoundingClientRect()
			const top = document.elementFromPoint(
				Math.round(box.left + box.width / 2),
				Math.round(box.top + box.height / 2),
			)
			return top === el || el.contains(top)
				? null
				: `${top?.tagName}.${(top?.className || '').toString().split(' ')[0]}`
		})
		expect(
			blockedBy,
			'Cancel must be the topmost element at its own centre',
		).toBeNull()

		await cancel.click()
		await expect(row, 'Cancel closes the add row').toBeHidden()
	})
})
