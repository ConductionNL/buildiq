// SPDX-License-Identifier: EUPL-1.2
//
// Tier-4 manifest consumer entrypoint per ADR-024, on Vue 3 and
// @conduction/nextcloud-vue 2.x (the runtime the builder previews with).
//
// The bundled manifest (./manifest.json, written by Buildiq at export time) is
// the single source of truth: every page becomes one route whose name IS the
// page id (CnAppNav targets `{ name: item.route }` and CnPageRenderer matches
// on `$route.name`), and CnAppRoot renders the menu and the pages from it.
//
// @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#T07
import {
	buildManifest,
	CnPageRenderer,
	defaultPageTypes,
	registerBuiltinDashboardWidgets,
	registerIcons,
	registerTranslations,
} from "@conduction/nextcloud-vue";
import {
	loadTranslations,
	translatePlural as n,
	translate as t,
} from "@nextcloud/l10n";
import { generateUrl } from "@nextcloud/router";
import { createApp } from "vue";
import { createRouter, createWebHistory } from "vue-router";

import pinia from "./pinia.js";
import App from "./App.vue";
import bundledManifest from "./manifest.json";
import { routerBase, routesFromManifest } from "./routes.js";

// Library CSS — must be explicit import (webpack tree-shakes side-effect imports from aliased packages).
import "@conduction/nextcloud-vue/css/index.css";
// The dashboard grid's width comes from gridstack's stylesheet, a peer of the library.
import "gridstack/dist/gridstack.min.css";

// Global (unscoped) app styles.
import "./assets/app.css";

// The library's icon set, resolved by name from the manifest's menu and pages.
registerIcons();
// Populate the dashboard widget catalogue; the barrel's side-effect
// registration can be dropped by webpack.
registerBuiltinDashboardWidgets();
try {
	registerTranslations();
} catch (e) {
	console.warn(
		"[app-template] library translations could not be registered",
		e,
	);
}

const manifest = buildManifest(bundledManifest, [], {});

const router = createRouter({
	history: createWebHistory(
		routerBase(
			window.location.pathname,
			"app-template",
			generateUrl("/apps/app-template"),
		),
	),
	routes: routesFromManifest(manifest, CnPageRenderer),
});

/**
 * Mount the app.
 *
 * @return {void}
 */
function mountApp() {
	const app = createApp(App, {
		manifest,
		pageTypes: { ...defaultPageTypes },
	});
	// Vue 3 has no global Vue.mixin / Vue.use; both are per app instance.
	app.mixin({ methods: { t, n } });
	app.use(pinia);
	app.use(router);
	// Vue 3 renders INSIDE the host element (Vue 2 replaced it), so the host is
	// the app's own element, not a second #content inside Nextcloud's.
	app.mount("#app-template-app");
}

// loadTranslations rejects (and skips its callback) for a language without an
// l10n file; mount on both paths so no user gets a blank page.
loadTranslations("app-template")
	.catch((error) => {
		console.warn("[app-template] translations could not be loaded", error);
	})
	.finally(mountApp);
