/*!
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright end-to-end spec for the data-scopes-authoring change's
 * multi-user / multi-version scenarios (REQ-OBDSA-004, REQ-OBDSA-006,
 * REQ-OBDSA-007).
 *
 * Fixtures: globalSetup's rbac-* users and storageStates (rbac-editor is in
 * `rbac-editors`, not in `rbac-viewers`), and support/draftSchemaChain.ts,
 * which gives the app a staging version with its OWN register and schema copy
 * beside production's. Without that second copy a staging edit is a
 * production edit (versions share production's register by default).
 *
 * Covers:
 *   1. REQ-OBDSA-004 — a non-admin editor who is not a member of `vets`
 *      sees the lock-out warning after scoping `read` to a group they are not in; Save
 *      stays enabled. A member of that group sees no warning for the
 *      same scope.
 *   2. REQ-OBDSA-006 — a scope change saved under `?_version=staging`
 *      leaves the production version's schema (a distinct OR schema
 *      object, per the app+version slug-prefix convention documented in
 *      `src/store/schemas.js` / `SchemaDesigner.vue#refreshList`)
 *      untouched.
 *   3. REQ-OBDSA-007 — an editor sees the Access sub-editor disabled
 *      with an owner-only note on the production version; an owner
 *      sees it enabled.
 */

import type { Browser, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { suppressSetupWizard, suppressSupportDialog } from './support/appFixture.ts'
import { grantAppRoles } from './support/appRoles.ts'
// PLAYWRIGHT_BASE_URL wins — see tests/e2e/support/baseUrl.ts.
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'
import { ensureDraftSchemaChain } from './support/draftSchemaChain.ts'
import { saveSchemaAndAwait } from './support/schemaSave.ts'

const ADMIN_STATE = 'tests/e2e/.auth/admin.json'
const EDITOR_STATE = 'tests/e2e/.auth/rbac-editor.json'
// A dedicated fixture app: the scenarios write authorization blocks.
const APP_SLUG = 'pw-access-scopes'
const STAGING_VERSION = 'staging'
const PRODUCTION_VERSION = 'production'
// The warning SchemaDesigner shows when the staged read scope excludes the author.
const LOCKOUT_TEXT = /can no longer see this schema's records/i

let schemas = { productionSchema: '', stagingSchema: '' }

/**
 * Open a page in a fresh context for one fixture user.
 *
 * @param browser Playwright browser.
 * @param state   storageState path minted by globalSetup.
 * @return {Promise<Page>}
 */
async function pageAs(browser: Browser, state: string): Promise<Page> {
	const context = await browser.newContext({ storageState: state })
	const page = await context.newPage()
	await suppressSupportDialog(page)
	await suppressSetupWizard(page)
	return page
}

/**
 * Open the Schema Designer detail view for a schema under `?_version=`.
 *
 * @param page        Playwright page.
 * @param schemaSlug  The schema slug.
 * @param versionSlug The `?_version=` value.
 * @return {Promise<void>}
 */
async function openSchemaDetail(
	page: Page,
	schemaSlug: string,
	versionSlug: string,
): Promise<void> {
	await page.goto(
		`${BASE_URL}/apps/buildiq/builder/${APP_SLUG}/schemas/${schemaSlug}?_version=${versionSlug}`,
		{ waitUntil: 'domcontentloaded' },
	)
	await expect(page.locator('.buildiq-access-editor')).toBeVisible({
		timeout: 30_000,
	})
}

/**
 * Scope the Read row to one specific group through the Access editor.
 *
 * @param page  Playwright page on a schema detail view.
 * @param group The group id to scope `read` to.
 * @return {Promise<void>}
 */
async function scopeReadToGroup(page: Page, group: string): Promise<void> {
	const readRow = page
		.locator('.buildiq-access-editor__row')
		.filter({ has: page.locator('h4', { hasText: /^\s*Read\s*$/ }) })
	await readRow.getByLabel('Scope').click()
	await page.getByRole('option', { name: /specific groups/i }).click()
	// The Groups picker is taggable: the typed id is offered as an option even
	// when no such group exists. Pick that option; Enter alone does not commit.
	const groupInput = readRow.getByLabel('Groups')
	await groupInput.click()
	await groupInput.pressSequentially(group)
	// NcSelect splits the label into two spans, so the option's accessible name
	// is not the plain id; its `title` is.
	await page
		.locator('.vs__dropdown-option')
		.filter({ has: page.locator(`[title="${group}"]`) })
		.first()
		.click()
	await page.keyboard.press('Escape')
	await expect(
		readRow.locator('.vs__selected').filter({ hasText: group }),
	).toHaveCount(1)
}

test.describe('data-scopes-authoring — multi-user / multi-version (REQ-OBDSA-004/006/007)', () => {
	test.setTimeout(120_000)

	test.beforeAll(async ({ browser }) => {
		test.setTimeout(240_000)
		const page = await pageAs(browser, ADMIN_STATE)
		await page.goto(`${BASE_URL}/apps/buildiq/`, {
			waitUntil: 'domcontentloaded',
		})
		schemas = await ensureDraftSchemaChain(page, APP_SLUG, 'PW Access Scopes')
		await grantAppRoles(page, APP_SLUG, { editors: ['group:rbac-editors'] })
		await page.context().close()
	})

	test('REQ-OBDSA-004: non-member editor sees the lock-out warning; a member editor does not', async ({
		browser,
	}) => {
		const page = await pageAs(browser, EDITOR_STATE)
		await openSchemaDetail(page, schemas.stagingSchema, STAGING_VERSION)

		// rbac-editor is not in rbac-viewers: scoping read there hides the records from them.
		await scopeReadToGroup(page, 'rbac-viewers')
		const warning = page.locator('.notecard').filter({ hasText: LOCKOUT_TEXT })
		await expect(warning).toBeVisible({ timeout: 10_000 })
		// Advisory only: Save stays enabled.
		await expect(page.getByRole('button', { name: /^save$/i })).toBeEnabled()

		// The same editor scoping read to their own group sees no warning.
		await openSchemaDetail(page, schemas.stagingSchema, STAGING_VERSION)
		await scopeReadToGroup(page, 'rbac-editors')
		await expect(
			page.locator('.buildiq-access-editor__row').first(),
		).toBeVisible()
		await expect(
			page.locator('.notecard').filter({ hasText: LOCKOUT_TEXT }),
		).toHaveCount(0)
		await page.context().close()
	})

	test('REQ-OBDSA-006: a draft-version scope change leaves the production schema unchanged', async ({
		browser,
	}) => {
		// @e2e data-scopes-authoring::draft-version-scope-change-leaves-production-untouched
		const page = await pageAs(browser, ADMIN_STATE)
		const readSchema = async (slug: string) => {
			const resp = await page.request.get(
				`${BASE_URL}/index.php/apps/openregister/api/schemas/${slug}`,
				{ headers: { 'OCS-APIRequest': 'true' } },
			)
			expect(resp.ok(), `GET schema ${slug}`).toBeTruthy()
			return resp.json()
		}
		const prodBefore = await readSchema(schemas.productionSchema)

		await openSchemaDetail(page, schemas.stagingSchema, STAGING_VERSION)
		// Unique per run: the fixture schema keeps the previous run's scope.
		const group = `staging-only-${Date.now()}`
		await scopeReadToGroup(page, group)
		// Wait for the schema WRITE, not `networkidle` (ADR-074 rule 4).
		await saveSchemaAndAwait(page)

		const draftAfter = await readSchema(schemas.stagingSchema)
		// The picker adds to the groups already on the row (earlier runs' scopes).
		expect(draftAfter.authorization?.read).toContain(group)

		const prodAfter = await readSchema(schemas.productionSchema)
		expect(
			prodAfter.authorization ?? null,
			'the production schema authorization must be untouched',
		).toEqual(prodBefore.authorization ?? null)
		await page.context().close()
	})

	test('REQ-OBDSA-007: editor sees a disabled Access sub-editor on production; owner sees it enabled', async ({
		browser,
	}) => {
		const editor = await pageAs(browser, EDITOR_STATE)
		await openSchemaDetail(editor, schemas.productionSchema, PRODUCTION_VERSION)
		const accessSection = editor.locator('.buildiq-access-editor')
		await expect(
			accessSection.getByText(/only be changed by an owner/i),
		).toBeVisible({ timeout: 10_000 })
		const pickers = accessSection.getByLabel('Scope')
		const count = await pickers.count()
		expect(count).toBeGreaterThan(0)
		for (let i = 0; i < count; i++) {
			await expect(pickers.nth(i)).toBeDisabled()
		}
		await editor.context().close()

		const owner = await pageAs(browser, ADMIN_STATE)
		await openSchemaDetail(owner, schemas.productionSchema, PRODUCTION_VERSION)
		const ownerSection = owner.locator('.buildiq-access-editor')
		await expect(
			ownerSection.getByText(/only be changed by an owner/i),
		).toHaveCount(0)
		await expect(ownerSection.getByLabel('Scope').first()).toBeEnabled()
		await owner.context().close()
	})
})
