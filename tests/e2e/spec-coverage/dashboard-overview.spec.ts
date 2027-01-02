// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for the Buildiq Dashboard landing page (manifest page
 * `Dashboard`, route `/`). This is the default landing surface and was
 * previously only smoke-touched by the rbac / chat-companion specs.
 *
 * The Dashboard is a `type: "dashboard"` manifest page (declarative-pages,
 * buildiq#2875): three stat widgets plus a "Recent apps" table widget. The
 * widget assertions below follow the rendered widgets (a stat widget's label is
 * a span, not a heading); not run on a stack by the reviewer:
 *   - Apps
 *   - Hybrid apps
 *   - Published versions
 *   - Recent apps (table widget)
 *
 * The numeric values are data-dependent, so these tests assert the widget
 * *titles* and the in-app navigation, which are static, plus a console
 * hygiene check scoped to the buildiq surface.
 *
 * ROUTING FORM (read before touching a locator here)
 * --------------------------------------------------
 * The buildiq admin surface runs a HISTORY-mode router, so vue-router
 * emits plain path hrefs (`/apps/buildiq/applications`). An earlier
 * revision of this spec matched `a[href$="/apps/buildiq/#/applications"]`
 * on the assumption of a hash router; that selector can never match, which
 * is why all four tests here failed. Live-verified against the running
 * instance before this was changed.
 *
 * MENU CONTENT
 * ------------
 * The in-app menu is driven by the manifest `menu` block, which declares
 * exactly four routed entries (Dashboard, Apps, Store, Features & roadmap)
 * plus one external Documentation link. `/schemas` and `/exports` are
 * routable pages but are deliberately NOT menu entries — asserting them
 * here previously encoded a menu that the manifest does not describe.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
// The one place a target enters this suite, and the place the shared-instance
// guard sits. This was a private `process.env.PLAYWRIGHT_BASE_URL ??
// 'http://localhost:8080'` constant, so a run with nothing set wrote to the
// shared dev instance. See tests/e2e/shared-instance.ts.
import { E2E_BASE_URL as BASE } from '../support/baseUrl.ts'
import { dismissWalkthrough } from '../support/overlays.ts'

// The page this spec drives: the manifest's `Dashboard` page at `/`.
const DashboardIndex = `${BASE}/apps/buildiq/`

// In-app nav link scoped by its buildiq href (avoids the NC top-bar).
// History-mode router => plain path hrefs, no `#` segment.
//
// ⚠️ SCOPED TO THE IN-APP NAVIGATION, NOT THE PAGE.
//
// `a[href$="/apps/buildiq/"]` matches TWO links on this page, and the first
// in DOM order is the wrong one: Nextcloud's own global app menu, in the
// <banner>, whose entry is labelled with the APP name. Measured from the
// failure's ARIA snapshot on run 31040914410:
//
//   - banner > navigation "Applications menu" > link "Buildiq" -> /apps/buildiq/
//   - navigation > list > link "Dashboard"    -> /apps/buildiq/
//
// so `.first()` asserted `toHaveText('Dashboard')` against a link that reads
// "Buildiq" and always failed. The other three entries passed only because
// no global menu link ends in `/applications`, `/templates` or
// `/features-roadmap` — i.e. this was luck, not scoping.
//
// `#app-navigation-vue` is the id NcAppNavigation renders and the target of
// the page's own "Skip to app navigation" link (visible in the same snapshot),
// and the snapshot shows all four in-app entries inside that one <nav>. This
// is a NARROWER locator, not a weaker assertion: the label check below is
// unchanged, and it now runs against the element it was written for.
function navLink(page: Page, path: string) {
	const suffix = path === '/' ? '/apps/buildiq/' : `/apps/buildiq${path}`
	return page
		.locator('#app-navigation-vue')
		.locator(`a[href$="${suffix}"]`)
		.first()
}

test.describe('Buildiq Dashboard', () => {
	test('renders the KPI and table widget titles', async ({ page }) => {
		await page.goto(DashboardIndex)
		await expect(page).toHaveTitle(/buildiq/i)

		// Widget labels come from the Dashboard page's `widgets` in the manifest and are
		// independent of the data. A stat widget draws its label in a span, not a
		// heading (CnStatWidget), so match its label element: that tells the
		// "Apps" stat from the same word in the nav entry / app rows.
		for (const title of ['Apps', 'Hybrid apps', 'Published versions', 'Draft apps']) {
			await expect(
				page
					.locator('.cn-stat-widget__label')
					.filter({ hasText: new RegExp(`^\\s*${title}\\s*$`) })
					.first(),
				`dashboard must render the "${title}" stat widget`,
			).toBeVisible({ timeout: 15_000 })
		}
		await expect(
			page.getByText('Recent apps', { exact: true }).first(),
			'dashboard must render the "Recent apps" table widget title',
		).toBeVisible({ timeout: 15_000 })
	})

	test('exposes the in-app navigation entries (Dashboard, Apps, Store, Features & roadmap)', async ({
		page,
	}) => {
		await page.goto(DashboardIndex)

		for (const [label, path] of [
			['Dashboard', '/'],
			['Apps', '/applications'],
			['Marketplace', '/templates'],
			['Features & roadmap', '/features-roadmap'],
		] as const) {
			const link = navLink(page, path)
			await expect(
				link,
				`in-app nav must contain "${label}" -> ${path}`,
			).toBeVisible({ timeout: 15_000 })
			// The href alone could match an unrelated link; pin the label too so a
			// renamed menu entry fails here instead of passing silently.
			await expect(
				link,
				`nav entry for ${path} must be labelled "${label}"`,
			).toHaveText(label)
		}
	})

	test('clicking the Apps nav entry routes to the applications index', async ({
		page,
	}) => {
		await page.goto(DashboardIndex)
		await expect(navLink(page, '/applications')).toBeVisible({ timeout: 15_000 })
		// The first-visit tour's full-viewport dim swallows this click.
		await dismissWalkthrough(page)

		await navLink(page, '/applications').click()

		await expect(page).toHaveURL(/\/applications\b/, { timeout: 15_000 })
		// Identify the applications index by its own visible primary action.
		// Do NOT assert the "Apps" <h2>: CnIndexPage renders an index page's
		// title into the app-sidebar header, which is collapsed by default, so
		// that heading is present in the DOM at 0x0 and never visible (verified
		// live on both /applications and /exports).
		await expect(
			page.getByRole('button', { name: 'Add app', exact: true }),
		).toBeVisible({ timeout: 15_000 })
	})

	test('dashboard load produces no buildiq-originated console errors', async ({
		page,
	}) => {
		const errors: string[] = []
		page.on('console', (m) => {
			if (m.type() !== 'error') return
			const text = m.text()
			// NC-core/env noise on the dev container, not buildiq.
			if (
				/user_status|Failed to load user status|Failed to load resource/i.test(
					text,
				)
			)
				return
			errors.push(text)
		})

		await page.goto(DashboardIndex)
		await expect(
			page.locator('.cn-stat-widget__label').filter({ hasText: /^\s*Apps\s*$/ }).first(),
		).toBeVisible({ timeout: 15_000 })
		await page.waitForTimeout(2000)

		expect(errors, `unexpected console errors:\n${errors.join('\n')}`).toEqual(
			[],
		)
	})
})
