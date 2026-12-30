/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-main-bundle-after-first-paint/specs/frontend-foundation/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = resolve(__dirname, '../..')
const read = (file) => readFileSync(resolve(root, file), 'utf8')

const LAZY = [
	'AgentsPageView',
	'AutomationsPageView',
	'BuilderHostView',
	'JourneyDesignerView',
	'ManifestLayersDetail',
	'PageDesignerView',
	'RuleSetsPageView',
	'SchemaDesignerView',
	'TemplateUsePageView',
	'TemplateFormsPageView',
	'WalkthroughDesignerView',
	'ApplicationApiTab',
	'ApplicationDiffTab',
	'ApplicationIconTab',
	'ApplicationManifestTab',
	'ApplicationTestsTab',
	'ApplicationVersionsTab',
	'ExportJobsTab',
]

describe('the main bundle carries only what the first page draws', () => {
	const registry = read('src/registry.js')

	it.each(LAZY)('%s is an async component, not a top-level import', (name) => {
		expect(registry).not.toMatch(new RegExp(`^import ${name} from`, 'm'))
		expect(registry).toMatch(
			new RegExp(
				`^const ${name} = lazy\\(\\s*\\(\\) => import\\('[^']+\\.vue'\\),?\\s*\\)`,
				'm',
			),
		)
	})

	it('keeps the Dashboard view in the bundle', () => {
		expect(registry).toMatch(
			/^import DashboardIndex from '\.\/views\/DashboardIndex\.vue'/m,
		)
	})

	it.each([
		'src/components/VirtualAppsActions.vue',
		'src/views/DashboardIndex.vue',
	])('%s loads the create-app wizard when it opens', (file) => {
		const source = read(file)
		expect(source).not.toMatch(/^import CreateApplicationWizard from/m)
		expect(source).toMatch(
			/const CreateApplicationWizard = defineAsyncComponent\(\s*\(\) =>\s*import\('\.\.\/dialogs\/CreateApplicationWizard\.vue'\),?\s*\)/,
		)
		expect(source).toMatch(/<CreateApplicationWizard[\s\S]*?v-if="showWizard"/)
	})

	it('the icon catalogue never imports the ESM @mdi/js as a namespace', () => {
		const source = read('src/utils/iconCatalogues.js')
		expect(source).not.toMatch(/import \* as \w+ from '@mdi\/js'/)
		expect(source).toMatch(
			/import \* as mdiJs from '@mdi\/js\/commonjs\/mdi\.js'/,
		)
	})

	it('the main entry loads the app after the first paint', () => {
		expect(read('webpack.config.js')).toMatch(
			/import: path\.join\(__dirname, 'src', 'mainEntry\.js'\)/,
		)
		expect(read('src/mainEntry.js')).toMatch(
			/afterFirstPaint\(\(\) => import\([^)]*'\.\/main\.js'\)\)/,
		)
	})
})
