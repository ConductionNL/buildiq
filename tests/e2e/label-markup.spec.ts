/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A maker's label is text, never markup (platform-properties, REQ-PLAT-004).
 *
 * A page title is typed by a maker and rendered to every user of the built
 * app, so markup in it must show literally. The test stores a title that would
 * run a script if it were inserted as HTML, opens the page as a user, and
 * checks three things: the page heading shows the markup as characters, no
 * element was created from it, and no dialog opened.
 *
 * The save already sanitises the value: measured on Nextcloud 35, the stored
 * title is `<img src="x">`, with the event handler gone. So the heading is
 * matched on its start, not on the exact string the maker typed. The test
 * still fails when the renderer inserts the title as HTML, because the heading
 * then holds an image and no `<img` text.
 */

import type { TemplateApp } from './support/templateApp.ts'

import { expect, test } from '@playwright/test'
import { suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import {
	adminPage,
	cloneTemplateApp,
	deleteApp,
	fixtureSlug,
	readManifest,
	writeManifest,
} from './support/templateApp.ts'

const ADMIN_STORAGE_STATE = 'tests/e2e/.auth/admin.json'

/** A title that runs `alert(1)` when it is inserted as HTML. */
const MARKUP_TITLE = '<img src=x onerror=alert(1)>'

/** The fixture app, cloned in beforeAll. */
let app: TemplateApp | null = null

/** The route of the index page whose title holds the markup. */
let pageRoute = ''

test.describe('platform-properties: a label with markup', () => {
	test.use({ storageState: ADMIN_STORAGE_STATE })

	test.beforeAll(async ({ browser }) => {
		const page = await adminPage(browser)
		try {
			await suppressSupportDialog(page)
			app = await cloneTemplateApp(
				page,
				fixtureSlug('label-markup'),
				'PW Label Markup',
			)
			const manifest = await readManifest(page, app.slug)
			const pages = manifest.pages || []
			const index = pages.find(
				(p: Record<string, any>) =>
					p.type === 'index' && p.config?.schema === app!.schema,
			)
			expect(
				index,
				'the template has an index page on its schema',
			).toBeTruthy()
			index.title = MARKUP_TITLE
			pageRoute = String(index.route ?? `/${index.id}`).replace(/^\/+/, '')
			await writeManifest(page, app.slug, { ...manifest, pages })
		} finally {
			await page.close()
		}
	})

	test.afterAll(async ({ browser }) => {
		const page = await adminPage(browser)
		try {
			await deleteApp(page, app?.uuid ?? '')
		} finally {
			await page.close()
		}
	})

	test('the title shows the text literally and no script runs', async ({
		page,
	}) => {
		// @e2e platform-properties::a-label-with-markup
		const dialogs: string[] = []
		page.on('dialog', async (dialog) => {
			dialogs.push(dialog.message())
			await dialog.dismiss()
		})

		await suppressSupportDialog(page)
		expect(app, 'the fixture app was cloned').not.toBeNull()
		await page.goto(
			`${BASE_URL}/index.php/apps/buildiq/builder/${app!.slug}/${pageRoute}`,
			{ waitUntil: 'domcontentloaded' },
		)

		const heading = page.getByRole('heading', { level: 1, name: /^<img src=/ })
		await expect(heading).toBeVisible({ timeout: 30_000 })
		await expect(heading.locator('img')).toHaveCount(0)
		await expect(page.locator('img[src="x"]')).toHaveCount(0)
		expect(dialogs, 'no dialog opened from the title').toEqual([])
	})
})
