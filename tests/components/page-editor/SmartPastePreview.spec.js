/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest spec for SmartPastePreview: the "Paste to fill" control the designer
 * preview shows on a signed-in form page that has smart paste switched on.
 * No model is called; the proposals are a fixed sample answer.
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { nextTick, reactive } from 'vue'
import SmartPastePreview, {
	sampleValue,
	smartPastePage,
} from '../../../src/components/page-editor/SmartPastePreview.vue'

const t = (_app, text) => text

function formPage(config = {}, id = 'apply') {
	return {
		id,
		type: 'form',
		config: {
			mode: 'authenticated',
			fields: [
				{ key: 'name', label: 'Name', type: 'string' },
				{ key: 'age', type: 'number' },
				{
					key: 'kind',
					label: 'Kind',
					type: 'select',
					options: ['Permit', 'Fee'],
				},
				{ key: 'secret', label: 'Secret', type: 'string' },
				{ key: 'scan', label: 'Scan', type: 'file' },
			],
			smartPaste: { enabled: true, fields: ['name', 'age', 'kind', 'scan'] },
			...config,
		},
	}
}

function mountPreview(pages, routeName = 'apply') {
	return mount(SmartPastePreview, {
		props: { manifest: { pages } },
		global: { mocks: { $route: { name: routeName } } },
	})
}

describe('sampleValue', () => {
	it('proposes a fixed sample per field type', () => {
		expect(sampleValue({ type: 'number' }, t)).toBe('42')
		expect(sampleValue({ type: 'boolean' }, t)).toBe('Yes')
		expect(sampleValue({ type: 'date' }, t)).toBe('2026-01-15')
		expect(sampleValue({ type: 'textarea' }, t)).toBe(
			'Sample text from the pasted message',
		)
		expect(sampleValue({ type: 'string' }, t)).toBe('Sample value')
		expect(sampleValue({ type: 'whatever' }, t)).toBe('Sample value')
	})

	it('proposes the first option of a select, by label, then value, then as given', () => {
		expect(
			sampleValue(
				{ type: 'select', options: [{ label: 'A', value: 'a' }] },
				t,
			),
		).toBe('A')
		expect(sampleValue({ type: 'select', options: [{ value: 'b' }] }, t)).toBe(
			'b',
		)
		expect(sampleValue({ type: 'select', options: ['Permit'] }, t)).toBe(
			'Permit',
		)
		expect(sampleValue({ type: 'select', options: [] }, t)).toBe('Sample value')
		expect(sampleValue({ type: 'select' }, t)).toBe('Sample value')
	})
})

describe('smartPastePage', () => {
	it('finds the signed-in form page with smart paste enabled', () => {
		const page = formPage()
		expect(smartPastePage({ pages: [page] }, 'apply')).toBe(page)
	})

	it('finds nothing for another page, another type, a missing or disabled setting', () => {
		expect(smartPastePage({ pages: [formPage()] }, 'other')).toBeNull()
		expect(
			smartPastePage({ pages: [{ ...formPage(), type: 'index' }] }, 'apply'),
		).toBeNull()
		expect(
			smartPastePage(
				{ pages: [formPage({ smartPaste: undefined })] },
				'apply',
			),
		).toBeNull()
		expect(
			smartPastePage(
				{ pages: [formPage({ smartPaste: { enabled: 'yes' } })] },
				'apply',
			),
		).toBeNull()
		expect(smartPastePage({}, 'apply')).toBeNull()
		expect(smartPastePage(null, 'apply')).toBeNull()
		expect(smartPastePage({ pages: [null] }, 'apply')).toBeNull()
	})

	it('never offers it on a public form, which is also what a form without a mode is', () => {
		expect(
			smartPastePage({ pages: [formPage({ mode: 'public' })] }, 'apply'),
		).toBeNull()
		expect(
			smartPastePage({ pages: [formPage({ mode: undefined })] }, 'apply'),
		).toBeNull()
	})
})

describe('SmartPastePreview', () => {
	it('renders nothing when the previewed page does not offer smart paste', () => {
		const wrapper = mountPreview([formPage()], 'other')
		expect(wrapper.find('[data-testid="smart-paste-preview"]').exists()).toBe(
			false,
		)
	})

	it('shows a collapsed toggle with the sample note, and no panel yet', () => {
		const wrapper = mountPreview([formPage()])
		const toggle = wrapper.find('[data-testid="smart-paste-preview-toggle"]')
		expect(toggle.text()).toBe('Paste to fill')
		expect(toggle.attributes('aria-expanded')).toBe('false')
		expect(wrapper.text()).toContain(
			'Preview: a sample answer, no AI is called.',
		)
		expect(wrapper.find('#smart-paste-preview-panel').exists()).toBe(false)
	})

	it('opens a panel proposing a sample for each allowed fillable field, in the form order', async () => {
		const wrapper = mountPreview([formPage()])
		await wrapper
			.find('[data-testid="smart-paste-preview-toggle"]')
			.trigger('click')
		expect(
			wrapper
				.find('[data-testid="smart-paste-preview-toggle"]')
				.attributes('aria-expanded'),
		).toBe('true')
		const proposals = wrapper.findAll('[data-testid^="smart-paste-proposal-"]')
		expect(proposals.map((p) => p.attributes('data-testid'))).toEqual([
			'smart-paste-proposal-name',
			'smart-paste-proposal-age',
			'smart-paste-proposal-kind',
		])
		expect(
			wrapper.find('[data-testid="smart-paste-proposal-age"]').text(),
		).toContain('42')
		expect(
			wrapper.find('[data-testid="smart-paste-proposal-kind"]').text(),
		).toContain('Permit')
		expect(wrapper.text()).toContain('Suggestion')
		expect(
			wrapper.find('[data-testid="smart-paste-proposal-secret"]').exists(),
		).toBe(false)
		expect(wrapper.text()).toContain('The other fields stay empty')
	})

	it('labels a proposal by the field label, falling back to its key', async () => {
		const wrapper = mountPreview([formPage()])
		await wrapper
			.find('[data-testid="smart-paste-preview-toggle"]')
			.trigger('click')
		const labels = wrapper.findAll('dt').map((dt) => dt.text())
		expect(labels).toEqual(['Name', 'age', 'Kind'])
	})

	it('shows the hint the maker wrote, or the default one', async () => {
		const written = mountPreview([
			formPage({
				smartPaste: {
					enabled: true,
					fields: ['name'],
					hint: 'Paste the complaint',
				},
			}),
		])
		await written
			.find('[data-testid="smart-paste-preview-toggle"]')
			.trigger('click')
		expect(written.text()).toContain('Paste the complaint')
		const fallback = mountPreview([
			formPage({ smartPaste: { enabled: true, fields: ['name'], hint: '' } }),
		])
		await fallback
			.find('[data-testid="smart-paste-preview-toggle"]')
			.trigger('click')
		expect(fallback.text()).toContain('Paste an email or letter')
	})

	it('closes the panel when another page is previewed', async () => {
		const pages = [formPage({}, 'apply'), formPage({}, 'second')]
		const route = reactive({ name: 'apply' })
		const wrapper = mount(SmartPastePreview, {
			props: { manifest: { pages } },
			global: { mocks: { $route: route } },
		})
		await wrapper
			.find('[data-testid="smart-paste-preview-toggle"]')
			.trigger('click')
		expect(wrapper.find('#smart-paste-preview-panel').exists()).toBe(true)
		route.name = 'second'
		await nextTick()
		expect(wrapper.find('[data-testid="smart-paste-preview"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('#smart-paste-preview-panel').exists()).toBe(false)
		expect(
			wrapper
				.find('[data-testid="smart-paste-preview-toggle"]')
				.attributes('aria-expanded'),
		).toBe('false')
	})
})
