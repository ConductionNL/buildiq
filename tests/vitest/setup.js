/**
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Global setup for Buildiq Vitest unit tests. Stubs the Nextcloud
 * `t()` and `n()` translation helpers so component renders that call
 * them resolve to the bare key string. Loaded automatically via
 * `test.setupFiles` in `vitest.config.js`.
 *
 * The helpers are exposed two ways because a compiled template looks them up
 * on the component instance, while plain script code calls `t(...)` on the
 * global. They are registered on `globalThis` AND, for mounted components,
 * through Vue Test Utils' global mount config.
 *
 * Vue 3 has no global `Vue` constructor, so the previous `Vue.mixin({...})`
 * is gone — `config.global.mocks` is the per-mount equivalent and applies to
 * every component mounted in the suite.
 */

import { config } from '@vue/test-utils'
import events from 'node:events'

// p-queue 10 (through @nextcloud/vue 9.14 and @nextcloud/dialogs 8) calls
// node's `events.setMaxListeners(Infinity, this)` on itself. Under jsdom the
// queue extends jsdom's EventTarget, which node refuses with
// ERR_INVALID_ARG_TYPE, so every component importing @nextcloud/vue failed to
// load. Browsers have no node:events and never reach this call; only that
// refusal is ignored here, anything else still throws.
const nodeSetMaxListeners = events.setMaxListeners
events.setMaxListeners = (n, ...targets) => {
	try {
		return nodeSetMaxListeners(n, ...targets)
	} catch (error) {
		if (error?.code === 'ERR_INVALID_ARG_TYPE') {
			return undefined
		}
		throw error
	}
}
import { installMonotonicClock } from './monotonicClock.js'

installMonotonicClock(Date)

const tStub = (_app, key, _vars) => key
const nStub = (_app, singular, plural, count) => (count === 1 ? singular : plural)

globalThis.t = tStub
globalThis.n = nStub

config.global.mocks = {
	...config.global.mocks,
	t: tStub,
	n: nStub,
}
