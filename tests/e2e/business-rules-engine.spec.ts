/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The business rules page (/business-rules, RuleSetsPage.vue): the test
 * sandbox, the decision-table editor and Export, driven in the browser.
 *
 *   @spec openspec/specs/business-rules-engine/spec.md
 *
 * Every test works on a rule set of its own (created through the same REST
 * calls the editor makes, removed afterwards), so the seeded demo rule sets
 * are never touched and a rerun starts clean.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { readFileSync } from 'fs'

const PAGE = '/index.php/apps/buildiq/business-rules'
const OBJECTS = '/index.php/apps/openregister/api/objects/buildiq'
const RULES = '/index.php/apps/buildiq/api/rules'
test.describe.configure({ timeout: 90_000 })

const JSON_HEADERS = { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json' }

/** A unique rule set slug per test run. */
function slugFor(name: string): string {
	return `pw-bre-${name}-${Date.now().toString(36)}`
}

/**
 * Create a decision-table rule set (age >= 18 approves, anything else is
 * refused by a catch-all) with the given test cases.
 */
async function seedRuleSet(
	request: APIRequestContext,
	slug: string,
	testCases: Array<{ name: string; age: number; decision: string }>,
): Promise<string[]> {
	const ids: string[] = []
	const rs = await request.post(OBJECTS + '/rule-set', {
		headers: JSON_HEADERS,
		data: { slug, name: slug, ruleType: 'decision-table', version: '1.0.0' },
	})
	expect(rs.ok(), await rs.text()).toBeTruthy()
	ids.push(`rule-set/${(await rs.json()).id}`)
	const table = await request.put(`${RULES}/${slug}/decision-table`, {
		headers: JSON_HEADERS,
		data: {
			hitPolicy: 'first',
			inputColumns: [
				{ name: 'age', type: 'integer', expressionPath: 'applicant.age' },
			],
			rules: [
				{ conditions: { age: '>=18' }, values: { decision: 'approve' } },
				{ conditions: {}, values: { decision: 'deny' } },
			],
		},
	})
	expect(table.ok(), await table.text()).toBeTruthy()
	for (const tc of testCases) {
		const res = await request.post(OBJECTS + '/rule-test-case', {
			headers: JSON_HEADERS,
			data: {
				ruleSetId: slug,
				name: tc.name,
				inputPayload: { applicant: { age: tc.age } },
				expectedResult: { decision: tc.decision },
				lastTestResult: 'not-run',
			},
		})
		expect(res.ok(), await res.text()).toBeTruthy()
		ids.push(`rule-test-case/${(await res.json()).id}`)
	}
	return ids
}

/** Remove what a test created; a failure here must not hide the test's own verdict. */
async function cleanUp(request: APIRequestContext, ids: string[]): Promise<void> {
	for (const id of ids) {
		await request
			.delete(`${OBJECTS}/${id}`, { headers: JSON_HEADERS })
			.catch(() => undefined)
	}
}

/** The row of one rule set on the business rules page. */
async function ruleSetRow(page: Page, slug: string) {
	await page.goto(PAGE)
	const row = page.getByTestId('rule-set-row').filter({ hasText: slug })
	await expect(row).toBeVisible({ timeout: 30_000 })
	return row
}

test.describe('Business rules: test sandbox', () => {
	test('a passing test case reads as passed', async ({ page, request }) => {
		// @e2e business-rules-engine::testcase-passes
		const slug = slugFor('pass')
		const ids = await seedRuleSet(request, slug, [
			{ name: 'Adult is approved', age: 25, decision: 'approve' },
		])
		try {
			const row = await ruleSetRow(page, slug)
			await row.getByRole('button', { name: 'Test', exact: true }).click()
			const dialog = page.getByRole('dialog', { name: /Test sandbox/ })
			const caseRow = dialog
				.getByTestId('test-case-row')
				.filter({ hasText: 'Adult is approved' })
			await expect(caseRow).toContainText('Not run')
			await dialog.getByRole('button', { name: 'Run all tests' }).click()
			await expect(dialog.getByTestId('test-summary')).toContainText(
				'Passed: 1 / 1',
			)
			await expect(dialog.getByTestId('test-summary')).not.toContainText(
				'failed',
			)
			await expect(caseRow).toContainText('Passed')
		} finally {
			await cleanUp(request, ids)
		}
	})

	test('a failing test case reads as failed with what it expected and what came out', async ({
		page,
		request,
	}) => {
		// @e2e business-rules-engine::testcase-fails-and-diff-is-shown
		const slug = slugFor('fail')
		const ids = await seedRuleSet(request, slug, [
			{ name: 'Adult is approved', age: 25, decision: 'approve' },
			{ name: 'Minor is approved', age: 15, decision: 'approve' },
		])
		try {
			const row = await ruleSetRow(page, slug)
			await row.getByRole('button', { name: 'Test', exact: true }).click()
			const dialog = page.getByRole('dialog', { name: /Test sandbox/ })
			await dialog.getByRole('button', { name: 'Run all tests' }).click()
			const summary = dialog.getByTestId('test-summary')
			await expect(summary).toContainText('Passed: 1 / 2')
			await expect(summary).toContainText('(1 failed)')
			const minor = dialog
				.getByTestId('test-case-row')
				.filter({ hasText: 'Minor is approved' })
			const adult = dialog
				.getByTestId('test-case-row')
				.filter({ hasText: 'Adult is approved' })
			await expect(minor).toContainText('Failed')
			await expect(minor.getByTestId('test-case-diff')).toContainText(
				'Expected: {"decision":"approve"}',
			)
			await expect(minor.getByTestId('test-case-diff')).toContainText(
				'Actual: {"decision":"deny"}',
			)
			await expect(adult).toContainText('Passed')
			await expect(adult.getByTestId('test-case-diff')).toHaveCount(0)

			// The page's own Run tests badge agrees.
			await page.keyboard.press('Escape')
			await row.getByRole('button', { name: 'Run tests' }).click()
			await expect(row).toContainText('1/2')
		} finally {
			await cleanUp(request, ids)
		}
	})
})

test.describe('Business rules: decision-table editor', () => {
	test('a new rule set with three input columns is saved under a slug from its name', async ({
		page,
		request,
	}) => {
		// @e2e business-rules-engine::grid-editor-creates-a-decisiontable-with-three-input-columns
		const name = `PW loan ${Date.now().toString(36)}`
		const slug = name.toLowerCase().replace(/ /g, '-')
		const ids: string[] = []
		try {
			await page.goto(PAGE)
			await page.getByRole('button', { name: 'New rule set' }).click()
			const dialog = page.getByRole('dialog', {
				name: /Decision table editor/,
			})
			await dialog.getByRole('textbox', { name: 'Rule set name' }).fill(name)
			const columns = [
				['age', 'applicant.age'],
				['income', 'applicant.income'],
				['creditScore', 'applicant.creditScore'],
			]
			for (const [index, [column, path]] of columns.entries()) {
				await dialog
					.getByRole('button', { name: 'Add input column' })
					.click()
				await dialog
					.getByRole('textbox', { name: 'Name', exact: true })
					.nth(index)
					.fill(column)
				await dialog
					.getByRole('textbox', { name: 'Payload path' })
					.nth(index)
					.fill(path)
			}
			await dialog.getByRole('button', { name: 'Add rule' }).click()
			// The editor's preview has an input per column too, under the same
			// label, so a rule cell is looked up inside the rule rows.
			await dialog.getByTestId('decision-rule-row').getByLabel('age').fill('>=18')
			await dialog.getByTestId('decision-rule-row').getByLabel('income').fill('>=2000')
			await dialog.getByTestId('decision-rule-row').getByLabel('creditScore').fill('>=600')
			await dialog.getByRole('textbox', { name: 'Decision' }).fill('approve')
			// Three input columns and the decision column.
			await expect(dialog.locator('thead th')).toHaveText([
				'age',
				'income',
				'creditScore',
				'Decision',
				'Ask AI',
			])

			await dialog.getByRole('button', { name: 'Save' }).click()
			await expect(dialog).toHaveCount(0)
			const row = page.getByTestId('rule-set-row').filter({ hasText: name })
			await expect(row).toBeVisible()
			const listed = await request.get(`${OBJECTS}/rule-set?slug=${slug}`, {
				headers: JSON_HEADERS,
			})
			for (const rs of (await listed.json()).results ?? []) {
				ids.push(`rule-set/${rs.id}`)
			}
			expect(ids).toHaveLength(1)

			// Reopened, the stored table has the three columns and the rule.
			await row.getByRole('button', { name: 'Edit' }).click()
			const again = page.getByRole('dialog', { name: /Decision table editor/ })
			await expect(again.locator('thead th')).toHaveText([
				'age',
				'income',
				'creditScore',
				'Decision',
				'Ask AI',
			])
			await expect(again.getByTestId('decision-rule-row').getByLabel('creditScore')).toHaveValue('>=600')
			await expect(
				again.getByRole('textbox', { name: 'Decision' }),
			).toHaveValue('approve')
		} finally {
			await cleanUp(request, ids)
		}
	})

	test('a catch-all rule before another rule warns that the later rule is unreachable', async ({
		page,
		request,
	}) => {
		// @e2e business-rules-engine::unreachable-rule-detection
		const slug = slugFor('reach')
		const ids = await seedRuleSet(request, slug, [])
		try {
			const row = await ruleSetRow(page, slug)
			await row.getByRole('button', { name: 'Edit' }).click()
			const dialog = page.getByRole('dialog', {
				name: /Decision table editor/,
			})
			const warning =
				'A catch-all rule appears before other rules. Later rules are unreachable.'
			// The stored table ends on its catch-all: nothing is shadowed.
			await expect(dialog.getByTestId('decision-rule-row').getByLabel('age')).toHaveCount(2)
			await expect(dialog.getByText(warning)).toHaveCount(0)
			// A rule added after the catch-all can never be reached.
			await dialog.getByRole('button', { name: 'Add rule' }).click()
			await dialog.getByTestId('decision-rule-row').getByLabel('age').nth(2).fill('>=65')
			await expect(dialog.getByText(warning)).toBeVisible()
			const rules = dialog.getByTestId('decision-rule-row')
			await expect(rules.nth(2)).toHaveClass(
				/decision-table-editor__row--unreachable/,
			)
			await expect(
				rules.nth(2).getByTestId('decision-rule-unreachable'),
			).toHaveText('This rule is unreachable (shadowed by rule 2)')
			await expect(
				rules.nth(0).getByTestId('decision-rule-unreachable'),
			).toHaveCount(0)
			// Narrowing the catch-all clears the warning.
			await dialog.getByTestId('decision-rule-row').getByLabel('age').nth(1).fill('<18')
			await expect(dialog.getByText(warning)).toHaveCount(0)
			await expect(
				dialog.getByTestId('decision-rule-unreachable'),
			).toHaveCount(0)
		} finally {
			await cleanUp(request, ids)
		}
	})

	test('a lone = is marked red, named, and blocks Save until it is fixed', async ({
		page,
		request,
	}) => {
		// @e2e business-rules-engine::feel-expression-validation-on-cell-edit
		const slug = slugFor('feel')
		const ids = await seedRuleSet(request, slug, [])
		try {
			const row = await ruleSetRow(page, slug)
			await row.getByRole('button', { name: 'Edit' }).click()
			const dialog = page.getByRole('dialog', {
				name: /Decision table editor/,
			})
			const cell = dialog.getByTestId('decision-rule-row').getByLabel('age').first()
			await expect(cell).toHaveValue('>=18')
			await expect(cell).not.toHaveClass(
				/decision-table-editor__cell--invalid/,
			)
			await cell.fill('= 18')
			await expect(cell).toHaveClass(/decision-table-editor__cell--invalid/)
			await expect(dialog.getByTestId('decision-cell-error')).toContainText(
				'Syntax error: unknown operator "=", expected "=="',
			)
			// Save is refused: the dialog stays open and nothing is stored.
			await dialog.getByRole('button', { name: 'Save' }).click()
			await expect(dialog).toBeVisible()
			await expect(cell).toHaveValue('= 18')

			await cell.fill('== 18')
			await expect(cell).not.toHaveClass(
				/decision-table-editor__cell--invalid/,
			)
			await expect(dialog.getByTestId('decision-cell-error')).toHaveCount(0)
			await dialog.getByRole('button', { name: 'Save' }).click()
			await expect(dialog).toHaveCount(0)
			// The fixed condition is what is stored now.
			await row.getByRole('button', { name: 'Edit' }).click()
			await expect(
				page
					.getByRole('dialog', { name: /Decision table editor/ })
					.getByTestId('decision-rule-row')
					.getByLabel('age')
					.first(),
			).toHaveValue('== 18')
		} finally {
			await cleanUp(request, ids)
		}
	})
})

test.describe('Business rules: export', () => {
	test('Export downloads the rule set with its table and test cases, without logs', async ({
		page,
		request,
	}) => {
		// @e2e business-rules-engine::a-maker-exports-a-rule-set
		const slug = slugFor('export')
		const ids = await seedRuleSet(request, slug, [
			{ name: 'Adult is approved', age: 25, decision: 'approve' },
			{ name: 'Minor is refused', age: 15, decision: 'deny' },
		])
		try {
			// An evaluation writes an execution log; the file must still hold none.
			await request.post(`${RULES}/${slug}/evaluate`, {
				headers: JSON_HEADERS,
				data: { applicant: { age: 30 } },
			})
			const row = await ruleSetRow(page, slug)
			const [download] = await Promise.all([
				page.waitForEvent('download'),
				row.getByRole('button', { name: 'Export' }).click(),
			])
			expect(download.suggestedFilename()).toBe(`${slug}.json`)
			const file = JSON.parse(readFileSync(await download.path(), 'utf8'))
			expect(file.ruleSet.slug).toBe(slug)
			expect(file.decisionTables).toHaveLength(1)
			expect(file.decisionTables[0].rules).toHaveLength(2)
			expect(
				file.testCases.map((tc: { name: string }) => tc.name).sort(),
			).toEqual(['Adult is approved', 'Minor is refused'])
			expect(JSON.stringify(Object.keys(file))).not.toMatch(/log/i)
		} finally {
			await cleanUp(request, ids)
		}
	})
})
