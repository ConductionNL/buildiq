/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Playwright e2e — application-rename-and-delete: an owner renames an app
 * from its detail page and deletes it from the applications index, keeping
 * or purging its data.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	ensureApp,
	suppressSetupWizard,
	suppressSupportDialog,
	suppressWalkthrough,
} from './support/appFixture.ts'

const LIVE = process.env.BUILDIQ_E2E_LIVE === '1'

test.describe.configure({ mode: 'serial', timeout: 120_000 })

test.beforeEach(async ({ page }) => {
	test.skip(!LIVE, 'needs a live Nextcloud (BUILDIQ_E2E_LIVE=1)')
	await suppressSetupWizard(page)
	await suppressWalkthrough(page)
	await suppressSupportDialog(page)
	await page.setViewportSize({ width: 1440, height: 900 })
})

interface AppRow {
	uuid: string
	name: string
	description: string
	slug: string
}

/**
 * Read one Application record from the applications list by slug.
 *
 * @param page the page.
 * @param slug the app slug.
 * @return the row, or null when no app has that slug.
 */
async function readApp(page: Page, slug: string): Promise<AppRow | null> {
	return page.evaluate(async (s) => {
		const r = await fetch('/index.php/apps/buildiq/api/applications', {
			headers: { 'OCS-APIRequest': 'true' },
		})
		const d = await r.json()
		const rows = Array.isArray(d) ? d : (d?.results ?? [])
		const a = rows.find((x: Record<string, unknown>) => x?.slug === s)
		if (!a) return null
		return {
			uuid: (a['@self']?.id ?? a.id) as string,
			name: a.name as string,
			description: (a.description ?? '') as string,
			slug: a.slug as string,
		}
	}, slug)
}

/**
 * List the ids of the OpenRegister registers whose slug carries the app slug.
 *
 * @param page the page.
 * @param slug the app slug.
 * @return the register ids of the app's versions.
 */
async function registerIds(page: Page, slug: string): Promise<string[]> {
	return page.evaluate(async (s) => {
		const r = await fetch(
			'/index.php/apps/openregister/api/registers?_limit=2000',
			{ headers: { 'OCS-APIRequest': 'true' } },
		)
		const d = await r.json()
		const rows = Array.isArray(d) ? d : (d?.results ?? [])
		return rows
			.filter((x: Record<string, unknown>) =>
				String(x?.slug ?? '').includes(s),
			)
			.map((x: Record<string, unknown>) => String(x.id ?? x.uuid))
	}, slug)
}

/**
 * Remove leftover registers a keep-data delete leaves behind (best effort).
 *
 * @param page the page.
 * @param ids the register ids to remove.
 * @return nothing.
 */
async function removeRegisters(page: Page, ids: string[]): Promise<void> {
	await page.evaluate(async (list) => {
		const tok =
			(window as unknown as { OC?: { requestToken?: string } }).OC
				?.requestToken || ''
		for (const id of list) {
			await fetch(`/index.php/apps/openregister/api/registers/${id}`, {
				method: 'DELETE',
				headers: { 'OCS-APIRequest': 'true', requesttoken: tok },
			})
		}
	}, ids)
}

/** A slug unique to this run, so leftovers of an earlier keep-data run never count. */
const RUN = Date.now().toString(36)

/**
 * Open the app's detail page and its Edit form.
 *
 * @param page the page.
 * @param uuid the Application uuid.
 * @return the form dialog locator.
 */
async function openEditForm(page: Page, uuid: string) {
	await page.goto(`/apps/buildiq/applications/${uuid}`, {
		waitUntil: 'domcontentloaded',
	})
	await page.getByRole('button', { name: /^Edit/ }).first().click()
	const dialog = page.getByRole('dialog').first()
	await expect(dialog.locator('[data-cn-field="slug"] input')).toBeVisible({
		timeout: 30_000,
	})
	return dialog
}

/**
 * Delete an app from the applications index, optionally ticking the purge box.
 *
 * @param page the page.
 * @param name the app display name.
 * @param purge whether to tick "Also permanently delete all data".
 * @return nothing.
 */
async function deleteFromIndex(
	page: Page,
	name: string,
	purge: boolean,
): Promise<void> {
	await page.goto('/apps/buildiq/applications', {
		waitUntil: 'domcontentloaded',
	})
	await expect(page.getByRole('button', { name: 'Add app' })).toBeVisible({
		timeout: 30_000,
	})
	await page.getByRole('button', { name: 'Table' }).click()
	const row = page.locator('tr', { hasText: name })
	await expect(row).toBeVisible({ timeout: 15_000 })
	await row
		.getByRole('button', { name: /actions/i })
		.first()
		.click()
	await page.getByRole('menuitem', { name: 'Delete' }).click()
	const confirm = page.getByRole('dialog', { name: 'Delete app', exact: true })
	await expect(confirm).toContainText(`Delete "${name}" and all of its versions?`)
	const box = confirm.getByRole('checkbox', {
		name: /Also permanently delete all data/,
	})
	await expect(box).not.toBeChecked()
	if (purge) await box.check({ force: true })
	await confirm.getByRole('button', { name: 'Delete', exact: true }).click()
	await expect(confirm).toBeHidden({ timeout: 30_000 })
}

// @e2e application-rename-and-delete::rename-a-virtual-app
test('an owner renames a virtual app and the detail page shows the new name and description', async ({
	page,
}) => {
	const slug = 'pw-rename-app'
	await ensureApp(page, slug, 'PW Rename App')
	const app = (await readApp(page, slug))!
	const dialog = await openEditForm(page, app.uuid)
	await dialog.locator('[data-cn-field="name"] input').fill('PW Renamed App')
	await dialog
		.locator(
			'[data-cn-field="description"] input, [data-cn-field="description"] textarea',
		)
		.first()
		.fill('Renamed by the e2e suite')
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(dialog).toBeHidden({ timeout: 30_000 })

	const stored = (await readApp(page, slug))!
	expect(stored.name).toBe('PW Renamed App')
	expect(stored.description).toBe('Renamed by the e2e suite')
	await page.reload({ waitUntil: 'domcontentloaded' })
	await expect(page.getByText('PW Renamed App').first()).toBeVisible({
		timeout: 30_000,
	})
	await expect(page.getByText('Renamed by the e2e suite').first()).toBeVisible()
})

// @e2e application-rename-and-delete::a-slug-ending-in-dark-is-refused
test('a slug ending in -dark is refused and the stored slug stays', async ({
	page,
}) => {
	const slug = `pw-dark-${RUN}`
	await ensureApp(page, slug, `PW Dark Slug ${RUN}`)
	const app = (await readApp(page, slug))!
	const dialog = await openEditForm(page, app.uuid)
	await dialog.locator('[data-cn-field="slug"] input').fill(`${slug}-dark`)
	await dialog.getByRole('button', { name: 'Save' }).click()
	// The save is refused: the form stays open and nothing is stored.
	await page.waitForTimeout(2_000)
	await expect(dialog).toBeVisible()
	expect(await readApp(page, `${slug}-dark`)).toBeNull()
	const stored = (await readApp(page, slug))!
	expect(stored.slug).toBe(slug)
})

// @e2e application-rename-and-delete::delete-an-app-and-keep-its-data
test('deleting an app without the data box removes the app but keeps its register', async ({
	page,
}) => {
	const slug = `pw-del-keep-${RUN}`
	const name = `PW Delete Keep ${RUN}`
	await ensureApp(page, slug, name)
	const before = await registerIds(page, slug)
	expect(before.length).toBeGreaterThan(0)
	await deleteFromIndex(page, name, false)
	expect(await readApp(page, slug)).toBeNull()
	const after = await registerIds(page, slug)
	for (const id of before) expect(after).toContain(id)
	await removeRegisters(page, after)
})

// @e2e application-rename-and-delete::delete-an-app-with-its-data
test('deleting an app with the data box removes the register and frees the slug', async ({
	page,
}) => {
	const slug = `pw-del-purge-${RUN}`
	const name = `PW Delete Purge ${RUN}`
	await ensureApp(page, slug, name)
	expect((await registerIds(page, slug)).length).toBeGreaterThan(0)
	await deleteFromIndex(page, name, true)
	expect(await readApp(page, slug)).toBeNull()
	expect(await registerIds(page, slug)).toEqual([])
	// The slug is free again: the same slug can be created anew.
	await ensureApp(page, slug, name)
	expect(await readApp(page, slug)).not.toBeNull()
	await deleteFromIndex(page, name, true)
})
