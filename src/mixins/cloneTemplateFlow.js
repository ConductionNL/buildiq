// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
//
// What happens after the clone dialog submits or installs: the create call,
// its error text, the install warnings and the redirect to the new app.
// Shared by the Templates gallery and the page a store section card leads to
// (ConductionNL/buildiq#2876). The host provides `cloneTarget`, `cloneOpen`
// and a `cloneDialog` ref.

import axios from '@nextcloud/axios'
import { showWarning } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'

export default {
	methods: {
		/**
		 * Create a draft app from the built-in template the dialog was opened
		 * for, then open the new app. A failure stays in the dialog.
		 *
		 * @param {{name: string, slug: string, description?: string}} payload The dialog input.
		 * @return {Promise<void>}
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		async onCloneSubmit(payload) {
			const templateSlug = this.cloneTarget?.slug
			if (!templateSlug) {
				return
			}
			try {
				const data = await this.postFromTemplate(templateSlug, payload)
				this.cloneOpen = false
				this.showInstallWarnings(data)
				this.redirectAfterClone(data)
			} catch (e) {
				this.$refs.cloneDialog?.setError(this.cloneErrorMessage(e))
			}
		},
		/**
		 * Post the create-from-template request.
		 *
		 * @param {string} templateSlug The built-in template's slug.
		 * @param {object} payload The dialog input.
		 * @return {Promise<object>} The created application.
		 */
		async postFromTemplate(templateSlug, payload) {
			const url = generateUrl(
				'/apps/buildiq/api/applications/from-template/{templateSlug}',
				{ templateSlug },
			)
			const { data } = await axios.post(url, payload)
			return data
		},
		/**
		 * A sentence for a failed create-from-template request. The endpoint
		 * answers codes (`slug_collision` carries only the slug as detail), so
		 * the known ones get their own text.
		 *
		 * @param {object} e The axios error.
		 * @return {string} The message to show in the dialog.
		 * @spec openspec/specs/template-catalogue-ui/spec.md
		 */
		cloneErrorMessage(e) {
			const data = e?.response?.data || {}
			return (
				this.knownCloneError(data, e?.response?.status)
				|| data.detail
				|| data.error
				|| t('buildiq', 'The app could not be created.')
			)
		},
		/**
		 * The text for an error code the create endpoint is known to answer.
		 *
		 * @param {{error?: string, detail?: string}} data The response body.
		 * @param {number|undefined} status The HTTP status.
		 * @return {string} The text, or '' for an unknown error.
		 */
		knownCloneError(data, status) {
			if (data.error === 'slug_collision') {
				return this.slugCollisionText(data.detail)
			}
			if (data.error === 'forbidden' || status === 403) {
				return t(
					'buildiq',
					'Only administrators can create an app from a template.',
				)
			}
			return ''
		},
		/**
		 * The text for a slug that is already taken.
		 *
		 * @param {string|undefined} slug The slug the endpoint named.
		 * @return {string} The sentence for the dialog.
		 */
		slugCollisionText(slug) {
			return t(
				'buildiq',
				'An app with the slug {slug} already exists. Choose another slug.',
				{ slug: slug || '' },
			)
		},
		/**
		 * Redirect to the new application after a GitHub install (the dialog owns
		 * the POST and emits `installed`).
		 *
		 * @param {object} created The created application payload.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/template-catalogue-ui/spec.md
		 */
		onInstalled(created) {
			this.cloneOpen = false
			// The install still succeeds (best-effort, no atomicity — see
			// app-channel-application), but a warning (e.g. a credential
			// missing the scope the skills channel's hermiq delegation
			// needs) must not silently vanish just because this handler
			// redirects immediately afterwards.
			this.showInstallWarnings(created)
			this.redirectAfterClone(created)
		},
		/**
		 * Toast any top-level `warnings` the install response carries.
		 *
		 * @param {{warnings?: Array<{message: string}>}} created The install response.
		 * @return {void}
		 * @spec openspec/specs/app-channel-application/spec.md
		 */
		showInstallWarnings(created) {
			const warnings = Array.isArray(created?.warnings) ? created.warnings : []
			warnings.forEach((warning) => {
				showWarning(warning.message)
			})
		},
		/**
		 * Observed behaviour of `redirectAfterClone` (retrofit annotation).
		 *
		 * @param {{slug: string}} created - The Application just cloned/installed from
		 *   a template, as returned by the clone endpoint. Only its `slug` is used, to
		 *   build the route params; a payload without one (a backend that answered 200
		 *   with no body) leaves the user on the gallery rather than navigating
		 *   nowhere.
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-template-catalogue-ui/tasks.md#task-1
		 */
		redirectAfterClone(created) {
			const slug = created?.slug
			if (!slug) {
				return
			}
			// Feature-detect chain #5 page editor; fall back to the manifest-driven
			// virtual-app manager, then the dashboard. Routes are registered from
			// the manifest with `name = page.id` (see main.js#routesFromManifest),
			// so probe by name against the registered route table first —
			// $router.resolve() on an unknown name emits a vue-router warning.
			if (this.hasRoute('PageEditor')) {
				this.$router.push({ name: 'PageEditor', params: { slug } })
				return
			}
			if (this.hasRoute('VirtualApps')) {
				this.$router.push({ name: 'VirtualApps', params: { slug } })
				return
			}
			this.$router.push({ name: 'Dashboard' })
		},
		/**
		 * Whether a named route is registered on the router. Routes are built
		 * from the manifest (flat, `name = page.id`), so a shallow scan of
		 * `$router.options.routes` is sufficient and avoids the vue-router
		 * warning that `$router.resolve()` logs for unknown route names.
		 *
		 * @param {string} name The route name to check.
		 * @return {boolean} True when a route with that name is registered.
		 */
		hasRoute(name) {
			const routes = this.$router?.options?.routes || []
			return routes.some((route) => route.name === name)
		},
	},
}
