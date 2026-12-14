// SPDX-License-Identifier: EUPL-1.2
//
// ncDashboard.js: the browser half of a promoted virtual-app widget.
//
// `VirtualAppWidget::load()` hands this entry the descriptors the signed-in
// user may see, as server-provided initial state, then adds this script.
// Nextcloud's Dashboard runs that load() on EVERY Dashboard page, whether the
// user shows the widget or not, so this entry stays small: it registers each
// descriptor's id with `OCA.Dashboard` and nothing more. The widgets
// themselves (`ncDashboardWidgets.js`, with the shared nextcloud-vue chunk and
// the library stylesheet) load on the first buildiq widget the Dashboard
// actually draws.
//
// It imports nothing from `@conduction/nextcloud-vue`, `vue` or a stylesheet
// on purpose: one such import makes every Dashboard load the whole library.
//
// @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md

import { loadState } from '@nextcloud/initial-state'

let widgets = null

/**
 * Load the widgets module once.
 *
 * @return {Promise<object>} The module.
 * @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md
 */
export function loadWidgets() {
	if (widgets === null) {
		widgets = import(
			/* webpackChunkName: "nc-dashboard-widgets" */ './ncDashboardWidgets.js'
		)
	}
	return widgets
}

/**
 * Whether a descriptor carries the id Nextcloud registers it under.
 *
 * @param {?object} descriptor A promoted widget descriptor.
 * @return {boolean}
 */
function hasWidgetId(descriptor) {
	return Boolean(descriptor && descriptor.id)
}

/**
 * Register every descriptor with Nextcloud's dashboard.
 *
 * The callback Nextcloud calls when it draws the panel loads the widgets
 * module and mounts the widget; a module that fails to load is logged with the
 * widget id, never swallowed.
 *
 * @param {Array<object>} descriptors The descriptors this user may see.
 * @param {object} [dashboard] The `OCA.Dashboard` registry.
 * @param {function(): Promise<object>} [load] Loads the widgets module.
 * @return {number} How many widgets were registered.
 * @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md
 */
export function registerNcDashboardWidgets(
	descriptors,
	dashboard,
	load = loadWidgets,
) {
	if (!dashboard || typeof dashboard.register !== 'function') {
		return 0
	}

	let registered = 0
	for (const descriptor of descriptors) {
		if (hasWidgetId(descriptor)) {
			dashboard.register(descriptor.id, (el) =>
				load()
					.then((module) => module.mountNcDashboardWidget(el, descriptor))
					.catch((error) => {
						// eslint-disable-next-line no-console
						console.error(
							'[buildiq:ncDashboard] widget failed to load',
							descriptor.id,
							error,
						)
					}),
			)
			registered++
		}
	}

	return registered
}

// Boot. Guarded so importing this module in a test does not need a dashboard.
if (typeof OCA !== 'undefined' && OCA && OCA.Dashboard) {
	registerNcDashboardWidgets(
		loadState('buildiq', 'ncDashboardWidgets', []),
		OCA.Dashboard,
	)
}
