// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * E2E coverage for the GitHub section of the `application-detail-ui` spec
 * (`src/modals/GitHubSyncModal.vue`, opened from the detail page's Actions
 * menu by `ApplicationDetailActions.vue`).
 *
 * The browser drives the real modal on the real detail page. Only the four
 * GitHub endpoints are answered by the test (`page.route`): a real round-trip
 * needs a GitHub account and the credential broker, which a test instance does
 * not have. What is under test is what the UI does with each answer, which is
 * exactly what these scenarios describe:
 *
 *   status   GET  /apps/buildiq/api/applications/{slug}/github/status
 *   creds    GET  /apps/openregister/api/(v1/)credentials (filtered to provider github)
 *   push     POST /apps/buildiq/api/applications/{slug}/github/push
 *   pull     POST /apps/buildiq/api/applications/{slug}/github/pull
 *
 * Not here: `non-owner-sees-status-but-not-write-controls`. As `rbac-viewer`
 * the detail page's Actions menu did not offer the GitHub entry within three
 * minutes on the sandbox stack, so that scenario stays uncovered until it is
 * driven for real.
 */

import type { Page, Route } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissOverlays,
	ensureApp,
	suppressSetupWizard,
	suppressSupportDialog,
} from '../support/appFixture.ts'
import { E2E_BASE_URL as BASE } from '../support/baseUrl.ts'

const SLUG = 'pw-ghsync'
const NAME = 'PW GitHub Sync'

const OLD_SHA = '1111111aaaaaaa2222222bbbbbbb3333333ccccc'
const NEW_SHA = '9f8e7d6c5b4a39281706f5e4d3c2b1a098765432'

type Status = Record<string, unknown>

/**
 * A linked status payload, with overrides.
 *
 * @param extra Fields to override.
 * @return The status body.
 */
function linkedStatus(extra: Status = {}): Status {
	return {
		githubRepo: { owner: 'conduction-e2e', name: 'pw-ghsync' },
		githubDefaultBranch: 'main',
		lastPushedSha: OLD_SHA,
		lastPulledSha: null,
		publishAvailable: true,
		brokerCredentialAvailable: true,
		...extra,
	}
}

/**
 * Answer the GitHub endpoints of the fixture app.
 *
 * @param page   The page.
 * @param state  Mutable status the status endpoint returns (push updates it).
 * @param opts   Optional credentials list and pull answer.
 * @param opts.credentials The credentials the credentials API lists.
 * @param opts.pull        Status and body the pull endpoint answers.
 * @return Counters of the push and pull calls.
 */
async function mockGitHub(
	page: Page,
	state: { status: Status },
	opts: {
		credentials?: Array<Record<string, unknown>>
		pull?: { status: number; body: unknown }
	} = {},
): Promise<{ pushes: unknown[]; pulls: unknown[] }> {
	const calls = { pushes: [] as unknown[], pulls: [] as unknown[] }
	const json = (route: Route, status: number, body: unknown) =>
		route.fulfill({
			status,
			contentType: 'application/json',
			body: JSON.stringify(body),
		})

	await page.route(
		`**/apps/buildiq/api/applications/${SLUG}/github/status`,
		(route) => json(route, 200, state.status),
	)
	await page.route(
		/\/apps\/openregister\/api\/(v1\/)?credentials(\?.*)?$/,
		(route) =>
			json(route, 200, {
				results: opts.credentials ?? [
					{ id: 'cred-gh-1', name: 'PW GitHub token', provider: 'github' },
					{ id: 'cred-other', name: 'Not GitHub', provider: 'gitlab' },
				],
			}),
	)
	await page.route(
		`**/apps/buildiq/api/applications/${SLUG}/github/push`,
		(route) => {
			calls.pushes.push(route.request().postDataJSON())
			state.status = { ...state.status, lastPushedSha: NEW_SHA }
			return json(route, 200, {
				outcome: 'ok',
				commitSha: NEW_SHA,
				branch: 'main',
			})
		},
	)
	await page.route(
		`**/apps/buildiq/api/applications/${SLUG}/github/pull`,
		(route) => {
			calls.pulls.push(route.request().postDataJSON())
			const answer = opts.pull ?? { status: 200, body: { outcome: 'ok' } }
			return json(route, answer.status, answer.body)
		},
	)
	return calls
}

/**
 * The fixture Application's object id.
 *
 * @param page A logged-in page.
 * @return The id.
 */
async function appObjectId(page: Page): Promise<string> {
	const res = await page.request.get(
		`${BASE}/index.php/apps/openregister/api/objects/buildiq/built-app?slug=${SLUG}&_limit=1`,
	)
	expect(res.ok(), 'the Application lookup must succeed').toBeTruthy()
	const row = ((await res.json()).results || [])[0]
	expect(row, `the "${SLUG}" fixture Application must exist`).toBeTruthy()
	return String(row['@self']?.id || row.uuid || row.id)
}

/**
 * Open the detail page and the GitHub modal from its Actions menu.
 *
 * @param page     The page.
 * @param objectId The Application object id.
 * @return The modal locator.
 */
async function openGitHub(page: Page, objectId: string) {
	await page.goto(`${BASE}/apps/buildiq/applications/${objectId}`, {
		waitUntil: 'domcontentloaded',
	})
	await expect(page.locator('.ob-detail-header__pill').first()).toBeVisible({
		timeout: 30_000,
	})
	await dismissOverlays(page)
	await page.getByRole('button', { name: 'Actions', exact: true }).first().click()
	await page.getByRole('menuitem', { name: 'GitHub', exact: true }).click()
	const modal = page.locator('.github-sync')
	await expect(modal).toBeVisible({ timeout: 15_000 })
	await expect(modal.locator('.github-sync__loading')).toHaveCount(0, {
		timeout: 15_000,
	})
	return modal
}

/**
 * Pick a credential in the modal's credential select.
 *
 * @param page  The page.
 * @param label The credential's visible label.
 */
async function pickCredential(page: Page, label: string): Promise<void> {
	const combo = page.getByRole('combobox', { name: 'GitHub credential' })
	// The credential list loads after the status; reopen until it is in,
	// then take the highlighted option with the keyboard (a click races the
	// dropdown's re-render and lands on a detached node).
	await expect(async () => {
		await combo.click()
		await combo.fill(label)
		await expect(
			page.locator('.vs__dropdown-option', { hasText: label }),
		).toBeVisible({ timeout: 2_000 })
		await combo.press('Enter')
		await expect(page.locator('.github-sync__credential')).toContainText(label, {
			timeout: 2_000,
		})
	}).toPass({ timeout: 30_000 })
	await expect(page.locator('.github-sync__credential')).toContainText(label)
}

test.describe('application-detail-ui — GitHub section of the detail cockpit', () => {
	test.use({ viewport: { width: 1600, height: 1200 } })
	test.describe.configure({ timeout: 120_000 })

	let objectId = ''

	test.beforeEach(async ({ page }) => {
		await suppressSupportDialog(page)
		await suppressSetupWizard(page)
		await ensureApp(page, SLUG, NAME)
		objectId = await appObjectId(page)
	})

	// @e2e application-detail-ui::owner-sees-the-github-section-with-actions
	test('an owner sees the credential picker, link-repo, Publish, Pull and the status readout', async ({
		page,
	}) => {
		const state = { status: linkedStatus() }
		await mockGitHub(page, state)
		const modal = await openGitHub(page, objectId)

		// Status readout.
		await expect(
			modal.locator('.github-sync__row', { hasText: 'Linked repository' }),
		).toContainText('conduction-e2e/pw-ghsync')
		await expect(
			modal.locator('.github-sync__row', { hasText: 'Last published commit' }),
		).toContainText(OLD_SHA.slice(0, 8))
		// Credential picker, listing only the github credential.
		await expect(modal.locator('.github-sync__credential')).toContainText(
			'GitHub credential',
		)
		await page.getByRole('combobox', { name: 'GitHub credential' }).click()
		await expect(
			page.locator('.vs__dropdown-option', { hasText: 'PW GitHub token' }),
		).toBeVisible()
		await expect(
			page.locator('.vs__dropdown-option', { hasText: 'Not GitHub' }),
		).toHaveCount(0)
		await page.keyboard.press('Escape')
		// Write controls.
		const actions = modal.locator('.github-sync__actions')
		await expect(
			actions.getByRole('button', { name: 'Re-link repository' }),
		).toBeVisible()
		await expect(
			actions.getByRole('button', { name: 'Publish', exact: true }),
		).toBeVisible()
		await expect(
			actions.getByRole('button', { name: 'Pull', exact: true }),
		).toBeEnabled()
	})

	// @e2e application-detail-ui::publish-disabled-with-a-hint-when-unavailable
	test('Publish is disabled with a hint when the status reports publishAvailable false', async ({
		page,
	}) => {
		const state = {
			status: linkedStatus({
				publishAvailable: false,
				brokerCredentialAvailable: false,
			}),
		}
		await mockGitHub(page, state)
		const modal = await openGitHub(page, objectId)
		await pickCredential(page, 'PW GitHub token')

		await expect(
			modal
				.locator('.github-sync__actions')
				.getByRole('button', { name: 'Publish', exact: true }),
		).toBeDisabled()
		await expect(modal).toContainText(
			'Publishing is unavailable: the credential broker or its GitHub write rules are not enabled on this instance.',
		)
		// Pull of the linked repo stays available.
		await expect(
			modal
				.locator('.github-sync__actions')
				.getByRole('button', { name: 'Pull', exact: true }),
		).toBeEnabled()
	})

	// @e2e application-detail-ui::publish-enabled-when-a-credential-and-rules-are-present
	test('Publish is enabled when publish and the broker credential are available and a credential is chosen', async ({
		page,
	}) => {
		const state = { status: linkedStatus() }
		await mockGitHub(page, state)
		const modal = await openGitHub(page, objectId)
		const publish = modal
			.locator('.github-sync__actions')
			.getByRole('button', { name: 'Publish', exact: true })

		await expect(modal).not.toContainText('Publishing is unavailable')
		await pickCredential(page, 'PW GitHub token')
		await expect(publish).toBeEnabled()
	})

	// @e2e application-detail-ui::publish-reflects-the-resulting-commit-sha
	test('a successful Publish shows the new commit sha in the status readout', async ({
		page,
	}) => {
		const state = { status: linkedStatus() }
		const calls = await mockGitHub(page, state)
		const modal = await openGitHub(page, objectId)
		await pickCredential(page, 'PW GitHub token')
		await modal
			.locator('.github-sync__actions')
			.getByRole('button', { name: 'Publish', exact: true })
			.click()

		const confirm = page.getByTestId('publish-confirm-submit')
		await expect(confirm).toBeEnabled({ timeout: 10_000 })
		await confirm.click()

		await expect(
			modal.locator('.github-sync__row', { hasText: 'Last published commit' }),
		).toContainText(NEW_SHA.slice(0, 8), { timeout: 15_000 })
		expect(calls.pushes, 'exactly one push request').toHaveLength(1)
		expect((calls.pushes[0] as Record<string, unknown>).credentialId).toBe(
			'cred-gh-1',
		)
	})

	// @e2e application-detail-ui::pull-surfaces-the-new-draft-version
	test('a successful Pull surfaces the new draft version and leaves production unchanged', async ({
		page,
	}) => {
		const state = { status: linkedStatus() }
		const calls = await mockGitHub(page, state, {
			pull: {
				status: 200,
				body: {
					outcome: 'ok',
					versionUuid: 'v-pulled-1',
					versionSlug: 'pulled-draft-1',
					sourceRef: 'main',
				},
			},
		})
		const modal = await openGitHub(page, objectId)
		await modal
			.locator('.github-sync__actions')
			.getByRole('button', { name: 'Pull', exact: true })
			.click()

		const note = modal
			.locator('.notecard--success, [class*="success"]')
			.filter({ hasText: 'Pulled a new draft version' })
		await expect(note).toContainText('"pulled-draft-1" from main', {
			timeout: 15_000,
		})
		await expect(note).toContainText('Your production version is unchanged.')
		expect(calls.pulls, 'exactly one pull request').toHaveLength(1)
		expect((calls.pulls[0] as Record<string, unknown>).ref).toBe('main')
	})

	// @e2e application-detail-ui::pull-parse-failure-is-surfaced-as-an-actionable-error
	test('a strict-parse failure on Pull names the offending file and creates no draft', async ({
		page,
	}) => {
		const state = { status: linkedStatus() }
		await mockGitHub(page, state, {
			pull: {
				status: 422,
				body: {
					error: 'Unknown key pagez in the manifest',
					file: 'buildiq/manifest.json',
				},
			},
		})
		const modal = await openGitHub(page, objectId)
		await modal
			.locator('.github-sync__actions')
			.getByRole('button', { name: 'Pull', exact: true })
			.click()

		await expect(modal).toContainText(
			'Unknown key pagez in the manifest (in buildiq/manifest.json)',
			{ timeout: 15_000 },
		)
		await expect(modal).not.toContainText('Pulled a new draft version')
	})
})
