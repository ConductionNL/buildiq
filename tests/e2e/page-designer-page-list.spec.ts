/*
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright coverage for the page list of the page designer
 * (openspec/specs/openbuild-page-designer, REQ-OBPD-002).
 *
 * Nothing here saves: both scenarios act on the in-flight manifest in the
 * designer, so the fixture app stays as ensureApp() left it.
 */

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = 'pw-page-list'

test.describe('buildiq page designer: page list', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await ensureApp(page, APP_SLUG, 'PW Page List')
		await page.goto(
			`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/pages?_version=production`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.waitForSelector('.page-designer__left', { timeout: 60_000 })
		await dismissOverlays(page)
	})

	// @e2e openbuild-page-designer::page-type-pick-mounts-the-matching-sub-editor
	test('picking type form mounts the form sub-editor and appends a form page', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()

		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('form')
		await page.getByRole('button', { name: /^confirm$/i }).click()

		await expect(rows).toHaveCount(before + 1)
		await expect(
			rows.nth(before).locator('.page-list-editor__type-tag'),
			'the appended page has type form',
		).toHaveText('form')
		await expect(
			page.locator('.page-designer__centre .form-page-editor'),
			'the centre pane mounts the form sub-editor',
		).toBeVisible()
		// A page of another type must not leave its editor behind.
		await expect(
			page.locator('.page-designer__centre .index-page-editor'),
		).toHaveCount(0)
	})

	// @e2e openbuild-page-designer::duplicate-id-blocks-save-with-a-marked-error
	test('two pages sharing an id are both marked and the preview save is blocked', async ({
		page,
	}) => {
		const rows = page.locator('.page-list-editor__row')
		const before = await rows.count()
		const saveButton = page
			.locator('.page-designer__tool-btn--primary')
			.first()

		for (let i = 0; i < 2; i++) {
			await page.locator('.page-list-editor__add').click()
			await page.locator('.page-list-editor__select').selectOption('index')
			await page.getByRole('button', { name: /^confirm$/i }).click()
			await expect(rows).toHaveCount(before + i + 1)
			await rows
				.nth(before + i)
				.getByPlaceholder('page id')
				.fill('dup-e2e')
			await rows
				.nth(before + i)
				.getByPlaceholder('/route/:param')
				.fill(`/dup-e2e-${i}`)
		}

		await expect(rows.nth(before)).toHaveClass(/page-list-editor__row--error/)
		await expect(rows.nth(before + 1)).toHaveClass(
			/page-list-editor__row--error/,
		)
		await expect(
			page.locator('.page-list-editor__error', {
				hasText: 'Duplicate page ids',
			}),
		).toContainText('dup-e2e')
		await expect(
			page.locator('.page-designer__error-list .page-designer__error-row'),
			'the side panel lists the duplication',
		).not.toHaveCount(0)
		await expect(saveButton, 'Save is disabled while ids clash').toBeDisabled()

		// Making the second id unique clears the marks and re-enables Save.
		await rows
			.nth(before + 1)
			.getByPlaceholder('page id')
			.fill('dup-e2e-b')
		await expect(rows.nth(before)).not.toHaveClass(
			/page-list-editor__row--error/,
		)
		await expect(saveButton).toBeEnabled()
	})
	// @e2e openbuild-page-designer::action-field-disables-route-and-href
	test('setting an action on a menu entry clears and disables route and href', async ({
		page,
	}) => {
		const menu = page.locator('.menu-tree-editor')
		await menu.locator('.menu-tree-editor__add').click()
		const entry = menu.locator('.menu-tree-editor__entry').last()
		const route = entry.getByPlaceholder('route name')
		const href = entry.getByPlaceholder('href URL')

		await route.fill('some-route')
		await href.fill('https://example.org/x')
		await expect(route).toBeEnabled()
		await expect(href).toBeEnabled()

		await entry
			.locator('select')
			.nth(1)
			.selectOption('user-settings')

		await expect(route, 'route is disabled once an action is set').toBeDisabled()
		await expect(href, 'href is disabled once an action is set').toBeDisabled()
		await expect(route, 'route value is cleared').toHaveValue('')
		await expect(href, 'href value is cleared').toHaveValue('')
		await expect(
			entry.locator('.menu-tree-editor__note'),
			'an inline note explains the rule',
		).toContainText('Route and href are ignored')

		// Removing the action makes both editable again.
		await entry.locator('select').nth(1).selectOption('')
		await expect(route).toBeEnabled()
		await expect(href).toBeEnabled()
	})
	// @e2e openbuild-page-designer::setting-submithandler-clears-submitendpoint
	test('typing a submit handler clears the submit URL typed before', async ({
		page,
	}) => {
		await page.locator('.page-list-editor__add').click()
		await page.locator('.page-list-editor__select').selectOption('form')
		await page.getByRole('button', { name: /^confirm$/i }).click()
		const editor = page.locator('.page-designer__centre .form-page-editor')
		await expect(editor).toBeVisible()

		const url = editor.getByPlaceholder('/api/objects/:slug/…')
		await url.fill('/api/objects/demo/thing')
		await expect(url).toHaveValue('/api/objects/demo/thing')

		await editor.getByLabel('Custom submit handler').check()
		const handler = editor.getByPlaceholder('customComponents registry key')
		await expect(handler, 'the picker shows the handler branch').toBeVisible()
		await handler.fill('MySubmitHandler')

		// Going back to the register branch must show the URL gone.
		await editor.getByLabel('Save to a register').check()
		await expect(
			editor.getByPlaceholder('/api/objects/:slug/…'),
			'submitEndpoint was cleared when a handler was set',
		).toHaveValue('')
	})
})
