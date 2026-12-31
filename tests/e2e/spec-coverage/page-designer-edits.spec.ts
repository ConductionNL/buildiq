// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * page-designer-ui: the designer's edit, undo, validation and save flows.
 *
 * page-designer-ui.spec.ts proves the panes render. This suite edits the
 * hello-world app's page list in the real designer and asserts each
 * scenario's outcome on screen: undo restores the previous value and offers
 * redo, a duplicate page id is flagged and blocks Save & open preview, and a
 * saved title is still there after a reload. Every test puts the page list
 * back as it found it.
 *
 * @spec openspec/specs/page-designer-ui/spec.md
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { E2E_BASE_URL as BASE } from '../support/baseUrl.ts'
import { dismissFirstVisitOverlays } from '../support/overlays.ts'

const PAGE_DESIGNER = `${BASE}/apps/buildiq/builder/hello-world/pages`

// The tests edit the same app's page list, so they run one after another.
test.describe.configure({ mode: 'serial' })

/**
 * Open the hello-world page designer and wait for the page list.
 *
 * @param page The page.
 * @return The designer host.
 */
async function openDesigner(page: Page): Promise<Locator> {
	await page.goto(PAGE_DESIGNER)
	const host = page.locator('.page-designer-host')
	await expect(host).toBeVisible({ timeout: 30_000 })
	await dismissFirstVisitOverlays(page)
	await expect(host.getByPlaceholder('page id').first()).toBeVisible({
		timeout: 30_000,
	})
	return host
}

/**
 * The Title field of the page whose page id is given.
 *
 * @param host The designer host.
 * @param index The page's position in the list.
 * @return The title input.
 */
function titleField(host: Locator, index: number): Locator {
	return host.getByPlaceholder('Title').nth(index)
}

// @e2e page-designer-ui::undo-a-change
test('undo reverts a page title edit and makes redo available', async ({ page }) => {
	const host = await openDesigner(page)
	const undo = host.getByTitle('Undo (Ctrl+Z)')
	const redo = host.getByTitle('Redo (Ctrl+Shift+Z / Ctrl+Y)')
	const title = titleField(host, 0)
	const original = await title.inputValue()
	await expect(undo).toBeDisabled()

	await title.fill(`${original} edited`)
	await title.blur()
	await expect(undo).toBeEnabled()
	await expect(redo).toBeDisabled()

	await undo.click()
	await expect(title).toHaveValue(original)
	await expect(redo).toBeEnabled()
})

// @e2e page-designer-ui::reject-duplicate-page-ids
test('a duplicate page id is flagged and blocks Save & open preview', async ({
	page,
}) => {
	const host = await openDesigner(page)
	const ids = host.getByPlaceholder('page id')
	const first = await ids.nth(0).inputValue()
	const third = ids.nth(2)
	const original = await third.inputValue()
	const preview = host.getByRole('button', { name: 'Save & open preview' })
	await expect(preview).toBeEnabled()

	await third.fill(first)
	await expect(host.getByText(`Duplicate page ids: ${first}`)).toBeVisible()
	await expect(
		host
			.locator('.page-designer__error-row')
			.filter({ hasText: 'must be unique' })
			.first(),
	).toBeVisible()
	await expect(preview).toBeDisabled()

	// A unique id clears the error and the preview is allowed again.
	await third.fill(original)
	await expect(host.getByText(/Duplicate page ids:/)).toHaveCount(0)
	await expect(preview).toBeEnabled()
})

// @e2e page-designer-ui::persist-edits
test('a saved page title is still there after a reload', async ({ page }) => {
	// Two saves and three designer loads on a slow test instance.
	test.setTimeout(180_000)
	let host = await openDesigner(page)
	const original = await titleField(host, 1).inputValue()
	const edited = `${original} ${Date.now()}`

	try {
		await titleField(host, 1).fill(edited)
		await titleField(host, 1).blur()
		await host.getByRole('button', { name: 'Save pages' }).click()
		await expect(host.getByText('Pages saved.')).toBeVisible({ timeout: 30_000 })

		host = await openDesigner(page)
		await expect(titleField(host, 1)).toHaveValue(edited, { timeout: 30_000 })
	} finally {
		// Put the title back; a second save straight after the first can meet a
		// busy database on a sqlite test instance, so the restore tries twice.
		for (let attempt = 0; attempt < 2; attempt++) {
			host = await openDesigner(page)
			if ((await titleField(host, 1).inputValue()) === original) {
				break
			}
			await titleField(host, 1).fill(original)
			await titleField(host, 1).blur()
			await host.getByRole('button', { name: 'Save pages' }).click()
			await expect(
				host.getByText(/Pages saved\.|Failed to save/).first(),
			).toBeVisible({ timeout: 30_000 })
		}
		await expect(titleField(host, 1)).toHaveValue(original)
	}
})
