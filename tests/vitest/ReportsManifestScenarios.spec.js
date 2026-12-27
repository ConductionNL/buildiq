// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.
//
// buildiq-reports: the Reports pages are declarative manifest pages over
// buildiq's own register (ADR-022), so OpenRegister's aggregation does the
// counting. These tests pin buildiq's half of each scenario: what the page
// asks OpenRegister for, and that every filter value is a status the schema
// can actually hold (a value outside the enum counts nothing, silently).

import { describe, expect, it } from 'vitest'
import register from '../../lib/Settings/openbuild_register.json'
import manifest from '../../src/manifest.json'

const page = (id) => manifest.pages.find((p) => p.id === id)
function widget(pageId, widgetId) {
	return page(pageId).config.widgets.find((w) => w.id === widgetId)
}
function statusEnum(slug) {
	return Object.values(register.components.schemas).find((s) => s.slug === slug)
		.properties.status.enum
}

describe('buildiq-reports', () => {
	it('The Reports page offers both reports: the menu opens Reports, its cards are Applications and Versions and exports, and Applications opens /reports/applications', () => {
		const entry = manifest.menu.find((e) => e.label === 'Reports')
		expect(entry.section).toBe('settings')
		expect(page(entry.route).route).toBe('/reports')

		const { cards, categories } = page('Reports').config
		expect(cards.map((c) => [c.label, categories[c.category]])).toEqual([
			['Applications', 'Apps'],
			['Versions and exports', 'Versions and delivery'],
		])
		const applications = cards.find((c) => c.label === 'Applications')
		expect(page(applications.route).route).toBe('/reports/applications')
		expect(page(cards[1].route).route).toBe('/reports/delivery')
	})

	it('Counts follow the app statuses: Published, Draft and Archived each count built-app by its own status', () => {
		const counts = ['apps-published', 'apps-draft', 'apps-archived'].map(
			(id) => {
				const { label, source } = widget('ApplicationsReport', id).content
				return [label, source.schema, source.metric, source.filter]
			},
		)
		expect(counts).toEqual([
			['Published', 'built-app', 'count', { status: 'published' }],
			['Draft', 'built-app', 'count', { status: 'draft' }],
			['Archived', 'built-app', 'count', { status: 'archived' }],
		])
		for (const [, , , filter] of counts) {
			expect(statusEnum('built-app')).toContain(filter.status)
		}
	})

	it('An empty instance says so: both app donuts and the Most recent table show "No apps yet"', () => {
		expect(
			widget('ApplicationsReport', 'apps-by-status').content.emptyLabel,
		).toBe('No apps yet')
		expect(widget('ApplicationsReport', 'apps-by-type').content.emptyLabel).toBe(
			'No apps yet',
		)
		expect(widget('ApplicationsReport', 'apps-recent').content.emptyText).toBe(
			'No apps yet',
		)
	})

	it('A failed export is counted: succeeded and failed count export-job by status, and Most recent exports lists every job with its Status', () => {
		const succeeded = widget('DeliveryReport', 'exports-succeeded').content
		const failed = widget('DeliveryReport', 'exports-failed').content
		expect([
			succeeded.label,
			succeeded.source.schema,
			succeeded.source.metric,
			succeeded.source.filter,
		]).toEqual([
			'Exports succeeded',
			'export-job',
			'count',
			{ status: 'succeeded' },
		])
		expect([
			failed.label,
			failed.source.schema,
			failed.source.metric,
			failed.source.filter,
		]).toEqual(['Exports failed', 'export-job', 'count', { status: 'failed' }])
		expect(statusEnum('export-job')).toEqual(
			expect.arrayContaining(['succeeded', 'failed']),
		)

		const recent = widget('DeliveryReport', 'exports-recent')
		expect(recent.title).toBe('Most recent exports')
		expect(recent.content.schema).toBe('export-job')
		expect(recent.content.filter).toEqual({})
		expect(recent.content.limit).toBe(8)
		expect(recent.content.sort).toEqual({ field: 'created', dir: 'desc' })
		expect(recent.content.columns.map((c) => c.label)).toEqual([
			'When',
			'Target',
			'Status',
		])
	})
})
