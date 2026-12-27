// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Buildiq's dialogs on the shared dialog shell (nextcloud-vue change
 * dialog-shell, task 4.3: one confirm and one form dialog per app).
 *
 * - Confirm: Delete app (board BqDeleteApp), opened from the Apps table's row
 *   actions. A danger confirm: title in the shell header with the close button
 *   on its line, named by the title alone, Cancel before Delete at the footer
 *   end, Delete filled in the danger colour, the focus on Cancel when it opens,
 *   Escape closes it and leaves the app in place.
 * - Form: the Create app wizard (Add app): the same header line, named by its
 *   title, Cancel before Next at the footer end.
 *
 * Needs a live Nextcloud with OpenRegister and Buildiq (BUILDIQ_E2E_LIVE).
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	ensureApp,
	suppressSetupWizard,
	suppressSupportDialog,
	suppressWalkthrough,
} from './support/appFixture.ts'

const LIVE = process.env.BUILDIQ_E2E_LIVE === '1'
const SLUG = 'dialog-shell-e2e'
const NAME = 'Dialog shell e2e'

test.describe.configure({ mode: 'serial' })

test.beforeEach(async ({ page }) => {
	test.skip(!LIVE, 'needs a live Nextcloud (BUILDIQ_E2E_LIVE=1)')
	await suppressSetupWizard(page)
	await suppressWalkthrough(page)
	await suppressSupportDialog(page)
	await page.setViewportSize({ width: 1440, height: 900 })
})

/**
 * Open the Apps index.
 *
 * @param page the page.
 * @return nothing.
 */
async function openApps(page: Page): Promise<void> {
	await page.goto('/apps/buildiq/applications', { waitUntil: 'domcontentloaded' })
	await expect(page.getByRole('button', { name: 'Add app' })).toBeVisible({
		timeout: 30_000,
	})
}

/**
 * Assert the shell header: the title and the close button share one line.
 *
 * @param dialog the dialog.
 * @param title the expected title.
 * @return nothing.
 */
async function expectHeaderLine(dialog: Locator, title: string): Promise<void> {
	const heading = dialog
		.locator('.cn-dialog__title, [id^="cn-dialog-title"]')
		.first()
	await expect(heading).toHaveText(title)
	const titleBox = (await heading.boundingBox())!
	const closeBox = (await dialog
		.locator('[data-testid="cn-dialog-close"]')
		.first()
		.boundingBox())!
	const closeMiddle = closeBox.y + closeBox.height / 2
	expect(closeMiddle, 'close on the title line').toBeGreaterThanOrEqual(
		titleBox.y - 12,
	)
	expect(closeMiddle, 'close on the title line').toBeLessThanOrEqual(
		titleBox.y + titleBox.height + 12,
	)
	expect(closeBox.x, 'close right of the title').toBeGreaterThan(
		titleBox.x + titleBox.width,
	)
}

test('Delete app is a danger confirm on the shell: header line, Cancel first and focused, Delete filled, Escape closes', async ({
	page,
}) => {
	await ensureApp(page, SLUG, NAME)
	await openApps(page)
	await page.getByRole('button', { name: 'Table' }).click()
	const row = page.locator('tr', { hasText: NAME })
	await expect(row).toBeVisible({ timeout: 15_000 })
	await row
		.getByRole('button', { name: /actions/i })
		.first()
		.click()
	await page.getByRole('menuitem', { name: 'Delete' }).click()

	// Named by the title alone.
	const confirm = page.getByRole('dialog', { name: 'Delete app', exact: true })
	await expect(confirm).toBeVisible({ timeout: 10_000 })
	await expectHeaderLine(confirm, 'Delete app')

	// Cancel then Delete, at the footer end.
	const cancel = confirm.getByRole('button', { name: 'Cancel' })
	const remove = confirm.getByRole('button', { name: 'Delete', exact: true })
	const cancelBox = (await cancel.boundingBox())!
	const removeBox = (await remove.boundingBox())!
	expect(cancelBox.x, 'Cancel left of Delete').toBeLessThan(removeBox.x)
	const dialogBox = (await confirm
		.locator('.modal-container')
		.first()
		.boundingBox())!
	expect(
		dialogBox.x + dialogBox.width - (removeBox.x + removeBox.width),
		'Delete at the footer end',
	).toBeLessThan(40)

	// A danger confirm opens on its safe answer, with the primary filled.
	await expect(cancel).toBeFocused()
	const fill = await remove.evaluate((el) => getComputedStyle(el).backgroundColor)
	const cancelFill = await cancel.evaluate(
		(el) => getComputedStyle(el).backgroundColor,
	)
	expect(fill, 'Delete filled, not the Cancel look').not.toBe(cancelFill)
	expect(fill).not.toBe('rgba(0, 0, 0, 0)')

	// Escape closes it and leaves the app in place.
	await page.keyboard.press('Escape')
	await expect(confirm).toBeHidden()
	await expect(row).toBeVisible()
})

test('the Create app wizard draws the shell: header line, named by its title, Cancel before Next', async ({
	page,
}) => {
	await openApps(page)
	await page.getByRole('button', { name: 'Add app' }).click()
	const wizard = page.locator('[data-testid-modal="cn-wizard-dialog"]')
	await expect(wizard).toBeVisible({ timeout: 10_000 })
	await expect(
		page.getByRole('dialog', { name: 'Create app', exact: true }),
	).toBeVisible()
	await expectHeaderLine(wizard, 'Create app')

	const cancel = wizard.getByRole('button', { name: 'Cancel' })
	const next = wizard.getByRole('button', { name: 'Next', exact: true })
	expect((await cancel.boundingBox())!.x, 'Cancel left of Next').toBeLessThan(
		(await next.boundingBox())!.x,
	)

	await page.keyboard.press('Escape')
	await expect(wizard).toBeHidden()
})
