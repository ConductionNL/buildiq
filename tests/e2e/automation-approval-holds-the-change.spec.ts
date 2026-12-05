/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openspec change `automation-approval-holds-the-change`,
 * task T06: a maker holds a field on updates; a colleague changes it and the
 * record still shows the old value; a second user approves in "My approvals"
 * and the new value is on the record.
 *
 * Fixture: the seeded `hello-world` app's `hello-message` schema, `body`
 * standing in for the spec's `iban`. The automation is written through
 * buildiq's `/api/automations` endpoints (as automation-approval-form.spec.ts
 * does) with `holdChange` on `body`, assigned to the approver group. The admin
 * is the colleague who changes the record; the approver is a member of
 * NC_HOLD_APPROVER_GROUP who signs in and approves in the "My approvals" widget
 * of the fixture app `pw-approval-hold`.
 *
 * Needs OpenRegister with openregister#12365 (a held change and its approval
 * task survive the write's rollback).
 *
 * @spec openspec/changes/automation-approval-holds-the-change/specs/automation-approval-action/spec.md
 */

import type { APIRequestContext, APIResponse, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, ensureApp, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const ADMIN_STORAGE_STATE = 'tests/e2e/.auth/admin.json'
const SOURCE_APP = process.env.NC_BUILDIQ_TEST_SLUG ?? 'hello-world'
const SCHEMA = process.env.BUILDIQ_E2E_FLOW_SCHEMA ?? 'hello-message'
const APPROVER_GROUP = process.env.NC_HOLD_APPROVER_GROUP ?? 'payroll'
const APPROVER = { user: process.env.NC_HOLD_APPROVER_USER ?? 'piet', pass: process.env.NC_HOLD_APPROVER_PASS ?? 'Fictief-piet-2026!' }

const APP_SLUG = 'pw-approval-hold'
const PAGE_ID = 'goedkeuringen'
const HEADERS = { 'OCS-APIRequest': 'true' }
const AUTOMATIONS = '/index.php/apps/buildiq/api/automations'
const OR_API = '/index.php/apps/openregister/api'
const RUN_ID = Date.now().toString(36)
const OLD_IBAN = 'NL00BANK0123456789'
const NEW_IBAN = 'NL99BANK9876543210'

/** Shared between the serial tests. */
const state = { automation: '', record: '', records: '' }

/**
 * The uuid of an OpenRegister object or buildiq record response.
 *
 * @param body The decoded response.
 * @return The uuid, or ''.
 */
function uuidOf(body: Record<string, any>): string {
	return String(body?.['@self']?.id ?? body?.uuid ?? body?.id ?? '')
}

/**
 * Fail with the status and the start of the body, so a refusal reads itself.
 *
 * @param resp The response.
 * @param what What was attempted.
 */
async function expectOk(resp: APIResponse, what: string): Promise<void> {
	expect(resp.ok(), `${what}: ${resp.status()} ${(await resp.text()).slice(0, 300)}`).toBeTruthy()
}

/**
 * The rows of a list answer: a bare array or `{results}`.
 *
 * @param data The decoded body.
 * @return The rows.
 */
function rowsOf(data: any): Array<Record<string, any>> {
	return Array.isArray(data) ? data : (data?.results ?? [])
}

/**
 * The open approval task OpenRegister opened for a record, if any.
 *
 * @param request The admin request context.
 * @param record  The record uuid.
 * @return The task, or null.
 */
async function openTaskFor(request: APIRequestContext, record: string): Promise<Record<string, any> | null> {
	for (const scope of ['pooled', 'assigned']) {
		const resp = await request.get(`${BASE_URL}${OR_API}/flow-tasks?scope=${scope}&isTerminal=false&limit=200`, { headers: HEADERS })
		if (!resp.ok()) {
			continue
		}
		const task = rowsOf(await resp.json()).find((row) => row?.objectUuid === record)
		if (task) {
			return task
		}
	}
	return null
}

/**
 * Call a Nextcloud route from the page, with its session and request token.
 *
 * @param page   A logged-in page.
 * @param method HTTP method.
 * @param path   Path from the web root.
 * @param body   JSON body, if any.
 * @return Status and parsed body.
 */
async function call(page: Page, method: string, path: string, body?: unknown): Promise<{ status: number; data: any }> {
	return page.evaluate(
		async ({ method, path, body }) => {
			const tok = (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken
				|| document.querySelector('head')?.getAttribute('data-requesttoken')
				|| ''
			const resp = await fetch(path, {
				method,
				headers: { requesttoken: tok, 'OCS-APIRequest': 'true', 'Content-Type': 'application/json' },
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
		{ method, path, body },
	)
}

/**
 * Give the fixture app one dashboard page holding the "My approvals" widget.
 *
 * @param page An admin page on the buildiq app.
 */
async function seedApprovalsPage(page: Page): Promise<void> {
	const path = `/index.php/apps/buildiq/api/applications/${APP_SLUG}/manifest`
	const read = await call(page, 'GET', path)
	expect(read.status, 'GET manifest').toBe(200)
	const manifest = read.data
	const pages = (manifest.pages || []).filter((p: { id: string }) => p.id !== PAGE_ID)
	pages.push({
		id: PAGE_ID,
		type: 'dashboard',
		route: `/${PAGE_ID}`,
		title: 'Approvals',
		config: {
			widgets: [{ id: 'approvals', title: 'My approvals', type: 'my-approvals' }],
			layout: [{ id: 'approvals', widgetId: 'approvals', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 6 }],
		},
	})
	const menu = [...(manifest.menu || []).filter((m: { id: string }) => m.id !== PAGE_ID), { id: PAGE_ID, label: 'Approvals', route: PAGE_ID }]
	const write = await call(page, 'PUT', path, { manifest: { ...manifest, pages, menu } })
	expect(write.status, `seed the approvals page: ${JSON.stringify(write.data).slice(0, 200)}`).toBeLessThan(300)
}

test.describe('automation-approval-holds-the-change: a held field waits for the second person', () => {
	test.describe.configure({ mode: 'serial', timeout: 150_000 })

	test.beforeAll(async ({ browser }) => {
		const admin = await browser.newContext({ storageState: ADMIN_STORAGE_STATE })
		const page = await admin.newPage()
		try {
			await suppressSupportDialog(page)
			await ensureApp(page, APP_SLUG, 'PW Approval Hold')
			await seedApprovalsPage(page)
		} finally {
			await admin.close()
		}
	})

	test.afterAll(async ({ browser, request }) => {
		if (state.automation !== '') {
			await request.post(`${BASE_URL}${AUTOMATIONS}/${state.automation}/disable`, { headers: HEADERS }).catch(() => {})
			await request.delete(`${BASE_URL}${AUTOMATIONS}/${state.automation}`, { headers: HEADERS }).catch(() => {})
		}
		if (state.record !== '') {
			await request.delete(`${BASE_URL}${state.records}/${state.record}`, { headers: HEADERS }).catch(() => {})
		}
		const admin = await browser.newContext({ storageState: ADMIN_STORAGE_STATE })
		const page = await admin.newPage()
		try {
			await page.goto(`${BASE_URL}/index.php/apps/buildiq/`, { waitUntil: 'domcontentloaded' })
			const listed = await call(page, 'GET', '/index.php/apps/buildiq/api/applications')
			const app = rowsOf(listed.data).find((row) => (row?.slug ?? row?.['@self']?.slug) === APP_SLUG)
			const uuid = String(app?.uuid ?? app?.['@self']?.id ?? app?.id ?? '')
			if (uuid !== '') {
				await call(page, 'DELETE', `/index.php/apps/buildiq/api/applications/${uuid}`)
			}
		} finally {
			await admin.close()
		}
	})

	// @e2e automation-approval-action/requirement-a-maker-can-hold-a-change-until-it-is-approved
	test('T06: a colleague\'s change to the held field waits; the approver approves it in My approvals', async ({ browser, request }) => {
		const versions = await request.get(`${BASE_URL}/index.php/apps/buildiq/api/applications/${SOURCE_APP}/versions`, { headers: HEADERS })
		await expectOk(versions, 'list the app versions')
		const production = rowsOf(await versions.json()).find((v) => v?.slug === 'production')
		const versionUuid = uuidOf(production ?? {})
		expect(versionUuid, `${SOURCE_APP} needs a production version`).not.toBe('')
		const register = String(production?.register ?? `openbuild-${SOURCE_APP}`)
		state.records = `${OR_API}/objects/${register}/${SCHEMA}`

		// 1. The maker holds `body` on updates.
		const created = await request.post(`${BASE_URL}${AUTOMATIONS}`, {
			headers: HEADERS,
			data: {
				applicationSlug: SOURCE_APP,
				versionUuid,
				enabled: false,
				slug: `pw-approval-hold-${RUN_ID}`,
				name: `PW approval hold ${RUN_ID}`,
				trigger: { type: 'object-updated', schema: SCHEMA },
				actions: [{ type: 'approval', assigneeGroup: APPROVER_GROUP, holdChange: { enabled: true, properties: ['body'] } }],
			},
		})
		await expectOk(created, 'create the holding automation')
		state.automation = uuidOf(await created.json())
		await expectOk(await request.post(`${BASE_URL}${AUTOMATIONS}/${state.automation}/compile`, { headers: HEADERS }), 'compile it')
		await expectOk(await request.post(`${BASE_URL}${AUTOMATIONS}/${state.automation}/enable`, { headers: HEADERS }), 'enable it')

		// 2. A record, then a colleague changes the held field: it waits.
		const record = await request.post(`${BASE_URL}${state.records}`, { headers: HEADERS, data: { title: `Leverancier ${RUN_ID}`, body: OLD_IBAN } })
		await expectOk(record, `create a ${SCHEMA} record`)
		state.record = uuidOf(await record.json())
		const change = await request.put(`${BASE_URL}${state.records}/${state.record}`, { headers: HEADERS, data: { title: `Leverancier ${RUN_ID}`, body: NEW_IBAN } })
		expect(change.status(), `the change is held: ${(await change.text()).slice(0, 200)}`).toBe(202)
		const stillOld = await request.get(`${BASE_URL}${state.records}/${state.record}`, { headers: HEADERS })
		expect((await stillOld.json()).body, 'the record still shows the old value').toBe(OLD_IBAN)
		const again = await request.put(`${BASE_URL}${state.records}/${state.record}`, { headers: HEADERS, data: { title: `Leverancier ${RUN_ID}`, body: 'NL11BANK1111111111' } })
		expect(again.status(), 'a second change waits behind the first').toBe(409)

		// 3. The approver signs in and approves in My approvals.
		const approver = await browser.newContext()
		const page = await approver.newPage()
		try {
			await page.goto(`${BASE_URL}/index.php/login`)
			await page.locator('input[name="user"]').fill(APPROVER.user)
			await page.locator('input[name="password"]').fill(APPROVER.pass)
			await page.locator('button[type="submit"]').first().click()
			await page.waitForSelector('#header, header.header', { timeout: 30_000 })
			await suppressSupportDialog(page)
			await page.route(/\/apps\/openregister\/api\/flow-tasks\?/, async (route) => {
				const response = await route.fetch()
				const data = await response.json().catch(() => null)
				const rows = rowsOf(data).filter((row) => row?.objectUuid === state.record)
				await route.fulfill({ response, json: Array.isArray(data) ? rows : { ...(data ?? {}), results: rows, total: rows.length } })
			})
			await page.goto(`${BASE_URL}/index.php/apps/buildiq/builder/${APP_SLUG}/${PAGE_ID}`, { waitUntil: 'domcontentloaded' })
			await dismissOverlays(page)
			const row = page.getByTestId('my-approvals-row')
			await expect(row).toHaveCount(1, { timeout: 30_000 })
			const decided = page.waitForResponse((resp) => /\/flow-tasks\/[^/]+\/complete/.test(resp.url()) && resp.request().method() === 'POST', { timeout: 20_000 })
			await row.getByTestId('approve-button').click()
			const completed = await decided
			expect(completed.ok(), `approve: ${completed.status()} ${(await completed.text()).slice(0, 200)}`).toBeTruthy()
		} catch (error) {
			await page.screenshot({ path: test.info().outputPath('approver.png') }).catch(() => {})
			throw error
		} finally {
			await approver.close()
		}

		// 4. The new value is on the record.
		await expect.poll(async () => {
			const resp = await request.get(`${BASE_URL}${state.records}/${state.record}`, { headers: HEADERS })
			return resp.ok() ? (await resp.json())?.body ?? null : `HTTP ${resp.status()}`
		}, { timeout: 30_000, message: 'the approved value is on the record' }).toBe(NEW_IBAN)
	})
})
