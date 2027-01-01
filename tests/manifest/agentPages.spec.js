/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Agents list and the agent detail page are manifest config over the agent
 * schema and registered widgets, not a custom page.
 *
 * @spec openspec/changes/declarative-pages-g13-agents-index/specs/agent-workspace/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const read = (path) => readFileSync(resolve(__dirname, '../../', path), 'utf-8')
const fragment = JSON.parse(read('src/manifest.d/70-agent-workspace.json'))
const page = (id) => fragment.pages.find((p) => p.id === id)
const registry = read('src/registry.js')

describe('the Agents pages', () => {
	it('declares the list as an index page over the agent schema, not a custom page', () => {
		const agents = page('Agents')
		expect(agents.route).toBe('/agents')
		expect(agents.type).toBe('index')
		expect(agents.component).toBeUndefined()
		expect(agents.config).toMatchObject({ register: 'buildiq', schema: 'buildAgent' })
		expect(agents.config.createQueryFields).toContain('applicationSlug')
	})

	it('keeps create and edit on the agent dialog through the form-dialog slot', () => {
		expect(page('Agents').slots['form-dialog']).toBe('AgentFormDialogSlot')
		expect(registry).toContain('AgentFormDialogSlot: modal(AgentFormDialogSlot')
	})

	it('declares a detail page whose body holds the chat and the run history once each', () => {
		const detail = page('AgentDetail')
		expect(detail.type).toBe('detail')
		expect(detail.route).toBe('/agents/:objectId')
		expect(detail.widgets).toBeUndefined()
		expect(detail.config.widgets.map((w) => w.id).sort()).toEqual(['agent-chat', 'agent-runs'])
		expect(detail.slots).toEqual({
			'widget-agent-chat': 'AgentChatWidget',
			'widget-agent-runs': 'AgentRunsWidget',
		})
		for (const key of Object.values(detail.slots)) {
			expect(registry).toContain(`${key}: widget(${key})`)
		}
		for (const item of detail.config.layout) {
			expect(item.gridX + item.gridWidth).toBeLessThanOrEqual(12)
		}
		expect(detail.config.layout.map((l) => l.widgetId).sort()).toEqual(['agent-chat', 'agent-runs'])
	})

	it('has no menu entry and no routed AgentsPageView', () => {
		expect(fragment.menu).toEqual([])
		expect(registry).not.toContain('AgentsPageView')
	})

	it('is reached from the app detail page with the applicationSlug filter', () => {
		const actions = read('src/components/ApplicationDetailActions.vue')
		expect(actions).toContain("name: 'Agents', query: { applicationSlug: slug }")
	})
})
