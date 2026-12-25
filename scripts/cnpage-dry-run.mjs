#!/usr/bin/env node
/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Dry run: would buildiq's dashboard pages read cleanly as the shared page
 * JSON (`cnPage` v1), and write back unchanged? Writes nothing.
 *
 *   node scripts/cnpage-dry-run.mjs                 # src/manifest.json, the templates, the wizard default
 *   node scripts/cnpage-dry-run.mjs app-export.json # a virtual app's manifest or an export
 *
 * Exits 1 when a dashboard has a problem or does not round-trip.
 */

import { readdirSync, readFileSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'
import { dryRunDashboards, findDashboardPages } from './lib/cnPageDryRun.mjs'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const templates = join(root, 'lib', 'Settings', 'templates')
const files =
	process.argv.length > 2
		? process.argv.slice(2)
		: [
				join(root, 'src', 'manifest.json'),
				join(root, 'lib', 'Resources', 'wizard', 'default-manifest.json'),
				...readdirSync(templates)
					.filter((name) => name.endsWith('.json'))
					.sort()
					.map((name) => join(templates, name)),
			]

let failed = false
let seen = 0
for (const file of files) {
	const dashboards = findDashboardPages(JSON.parse(readFileSync(file, 'utf8')))
	if (dashboards.length === 0) {
		continue
	}
	seen += dashboards.length
	const report = dryRunDashboards(dashboards)
	const bad = report.problems.length > 0 || report.lossy.length > 0
	failed = failed || bad
	console.log(
		`${bad ? 'FAIL' : 'ok  '} ${relative(process.cwd(), file)}: ${report.ok}/${report.dashboards} dashboards, ${report.widgets} widgets`,
	)
	for (const entry of report.problems) {
		console.log(`     ${entry.id}: ${entry.problems.join('; ')}`)
	}
	for (const id of report.lossy) {
		console.log(`     ${id}: does not write back unchanged`)
	}
}
if (seen === 0) {
	console.log('no dashboard pages found')
}
process.exit(failed ? 1 : 0)
