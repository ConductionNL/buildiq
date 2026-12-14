// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Playwright e2e — a registration form's fee reaches the portal (forms-fee-on-submit T07).
 *
 * WHAT THIS ASSERTS
 * -----------------
 * The whole chain from buildiq's form to the resident's confirmation page:
 * buildiq stores a form with a fee of 25 EUR at sign-in level `substantial`,
 * serves it with that fee, and portaliq (intake-pay-on-submit T09) takes the
 * form's amount, currency and description over the case type's own fee,
 * while the case type keeps the pay action (decision 25 Nov 2026 13:50 CET).
 * The resident, signed in at `substantial`, sends the form and is offered
 * "Pay €25.00 now", not the case type's €38.50.
 *
 * The run seeds its own destination register and schema, a case type with a
 * `portalFee`, the form through buildiq's own form API, a binding on this
 * run's route and a site page with an `intakeForm` widget, and deletes them
 * afterwards. It needs buildiq, portaliq (with dev-login enabled, as its
 * `tests/e2e/ci-seed.sh` sets up) and OpenRegister on the instance.
 *
 * WHAT NEEDS MORE THAN THIS INSTANCE
 * ----------------------------------
 * The sent request, its fee line and "Pay now" need a portal session at
 * level `substantial`, which dev-login does not mint (it signs `low`):
 * BUILDIQ_E2E_SUBSTANTIAL_BEARER holds the bearer of such a session. Without
 * it those tests are skipped and say why.
 *
 * Paying itself ("returns as paid with integriq's `log` provider") runs only
 * with BUILDIQ_E2E_PAY_WALK=1: the form's requests become dossiq cases, the
 * case type's `payAction` is dossiq's `payFee`, shillinq has "Sandbox
 * payments" on, integriq's `log` provider hands out its own checkout, and the
 * instance is served over https (the portal follows only an https checkout
 * on one of its `paymentHosts`).
 *
 * Live 29 Nov 2026, after openregister#11435, the walk reaches the payment:
 * the binding publishes onto `dossiq/case`, the checkout settles and the
 * resident comes back to the form page with their reference (dossiq#7183,
 * shillinq#3421, portaliq#3008). Since portaliq#3030, dossiq#7308 and
 * shillinq#3431 the page asks the case type's `statusAction` (dossiq's
 * `feeStatus`) live and shows "Paid": all three tests passed live on
 * 29 Nov 2026. A fresh instance also needs: shillinq's
 * `paymentActionApps` granting dossiq `payment.request`, an enabled integriq
 * payment source with provider `log`, dossiq's background service account,
 * and the instance's TLS certificate trusted by Nextcloud itself.
 *
 * @spec openspec/specs/registration-form-builder/spec.md
 * @e2e registration-form-builder/requirement-a-registration-form-can-carry-a-fee-to-pay-on-submit-req-obrf-010/a-permit-with-a-fee
 */
import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { E2E_BASE_URL } from './support/baseUrl.ts'

const OR_OBJECTS = '/index.php/apps/openregister/api/objects'
const FORMS = '/index.php/apps/buildiq/api/registration-forms'
const PORTAL_API = '/index.php/apps/portaliq/portal/api'
const SITE_PATH = '/index.php/apps/portaliq/site'
const SITE_TOKEN_KEY = 'portaliq.session.token'
const PORTAL = process.env.BUILDIQ_E2E_PORTAL || 'open-tilburg'
const ADMIN = Buffer.from(process.env.BUILDIQ_E2E_ADMIN || 'admin:admin').toString(
	'base64',
)
const ADMIN_HEADERS = { Authorization: `Basic ${ADMIN}`, 'OCS-APIRequest': 'true' }

/** A portal session at level `substantial`, when the run has one. */
const SUBSTANTIAL_BEARER = process.env.BUILDIQ_E2E_SUBSTANTIAL_BEARER || ''
const NO_SUBSTANTIAL =
	'needs BUILDIQ_E2E_SUBSTANTIAL_BEARER: a form with a fee opens only at level substantial, and dev-login signs low'

/** The case type's own fee; the form's fee must win over its amount. */
const CASE_TYPE_FEE = {
	amount: '38.50',
	currency: 'EUR',
	description: 'Leges',
	payAction: 'create-payment',
}

/**
 * The paying walk needs more than buildiq and portaliq: dossiq (its `payFee`
 * action and the case the form files), shillinq with "Sandbox payments" on,
 * integriq with its `log` provider, and the instance served over https (the
 * portal follows only an https checkout on one of its `paymentHosts`).
 * BUILDIQ_E2E_PAY_WALK=1 says the run has all of that.
 */
const PAY_WALK = process.env.BUILDIQ_E2E_PAY_WALK === '1'
const NO_PAY_WALK =
	'needs BUILDIQ_E2E_PAY_WALK=1: dossiq, shillinq with Sandbox payments on, integriq, and the instance on https'

/** The case type's fee when dossiq takes the payment: its `payFee` endpoint action. */
const DOSSIQ_CASE_TYPE_FEE = {
	...CASE_TYPE_FEE,
	payAction: 'payFee',
	statusAction: 'feeStatus',
}

/** The form's fee, as the maker sets it in buildiq (REQ-OBRF-010). */
const FORM_FEE = {
	amount: 25,
	currency: 'EUR',
	description: 'Leges evenementenvergunning',
}

/** 25 EUR as the site writes it, in Dutch or English. */
const AMOUNT = '€\\s?25[,.]00'

/** What this run created, as `register/schema/id`, to delete afterwards. */
const created: string[] = []
const destination = `e2e-evenement-${Date.now()}`
const destinationIds: { schema?: number; register?: number } = {}

/**
 * Create one object through OpenRegister's object API, as the admin.
 *
 * @param request - The request fixture.
 * @param register - The register.
 * @param schema - The schema.
 * @param data - The object.
 * @return The id.
 */
async function seed(
	request: APIRequestContext,
	register: string,
	schema: string,
	data: Record<string, unknown>,
): Promise<string> {
	const res = await request.post(`${OR_OBJECTS}/${register}/${schema}`, {
		headers: ADMIN_HEADERS,
		data,
	})
	expect(
		res.ok(),
		`OpenRegister must store ${register}/${schema}: ${await res.text()}`,
	).toBeTruthy()
	const body = await res.json()
	const id = String(body.id ?? body['@self']?.id ?? '')
	expect(id).not.toBe('')
	created.push(`${register}/${schema}/${id}`)
	return id
}

/**
 * The destination register and schema, once per run.
 *
 * @param request - The request fixture.
 */
async function seedDestination(request: APIRequestContext): Promise<void> {
	if (destinationIds.register) {
		return
	}
	const schema = await request.post('/index.php/apps/openregister/api/schemas', {
		headers: ADMIN_HEADERS,
		data: {
			title: `E2E ${destination}`,
			slug: destination,
			properties: {
				caseType: { type: 'string' },
				naam: { type: 'string' },
				reference: { type: 'string', 'x-openregister': { reference: true } },
				subjectRef: { type: 'string' },
				paymentStatus: { type: 'string' },
			},
			authorization: { create: ['public'], read: ['admin'] },
		},
	})
	expect(
		schema.ok(),
		`the destination schema must be created: ${await schema.text()}`,
	).toBeTruthy()
	destinationIds.schema = (await schema.json()).id
	const register = await request.post(
		'/index.php/apps/openregister/api/registers',
		{
			headers: ADMIN_HEADERS,
			data: {
				title: `E2E ${destination}`,
				slug: destination,
				schemas: [destinationIds.schema],
			},
		},
	)
	expect(
		register.ok(),
		`the destination register must be created: ${await register.text()}`,
	).toBeTruthy()
	destinationIds.register = (await register.json()).id
}

/**
 * A case type with its own fee and pay action, a buildiq form with a fee of
 * 25 EUR at level `substantial`, a binding and a page that shows the form.
 *
 * @param request - The request fixture.
 * @return The binding's route and the page's route.
 */
async function seedFeeForm(
	request: APIRequestContext,
): Promise<{ route: string; pageRoute: string }> {
	const stamp = Date.now()
	const caseType = `evenement-${stamp}`
	const route = `aanvragen/evenement-${stamp}`
	const pageRoute = `/e2e/evenement-${stamp}`
	await seedDestination(request)

	const typeId = await seed(request, 'portaliq', 'portalCaseType', {
		title: `Evenementenvergunning ${stamp}`,
		portalFee: CASE_TYPE_FEE,
	})

	const name = `${caseType}-client`
	const saved = await request.put(FORMS, {
		headers: { ...ADMIN_HEADERS, 'Content-Type': 'application/json' },
		data: {
			targetApp: 'portaliq',
			typeProperty: 'caseType',
			// The portal finds the form by the case type object's id (PortalFormBindingResolver::formAnswersTheBinding).
			typeValue: typeId,
			caseType: typeId,
			audience: 'client',
			name,
			status: 'published',
			register: destination,
			schema: destination,
			isPublic: false,
			minTrust: 'substantial',
			fee: FORM_FEE,
			fields: [{ name: 'naam', order: 1, required: true }],
		},
	})
	expect(
		saved.ok(),
		`buildiq must store the form with its fee: ${await saved.text()}`,
	).toBeTruthy()
	const found = await request.get(`${OR_OBJECTS}/buildiq/registrationForm`, {
		headers: ADMIN_HEADERS,
		params: { name, _limit: '1' },
	})
	const rows = ((await found.json()).results ?? []) as Array<
		Record<string, unknown>
	>
	const formId = String(rows[0]?.id ?? '')
	expect(formId, `the stored form ${name} is listed`).not.toBe('')
	created.push(`buildiq/registrationForm/${formId}`)
	expect(rows[0]?.fee, 'the stored form keeps its fee').toMatchObject(FORM_FEE)

	await seed(request, 'portaliq', 'portalFormBinding', {
		portal: PORTAL,
		route,
		typeRegister: 'portaliq',
		typeSchema: 'portalCaseType',
		typeId,
		audience: 'client',
		formRegister: 'buildiq',
		formSchema: 'registrationForm',
		destination: {
			register: destination,
			schema: destination,
			subjectField: 'subjectRef',
			paymentField: 'paymentStatus',
		},
		intakeKind: 'hosted',
		status: 'published',
	})
	await seed(request, 'portaliq', 'page', {
		title: `Evenementenvergunning ${stamp}`,
		route: pageRoute,
		portal: PORTAL,
		status: 'published',
		locale: 'nl',
		summary: 'Testpagina met een formulier dat leges kost.',
		body: {
			type: 'grid',
			widgets: [
				{
					id: 'aanvraag',
					widgetKey: 'intakeForm',
					slot: 'body',
					gridX: 0,
					gridY: 0,
					gridWidth: 12,
					gridHeight: 6,
					props: { route },
				},
			],
		},
	})

	return { route, pageRoute }
}

/**
 * A form with a fee of 25 EUR whose requests become dossiq cases, on a case
 * type whose fee is paid through dossiq's `payFee`: the form's amount, the
 * case type's pay action. Every case needs a dossiq case type and a title,
 * which the binding sets as fixed values; the resident's subject lands on
 * `portalSubject`, the field dossiq's pay action finds the case by.
 *
 * @param request - The request fixture.
 * @return The page's route.
 */
async function seedPayingForm(
	request: APIRequestContext,
): Promise<{ pageRoute: string }> {
	const stamp = Date.now()
	const route = `aanvragen/evenement-betalen-${stamp}`
	const pageRoute = `/e2e/evenement-betalen-${stamp}`

	const dossiqTypes = await request.get(`${OR_OBJECTS}/dossiq/caseType`, {
		headers: ADMIN_HEADERS,
		params: { _limit: '1' },
	})
	expect(
		dossiqTypes.ok(),
		`dossiq's case types must be readable: ${await dossiqTypes.text()}`,
	).toBeTruthy()
	const dossiqType = String(
		((await dossiqTypes.json()).results ?? [])[0]?.id ?? '',
	)
	expect(dossiqType, 'dossiq has a case type for the filed case').not.toBe('')

	const typeId = await seed(request, 'portaliq', 'portalCaseType', {
		title: `Evenementenvergunning betalen ${stamp}`,
		portalFee: DOSSIQ_CASE_TYPE_FEE,
	})

	const name = `evenement-betalen-${stamp}-client`
	const saved = await request.put(FORMS, {
		headers: { ...ADMIN_HEADERS, 'Content-Type': 'application/json' },
		data: {
			targetApp: 'portaliq',
			typeProperty: 'caseType',
			typeValue: typeId,
			caseType: typeId,
			audience: 'client',
			name,
			status: 'published',
			register: 'dossiq',
			schema: 'case',
			isPublic: false,
			minTrust: 'substantial',
			fee: FORM_FEE,
			// A case needs a title and a dossiq case type: the resident gives
			// the title, the form presets the case type.
			fields: [{ name: 'title', order: 1, required: true, maxLength: 255 }],
			presets: [{ field: 'caseType', value: dossiqType }],
		},
	})
	expect(
		saved.ok(),
		`buildiq must store the form with its fee: ${await saved.text()}`,
	).toBeTruthy()
	const found = await request.get(`${OR_OBJECTS}/buildiq/registrationForm`, {
		headers: ADMIN_HEADERS,
		params: { name, _limit: '1' },
	})
	const formId = String(((await found.json()).results ?? [])[0]?.id ?? '')
	expect(formId, `the stored form ${name} is listed`).not.toBe('')
	created.push(`buildiq/registrationForm/${formId}`)

	await seed(request, 'portaliq', 'portalFormBinding', {
		portal: PORTAL,
		route,
		typeRegister: 'portaliq',
		typeSchema: 'portalCaseType',
		typeId,
		audience: 'client',
		formRegister: 'buildiq',
		formSchema: 'registrationForm',
		destination: {
			register: 'dossiq',
			schema: 'case',
			subjectField: 'portalSubject',
			paymentField: 'paymentState',
			fixed: { caseType: dossiqType },
		},
		intakeKind: 'hosted',
		status: 'published',
	})
	await seed(request, 'portaliq', 'page', {
		title: `Evenementenvergunning betalen ${stamp}`,
		route: pageRoute,
		portal: PORTAL,
		status: 'published',
		locale: 'nl',
		summary: 'Testpagina met een formulier dat leges kost en betaald wordt.',
		body: {
			type: 'grid',
			widgets: [
				{
					id: 'aanvraag',
					widgetKey: 'intakeForm',
					slot: 'body',
					gridX: 0,
					gridY: 0,
					gridWidth: 12,
					gridHeight: 6,
					props: { route },
				},
			],
		},
	})

	return { pageRoute }
}

/**
 * Let the portal follow a checkout on this instance's host: the sandbox
 * checkout is integriq's own page. Returns what puts the portal back.
 *
 * @param request - The request fixture.
 * @param host - The host name the checkout is on.
 * @return Restores the portal's `paymentHosts`.
 */
async function allowCheckoutHost(
	request: APIRequestContext,
	host: string,
): Promise<() => Promise<void>> {
	const portals = await request.get(`${OR_OBJECTS}/portaliq/portal`, {
		headers: ADMIN_HEADERS,
		params: { slug: PORTAL, _limit: '1' },
	})
	const portal = ((await portals.json()).results ?? [])[0] as
		Record<string, unknown> | undefined
	expect(portal?.id, `the portal ${PORTAL} exists`).toBeTruthy()
	const before = Array.isArray(portal?.paymentHosts)
		? (portal?.paymentHosts as string[])
		: []
	const set = async (hosts: string[]) => {
		const res = await request.patch(
			`${OR_OBJECTS}/portaliq/portal/${portal?.id}`,
			{ headers: ADMIN_HEADERS, data: { paymentHosts: hosts } },
		)
		expect(
			res.ok(),
			`the portal's paymentHosts must be writable: ${await res.text()}`,
		).toBeTruthy()
	}
	await set([...new Set([...before, host])])
	return () => set(before)
}

/**
 * Put the bearer where the site reads it before the app boots.
 *
 * @param page - The page, not yet navigated.
 * @param token - The bearer.
 */
async function signIn(page: Page, token: string): Promise<void> {
	await page.addInitScript(
		([key, value]) => {
			window.sessionStorage.setItem(key, value)
		},
		[SITE_TOKEN_KEY, token],
	)
}

/**
 * The site address of a page route on this run's portal.
 *
 * @param route - The page route.
 * @return The address.
 */
function siteAddress(route: string): string {
	return `${SITE_PATH}?portal=${encodeURIComponent(PORTAL)}&route=${encodeURIComponent(route)}`
}

test.describe("forms-fee-on-submit: the form's fee is what the resident pays", () => {
	test.afterAll(async ({ request }) => {
		for (const ref of created.splice(0).reverse()) {
			await request.delete(`${OR_OBJECTS}/${ref}`, { headers: ADMIN_HEADERS })
		}
		if (destinationIds.register) {
			await request.delete(
				`/index.php/apps/openregister/api/registers/${destinationIds.register}`,
				{ headers: ADMIN_HEADERS },
			)
		}
		if (destinationIds.schema) {
			await request.delete(
				`/index.php/apps/openregister/api/schemas/${destinationIds.schema}`,
				{ headers: ADMIN_HEADERS },
			)
		}
	})

	test("the portal renders the form with the form's fee, not the case type's", async ({
		request,
	}) => {
		test.skip(SUBSTANTIAL_BEARER === '', NO_SUBSTANTIAL)
		const { route } = await seedFeeForm(request)
		// The form asks for sign-in at substantial, so the portal renders it to such a session only.
		const form = await request.get(`${PORTAL_API}/intake/form`, {
			headers: { Authorization: `Bearer ${SUBSTANTIAL_BEARER}` },
			params: { route, portal: PORTAL },
		})
		expect(
			form.ok(),
			`the form route answers: ${await form.text()}`,
		).toBeTruthy()
		const render = await form.json()
		expect(Number(render.fee?.amount)).toBe(25)
		expect(render.fee?.currency).toBe('EUR')
		expect(render.fee?.description).toBe(FORM_FEE.description)
	})

	test('signed in at substantial, the resident sends the form and is offered Pay €25.00 now', async ({
		page,
		request,
	}) => {
		test.skip(SUBSTANTIAL_BEARER === '', NO_SUBSTANTIAL)
		const { pageRoute } = await seedFeeForm(request)

		await signIn(page, SUBSTANTIAL_BEARER)
		await page.goto(siteAddress(pageRoute))
		await page.waitForLoadState('domcontentloaded')
		// A plain text field carries its test id on the input itself.
		await page.getByTestId('intake-field-naam').fill('Buurtfeest Kerkstraat')
		await page.getByTestId('intake-form-submit').click()

		await expect(page.getByTestId('intake-form-done')).toBeVisible()
		await expect(page.getByTestId('intake-form-reference')).not.toBeEmpty()
		await expect(page.getByTestId('intake-form-fee')).toContainText(
			new RegExp(`(Deze aanvraag kost|This request costs) ${AMOUNT}`),
		)
		await expect(page.getByTestId('intake-form-pay')).toContainText(
			new RegExp(
				`(Betaal ${AMOUNT} nu|Nu ${AMOUNT} betalen|Pay ${AMOUNT} now)`,
			),
		)
	})

	test("paying with integriq's log provider brings the resident back to Paid", async ({
		page,
		request,
	}) => {
		test.skip(SUBSTANTIAL_BEARER === '', NO_SUBSTANTIAL)
		test.skip(!PAY_WALK, NO_PAY_WALK)
		test.setTimeout(120_000)
		const { pageRoute } = await seedPayingForm(request)
		const restoreHosts = await allowCheckoutHost(
			request,
			new URL(E2E_BASE_URL).hostname,
		)
		try {
			await signIn(page, SUBSTANTIAL_BEARER)
			await page.goto(siteAddress(pageRoute))
			await page.waitForLoadState('domcontentloaded')
			await page
				.getByTestId('intake-field-title')
				.fill('Buurtfeest Kerkstraat')
			await page.getByTestId('intake-form-submit').click()
			await expect(page.getByTestId('intake-form-done')).toBeVisible()
			const reference = (
				await page.getByTestId('intake-form-reference').innerText()
			).trim()
			expect(reference).not.toBe('')

			// "Pay €25.00 now": dossiq's payFee raises the fee in shillinq,
			// integriq's log provider hands out its sandbox checkout, and
			// opening that settles the payment and sends the resident back.
			await page.getByTestId('intake-form-pay').click()
			await page.waitForURL(/\/apps\/portaliq\/site.*reference=/, {
				timeout: 60_000,
			})
			await expect(page.getByTestId('intake-form-reference')).toHaveText(
				reference,
			)
			await expect(page.getByTestId('intake-form-payment')).toContainText(
				/Betaald|Paid/,
				{ timeout: 30_000 },
			)
			await expect(page.getByTestId('intake-form-pay')).toHaveCount(0)
		} finally {
			await restoreHosts()
		}
	})
})
