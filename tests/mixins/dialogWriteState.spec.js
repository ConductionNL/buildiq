/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest unit tests for src/mixins/dialogWriteState.js: the shared state of a
 * dialog whose parent performs the write.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 */

import { describe, expect, it, vi } from 'vitest'
import dialogWriteState from '../../src/mixins/dialogWriteState.js'

/**
 * A stand-in for a component that uses the mixin: its data, bound methods
 * and a spy for $emit.
 *
 * @return {object} The component stand-in.
 */
function mixinHost() {
	const host = { ...dialogWriteState.data(), $emit: vi.fn() }
	for (const [name, method] of Object.entries(dialogWriteState.methods)) {
		host[name] = method.bind(host)
	}
	return host
}

describe('dialogWriteState', () => {
	it('starts with no error and not busy', () => {
		const host = mixinHost()
		expect(host.error).toBe('')
		expect(host.busy).toBe(false)
	})

	it('declares the update:open event the parent listens to', () => {
		expect(dialogWriteState.emits).toEqual(['update:open'])
	})

	it('shows a failed write and allows another try', () => {
		const host = mixinHost()
		host.busy = true

		host.setError('The template name is taken')

		expect(host.error).toBe('The template name is taken')
		expect(host.busy).toBe(false)
	})

	it('gives every host its own state', () => {
		const first = mixinHost()
		const second = mixinHost()

		first.setError('boom')

		expect(second.error).toBe('')
	})

	it('syncs the open state with the parent', () => {
		const host = mixinHost()

		host.onOpenUpdate(false)

		expect(host.$emit).toHaveBeenCalledWith('update:open', false)
	})
})
