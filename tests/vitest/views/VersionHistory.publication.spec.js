/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests pinning the publication line and release notes each
 * `src/views/VersionHistory.vue` row shows (openbuild-runtime REQ-OBR-008a).
 */

import { shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))

import VersionHistory from '../../../src/views/VersionHistory.vue'

/**
 * Mount the panel with the given rows already loaded.
 *
 * @param {Array<object>} versions The version rows.
 * @return {Promise<object>} The wrapper.
 */
async function mountWithRows(versions) {
	const wrapper = shallowMount(VersionHistory, { stubs: { 'router-link': true } })
	wrapper.vm.versions = versions
	await wrapper.vm.$nextTick()
	return wrapper
}

describe('VersionHistory publication stamp', () => {
	const setupT = globalThis.t
	beforeEach(() => {
		// The shared stub returns the key; these assertions need the placeholders filled.
		globalThis.t = (_app, key, vars = {}) =>
			key.replace(/\{(\w+)\}/g, (_, name) => vars[name])
	})
	afterEach(() => {
		globalThis.t = setupT
	})

	// @spec openspec/specs/openbuild-runtime/spec.md#scenario-history-panel-renders-snapshots
	it('shows when, by whom and with which notes each row was published', async () => {
		const iso = '2026-12-20T10:30:00Z'
		const wrapper = await mountWithRows([
			{
				id: 'v3',
				name: 'Third',
				semver: '1.2.0',
				status: 'published',
				publishedAt: iso,
				publishedBy: 'alice',
				notes: 'Adds the intake form',
			},
			{
				id: 'v2',
				name: 'Second',
				semver: '1.1.0',
				status: 'archived',
				publishedAt: '2026-12-01T09:00:00Z',
			},
			{ id: 'v1', name: 'Draft', semver: '1.3.0', status: 'draft' },
		])

		const rows = wrapper.findAll('.version-history__row')
		expect(rows).toHaveLength(3)

		const when = new Date(iso).toLocaleString()
		expect(rows.at(0).find('[data-test="version-published"]').text()).toBe(
			`Published ${when} by alice`,
		)
		expect(rows.at(0).find('[data-test="version-notes"]').text()).toBe(
			'Adds the intake form',
		)

		expect(rows.at(1).find('[data-test="version-published"]').text()).toBe(
			`Published ${new Date('2026-12-01T09:00:00Z').toLocaleString()}`,
		)
		expect(rows.at(1).find('[data-test="version-notes"]').exists()).toBe(false)

		expect(rows.at(2).find('[data-test="version-published"]').exists()).toBe(
			false,
		)
		expect(rows.at(2).find('[data-test="version-notes"]').exists()).toBe(false)
	})

	it('keeps an unparsable date as written and ignores blank or non-string notes', () => {
		const wrapper = shallowMount(VersionHistory)
		expect(wrapper.vm.rowPublishedLine({ publishedAt: 'yesterday' })).toBe(
			'Published yesterday',
		)
		expect(wrapper.vm.rowPublishedLine(null)).toBe('')
		expect(wrapper.vm.rowNotes({ notes: '   ' })).toBe('')
		expect(wrapper.vm.rowNotes({ notes: 42 })).toBe('')
		expect(wrapper.vm.rowNotes(null)).toBe('')
	})
})
