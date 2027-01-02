/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Forms page hands the form library the template categories and keeps the
 * chosen one in ?category=.
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('../../src/components/store/FormLibraryView.vue', () => ({
	default: {
		name: 'FormLibraryView',
		props: ['categoryOptions', 'category'],
		emits: ['update:category'],
		render() {
			return null
		},
	},
}))

const { default: TemplateFormsPage } =
	await import('../../src/views/TemplateFormsPage.vue')

function factory(query = {}) {
	const replace = vi.fn()
	const wrapper = mount(TemplateFormsPage, {
		global: {
			mocks: {
				$route: { query },
				$router: { replace },
				t: (app, text) => text,
			},
		},
	})
	return {
		wrapper,
		replace,
		library: wrapper.findComponent({ name: 'FormLibraryView' }),
	}
}

describe('TemplateFormsPage', () => {
	it('offers the four template categories and reads the one in the address', () => {
		const { library } = factory({ category: 'field-work' })
		expect(library.props('categoryOptions').map((option) => option.id)).toEqual([
			'government-services',
			'internal-operations',
			'citizen-engagement',
			'field-work',
		])
		expect(library.props('category')).toBe('field-work')
	})

	it('ignores an unknown category in the address', () => {
		const { library } = factory({ category: 'nope' })
		expect(library.props('category')).toBe(null)
	})

	it('keeps a chosen category in the address and drops it when cleared', () => {
		const { library, replace } = factory({ q: 'x' })
		library.vm.$emit('update:category', 'citizen-engagement')
		expect(replace).toHaveBeenLastCalledWith({
			query: { q: 'x', category: 'citizen-engagement' },
		})
		library.vm.$emit('update:category', null)
		expect(replace).toHaveBeenLastCalledWith({ query: { q: 'x' } })
	})

	it('reads the id of the option object the category select emits', () => {
		const { library, replace } = factory({ q: 'x' })
		library.vm.$emit('update:category', { id: 'field-work', label: 'Field work' })
		expect(replace).toHaveBeenLastCalledWith({
			query: { q: 'x', category: 'field-work' },
		})
		library.vm.$emit('update:category', { id: 'toString', label: 'x' })
		expect(replace).toHaveBeenLastCalledWith({ query: { q: 'x' } })
	})
})
