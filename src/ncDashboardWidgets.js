// SPDX-License-Identifier: EUPL-1.2
//
// ncDashboardWidgets.js: the async half of the ncDashboard entry.
//
// Nextcloud's Dashboard runs every enabled widget's load() on every Dashboard
// page, whether the user shows that widget or not. So `src/ncDashboard.js`
// only registers the ids with `OCA.Dashboard`; this module, with the shared
// nextcloud-vue chunk and the library stylesheet, loads on the first buildiq
// widget the Dashboard actually draws.
//
// Rendering goes through the shared library's `CnWidgetWrapper` with
// `chrome="nc-dashboard"`, the variant built to match the native panel's
// design tokens. No panel styling is written here: a hand-rolled panel that is
// nearly right is worse than one that is exactly right, because nobody notices
// the drift until a Nextcloud theme update moves the tokens.
//
// Three lessons `src/builder.js` already learned are repeated here because all
// three fail SILENTLY:
//
//  1. `registerBuiltinDashboardWidgets()` must be called. The library
//     self-registers its widget types through bare side-effect imports in its
//     barrel, which webpack is free to drop and does. Without the explicit
//     call the registry is empty and every widget renders "Widget unavailable".
//  2. `gridstack/dist/gridstack.min.css` must be imported. It is a
//     peerDependency since nc-vue#557, and without it grid items render 0px
//     wide.
//  3. `publicPath: 'auto'` is set globally in `webpack.config.js`. Leave it. A
//     hardcoded `/apps/{appId}/js/` breaks async chunks under `custom_apps/`.
//
// @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md

import {
	CnWidgetWrapper,
	getWidgetTypeEntry,
	registerBuiltinDashboardWidgets,
	registerIcons,
	registerTranslations,
} from '@conduction/nextcloud-vue'
import { translatePlural as n, translate as t } from '@nextcloud/l10n'
import { NcEmptyContent } from '@nextcloud/vue'
import { createApp, h } from 'vue'
import pinia from './pinia.js'
import { registerDirectives } from './registerDirectives.js'
import { runtimeRegistry } from './runtimeRegistry.js'

import '@conduction/nextcloud-vue/css/index.css'
// @nextcloud/dialogs 8 has no style.css export: its toast entry imports
// the toast stylesheet itself, so loading that entry brings the styles.
import '@nextcloud/dialogs/toast'
// See lesson 2 above. Without this every grid item renders 0px wide.
import 'gridstack/dist/gridstack.min.css'
import './assets/app.css'

/**
 * Resolve the Vue component a descriptor's `widgetKey` names.
 *
 * Same order `CnWidgetGrid` applies: the library's built-in catalog first,
 * then the consumer registry, which wins last so an app can skin one widget
 * without mutating the shared registry.
 *
 * @param {object} descriptor A promoted widget descriptor.
 * @param {object} [registry] The consumer registry to resolve against.
 * @return {object|null} The component, or null when the key resolves to nothing.
 */
export function resolveWidgetComponent(descriptor, registry = runtimeRegistry) {
	const key = descriptor && descriptor.widgetKey
	if (!key) {
		return null
	}
	const override = registryEntry(registry, key)
	return override ? overrideComponent(override) : catalogRenderer(key)
}

/**
 * The consumer registry entry for a widget key, if any.
 *
 * @param {?object} registry The consumer registry.
 * @param {string} key The widget key.
 * @return {object|undefined} The entry, or a falsy value without one.
 */
function registryEntry(registry, key) {
	return registry && registry[key]
}

/**
 * The component a consumer registry entry holds: its `component`, or itself.
 *
 * @param {object} override The registry entry.
 * @return {object} The component.
 */
function overrideComponent(override) {
	return override.component || override
}

/**
 * The renderer the library's built-in catalog holds for a widget key.
 *
 * @param {string} key The widget key.
 * @return {object|null} The renderer, or null when the catalog has none.
 */
function catalogRenderer(key) {
	const entry = getWidgetTypeEntry(key)
	return (entry && entry.renderer) || null
}

/**
 * Build the root component for one promoted widget.
 *
 * The wrapper's own title is switched OFF: Nextcloud already renders the panel
 * header from `IWidget::getTitle()` and `IIconWidget::getIconUrl()`, so
 * letting the wrapper draw a second one gives the panel two titles.
 *
 * @param {object} descriptor A promoted widget descriptor.
 * @param {object} [registry] The consumer registry to resolve against.
 * @return {object} A Vue component definition.
 */
export function createNcDashboardWidget(descriptor, registry = runtimeRegistry) {
	const component = resolveWidgetComponent(descriptor, registry)
	const props = descriptor.props || {}
	// A placement's `props` are the widget's props, so its `content` is
	// `props.content` (the manifest's `{ props: { content: { text } } }`). A
	// flat bag without one is the content itself, as older placements wrote it.
	const content =
		props.content !== null && typeof props.content === 'object'
			? props.content
			: props

	return {
		name: 'BuildiqNcDashboardWidget',
		render() {
			return h(
				CnWidgetWrapper,
				{
					chrome: 'nc-dashboard',
					title: descriptor.title || '',
					showTitle: false,
					showActions: false,
					widgetId: descriptor.id,
				},
				{
					default: () =>
						component
							? h(component, {
									...props,
									content,
									dataSource: descriptor.dataSource || {},
								})
							: // Visible as UNKNOWN, never as a blank panel. A blank
								// panel reads as "this widget has nothing to show"
								// and sends nobody looking for the missing key.
								h(NcEmptyContent, {
									name: t('buildiq', 'Widget unavailable'),
									description: descriptor.widgetKey || '',
								}),
				},
			)
		},
	}
}

let booted = false

/**
 * Register the library's icons, widget catalog and translations, once.
 *
 * A translation registration that throws is logged; the widget still mounts
 * with the library strings in English.
 *
 * @return {void}
 * @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md
 */
export function bootLibrary() {
	if (booted) {
		return
	}
	booted = true
	registerIcons()
	// See lesson 1 above. Without this the catalog is empty and every widget
	// renders "Widget unavailable".
	registerBuiltinDashboardWidgets()
	try {
		registerTranslations()
	} catch (e) {
		// eslint-disable-next-line no-console
		console.warn(
			'[buildiq:ncDashboard] registerTranslations failed; lib strings fall back to English source',
			e,
		)
	}
}

/**
 * Mount one promoted widget into the panel element Nextcloud hands over.
 *
 * @param {Element} el The panel's content element.
 * @param {object} descriptor A promoted widget descriptor.
 * @return {object} The mounted Vue app.
 * @spec openspec/changes/archive/2026-11-30-nc-dashboard-widgets-on-demand/specs/nc-dashboard-widgets/spec.md
 */
export function mountNcDashboardWidget(el, descriptor) {
	bootLibrary()
	const app = createApp(createNcDashboardWidget(descriptor))
	app.mixin({ methods: { t, n } })
	app.use(pinia)
	registerDirectives(app)
	app.mount(el)
	return app
}
