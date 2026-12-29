/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests for the dialogWriteState mixin: the state a dialog starts with, how a
 * failed write is shown and unlocks the dialog, and the open-state sync with
 * the parent.
 */

import { describe, expect, it, vi } from 'vitest'
import dialogWriteState from '../../src/mixins/dialogWriteState.js'

/**
 * A stand-in component instance: the mixin's data and methods on one object.
 *
 * @return {object} the instance, with `$emit` recorded
 */
function instance() {
	const ctx = { ...dialogWriteState.data(), $emit: vi.fn() }
	for (const [name, method] of Object.entries(dialogWriteState.methods)) {
		ctx[name] = method.bind(ctx)
	}
	return ctx
}

describe('the dialog write state', () => {
	it('starts without an error and not busy, and declares the open-state event', () => {
		expect(dialogWriteState.data()).toEqual({ error: '', busy: false })
		expect(dialogWriteState.emits).toEqual(['update:open'])
	})

	it('shows a failed write and lets the user try again', () => {
		const dialog = instance()
		dialog.busy = true

		dialog.setError('Could not save the template.')

		expect(dialog.error).toBe('Could not save the template.')
		expect(dialog.busy).toBe(false)
	})

	it('hands each dialog its own state', () => {
		const first = dialogWriteState.data()
		first.error = 'x'

		expect(dialogWriteState.data().error).toBe('')
	})

	it('tells the parent the open state the dialog asked for', () => {
		const dialog = instance()

		dialog.onOpenUpdate(false)
		dialog.onOpenUpdate(true)

		expect(dialog.$emit.mock.calls).toEqual([['update:open', false], ['update:open', true]])
	})
})
