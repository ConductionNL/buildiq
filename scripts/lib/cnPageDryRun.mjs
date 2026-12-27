/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Do buildiq's pages read cleanly as the shared page JSON (`cnPage` v1) and
 * write back unchanged? A dashboard page (`type: dashboard`, `config.widgets`
 * + `config.layout`) is read as the kit's `manifest-dashboard` format, a page
 * body of widget entries (`config.widgets` alone) as `manifest-v2`.
 * Nothing is written (hydra change shared-page-editor-kit, task 5.3).
 */

import {
	fromCnPage,
	migrateCnPages,
	toCnPage,
} from '@conduction/nextcloud-vue/dist/esm/utils/cnPage.js'

/**
 * @param {unknown} value Plain JSON.
 * @return {unknown} The same value with object keys sorted, to compare.
 */
function sorted(value) {
	if (Array.isArray(value)) {
		return value.map(sorted)
	}
	if (value && typeof value === 'object') {
		return Object.fromEntries(
			Object.keys(value)
				.sort()
				.map((key) => [key, sorted(value[key])]),
		)
	}
	return value
}

/**
 * Every dashboard page in a manifest-shaped document, wherever it nests.
 *
 * @param {unknown} document A manifest, a template or an app export.
 * @return {Array<{id: string, widgets: Array<object>, layout: Array<object>}>} The dashboard configs.
 */
export function findDashboardPages(document) {
	const found = []
	const walk = (node) => {
		if (Array.isArray(node)) {
			node.forEach(walk)
			return
		}
		if (!node || typeof node !== 'object') {
			return
		}
		if (
			node.type === 'dashboard'
			&& node.config
			&& typeof node.config === 'object'
		) {
			found.push({
				id: String(node.id ?? found.length),
				widgets: Array.isArray(node.config.widgets)
					? node.config.widgets
					: [],
				layout: Array.isArray(node.config.layout) ? node.config.layout : [],
			})
		}
		Object.values(node).forEach(walk)
	}
	walk(document)
	return found
}

/**
 * Dry-run the kit's migration over dashboard configs and check each writes back unchanged.
 *
 * @param {Array<{id: string, widgets: Array<object>, layout: Array<object>}>} dashboards The configs.
 * @return {{dashboards: number, ok: number, widgets: number, problems: Array<{id: string, problems: string[]}>, lossy: string[]}} The report.
 */
export function dryRunDashboards(dashboards) {
	const report = migrateCnPages(dashboards, 'manifest-dashboard')
	const lossy = dashboards
		.filter((config) => {
			const back = fromCnPage(
				toCnPage(config, 'manifest-dashboard'),
				'manifest-dashboard',
			)
			return (
				JSON.stringify(sorted(back))
				!== JSON.stringify(
					sorted({ widgets: config.widgets, layout: config.layout }),
				)
			)
		})
		.map((config) => config.id)
	return {
		dashboards: dashboards.length,
		ok: report.pages.filter((page) => page.ok).length,
		widgets: report.pages.reduce((sum, page) => sum + page.widgets, 0),
		problems: report.pages
			.filter((page) => !page.ok)
			.map((page) => ({ id: page.id, problems: page.problems })),
		lossy,
	}
}
