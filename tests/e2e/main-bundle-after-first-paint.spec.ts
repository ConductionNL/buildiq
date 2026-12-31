/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * E2E coverage for main-bundle-after-first-paint: the Apps index loads no
 * designer, sidebar tab or create-app wizard code, and Nextcloud's header paints
 * before the app mounts; a designer and the wizard load when they are opened.
 *
 *   @spec openspec/changes/archive/2026-11-30-main-bundle-after-first-paint/specs/frontend-foundation/spec.md
 *
 * Uses the admin session the project's storage state carries; it creates no data.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, ensureApp } from './support/appFixture.ts'

const APP = { slug: 'pw-lazy-boot', name: 'PW Lazy Boot' }

/** Chunk names that only a designer, a sidebar tab or the wizard pulls in. */
const LAZY_ONLY =
	/SchemaDesigner|PageDesigner|JourneyDesigner|WalkthroughDesigner|TemplateGallery|CreateApplicationWizard/

/**
 * Collect the buildiq script URLs a page loads from now on.
 *
 * @param page The page.
 * @return The list, filled as responses arrive.
 */
function buildiqScripts(page: Page): string[] {
	const seen: string[] = []
	page.on('response', (response) => {
		// The app root is apps/, custom_apps/ or apps-extra/, depending on the install.
		const match = /\/buildiq\/js\/([^?]+)/.exec(response.url())
		if (match) {
			seen.push(match[1])
		}
	})
	return seen
}

test.describe('the app loads only what the page draws, after the first paint', () => {
	test.beforeAll(async ({ browser }) => {
		const context = await browser.newContext({
			storageState: 'tests/e2e/.auth/admin.json',
		})
		const page = await context.newPage()
		await ensureApp(page, APP.slug, APP.name)
		await context.close()
	})

	test('the Apps index loads no designer, tab or wizard code and the header paints first', async ({
		page,
	}) => {
		// @e2e frontend-foundation::opening-the-apps-index
		await page.addInitScript(() => {
			const w = window as unknown as {
				__headerPaint?: number
				__appMount?: number
			}
			new PerformanceObserver((list) => {
				for (const entry of list.getEntries()) {
					if (
						w.__headerPaint === undefined
						&& entry.name === 'first-contentful-paint'
					) {
						w.__headerPaint = entry.startTime
					}
				}
			}).observe({ type: 'paint', buffered: true })
			new MutationObserver(() => {
				if (
					w.__appMount === undefined
					&& document.querySelector('#content[data-v-app]')
				) {
					w.__appMount = performance.now()
				}
			}).observe(document, {
				childList: true,
				subtree: true,
				attributes: true,
			})
		})
		const scripts = buildiqScripts(page)
		// The list pages at 20 cards; searched for the fixture app, it is on the
		// first page on an instance with any number of apps.
		await page.goto(
			`/index.php/apps/buildiq/applications?_search=${encodeURIComponent(APP.name)}`,
		)
		await expect(page.getByText(APP.name).first()).toBeVisible({
			timeout: 30_000,
		})
		expect(scripts.filter((name) => LAZY_ONLY.test(name))).toEqual([])
		const times = await page.evaluate(() => {
			const w = window as unknown as {
				__headerPaint?: number
				__appMount?: number
			}
			return { paint: w.__headerPaint, mount: w.__appMount }
		})
		expect(times.paint, 'the page painted').toBeDefined()
		expect(times.mount, 'the app mounted').toBeDefined()
		expect(times.paint as number).toBeLessThan(times.mount as number)
	})

	test('a designer loads its chunk when it is opened', async ({ page }) => {
		// @e2e frontend-foundation::opening-a-designer
		const scripts = buildiqScripts(page)
		await page.goto(
			`/index.php/apps/buildiq/builder/${APP.slug}/pages?_version=production`,
		)
		await dismissOverlays(page)
		await expect(page.locator('.page-designer__left')).toBeVisible({
			timeout: 60_000,
		})
		expect(scripts.some((name) => /PageDesigner/.test(name))).toBe(true)
	})

	test('Add app loads and opens the create-app wizard', async ({ page }) => {
		// @e2e frontend-foundation::adding-an-app
		await page.goto('/index.php/apps/buildiq/applications')
		await dismissOverlays(page)
		const scripts = buildiqScripts(page)
		await page.getByRole('button', { name: /^add app$/i }).click()
		const wizard = page.getByRole('dialog').filter({ hasText: 'Create app' })
		await expect(wizard).toBeVisible({ timeout: 30_000 })
		expect(scripts.some((name) => /CreateApplicationWizard/.test(name))).toBe(
			true,
		)
	})

	// @e2e exclude frontend-foundation::a-hidden-tab a headless browser page is never hidden; tests/vitest/afterFirstPaint.spec.js covers the hidden-document path
})
