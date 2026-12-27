/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * Run a callback once the browser has had the chance to paint: after the next
 * animation frame and the task that follows it. A hidden document gets no
 * animation frames, so there the callback runs on the next task.
 *
 * @param {() => unknown} callback What to run.
 * @param {object} [env] The window-like environment (for tests).
 * @return {void}
 *
 * @spec openspec/changes/archive/2026-11-30-main-bundle-after-first-paint/specs/frontend-foundation/spec.md
 */
export function afterFirstPaint(callback, env = globalThis) {
	const later = () => env.setTimeout(callback, 0)
	if (
		env.document?.hidden === true
		|| typeof env.requestAnimationFrame !== 'function'
	) {
		later()
		return
	}
	env.requestAnimationFrame(later)
}
