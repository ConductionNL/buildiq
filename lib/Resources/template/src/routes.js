// SPDX-License-Identifier: EUPL-1.2
//
// Routes and router base of the exported app, built from its manifest.
//
// @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#T07

/**
 * The vue-router 4 routes for a manifest: one route per page, named by its id.
 *
 * A route whose path has a `:` parameter passes the params as props. The first
 * page is home: any unknown URL lands on it. vue-router 4 has no bare `*`
 * wildcard (it never matches, silently), so the catch-all uses `pathMatch`.
 *
 * @param {object} manifest The manifest, with `pages[]`.
 * @param {object} renderer The component that renders a manifest page.
 * @return {Array<object>} The routes.
 */
export function routesFromManifest(manifest, renderer) {
	const pages = Array.isArray(manifest?.pages) ? manifest.pages : [];
	// The router keeps bookkeeping on the component object, and the library's
	// exports are frozen module records: give it a copy.
	const component = { ...renderer };
	const routes = pages
		.filter(
			(page) =>
				typeof page?.id === "string" && typeof page?.route === "string",
		)
		.map((page) => ({
			name: page.id,
			path: page.route,
			component,
			props: page.route.includes(":"),
		}));
	const home = routes.length > 0 ? routes[0].path : "/";
	routes.push({
		path: "/:pathMatch(.*)*",
		redirect: home.includes(":") ? "/" : home,
	});
	return routes;
}

/**
 * The router base for this page load.
 *
 * Nextcloud serves an app under both `/apps/<id>` and `/index.php/apps/<id>`;
 * generateUrl() returns only one of them, so a visitor on the other form would
 * match no route. Taking the base from the pathname makes both resolve.
 *
 * @param {string} pathname The current `window.location.pathname`.
 * @param {string} appId The app id.
 * @param {string} fallback The base when the pathname does not name the app.
 * @return {string} The base vue-router strips from the URL.
 */
export function routerBase(pathname, appId, fallback) {
	const escaped = appId.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
	const match = String(pathname).match(
		new RegExp(`^(.*/apps/${escaped})(?:/|$)`),
	);
	return match ? match[1] : fallback;
}
