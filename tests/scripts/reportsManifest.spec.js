// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Vitest spec: the two buildiq reports are declared in the manifest the way
 * the buildiq-reports spec reads them. The pages are declarative
 * (`type: reports` and `type: dashboard`, rendered by nextcloud-vue), so the
 * contract buildiq owns is the manifest: the navigation entry, the two cards
 * and their routes, which status each count filters on, and what an empty
 * instance shows.
 *
 * @spec openspec/specs/buildiq-reports/spec.md#the-reports-page-offers-both-reports
 * @spec openspec/specs/buildiq-reports/spec.md#counts-follow-the-app-statuses
 * @spec openspec/specs/buildiq-reports/spec.md#an-empty-instance-says-so
 * @spec openspec/specs/buildiq-reports/spec.md#a-failed-export-is-counted
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
)

/**
 * The page with this id.
 *
 * @param {string} id The page id.
 * @return {object} The page.
 */
function page(id) {
	const found = manifest.pages.find((p) => p.id === id)
	expect(found, `page ${id}`).toBeDefined()
	return found
}

/**
 * The widget with this id on a page.
 *
 * @param {string} pageId The page id.
 * @param {string} widgetId The widget id.
 * @return {object} The widget.
 */
function widget(pageId, widgetId) {
	const found = page(pageId).config.widgets.find((w) => w.id === widgetId)
	expect(found, `${pageId}/${widgetId}`).toBeDefined()
	return found
}

describe('buildiq reports in the manifest', () => {
	it('the Reports navigation entry opens a page with the Applications and Versions and exports cards', () => {
		const menu = manifest.menu.find((m) => m.id === 'ReportsMenu')
		expect(menu.label).toBe('Reports')
		expect(menu.route).toBe('Reports')

		const reports = page('Reports')
		expect(reports.type).toBe('reports')
		expect(reports.route).toBe('/reports')
		expect(reports.config.cards.map((c) => c.label)).toEqual([
			'Applications',
			'Versions and exports',
		])

		const applications = reports.config.cards.find(
			(c) => c.label === 'Applications',
		)
		expect(page(applications.route).route).toBe('/reports/applications')
	})

	it('counts published, draft and archived apps by their status', () => {
		const counts = Object.fromEntries(
			['apps-published', 'apps-draft', 'apps-archived'].map((id) => {
				const w = widget('ApplicationsReport', id)
				expect(w.content.source.schema).toBe('built-app')
				expect(w.content.source.metric).toBe('count')
				return [w.content.label, w.content.source.filter]
			}),
		)
		expect(counts).toEqual({
			Published: { status: 'published' },
			Draft: { status: 'draft' },
			Archived: { status: 'archived' },
		})
	})

	it('says "No apps yet" in both donuts and the table on an empty instance', () => {
		for (const id of ['apps-by-status', 'apps-by-type']) {
			const w = widget('ApplicationsReport', id)
			expect(w.content.chartKind).toBe('donut')
			expect(w.content.emptyLabel).toBe('No apps yet')
		}
		const table = widget('ApplicationsReport', 'apps-recent')
		expect(table.type).toBe('object-table')
		expect(table.content.emptyText).toBe('No apps yet')
	})

	it('counts succeeded and failed exports apart and lists the newest exports with their status', () => {
		const succeeded = widget('DeliveryReport', 'exports-succeeded').content
		const failed = widget('DeliveryReport', 'exports-failed').content
		expect([succeeded.label, succeeded.source]).toEqual([
			'Exports succeeded',
			{
				register: 'buildiq',
				schema: 'export-job',
				metric: 'count',
				filter: { status: 'succeeded' },
			},
		])
		expect([failed.label, failed.source]).toEqual([
			'Exports failed',
			{
				register: 'buildiq',
				schema: 'export-job',
				metric: 'count',
				filter: { status: 'failed' },
			},
		])

		const recent = widget('DeliveryReport', 'exports-recent')
		expect(recent.title).toBe('Most recent exports')
		expect(recent.content.schema).toBe('export-job')
		expect(recent.content.filter).toEqual({})
		expect(recent.content.sort).toEqual({ field: 'created', dir: 'desc' })
		expect(recent.content.columns.map((c) => c.key)).toContain('status')
	})
})
