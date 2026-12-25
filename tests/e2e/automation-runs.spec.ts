/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Playwright e2e for openspec change `logic-automation-run-log`, task T09
 * (REQ-BQRL-001 to REQ-BQRL-004): a manual automation that runs leaves a run
 * record, a maker reads it through `GET /api/automations/{uuid}/runs` and in
 * the "Runs" dialog of the Automations page, and a colleague without a role on
 * the application gets the refusal the status endpoint gives.
 *
 *   1. A manual automation runs on a record; its run is listed newest first
 *      with a summary, and `outcome=failed` leaves it out (REQ-BQRL-001,
 *      REQ-BQRL-002).
 *   2. A colleague without a role on the app is refused exactly as `status`
 *      refuses them, and reads no run (REQ-BQRL-002).
 *   3. "Runs" on the Automations page lists the run; expanding it shows the
 *      "Action | Outcome" table and the duration (REQ-BQRL-003).
 *   4. An automation that never ran says "No run in the last 90 days" and
 *      shows no table (REQ-BQRL-003).
 *   5. A notification-only automation shows what OpenRegister recorded for
 *      its notification as a run row, from OpenRegister's own outcome record
 *      (REQ-BQRL-004). Needs an OpenRegister that records automation outcomes.
 *
 * The automations are written through buildiq's own `/api/automations`
 * endpoints, as `automations-flow-backend.spec.ts` does, on the seeded
 * `hello-world` app and its `hello-message` schema (override with
 * NC_BUILDIQ_TEST_SLUG / BUILDIQ_E2E_FLOW_SCHEMA). Every automation and record
 * this spec creates is deleted again in `afterAll`. The colleague is the
 * globalSetup fixture user `rbac-outsider`, from an empty storage state.
 *
 * The manual run is queued: OpenRegister's flow worker (a background job)
 * executes it, so the instance must run its background jobs (cron) while
 * this spec runs; the run is listed `waiting` until then.
 *
 * GUARDED: the manual run needs OpenRegister to start a manual flow for an app
 * user. Until it can, `POST /api/automations/{uuid}/run` (and the manual
 * listing) answers 503 and the scenarios that need a recorded run skip with
 * that reason; scenarios 2, 4 and 5 need no run and stay live. A run-log
 * service that is not wired answers 503 on `/runs` and skips likewise.
 *
 * A failing step is made on demand by a second update that matches no record
 * (scenario 6: the run is failed per step and the list shows the failure), and
 * a webhook-only automation on object creation shows no log at all (scenario 7).
 *
 * A manual automation whose condition is false for the record is recorded
 * `skipped` with a reason that names the condition, and its action does not
 * write the record (scenario 8).
 *
 * Not covered here: the approval run that
 * waits for a decision (automation-approval-form.spec.ts drives the approval),
 * and pruning (REQ-BQRL-005, `@e2e exclude`, PHPUnit with a fixed clock).
 *
 * NOTE: Playwright binaries are NOT installed by `npm install`. Run
 * `npm run test:e2e:install` once before invoking `npm run test:e2e`.
 *
 * @spec openspec/specs/automation-designer/spec.md
 */

import type { APIRequestContext, APIResponse, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissOverlays, suppressSupportDialog } from './support/appFixture.ts'
import { E2E_BASE_URL as BASE_URL } from './support/baseUrl.ts'

const APP_SLUG = process.env.NC_BUILDIQ_TEST_SLUG ?? 'hello-world'
/** The app's display name: the app-picker option's `[title]`. */
const APP_TITLE = process.env.NC_BUILDIQ_TEST_TITLE ?? 'Hello World'
const SCHEMA = process.env.BUILDIQ_E2E_FLOW_SCHEMA ?? 'hello-message'
const OUTSIDER_USER = process.env.NC_RBAC_OUTSIDER_USER ?? 'rbac-outsider'
const OUTSIDER_PASS = process.env.NC_RBAC_OUTSIDER_PASS ?? 'RbacOutsider-1!'

const HEADERS = { 'OCS-APIRequest': 'true' }
const AUTOMATIONS = '/index.php/apps/buildiq/api/automations'
const RUN_ID = Date.now().toString(36)

const RAN = { slug: `pw-runs-manual-${RUN_ID}`, name: `PW runs manual ${RUN_ID}` }
const NEVER = { slug: `pw-runs-never-${RUN_ID}`, name: `PW runs never ${RUN_ID}` }
const NOTIFY = {
	slug: `pw-runs-notify-${RUN_ID}`,
	name: `PW runs notification ${RUN_ID}`,
}
const FAILS = { slug: `pw-runs-fails-${RUN_ID}`, name: `PW runs failing ${RUN_ID}` }
/** What OpenRegister's flow worker says when an update matches no object. */
const NO_MATCH = 'An update matched no object; an update never silently inserts one.'
/** A uuid no record has, so the second action of FAILS fails on every run. */
const NO_RECORD = '00000000-0000-4000-8000-000000000000'
/** A manual automation whose condition is false for the test record. */
const SKIPS = { slug: `pw-runs-skips-${RUN_ID}`, name: `PW runs skipped ${RUN_ID}` }
/** The condition SKIPS carries: the test record's title is never 'hoog'. */
const FALSE_CONDITION = "payload.title == 'hoog'"
const NOWHERE = {
	slug: `pw-runs-nowhere-${RUN_ID}`,
	name: `PW runs webhook only ${RUN_ID}`,
}

/** Uuids this run created, removed in afterAll. */
const createdAutomations: string[] = []
const createdRecords: string[] = []

/** Shared between the serial tests. */
const state = {
	ran: '',
	never: '',
	notify: '',
	nowhere: '',
	fails: '',
	skips: '',
	record: '',
	records: '',
	runSkipReason: '',
}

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
	expect(
		resp.ok(),
		`${what}: ${resp.status()} ${(await resp.text()).slice(0, 300)}`,
	).toBeTruthy()
}

/**
 * The app's production version: its uuid and the register its records live in.
 *
 * A compiled automation reads and writes the records of the version's own
 * register (`openbuild-<slug>` for the seeded fixture), so the record the
 * manual run acts on is created there, not in buildiq's own register.
 *
 * @param request The admin request context.
 * @return The version uuid and register slug.
 */
async function productionVersion(
	request: APIRequestContext,
): Promise<{ uuid: string; register: string }> {
	const resp = await request.get(
		`${BASE_URL}/index.php/apps/buildiq/api/applications/${APP_SLUG}/versions`,
		{ headers: HEADERS },
	)
	await expectOk(resp, 'list the app versions')
	const versions = await resp.json()
	const production = (Array.isArray(versions) ? versions : []).find(
		(v: any) => v?.slug === 'production',
	)
	const uuid = uuidOf(production ?? {})
	expect(uuid, `${APP_SLUG} needs a production version`).not.toBe('')
	const register = String(production?.register ?? '')
	expect(register, `${APP_SLUG}'s production version names its register`).not.toBe(
		'',
	)
	return { uuid, register }
}

/**
 * Create an automation (disabled); returns its uuid.
 *
 * @param request    The admin request context.
 * @param definition The automation, without app/version.
 * @return The automation uuid.
 */
async function createAutomation(
	request: APIRequestContext,
	definition: Record<string, any>,
): Promise<string> {
	const resp = await request.post(`${BASE_URL}${AUTOMATIONS}`, {
		headers: HEADERS,
		data: {
			applicationSlug: APP_SLUG,
			versionUuid: (await productionVersion(request)).uuid,
			enabled: false,
			...definition,
		},
	})
	await expectOk(resp, `create automation ${definition.slug}`)
	const uuid = uuidOf(await resp.json())
	expect(uuid).not.toBe('')
	createdAutomations.push(uuid)
	return uuid
}

/**
 * Open the Automations page on the fixture app's production version.
 *
 * The app picker is an NcSelect whose option splits a label of ten characters
 * or more into two spans, so its accessible name is mangled ("Hello Wo rld");
 * match the option on its `[title]` instead (see automations-rbac.spec.ts).
 *
 * @param page The page.
 */
async function openAutomationsPage(page: Page): Promise<void> {
	await suppressSupportDialog(page)
	await page.goto('/apps/buildiq/automations', { waitUntil: 'domcontentloaded' })
	await page.waitForSelector('.automations-page', { timeout: 30_000 })
	await dismissOverlays(page)
	await page.getByRole('combobox', { name: /application/i }).click()
	await page
		.getByRole('option')
		.filter({ has: page.locator(`[title="${APP_TITLE}"]`) })
		.first()
		.click()
	await page.getByRole('combobox', { name: /version/i }).click()
	await page.getByRole('option').first().click()
}

/**
 * The Automations page row of one automation.
 *
 * @param page The page.
 * @param name The automation's name.
 * @return The row.
 */
function automationRow(page: Page, name: string) {
	return page.getByTestId('automation-row').filter({ hasText: name })
}

test.describe('logic-automation-run-log: the runs of an automation', () => {
	test.describe.configure({ mode: 'serial', timeout: 90_000 })

	test.beforeAll(async ({ request }) => {
		state.ran = await createAutomation(request, {
			slug: RAN.slug,
			name: RAN.name,
			trigger: { type: 'manual' },
			actions: [
				{
					type: 'object-op',
					operation: 'update',
					schema: SCHEMA,
					match: { uuid: '{{uuid}}' },
					fieldMapping: { body: 'Run by hand for the run log' },
				},
			],
		})
		await expectOk(
			await request.post(`${BASE_URL}${AUTOMATIONS}/${state.ran}/compile`, {
				headers: HEADERS,
			}),
			'compile the manual automation',
		)
		await expectOk(
			await request.post(`${BASE_URL}${AUTOMATIONS}/${state.ran}/enable`, {
				headers: HEADERS,
			}),
			'enable it',
		)

		state.never = await createAutomation(request, {
			slug: NEVER.slug,
			name: NEVER.name,
			trigger: { type: 'manual' },
			actions: [
				{
					type: 'object-op',
					operation: 'update',
					schema: SCHEMA,
					match: { uuid: '{{uuid}}' },
					fieldMapping: { body: 'Never run' },
				},
			],
		})

		state.notify = await createAutomation(request, {
			slug: NOTIFY.slug,
			name: NOTIFY.name,
			trigger: { type: 'object-created', schema: SCHEMA },
			actions: [
				{
					type: 'send-notification',
					channels: ['nextcloud'],
					// Recipient records, the x-openregister-notifications shape the
					// automation schema and the editor use (the editor's default).
					recipients: [{ kind: 'object-acl', permission: 'manage' }],
					// A subject per language, as the editor writes it.
					subject: { en: 'New message', nl: 'Nieuw bericht' },
				},
			],
		})

		// On object creation with a webhook as its only action: OpenRegister
		// calls the webhook and keeps no per-run record, so there is no log.
		state.nowhere = await createAutomation(request, {
			slug: NOWHERE.slug,
			name: NOWHERE.name,
			trigger: { type: 'object-created', schema: SCHEMA },
			actions: [
				{ type: 'webhook', url: 'https://hook.example.invalid/new-message' },
			],
		})

		// Two actions, the second of which updates a record that does not exist:
		// the first step succeeds and the second fails, on every run.
		state.fails = await createAutomation(request, {
			slug: FAILS.slug,
			name: FAILS.name,
			trigger: { type: 'manual' },
			actions: [
				{
					type: 'object-op',
					operation: 'update',
					schema: SCHEMA,
					match: { uuid: '{{uuid}}' },
					fieldMapping: { body: 'First action ran' },
				},
				{
					type: 'object-op',
					operation: 'update',
					schema: SCHEMA,
					match: { uuid: NO_RECORD },
					fieldMapping: { body: 'Never written' },
				},
			],
		})
		// A condition that does not hold for the record: the run does none of
		// the automation's work and is recorded skipped, naming the condition.
		state.skips = await createAutomation(request, {
			slug: SKIPS.slug,
			name: SKIPS.name,
			trigger: { type: 'manual' },
			condition: { type: 'feel', expression: FALSE_CONDITION },
			actions: [
				{
					type: 'object-op',
					operation: 'update',
					schema: SCHEMA,
					match: { uuid: '{{uuid}}' },
					fieldMapping: { body: 'Written only when the condition holds' },
				},
			],
		})
		for (const uuid of [state.fails, state.skips]) {
			await expectOk(
				await request.post(`${BASE_URL}${AUTOMATIONS}/${uuid}/compile`, {
					headers: HEADERS,
				}),
				`compile ${uuid}`,
			)
			await expectOk(
				await request.post(`${BASE_URL}${AUTOMATIONS}/${uuid}/enable`, {
					headers: HEADERS,
				}),
				`enable ${uuid}`,
			)
		}

		state.records = `/index.php/apps/openregister/api/objects/${(await productionVersion(request)).register}/${SCHEMA}`
		const record = await request.post(`${BASE_URL}${state.records}`, {
			headers: HEADERS,
			data: { title: `pw-runs-${RUN_ID}` },
		})
		await expectOk(record, `create a ${SCHEMA} record`)
		state.record = uuidOf(await record.json())
		createdRecords.push(state.record)
	})

	test.afterAll(async ({ request }) => {
		for (const uuid of createdAutomations) {
			await request
				.post(`${BASE_URL}${AUTOMATIONS}/${uuid}/disable`, {
					headers: HEADERS,
				})
				.catch(() => {})
			await request
				.delete(`${BASE_URL}${AUTOMATIONS}/${uuid}`, { headers: HEADERS })
				.catch(() => {})
		}
		for (const uuid of createdRecords) {
			await request
				.delete(`${BASE_URL}${state.records}/${uuid}`, { headers: HEADERS })
				.catch(() => {})
		}
	})

	test('REQ-BQRL-001, REQ-BQRL-002: a manual run is recorded and an editor reads it, newest first, with its summary', async ({
		request,
	}) => {
		const run = await request.post(
			`${BASE_URL}${AUTOMATIONS}/${state.ran}/run`,
			{ headers: HEADERS, data: { object: state.record } },
		)
		if (run.status() === 503) {
			state.runSkipReason =
				'OpenRegister cannot start a manual flow for an app user yet (503)'
		}
		test.skip(state.runSkipReason !== '', state.runSkipReason)
		expect(
			run.status(),
			`start the run: ${(await run.text()).slice(0, 300)}`,
		).toBe(202)

		const runsUrl = `${BASE_URL}${AUTOMATIONS}/${state.ran}/runs`
		const probe = await request.get(runsUrl, { headers: HEADERS })
		if (probe.status() === 503) {
			state.runSkipReason =
				'the run log is not available on this instance (503)'
		}
		test.skip(state.runSkipReason !== '', state.runSkipReason)

		let body: Record<string, any> = {}
		await expect
			.poll(
				async () => {
					const resp = await request.get(runsUrl, { headers: HEADERS })
					body = resp.ok() ? await resp.json() : {}
					// The run is listed 'waiting' as soon as it is queued and completed
					// from its flow run once OpenRegister's flow worker has run it.
					return (body.results ?? []).filter(
						(r: any) =>
							r?.subject?.uuid === state.record
							&& r?.outcome !== 'waiting',
					).length
				},
				{
					timeout: 120_000,
					message:
						'one finished run record for this automation and record',
				},
			)
			.toBe(1)

		const recorded = body.results.find(
			(r: any) => r?.subject?.uuid === state.record,
		)
		expect(recorded.trigger).toBe('manual')
		expect(recorded.outcome).toBe('succeeded')
		expect(typeof recorded.durationMs).toBe('number')
		expect(recorded.steps, 'one step per action').toHaveLength(1)
		expect(recorded.steps[0].outcome).toBe('succeeded')
		expect(recorded, 'the record carries no input payload').not.toHaveProperty(
			'payload',
		)

		const starts = (body.results as Array<{ startedAt: string }>).map((r) =>
			Date.parse(r.startedAt),
		)
		expect(starts, 'newest first').toEqual([...starts].sort((a, b) => b - a))
		expect(body.summary).toMatchObject({ lastOutcome: 'succeeded' })
		expect(body.summary.lastRunAt).toBeTruthy()

		const failed = await request.get(`${runsUrl}?outcome=failed`, {
			headers: HEADERS,
		})
		await expectOk(failed, 'filter the runs on failures')
		const failedRuns = (await failed.json()).results ?? []
		expect(
			failedRuns.every((r: any) => r.outcome === 'failed'),
			'only failed runs come back',
		).toBeTruthy()
		expect(failedRuns.map((r: any) => r?.subject?.uuid)).not.toContain(
			state.record,
		)
	})

	test('REQ-BQRL-002: a colleague without a role gets the refusal status gives, and no run', async ({
		playwright,
	}) => {
		const outsider = await playwright.request.newContext({
			baseURL: BASE_URL,
			storageState: { cookies: [], origins: [] },
			httpCredentials: {
				username: OUTSIDER_USER,
				password: OUTSIDER_PASS,
				send: 'always',
			},
			extraHTTPHeaders: HEADERS,
		})
		try {
			const status = await outsider.get(`${AUTOMATIONS}/${state.ran}/status`)
			const runs = await outsider.get(`${AUTOMATIONS}/${state.ran}/runs`)
			expect(
				status.ok(),
				'the status endpoint refuses a colleague without a role',
			).toBeFalsy()
			expect(
				runs.status(),
				'the runs endpoint refuses with the same status',
			).toBe(status.status())
			const body = await runs.json().catch(() => ({}))
			expect(body.results ?? [], 'no run is returned').toEqual([])
			const statusBody = await status.json().catch(() => ({}))
			if (statusBody.error !== undefined) {
				expect(body.error, 'and with the same refusal').toBe(
					statusBody.error,
				)
			}
		} finally {
			await outsider.dispose()
		}
	})

	// @e2e automation-designer::an-editor-reads-the-runs
	// @e2e automation-designer::the-run-detail-reads-like-a-test-result
	// @e2e automation-designer::filtering-on-failures
	test('REQ-BQRL-003: "Runs" lists the run, and its detail reads like a test result', async ({
		page,
	}) => {
		test.skip(state.runSkipReason !== '', state.runSkipReason)
		await openAutomationsPage(page)

		const row = automationRow(page, RAN.name)
		await expect(row).toBeVisible({ timeout: 30_000 })
		await expect(
			row.getByTestId('last-run'),
			'the row shows its last run',
		).toContainText(/Last run/i)

		await row.getByTestId('runs-button').click()
		const dialog = page.locator('.automation-runs')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		const runRow = dialog
			.getByTestId('run-row')
			.filter({ hasText: state.record })
		await expect(runRow).toHaveCount(1, { timeout: 15_000 })
		await expect(runRow).toContainText('manual')
		await expect(runRow).toContainText('succeeded')
		await expect(
			runRow.getByRole('link', { name: state.record }),
			'the object cell links to the object',
		).toBeVisible()

		// The row toggles its detail; its object cell is a link that opens the
		// record (and stops the toggle), so click the first cell, not the middle.
		await runRow.locator('td').first().click()
		await expect(runRow).toHaveAttribute('aria-expanded', 'true')
		const detail = dialog.getByTestId('run-detail')
		await expect(
			detail.getByRole('columnheader', { name: 'Action', exact: true }),
		).toBeVisible()
		await expect(
			detail.getByRole('columnheader', { name: 'Outcome', exact: true }),
		).toBeVisible()
		await expect(detail.getByTestId('run-step')).toHaveCount(1)
		await expect(detail.locator('.automation-runs__duration')).toContainText(
			/Duration \d+ ms/,
		)

		// Filtering on failures: choosing "failed" in the dialog's outcome filter
		// leaves only failed runs, so the succeeded run disappears.
		await dialog.getByTestId('runs-outcome-filter').click()
		await page.getByRole('option', { name: /^failed$/i }).click()
		await expect(
			dialog.getByTestId('run-row').filter({ hasText: state.record }),
		).toHaveCount(0, { timeout: 15_000 })
		const shown = dialog.getByTestId('run-row')
		for (let i = 0; i < (await shown.count()); i++) {
			await expect(shown.nth(i)).toContainText(/failed/i)
		}
	})

	// @e2e automation-designer::an-automation-that-never-ran-says-so
	test('REQ-BQRL-003: an automation that never ran says so, with no empty table', async ({
		page,
	}) => {
		await openAutomationsPage(page)

		const row = automationRow(page, NEVER.name)
		await expect(row).toBeVisible({ timeout: 30_000 })
		await expect(row.getByTestId('last-run')).toHaveText(
			'No run in the last 90 days',
		)

		await row.getByTestId('runs-button').click()
		const dialog = page.locator('.automation-runs')
		await expect(dialog.getByTestId('runs-empty')).toHaveText(
			'No run in the last 90 days',
			{ timeout: 15_000 },
		)
		await expect(dialog.getByTestId('runs-table')).toHaveCount(0)
	})

	// @e2e automation-designer::a-notifications-runs-come-from-openregisters-record
	test("REQ-BQRL-004: a notification's runs come from OpenRegister's record", async ({
		page,
		request,
	}) => {
		// Enabling compiles the notification with its outcome key; the record
		// created after it fires the notification, which OpenRegister records.
		await expectOk(
			await request.post(`${BASE_URL}${AUTOMATIONS}/${state.notify}/enable`, {
				headers: HEADERS,
			}),
			'enable the notification',
		)
		const created = await request.post(`${BASE_URL}${state.records}`, {
			headers: HEADERS,
			data: { title: `pw-runs-notify-${RUN_ID}` },
		})
		await expectOk(
			created,
			`create a ${SCHEMA} record that fires the notification`,
		)
		const recordUuid = uuidOf(await created.json())
		createdRecords.push(recordUuid)

		await expect
			.poll(
				async () => {
					const resp = await request.get(
						`${BASE_URL}${AUTOMATIONS}/${state.notify}/runs`,
						{ headers: HEADERS },
					)
					const body = resp.ok() ? await resp.json() : {}
					return (body?.results ?? []).filter(
						(run: any) =>
							run?.source === 'openregister'
							&& run?.subject?.uuid === recordUuid,
					).length
				},
				{
					timeout: 30_000,
					message: 'OpenRegister records the notification it sent',
				},
			)
			.toBeGreaterThan(0)

		await openAutomationsPage(page)
		const row = automationRow(page, NOTIFY.name)
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByTestId('runs-button').click()

		const dialog = page.locator('.automation-runs')
		await expect(
			dialog.getByTestId('runs-entirely-in-openregister'),
		).toHaveCount(0)
		const run = dialog.getByTestId('run-row').filter({ hasText: recordUuid })
		await expect(run).toBeVisible({ timeout: 15_000 })
		// The middle of the row is its object link, which opens the record and
		// leaves this page; the first cell toggles the detail (as REQ-BQRL-003).
		await run.locator('td').first().click()
		await expect(run).toHaveAttribute('aria-expanded', 'true')
		await expect(dialog.getByTestId('run-step').first()).toContainText(
			'send-notification',
		)
	})

	// @e2e automation-designer::an-automation-with-no-record-anywhere-does-not-fake-a-log
	test('REQ-BQRL-004: a webhook-only automation on object creation says it runs entirely in OpenRegister, with no run row', async ({
		page,
	}) => {
		await openAutomationsPage(page)
		const row = automationRow(page, NOWHERE.name)
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByTestId('runs-button').click()

		const dialog = page.locator('.automation-runs')
		await expect(dialog.getByTestId('runs-entirely-in-openregister')).toHaveText(
			'This automation runs entirely in OpenRegister',
			{ timeout: 15_000 },
		)
		await expect(dialog.getByTestId('run-row')).toHaveCount(0)
		await expect(dialog.getByTestId('runs-table')).toHaveCount(0)
		await expect(dialog.getByTestId('runs-empty')).toHaveCount(0)
	})

	/**
	 * Run an automation by hand on the test record and wait for its finished run.
	 *
	 * @param request    The admin request context.
	 * @param automation The automation uuid.
	 * @return The runs answer, holding exactly one finished run on the record.
	 */
	async function runToTheEnd(
		request: APIRequestContext,
		automation: string,
	): Promise<Record<string, any>> {
		const run = await request.post(
			`${BASE_URL}${AUTOMATIONS}/${automation}/run`,
			{ headers: HEADERS, data: { object: state.record } },
		)
		test.skip(
			run.status() === 503,
			'OpenRegister cannot start a manual flow for an app user yet (503)',
		)
		expect(
			run.status(),
			`start the run: ${(await run.text()).slice(0, 300)}`,
		).toBe(202)

		let body: Record<string, any> = {}
		await expect
			.poll(
				async () => {
					const resp = await request.get(
						`${BASE_URL}${AUTOMATIONS}/${automation}/runs`,
						{ headers: HEADERS },
					)
					body = resp.ok() ? await resp.json() : {}
					return (body.results ?? []).filter(
						(r: any) =>
							r?.subject?.uuid === state.record
							&& r?.outcome !== 'waiting',
					).length
				},
				{
					timeout: 120_000,
					message:
						'one finished run record for this automation and record',
				},
			)
			.toBe(1)
		return body
	}

	// @e2e automation-designer::a-manual-run-with-a-failing-action-is-recorded-with-the-failure
	// @e2e automation-designer::a-failed-last-run-is-visible-on-the-list
	test('REQ-BQRL-001, REQ-BQRL-003: a run whose second action fails is recorded per step, and the list shows the failure', async ({
		page,
		request,
	}) => {
		const body = await runToTheEnd(request, state.fails)
		const runs = (body.results as any[]).filter(
			(r) => r?.subject?.uuid === state.record,
		)
		expect(
			runs,
			'one automation-run record for this automation and subject',
		).toHaveLength(1)
		expect(runs[0].outcome).toBe('failed')
		expect(runs[0].steps).toHaveLength(2)
		expect(runs[0].steps[0]).toMatchObject({ outcome: 'succeeded' })
		expect(runs[0].steps[1]).toMatchObject({
			outcome: 'failed',
			message: NO_MATCH,
		})

		await openAutomationsPage(page)
		const row = automationRow(page, FAILS.name)
		await expect(row).toBeVisible({ timeout: 30_000 })
		await expect(row.getByTestId('last-run')).toHaveText(
			`Last run failed: ${NO_MATCH}`,
		)

		await row.getByTestId('runs-button').click()
		const dialog = page.locator('.automation-runs')
		const run = dialog.getByTestId('run-row').filter({ hasText: state.record })
		await expect(run).toHaveCount(1, { timeout: 15_000 })
		await expect(run).toContainText('failed')
		await run.locator('td').first().click()
		const steps = dialog.getByTestId('run-step')
		await expect(steps).toHaveCount(2)
		await expect(steps.nth(0)).toContainText('succeeded')
		await expect(steps.nth(1)).toContainText(`failed: ${NO_MATCH}`)
	})

	// @e2e automation-designer::a-false-condition-is-a-skipped-run-with-its-reason
	test('REQ-BQRL-001: a run whose condition is false for the record is skipped, with the condition as its reason', async ({
		page,
		request,
	}) => {
		const body = await runToTheEnd(request, state.skips)
		const runs = (body.results as any[]).filter(
			(r) => r?.subject?.uuid === state.record,
		)
		expect(
			runs,
			'one automation-run record for this automation and subject',
		).toHaveLength(1)
		expect(runs[0].outcome).toBe('skipped')
		expect(runs[0].reason).toBe(`The condition was false: ${FALSE_CONDITION}.`)

		// The action did not run: the record does not carry its value.
		const record = await request.get(
			`${BASE_URL}${state.records}/${state.record}`,
			{ headers: HEADERS },
		)
		await expectOk(record, 'read the test record back')
		expect(
			(await record.json()).body,
			'the skipped action wrote nothing',
		).not.toBe('Written only when the condition holds')

		await openAutomationsPage(page)
		const row = automationRow(page, SKIPS.name)
		await expect(row).toBeVisible({ timeout: 30_000 })
		await expect(row.getByTestId('last-run')).toContainText(/skipped/i)

		await row.getByTestId('runs-button').click()
		const dialog = page.locator('.automation-runs')
		const run = dialog.getByTestId('run-row').filter({ hasText: state.record })
		await expect(run).toHaveCount(1, { timeout: 15_000 })
		await expect(run).toContainText('skipped')
		await run.locator('td').first().click()
		await expect(run).toHaveAttribute('aria-expanded', 'true')
		await expect(
			dialog.getByTestId('run-detail').locator('.automation-runs__reason'),
		).toHaveText(`The condition was false: ${FALSE_CONDITION}.`)
	})
})
