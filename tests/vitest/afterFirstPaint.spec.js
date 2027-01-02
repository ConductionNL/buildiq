/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-main-bundle-after-first-paint/specs/frontend-foundation/spec.md
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-a-hidden-tab
 */

import { describe, expect, it, vi } from 'vitest'
import { afterFirstPaint } from '../../src/utils/afterFirstPaint.js'

/**
 * A window-like environment whose frame and timer queues the test drains.
 *
 * @param {boolean} hidden Whether the document is hidden.
 * @return {object} The environment and its queues.
 */
function fakeEnv(hidden = false) {
	const frames = []
	const timers = []
	return {
		frames,
		timers,
		document: { hidden },
		requestAnimationFrame: (fn) => frames.push(fn),
		setTimeout: (fn) => timers.push(fn),
	}
}

describe('afterFirstPaint', () => {
	it('runs the callback in the task after the next animation frame', () => {
		const env = fakeEnv()
		const callback = vi.fn()
		afterFirstPaint(callback, env)
		expect(callback).not.toHaveBeenCalled()
		expect(env.timers).toHaveLength(0)
		env.frames.shift()()
		expect(callback).not.toHaveBeenCalled()
		env.timers.shift()()
		expect(callback).toHaveBeenCalledTimes(1)
	})

	it('runs on the next task in a hidden document, which gets no frames', () => {
		const env = fakeEnv(true)
		const callback = vi.fn()
		afterFirstPaint(callback, env)
		expect(env.frames).toHaveLength(0)
		env.timers.shift()()
		expect(callback).toHaveBeenCalledTimes(1)
	})

	it('runs on the next task when there is no requestAnimationFrame', () => {
		const env = fakeEnv()
		delete env.requestAnimationFrame
		const callback = vi.fn()
		afterFirstPaint(callback, env)
		env.timers.shift()()
		expect(callback).toHaveBeenCalledTimes(1)
	})
})
