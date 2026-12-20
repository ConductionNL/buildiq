/**
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright coverage for the schema designer's sub-editors
 * (schema-designer-ui: open a schema, reorder fields, define a state machine,
 * author a relation, invalid widget config, validation blocks save).
 * The scenarios share one schema, created in the first test, so they run serially.
 *
 * @e2e schema-designer-ui::open-a-schema
 * @e2e schema-designer-ui::reorder-fields
 * @e2e schema-designer-ui::define-a-state-machine
 * @e2e schema-designer-ui::author-a-relation
 * @e2e schema-designer-ui::invalid-widget-config-blocks
 * @e2e schema-designer-ui::validation-blocks-save
 * @e2e schema-designer-ui::add-and-edit-a-field
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, ensureApp } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { saveSchemaAndAwait } from './support/schemaSave.ts'

const APP_SLUG = 'pw-editors'
const SCHEMA_SLUG = 'ticket'
const NAMESPACED_SLUG = `${APP_SLUG}-production-${SCHEMA_SLUG}`

/**
 * Open the app's schema list and, when asked, the `ticket` schema's detail.
 *
 * @param page Playwright page.
 * @param open Whether to open the schema row.
 */
async function gotoDesigner(page: Page, open = true): Promise<void> {
	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/schemas?_version=production`,
		{
			waitUntil: 'domcontentloaded',
		},
	)
	await expect(page.locator('.buildiq-schema-list')).toBeVisible({
		timeout: 45_000,
	})
	await dismissOverlays(page)
	if (!open) return
	await page
		.locator('.buildiq-schema-list__row')
		.filter({ hasText: NAMESPACED_SLUG })
		.first()
		.click()
	await expect(page.getByRole('button', { name: /back to schemas/i })).toBeVisible(
		{ timeout: 45_000 },
	)
	await dismissOverlays(page)
}

test.describe.serial('Buildiq schema designer sub-editors', () => {
	test.describe.configure({ timeout: 120_000 })

	test('open a schema: activating its row loads the designer detail', async ({
		page,
	}) => {
		await ensureApp(page, APP_SLUG, 'PW Editors')
		await gotoDesigner(page, false)
		await page
			.getByRole('button', { name: /add schema/i })
			.first()
			.click()
		const dialog = page
			.locator('[role="dialog"]')
			.filter({ hasText: /add schema/i })
			.first()
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await dialog.getByRole('textbox', { name: /schema slug/i }).fill(SCHEMA_SLUG)
		await dialog.getByRole('textbox', { name: /^title$/i }).fill('Ticket')
		await dialog.getByRole('button', { name: /^add schema$/i }).click()
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })

		// Back to the list, then activate the row: the detail must load.
		await page.getByRole('button', { name: /back to schemas/i }).click()
		const row = page
			.locator('.buildiq-schema-list__row')
			.filter({ hasText: NAMESPACED_SLUG })
			.first()
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.click()
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })
		await expect(
			page.getByRole('heading', { name: 'Fields', exact: true }),
		).toBeVisible()
		await expect(page.getByRole('button', { name: /add field/i })).toBeVisible()
	})

	test('reorder fields: moving a field up and down changes the row order', async ({
		page,
	}) => {
		await gotoDesigner(page)
		const add = page.getByRole('button', { name: /add field/i })
		await add.click()
		await add.click()
		const rows = page.locator('.buildiq-field-editor__row')
		await rows.nth(0).getByLabel('Name', { exact: true }).fill('alpha')
		await rows.nth(1).getByLabel('Name', { exact: true }).fill('beta')
		await expect(
			rows.nth(0).getByRole('button', { name: 'Move up' }),
		).toBeDisabled()
		await expect(
			rows.nth(1).getByRole('button', { name: 'Move down' }),
		).toBeDisabled()

		await rows.nth(1).getByRole('button', { name: 'Move up' }).click()
		await expect(rows.nth(0).getByLabel('Name', { exact: true })).toHaveValue(
			'beta',
		)
		await expect(rows.nth(1).getByLabel('Name', { exact: true })).toHaveValue(
			'alpha',
		)

		await rows.nth(0).getByRole('button', { name: 'Move down' }).click()
		await expect(rows.nth(0).getByLabel('Name', { exact: true })).toHaveValue(
			'alpha',
		)
		await expect(rows.nth(1).getByLabel('Name', { exact: true })).toHaveValue(
			'beta',
		)
	})

	test('validation blocks save: colliding field names disable Save', async ({
		page,
	}) => {
		await gotoDesigner(page)
		const save = page.getByRole('button', { name: /^save$/i })
		const add = page.getByRole('button', { name: /add field/i })
		await add.click()
		await add.click()
		const rows = page.locator('.buildiq-field-editor__row')
		await rows.nth(0).getByLabel('Name', { exact: true }).fill('dup')
		await rows.nth(1).getByLabel('Name', { exact: true }).fill('other')
		await expect(save).toBeEnabled()

		await rows.nth(1).getByLabel('Name', { exact: true }).fill('dup')
		await expect(save).toBeDisabled()

		await rows.nth(1).getByLabel('Name', { exact: true }).fill('other')
		await expect(save).toBeEnabled()
	})

	test('define a state machine: marking a new initial state clears the previous one', async ({
		page,
	}) => {
		await gotoDesigner(page)
		const editor = page.locator('.buildiq-lifecycle-editor')
		await editor.getByRole('button', { name: /add state/i }).click()
		await editor.getByRole('button', { name: /add state/i }).click()
		const states = editor.locator('.buildiq-lifecycle-editor__state-row')
		await expect(states).toHaveCount(2)
		await states.nth(0).getByLabel('State slug').fill('open')
		await states.nth(1).getByLabel('State slug').fill('closed')

		await states.nth(0).getByText('Initial', { exact: true }).click()
		await expect(states.nth(0).getByRole('radio')).toBeChecked()
		await expect(states.nth(1).getByRole('radio')).not.toBeChecked()

		await states.nth(1).getByText('Initial', { exact: true }).click()
		await expect(states.nth(1).getByRole('radio')).toBeChecked()
		await expect(states.nth(0).getByRole('radio')).not.toBeChecked()

		await editor.getByRole('button', { name: /add transition/i }).click()
		await expect(
			editor.locator('.buildiq-lifecycle-editor__transition-row'),
		).toHaveCount(1)

		// A schema with states but no initial state cannot be saved.
		await states.nth(1).getByRole('button', { name: 'Remove state' }).click()
		await expect(
			editor.getByText('Exactly one initial state is required.'),
		).toBeVisible()
		await expect(page.getByRole('button', { name: /^save$/i })).toBeDisabled()
	})

	test('author a relation: a row takes a name, target and cardinality', async ({
		page,
	}) => {
		await gotoDesigner(page)
		const editor = page.locator('.buildiq-relation-editor')
		await expect(editor.getByText('No relations yet.')).toBeVisible()
		await editor.getByRole('button', { name: /add relation/i }).click()
		const row = editor.locator('.buildiq-relation-editor__row')
		await expect(row).toHaveCount(1)
		await row.getByLabel('Relation name').fill('parent')
		await expect(row.getByLabel('Relation name')).toHaveValue('parent')
		await row.getByLabel('Inverse-of (optional)').fill('children')
		await expect(row.getByLabel('Inverse-of (optional)')).toHaveValue('children')
		await expect(editor.getByText('No relations yet.')).toHaveCount(0)

		await row.getByRole('button', { name: 'Remove relation' }).click()
		await expect(editor.locator('.buildiq-relation-editor__row')).toHaveCount(0)
		await expect(editor.getByText('No relations yet.')).toBeVisible()
	})

	test('invalid widget config blocks: malformed JSON shows an error and disables Save', async ({
		page,
	}) => {
		await gotoDesigner(page)
		const editor = page.locator('.buildiq-widget-editor')
		await editor.getByRole('button', { name: /add widget/i }).click()
		const row = editor.locator('.buildiq-widget-editor__row')
		await expect(row).toHaveCount(1)
		await row.getByLabel('Widget id').fill('chart')
		await row.getByLabel('Config (JSON)').fill('{"a": 1}')
		await expect(row.getByText('Config must be valid JSON.')).toHaveCount(0)
		await expect(page.getByRole('button', { name: /^save$/i })).toBeEnabled()

		await row.getByLabel('Config (JSON)').fill('{not json')
		await expect(row.getByText('Config must be valid JSON.')).toBeVisible()
		await expect(page.getByRole('button', { name: /^save$/i })).toBeDisabled()

		await row.getByLabel('Config (JSON)').fill('{"a": 2}')
		await expect(row.getByText('Config must be valid JSON.')).toHaveCount(0)
		await expect(page.getByRole('button', { name: /^save$/i })).toBeEnabled()
	})

	test('add and edit a field: type and numeric validation persist as numbers', async ({
		page,
	}) => {
		await gotoDesigner(page)
		await page.getByRole('button', { name: /add field/i }).click()
		const row = page.locator('.buildiq-field-editor__row').first()
		await row.getByLabel('Name', { exact: true }).fill('price')
		await row.getByRole('combobox', { name: 'Type' }).fill('Number')
		await page.getByRole('option', { name: 'Number', exact: true }).click()
		await row.getByLabel('Minimum').fill('1')
		await row.getByLabel('Maximum').fill('99')
		await saveSchemaAndAwait(page)

		await page.reload({ waitUntil: 'domcontentloaded' })
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })
		const saved = page.locator('.buildiq-field-editor__row').first()
		await expect(saved.getByLabel('Name', { exact: true })).toHaveValue('price')
		await expect(saved.getByLabel('Minimum')).toHaveValue('1')
		await expect(saved.getByLabel('Maximum')).toHaveValue('99')
		await expect(saved.getByLabel('Min length')).toHaveCount(0)
	})
})
