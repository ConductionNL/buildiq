/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-page-designer, REQ-OBPD-011: the validator
 * is debounced, so eight keystrokes within 200ms start it at most once.
 * Nothing is saved, so the fixture app stays as ensureApp() left it.
 *
 * The composable arms one 300ms timer per edit and clears the previous one.
 * An init script wraps setTimeout and counts the 300ms callbacks that
 * actually fire, which is the only way to see validator runs from outside.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-designer-debounce'

test.describe('openbuild-page-designer: the validator is debounced', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await page.addInitScript(() => {
			const w = window as unknown as { __fired300: number }
			w.__fired300 = 0
			const original = window.setTimeout.bind(window)
			;(window as unknown as { setTimeout: unknown }).setTimeout = (
				fn: TimerHandler,
				delay?: number,
				...args: unknown[]
			) => {
				if (delay === 300 && typeof fn === 'function') {
					const inner = fn
					return original(() => {
						w.__fired300++
						return (inner as () => void)()
					}, delay)
				}
				return original(fn as TimerHandler, delay, ...args)
			}
		})
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page Designer Debounce')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::validator-debounce-coalesces-rapid-edits
	test('eight keystrokes within 200ms run the validator at most once', async ({
		page,
	}) => {
		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('index')
		await page.getByRole('button', { name: /^confirm$/i }).click()
		const input = page
			.locator('.page-list-editor__row')
			.last()
			.getByPlaceholder('Title')
		await input.fill('x')
		await page.waitForTimeout(1000)

		const fired = () =>
			page.evaluate(
				() => (window as unknown as { __fired300: number }).__fired300,
			)
		const before = await fired()
		await input.pressSequentially('abcdefgh', { delay: 20 })
		await page.waitForTimeout(1000)
		const runs = (await fired()) - before

		await expect(input).toHaveValue('xabcdefgh')
		expect(runs).toBeGreaterThanOrEqual(1)
		expect(runs).toBeLessThanOrEqual(1)
		await expect(page.locator('.page-designer__ok')).toBeVisible()
	})
})
