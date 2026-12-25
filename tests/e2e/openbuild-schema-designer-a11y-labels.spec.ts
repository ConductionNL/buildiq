/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-schema-designer: every icon-only remove button
 * in the lifecycle, widget and relation sub-editors carries an action-specific
 * accessible name.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-sd-a11y'
const RUN = Date.now().toString(36)
const SCHEMA = `ticket-${RUN}`

/**
 * ensureApp with a few retries: the wizard can lose a write to a briefly
 * locked database on a single-file SQLite instance.
 *
 * @param page Playwright page.
 */
async function ensureAppRetry(page: Page): Promise<void> {
	for (let attempt = 1; ; attempt++) {
		try {
			await ensureApp(page, APP_SLUG, 'PW SD A11y')
			return
		} catch (err) {
			if (attempt >= 4) {
				throw err
			}
			await page.waitForTimeout(2_000)
		}
	}
}

/**
 * Open the schema list of the app.
 *
 * @param page Playwright page.
 */
async function openSchemaList(page: Page): Promise<void> {
	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/schemas?_version=production`,
		{ waitUntil: 'domcontentloaded' },
	)
	await expect(page.locator('.buildiq-schema-list')).toBeVisible({
		timeout: 45_000,
	})
	await dismissOverlays(page)
}

/**
 * Add a schema from the list and land in its designer.
 *
 * @param page Playwright page on the schema list.
 * @param slug The new schema slug.
 * @param title The new schema title.
 */
async function addSchema(page: Page, slug: string, title: string): Promise<void> {
	await page
		.getByRole('button', { name: /add schema/i })
		.first()
		.click()
	const dialog = page
		.locator('[role="dialog"]')
		.filter({ hasText: /add schema/i })
		.first()
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByRole('textbox', { name: /schema slug/i }).fill(slug)
	await dialog.getByRole('textbox', { name: /^title$/i }).fill(title)
	await dialog.getByRole('button', { name: /^add schema$/i }).click()
	await expect(page.getByRole('button', { name: /back to schemas/i })).toBeVisible(
		{ timeout: 45_000 },
	)
	await dismissOverlays(page)
}

test.describe('openbuild-schema-designer: icon-only buttons carry an accessible name', () => {
	test.use({ viewport: { width: 1600, height: 1400 } })
	test.describe.configure({ mode: 'serial', timeout: 150_000 })

	let page: Page

	test.beforeAll(async ({ browser }) => {
		page = await (
			await browser.newContext({ viewport: { width: 1600, height: 1400 } })
		).newPage()
		await suppressSupportDialog(page)
		await ensureAppRetry(page)
		await openSchemaList(page)
		await addSchema(page, SCHEMA, 'Ticket')
	})

	test.afterAll(async () => {
		await page.context().close()
	})

	// @e2e openbuild-schema-designer::remove-state-button-exposes-its-action-to-assistive-technology
	test('the remove-state icon button is announced as Remove state', async () => {
		const editor = page.locator('.buildiq-lifecycle-editor')
		await editor.getByRole('button', { name: /add state/i }).click()
		const row = editor.locator('.buildiq-lifecycle-editor__state-row').first()
		await expect(row).toBeVisible()

		// THEN the button's accessible name is the action, not a bare "button"
		const remove = row.getByRole('button', { name: 'Remove state', exact: true })
		await expect(remove).toHaveCount(1)
		await expect(remove).toHaveAttribute('aria-label', 'Remove state')
		await expect(remove).toHaveText('')
	})

	// @e2e openbuild-schema-designer::remove-transition-remove-action-remove-widget-remove-relation-buttons-are-equally-labelled
	test('remove-transition, remove-action, remove-widget and remove-relation are each named for their action', async () => {
		const lifecycle = page.locator('.buildiq-lifecycle-editor')
		// A transition needs two states to connect.
		await lifecycle.getByRole('button', { name: /add state/i }).click()
		await expect(
			lifecycle.locator('.buildiq-lifecycle-editor__state-row'),
		).toHaveCount(2)
		await lifecycle.getByRole('button', { name: /add transition/i }).click()
		const transition = lifecycle
			.locator('.buildiq-lifecycle-editor__transition-row')
			.first()
		await transition.getByRole('button', { name: /add action/i }).click()
		await expect(
			transition.getByRole('button', {
				name: 'Remove transition',
				exact: true,
			}),
		).toHaveCount(1)
		await expect(
			transition.getByRole('button', { name: 'Remove action', exact: true }),
		).toHaveCount(1)

		const widgets = page.locator('.buildiq-widget-editor')
		await widgets.getByRole('button', { name: /add widget/i }).click()
		await expect(
			widgets.getByRole('button', { name: 'Remove widget', exact: true }),
		).toHaveCount(1)

		const relations = page.locator('.buildiq-relation-editor')
		await relations.getByRole('button', { name: /add relation/i }).click()
		await expect(
			relations.getByRole('button', { name: 'Remove relation', exact: true }),
		).toHaveCount(1)

		// Each name is distinct from the others.
		const names = new Set(
			await page
				.locator(
					'.buildiq-lifecycle-editor [aria-label^="Remove"], .buildiq-widget-editor [aria-label^="Remove"], .buildiq-relation-editor [aria-label^="Remove"]',
				)
				.evaluateAll((els) =>
					els.map((el) => el.getAttribute('aria-label')),
				),
		)
		expect(names).toEqual(
			new Set([
				'Remove state',
				'Remove transition',
				'Remove action',
				'Remove widget',
				'Remove relation',
			]),
		)
	})
})
