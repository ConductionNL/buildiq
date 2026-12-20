/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * field-access-in-the-field-editor 3.2: the salary example, live.
 *
 * An author sets "hr and payroll read the salary, only payroll changes it" in
 * buildiq's field editor and saves. The schema read back from OpenRegister
 * carries exactly that `authorization` block, and OpenRegister then leaves the
 * salary out for a user outside both groups while hr and payroll still get it.
 *
 * Needs three fictitious users (names and passwords in NC_FIELD_ACCESS_*
 * below): one in `hr`, one in `payroll`, one in neither. beforeAll creates
 * them and the two groups through Nextcloud's provisioning API when missing.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import path from 'node:path'
import {
	dismissOverlays,
	ensureApp,
	suppressSetupWizard,
	suppressSupportDialog,
} from './support/appFixture.ts'
import { E2E_BASE_URL } from './support/baseUrl.ts'
import { saveSchemaAndAwait } from './support/schemaSave.ts'

const ADMIN = {
	baseURL: E2E_BASE_URL,
	storageState: path.resolve(__dirname, '.auth', 'admin.json'),
}
const APP_SLUG = 'pw-field-access'
const VERSION = 'production'
const SCHEMA_SLUG = 'employee'
const NAMESPACED_SLUG = `${APP_SLUG}-${VERSION}-${SCHEMA_SLUG}`

const HR = {
	user: process.env.NC_FIELD_ACCESS_HR_USER ?? 'hanna',
	pass: process.env.NC_FIELD_ACCESS_HR_PASS ?? 'Fictief-hanna-2026!',
}
const PAYROLL = {
	user: process.env.NC_FIELD_ACCESS_PAYROLL_USER ?? 'piet',
	pass: process.env.NC_FIELD_ACCESS_PAYROLL_PASS ?? 'Fictief-piet-2026!',
}
const OUTSIDER = {
	user: process.env.NC_FIELD_ACCESS_OTHER_USER ?? 'olaf',
	pass: process.env.NC_FIELD_ACCESS_OTHER_PASS ?? 'Fictief-olaf-2026!',
}

let register = ''
let objectId = ''

/**
 * Call a Nextcloud route from inside the page, with its session and request token.
 *
 * @param page   A signed-in page on a Nextcloud route.
 * @param method The HTTP method.
 * @param url    The path from the web root.
 * @param body   The JSON body, if any.
 * @return The status and the parsed answer.
 */
async function api(
	page: Page,
	method: string,
	url: string,
	body?: unknown,
): Promise<{ status: number; data: any }> {
	return page.evaluate(
		async ({ method, url, body }) => {
			const token =
				(window as unknown as { OC?: { requestToken?: string } }).OC
					?.requestToken
				|| document.querySelector('head')?.getAttribute('data-requesttoken')
				|| ''
			const resp = await fetch(url, {
				method,
				headers: {
					requesttoken: token,
					'Content-Type': 'application/json',
					'OCS-APIRequest': 'true',
				},
				body: body === undefined ? undefined : JSON.stringify(body),
			})
			const text = await resp.text()
			let data: unknown = text
			try {
				data = JSON.parse(text)
			} catch {
				// Not JSON; keep the text for the failure message.
			}
			return { status: resp.status, data }
		},
		{ method, url, body },
	)
}

/**
 * The stored schema, read by slug from OpenRegister.
 *
 * @param page A signed-in page.
 * @return The schema, or null.
 */
async function storedSchema(page: Page): Promise<any> {
	const { status, data } = await api(
		page,
		'GET',
		`/index.php/apps/openregister/api/schemas/${NAMESPACED_SLUG}`,
	)
	return status === 200 ? data : null
}

/**
 * A request context signed in as one user with basic auth.
 *
 * @param who The user and password.
 * @return The context.
 */
async function as(who: { user: string; pass: string }): Promise<APIRequestContext> {
	return playwrightRequest.newContext({
		baseURL: E2E_BASE_URL,
		// `send: 'always'`: OpenRegister answers an anonymous read with 404, not a
		// 401 challenge, so credentials sent only on a challenge would never go out.
		httpCredentials: { username: who.user, password: who.pass, send: 'always' },
		storageState: { cookies: [], origins: [] },
		extraHTTPHeaders: { 'OCS-APIRequest': 'true' },
	})
}

/**
 * Make sure a group and a user in it exist, through the provisioning API.
 *
 * Idempotent: an existing group or user is kept (OCS answers 102 / 400 then);
 * the user's password is set again so a stale one cannot fail the run.
 *
 * @param page  A signed-in admin page on a Nextcloud route.
 * @param who   The user and password.
 * @param group The group to put them in, or '' for none.
 * @return Nothing.
 */
async function provision(
	page: Page,
	who: { user: string; pass: string },
	group: string,
): Promise<void> {
	if (group !== '') {
		await api(page, 'POST', '/ocs/v2.php/cloud/groups?format=json', {
			groupid: group,
		})
	}
	const created = await api(page, 'POST', '/ocs/v2.php/cloud/users?format=json', {
		userid: who.user,
		password: who.pass,
		groups: group === '' ? [] : [group],
	})
	if (created.status >= 300 || created.data?.ocs?.meta?.statuscode !== 200) {
		await api(page, 'PUT', `/ocs/v2.php/cloud/users/${who.user}?format=json`, {
			key: 'password',
			value: who.pass,
		})
		if (group !== '') {
			await api(
				page,
				'POST',
				`/ocs/v2.php/cloud/users/${who.user}/groups?format=json`,
				{ groupid: group },
			)
		}
	}
}

test.describe('field-access-in-the-field-editor: the salary example, live', () => {
	test.describe.configure({ mode: 'serial', timeout: 180_000 })
	test.use({ viewport: { width: 1600, height: 1200 } })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage(ADMIN)
		try {
			await suppressSupportDialog(page)
			await page.goto('/apps/buildiq/', { waitUntil: 'domcontentloaded' })
			// The three fictitious users and the two groups the editor offers.
			await provision(page, HR, 'hr')
			await provision(page, PAYROLL, 'payroll')
			await provision(page, OUTSIDER, '')
			await ensureApp(page, APP_SLUG, 'PW Field access')
			const { data } = await api(
				page,
				'GET',
				`/index.php/apps/buildiq/api/applications/${APP_SLUG}/versions`,
			)
			const rows = Array.isArray(data) ? data : (data?.results ?? [])
			const version = rows.find((v: any) => v?.slug === VERSION)
			register =
				typeof version?.register === 'string'
					? version.register
					: `buildiq-${APP_SLUG}-${VERSION}`
		} finally {
			await page.close()
		}
	})

	test.afterAll(async ({ browser }) => {
		if (process.env.FIELD_ACCESS_KEEP === '1') {
			return
		}
		const page = await browser.newPage(ADMIN)
		try {
			await page.goto('/apps/buildiq/', { waitUntil: 'domcontentloaded' })
			if (objectId !== '') {
				await api(
					page,
					'DELETE',
					`/index.php/apps/openregister/api/objects/${register}/${NAMESPACED_SLUG}/${objectId}`,
				).catch(() => undefined)
			}
			const schema = await storedSchema(page)
			if (schema?.id !== undefined) {
				await api(
					page,
					'DELETE',
					`/index.php/apps/openregister/api/schemas/${schema.id}`,
				)
			}
		} finally {
			await page.close()
		}
	})

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
	})

	// @e2e field-access/requirement-the-field-editor-authors-who-may-see-and-change-a-field
	test('3.2: the author sets the salary rules in buildiq; OpenRegister reads them back and hides the salary from others', async ({
		page,
	}) => {
		// 1. The schema, with a salary field that has no rules yet.
		await page.goto(
			`/apps/buildiq/builder/${APP_SLUG}/schemas?_version=${VERSION}`,
			{ waitUntil: 'domcontentloaded' },
		)
		await expect(page.locator('.buildiq-schema-list')).toBeVisible({
			timeout: 45_000,
		})
		await dismissOverlays(page)
		if ((await storedSchema(page)) === null) {
			await page
				.getByRole('button', { name: /add schema/i })
				.first()
				.click()
			const addDialog = page
				.locator('[role="dialog"]')
				.filter({ hasText: /add schema/i })
				.first()
			await expect(addDialog).toBeVisible({ timeout: 15_000 })
			await addDialog
				.getByRole('textbox', { name: /schema slug/i })
				.fill(SCHEMA_SLUG)
			await addDialog
				.getByRole('textbox', { name: /^title$/i })
				.fill('Employee')
			await addDialog.getByRole('button', { name: /^add schema$/i }).click()
			await expect(
				page.getByRole('button', { name: /back to schemas/i }),
			).toBeVisible({ timeout: 45_000 })
		}
		const schema = await storedSchema(page)
		expect(schema, `schema ${NAMESPACED_SLUG} must exist`).not.toBeNull()
		const body = {
			...schema,
			properties: {
				name: { type: 'string', title: 'Name' },
				department: { type: 'string', title: 'Department' },
				salary: { type: 'number', title: 'Salary' },
			},
		}
		delete body['@self']
		const seeded = await api(
			page,
			'PUT',
			`/index.php/apps/openregister/api/schemas/${schema.id}`,
			body,
		)
		expect(
			seeded.status,
			JSON.stringify(seeded.data).slice(0, 200),
		).toBeLessThan(300)

		// 2. In buildiq's field editor: hr and payroll read, payroll changes.
		await page.goto(
			`/apps/buildiq/builder/${APP_SLUG}/schemas/${NAMESPACED_SLUG}?_version=${VERSION}`,
			{ waitUntil: 'domcontentloaded' },
		)
		await expect(
			page.getByRole('button', { name: /back to schemas/i }),
		).toBeVisible({ timeout: 45_000 })
		await dismissOverlays(page)
		const section = page.getByTestId('field-access-salary')
		await section.scrollIntoViewIfNeeded()
		await expect(section).toBeVisible({ timeout: 30_000 })
		await expect(
			section.getByText('Who may see and change this field'),
		).toBeVisible()
		for (const [action, group] of [
			['read', 'hr'],
			['read', 'payroll'],
			['update', 'payroll'],
		]) {
			const box = section.getByTestId(`cn-property-access-${action}-${group}`)
			await expect(box, `the ${group} row must offer ${action}`).toBeVisible({
				timeout: 15_000,
			})
			// NcCheckboxRadioSwitch passes the test id to its input or to its wrapper,
			// depending on the version; check whichever input it names.
			const input = box.locator('xpath=self::input | .//input').first()
			await input.check({ force: true })
			await expect(input).toBeChecked()
		}
		await saveSchemaAndAwait(page)

		// 3. Read the schema back from OpenRegister.
		const stored = await storedSchema(page)
		// CnPropertyAccessEditor writes a plain rule as `{group}` (its documented
		// shape); OpenRegister's PropertyRbacHandler reads it as the bare group name.
		const groupsOf = (rules: unknown[]) =>
			(rules ?? [])
				.map((r: any) => (typeof r === 'string' ? r : r?.group))
				.sort()
		const authorization = stored.properties.salary.authorization
		expect(Object.keys(authorization).sort()).toEqual(['read', 'update'])
		expect(groupsOf(authorization.read)).toEqual(['hr', 'payroll'])
		expect(groupsOf(authorization.update)).toEqual(['payroll'])
		expect(stored.properties.name.authorization).toBeUndefined()

		// 4. An employee record, and who sees its salary.
		const created = await api(
			page,
			'POST',
			`/index.php/apps/openregister/api/objects/${register}/${NAMESPACED_SLUG}`,
			{ name: 'Fien Fictief', department: 'Finance', salary: 4100 },
		)
		expect(
			created.status,
			JSON.stringify(created.data).slice(0, 200),
		).toBeLessThan(300)
		objectId = String(created.data?.id ?? created.data?.['@self']?.id ?? '')
		expect(objectId).not.toBe('')

		const url = `/index.php/apps/openregister/api/objects/${register}/${NAMESPACED_SLUG}/${objectId}`
		for (const [who, seesSalary] of [
			[HR, true],
			[PAYROLL, true],
			[OUTSIDER, false],
		] as const) {
			const ctx = await as(who)
			try {
				const resp = await ctx.get(url)
				expect(resp.status(), `${who.user} reads the record`).toBe(200)
				const data = await resp.json()
				expect(data.name).toBe('Fien Fictief')
				if (seesSalary) {
					expect(data.salary, `${who.user} gets the salary`).toBe(4100)
				} else {
					expect(
						'salary' in data,
						`${who.user} must not get the salary`,
					).toBe(false)
				}
			} finally {
				await ctx.dispose()
			}
		}
	})
})
