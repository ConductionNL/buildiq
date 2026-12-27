// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Playwright e2e for the authoring surface of registration forms.
 *
 * WHAT THIS ASSERTS THAT PHPUNIT CANNOT
 * -------------------------------------
 * RegistrationFormAuthoringServiceTest covers the refusals against an
 * in-memory store. What it cannot see is whether the route is reachable. The
 * buildiq SPA answers `/{path}` with its own shell at 200, so an unregistered
 * route comes back as `200 text/html` rather than as a 404: these assertions
 * read the CONTENT TYPE, not the status.
 *
 * @spec openspec/specs/registration-form-builder/spec.md
 * @e2e registration-form-builder/requirement-a-case-type-carries-several-forms-req-obrf-004/two-forms-cannot-share-a-name-on-one-type
 */
import { expect, test } from '@playwright/test'
import { anonymousContext } from './support/anonymous.ts'

const API = '/index.php/apps/buildiq/api/registration-forms'
const HEADERS = { 'OCS-APIRequest': 'true' }

test.describe('registration form authoring', () => {
	test('the authoring route exists rather than falling through to the SPA shell', async ({
		request,
	}) => {
		const response = await request.get(`${API}?register=dossiq&schema=Zaak`, {
			headers: HEADERS,
		})

		test.skip(response.status() === 404, 'buildiq is not installed here')

		if (response.status() === 200) {
			expect(
				response.headers()['content-type'] ?? '',
				'the registration-form route fell through to the SPA shell, so it is not registered',
			).not.toContain('text/html')
		}
	})

	test('the target-schema route the builder pickers read exists', async ({
		request,
	}) => {
		// The builder's property, preset and channel pickers are this route's
		// answer. Unregistered, it comes back as the SPA shell at 200 and the
		// pickers quietly fall back to free text, which looks like a schema that
		// declares nothing rather than like a broken route.
		const response = await request.get(
			`${API}/target?register=dossiq&schema=Zaak&channelProperty=intakeChannel`,
			{ headers: HEADERS },
		)

		test.skip(response.status() === 404, 'buildiq is not installed here')

		if (response.status() === 200) {
			expect(
				response.headers()['content-type'] ?? '',
				'the target-schema route fell through to the SPA shell, so it is not registered',
			).not.toContain('text/html')
		}
	})

	test('a caller with no account cannot read another app data model', async ({
		playwright,
	}) => {
		const anonymous = await anonymousContext(playwright)

		const response = await anonymous.get(
			`${API}/target?register=dossiq&schema=Zaak`,
			{ headers: HEADERS },
		)

		expect(
			response.status(),
			'an anonymous caller read the consuming schema property list',
		).not.toBe(200)

		await anonymous.dispose()
	})

	test('a caller with no account cannot author a form a citizen fills in', async ({
		playwright,
	}) => {
		// The least privileged principal that should be refused. A preset on a
		// form can carry a value the citizen never sees, so an anonymous write
		// must never reach the rules.
		const anonymous = await anonymousContext(playwright)

		const response = await anonymous.put(API, {
			headers: HEADERS,
			data: {
				id: 'rf-e2e',
				name: 'Aanvraag',
				audience: 'client',
				register: 'dossiq',
				schema: 'Zaak',
				status: 'published',
			},
		})

		expect(
			response.status(),
			'an anonymous caller was allowed to write a registration form',
		).not.toBe(200)

		await anonymous.dispose()
	})

	test('each form of a type keeps its own channel', async ({ request }) => {
		// forms-per-case-type 8.2: a channel per form (REQ-OBRF-009). Saved as
		// drafts, so the destination check reports findings without refusing.
		const typeValue = `e2e-channel-${Date.now()}`
		const base = {
			targetApp: 'dossiq',
			register: 'dossiq',
			schema: 'Zaak',
			typeProperty: 'caseType',
			typeValue,
			audience: 'client',
			status: 'draft',
		}
		const saved: string[] = []
		try {
			for (const [name, channel] of [
				['E2E balie', 'desk'],
				['E2E portaal', 'portal'],
			]) {
				const response = await request.put(API, {
					headers: HEADERS,
					data: { ...base, name, channel },
				})
				test.skip(response.status() === 404, 'buildiq is not installed here')
				expect(
					response.ok(),
					`could not save the draft "${name}"`,
				).toBeTruthy()
				const body = await response.json()
				const form = body.form ?? body
				saved.push(String(form.id ?? form.uuid ?? ''))
			}

			const listed = await request.get(`${API}?register=dossiq&schema=Zaak`, {
				headers: HEADERS,
			})
			expect(listed.ok()).toBeTruthy()
			const items = ((await listed.json()).items ?? []) as Array<
				Record<string, unknown>
			>
			const mine = items.filter((item) => item.typeValue === typeValue)

			expect(
				Object.fromEntries(mine.map((item) => [item.name, item.channel])),
			).toEqual({
				'E2E balie': 'desk',
				'E2E portaal': 'portal',
			})
		} finally {
			for (const id of saved.filter(Boolean)) {
				await request.delete(
					`/index.php/apps/openregister/api/objects/buildiq/registrationForm/${id}`,
					{ headers: HEADERS },
				)
			}
		}
	})
})
