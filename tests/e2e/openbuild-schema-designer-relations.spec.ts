/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openbuild-schema-designer REQ-BQCV-003: a maker links one
 * object type to another with a relation field (cardinality one or many), and
 * the saved schema carries the relation.
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { saveSchemaAndAwait } from './support/schemaSave.ts'

const APP_SLUG = 'pw-sd-relations'
const RUN = Date.now().toString(36)
const PERSON = `person-${RUN}`
const REQUEST = `request-${RUN}`
const PROJECT = `project-${RUN}`

/**
 * The namespaced slug OpenRegister stores a schema of the app under.
 *
 * @param slug The schema slug as the designer shows it.
 * @return The stored slug.
 */
function stored(slug: string): string {
	return `${APP_SLUG}-production-${slug}`
}

/**
 * ensureApp with a few retries: the wizard can lose a write to a briefly
 * locked database on a single-file SQLite instance.
 *
 * @param page Playwright page.
 */
async function ensureAppRetry(page: Page): Promise<void> {
	for (let attempt = 1; ; attempt++) {
		try {
			await ensureApp(page, APP_SLUG, 'PW SD Relations')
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
 * The stored schema, read by namespaced slug from OpenRegister.
 *
 * @param page A signed-in page.
 * @param slug The schema slug as the designer shows it.
 * @return The schema JSON.
 */
async function storedSchema(page: Page, slug: string): Promise<any> {
	return page.evaluate(async (full) => {
		const resp = await fetch(
			`/index.php/apps/openregister/api/schemas/${full}`,
			{ headers: { 'OCS-APIRequest': 'true' } },
		)
		return resp.json()
	}, stored(slug))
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

/**
 * Add a relation field: name it, then pick the target schema and cardinality.
 *
 * @param page Page with a schema designer open.
 * @param name Property name.
 * @param target Target schema slug.
 * @param cardinality 'One' or 'Many' as the picker labels it.
 * @return The new row.
 */
async function addRelationField(
	page: Page,
	name: string,
	target: string,
	cardinality: 'One' | 'Many',
): Promise<Locator> {
	const rows = page.locator('.buildiq-field-editor__row')
	const index = await rows.count()
	await page.getByRole('button', { name: /add field/i }).click()
	const row = rows.nth(index)
	await row.getByLabel('Name', { exact: false }).first().fill(name)
	await row.getByLabel('Type', { exact: true }).click()
	await page
		.getByRole('option', { name: /^Relation$/ })
		.first()
		.click()
	await row.getByLabel('Target schema').click()
	await page
		.getByRole('option')
		.filter({ hasText: stored(target) })
		.first()
		.click()
	await row.getByLabel('Cardinality').click()
	await page
		.getByRole('option', { name: new RegExp(`^${cardinality}$`) })
		.first()
		.click()
	return row
}

test.describe('openbuild-schema-designer: relations between object types', () => {
	test.use({ viewport: { width: 1600, height: 1400 } })
	test.describe.configure({ mode: 'serial', timeout: 180_000 })

	let page: Page

	test.beforeAll(async ({ browser }) => {
		page = await (
			await browser.newContext({ viewport: { width: 1600, height: 1400 } })
		).newPage()
		await suppressSupportDialog(page)
		await ensureAppRetry(page)
		// The relation target must exist before a field can point at it.
		await openSchemaList(page)
		await addSchema(page, PERSON, 'Person')
		await openSchemaList(page)
		await addSchema(page, PROJECT, 'Project')
		await openSchemaList(page)
		await addSchema(page, REQUEST, 'Request')
	})

	test.afterAll(async () => {
		await page.context().close()
	})

	// @e2e openbuild-schema-designer::a-request-points-at-the-person
	test('a relation field of cardinality one is saved as a reference to the person', async () => {
		// The designer of the request schema is open after addSchema.
		const row = await addRelationField(page, 'applicant', PERSON, 'One')
		await expect(row.getByLabel('Target schema')).toBeVisible()
		await saveSchemaAndAwait(page)

		// THEN the saved request schema marks applicant as a relation to person
		const schema = await storedSchema(page, REQUEST)
		const applicant = schema.properties.applicant
		expect(applicant['x-openregister-relation']).toMatchObject({
			target: stored(PERSON),
			cardinality: 'one',
		})
		expect(applicant.type).not.toBe('array')

		// AND the Relations section lists applicant with target person
		const listed = page.getByTestId('relation-editor-field-relation')
		await expect(listed).toHaveCount(1)
		await expect(listed.first()).toContainText('applicant')
		await expect(listed.first()).toContainText(stored(PERSON))
		await expect(listed.first()).toContainText('One')
	})

	// @e2e openbuild-schema-designer::a-many-relation-keeps-a-list
	test('a relation field of cardinality many is saved as a list of person references', async () => {
		await openSchemaList(page)
		await page
			.locator('.buildiq-schema-list')
			.getByText(PROJECT, { exact: false })
			.first()
			.click()
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })
		await dismissOverlays(page)

		await addRelationField(page, 'members', PERSON, 'Many')
		await saveSchemaAndAwait(page)

		// THEN the saved schema stores members as a list of person references
		const schema = await storedSchema(page, PROJECT)
		const members = schema.properties.members
		expect(members.type).toBe('array')
		expect(members['x-openregister-relation']).toMatchObject({
			target: stored(PERSON),
			cardinality: 'many',
		})
		expect(members.items.type).toBe('string')
		expect(members.items.$ref).toBe(stored(PERSON))

		// AND the Relations section lists it as a many relation
		const listed = page.getByTestId('relation-editor-field-relation')
		await expect(listed).toHaveCount(1)
		await expect(listed.first()).toContainText('Many')
	})
})
