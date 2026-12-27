<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->
<!--
	RegisterWidget — read-only card listing the app's per-version OpenRegister
	register and the schemas it contains, with an "Open in OpenRegister"
	deep-link. (application-detail-overview / layered-versioned-app-deltas.)

	Object and file counts are intentionally NOT shown here — they already live in
	the dashboard KPI tiles (Object count + Storage), so the Register widget
	instead lists the register's schemas (what's actually IN the register). The
	primary action navigates to the OpenRegister registry detail page via a
	top-level Nextcloud URL — OpenRegister is a sibling app, not part of
	Buildiq's router.
-->
<template>
	<div class="ob-register-widget">
		<header class="ob-register-widget__header">
			<h3 class="ob-register-widget__title">
				{{ t('buildiq', 'Register') }}
			</h3>
			<p v-if="registerSlug" class="ob-register-widget__slug">
				<code>{{ registerSlug }}</code>
			</p>
		</header>

		<!-- Schema list (replaces the old schema/object/file count grid). -->
		<div class="ob-register-widget__schemas">
			<div class="ob-register-widget__schemas-head">
				<span class="ob-register-widget__schemas-label">{{
					t('buildiq', 'Schemas')
				}}</span>
				<span v-if="!loading" class="ob-register-widget__schemas-count">{{
					schemas.length
				}}</span>
			</div>

			<NcLoadingIcon
				v-if="loading"
				:size="24"
				class="ob-register-widget__loading" />

			<p v-else-if="schemas.length === 0" class="ob-register-widget__empty">
				{{ t('buildiq', 'This register defines no schemas.') }}
			</p>

			<ul v-else class="ob-register-widget__schema-list">
				<li
					v-for="schema in visibleSchemas"
					:key="schema.id"
					class="ob-register-widget__schema">
					{{ schema.name }}
				</li>
				<li
					v-if="schemas.length > visibleLimit"
					class="ob-register-widget__schema ob-register-widget__schema--more">
					{{
						n(
							'buildiq',
							'+%n more schema',
							'+%n more schemas',
							schemas.length - visibleLimit,
						)
					}}
				</li>
			</ul>
		</div>

		<footer class="ob-register-widget__footer">
			<NcButton
				v-if="canImport"
				variant="secondary"
				@click="$emit('import-data', { registerSlug, schemas })">
				{{ t('buildiq', 'Import data') }}
			</NcButton>
			<!-- NcButton renders an anchor when given an href, so this keeps the
			     button styling and gains the browser's link behaviour. -->
			<NcButton
				variant="primary"
				:href="openRegisterUrl"
				:disabled="!registerSlug">
				{{ t('buildiq', 'Open in OpenRegister') }}
			</NcButton>
		</footer>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

/**
 * The `results` array of an OpenRegister list response, or an empty list.
 *
 * @param {object|null} data The response body.
 * @return {Array<object>}
 */
function resultsOf(data) {
	return data && Array.isArray(data.results) ? data.results : []
}

/**
 * A schema's id as a string, preferring `@self.id`; '' when it has none.
 *
 * @param {object} schema A schema from the schemas list.
 * @return {string}
 */
function schemaIdOf(schema) {
	return String((schema['@self'] && schema['@self'].id) || schema.id || '')
}

/**
 * Whether an empty schemas read should be re-attempted: a cold page load can
 * see the register before OpenRegister populated its schemas, so an empty
 * result is retried a bounded number of times.
 *
 * @param {Array} result The rows the read produced.
 * @param {number} attempt The 0-based attempt index.
 * @return {boolean}
 */
function shouldRetryEmptyRead(result, attempt) {
	return result.length === 0 && attempt < 3
}

/**
 * Map every schema id OpenRegister knows to its display title.
 *
 * @return {Promise<Map<string, string>>}
 */
async function readSchemaTitles() {
	const schemasUrl = generateUrl('/apps/openregister/api/schemas')
	const { data } = await axios.get(schemasUrl, {
		params: { _limit: 10000 },
		headers: { 'OCS-APIREQUEST': 'true' },
	})
	const byId = new Map()
	resultsOf(data).forEach((s) => {
		const id = schemaIdOf(s)
		if (id) byId.set(id, s.title || s.slug || id)
	})
	return byId
}

export default {
	name: 'RegisterWidget',
	components: { NcButton, NcLoadingIcon },
	props: {
		/** The app's kebab-case slug. */
		appSlug: { type: String, required: true },
		/** The active version's slug (the per-version register is `buildiq-{appSlug}-{versionSlug}`). */
		versionSlug: { type: String, required: true },
		/**
		 * Whether this is a hybrid app. A hybrid app's data + schemas live in the
		 * INSTALLED app's register (named after the app), not the empty per-version
		 * `buildiq-{appSlug}-{versionSlug}` register — so the widget points at the
		 * fleet register for hybrids.
		 */
		isHybrid: { type: Boolean, default: false },
		/**
		 * The active version's REAL register slug. Versions may share production's
		 * register (manifest-only versioning), so the `buildiq-{appSlug}-{versionSlug}`
		 * convention can name a non-existent register; when this override is set it
		 * takes precedence.
		 */
		registerSlugOverride: { type: String, default: '' },
		/**
		 * Whether the caller holds a build/manage role on the Application. When
		 * true the widget surfaces the "Import data" affordance (the import
		 * itself is independently re-gated server-side by OpenRegister's own
		 * register manage-permission). Default false — non-builders never see
		 * the affordance.
		 */
		canImport: { type: Boolean, default: false },
	},

	emits: ['import-data'],
	data() {
		return {
			/** @type {Array<{id: (string|number), name: string}>} */
			schemas: [],
			loading: false,
			/** Max schema names shown before collapsing into "+N more". */
			visibleLimit: 12,
		}
	},

	computed: {
		/**
		 * The register to show. For a HYBRID app this is the installed fleet
		 * app's register (named after the app — that is where its schemas/data
		 * actually live); for a VIRTUAL app it is the per-version register
		 * `buildiq-{appSlug}-{versionSlug}` (ADR-002 / buildiq-versioning-model).
		 *
		 * @return {string}
		 * @spec openspec/specs/application-detail-overview/spec.md
		 */
		registerSlug() {
			if (this.registerSlugOverride) return this.registerSlugOverride
			if (this.isHybrid) return this.appSlug
			// Until the app and its version are known there is no register to
			// name. Building the slug anyway showed "openbuild-{slug}-" while
			// the page loaded.
			if (!this.appSlug || !this.versionSlug) return ''
			return `openbuild-${this.appSlug}-${this.versionSlug}`
		},

		/**
		 * OpenRegister's register detail page — a top-level Nextcloud URL, not a
		 * Vue Router route, so it is an href rather than a router push. Carries
		 * `?_version=` (same convention as the Schemas/Pages/Menu widgets'
		 * `buildVersionedRoute` links) so a non-production version stays
		 * identifiable even when it SHARES production's register and the slug
		 * itself carries no version marker.
		 *
		 * @return {string}
		 * @spec openspec/specs/application-detail-overview/spec.md#requirement-register-widget-renders-read-only-with-an-open-in-openregister-deep-link
		 */
		openRegisterUrl() {
			if (!this.registerSlug) {
				return undefined
			}
			const base = generateUrl(
				`/apps/openregister/registers/${encodeURIComponent(this.registerSlug)}`,
			)
			return this.versionSlug
				? `${base}?_version=${encodeURIComponent(this.versionSlug)}`
				: base
		},

		/**
		 * Whether both the app slug and the version slug are known yet.
		 *
		 * @return {boolean}
		 */
		slugsKnown() {
			return Boolean(this.appSlug && this.versionSlug)
		},

		/**
		 * The schemas shown inline (the rest collapse into a "+N more" row).
		 *
		 * @return {Array<{id: (string|number), name: string}>}
		 */
		visibleSchemas() {
			return this.schemas.slice(0, this.visibleLimit)
		},
	},

	watch: {
		registerSlug: 'loadSchemas',
	},

	mounted() {
		this.loadSchemas()
	},

	methods: {
		/**
		 * Resolve the register by slug and list its schemas by name. Two reads:
		 * the registers list (to find this register's schema ids) and the schemas
		 * list (to map those ids to titles).
		 *
		 * Retries a few times while the result is empty: on a cold page load (and
		 * especially right after an app/container restart) OpenRegister may not
		 * have the register's `schemas` populated yet when the widget first
		 * mounts, which would otherwise leave a misleading "no schemas" state that
		 * never recovers. Each attempt re-resolves, so it self-heals once OR is
		 * ready. Bounded so a genuinely empty register settles instead of looping.
		 *
		 * @param {number} attempt The current attempt index (0-based).
		 * @return {Promise<void>}
		 */
		async loadSchemas(attempt = 0) {
			if (!this.slugsKnown) return
			if (attempt === 0) this.loading = true

			const result = await this.readRegisterSchemasOrEmpty()

			// Self-heal a cold-load race: re-attempt while empty (bounded).
			if (shouldRetryEmptyRead(result, attempt)) {
				setTimeout(() => this.loadSchemas(attempt + 1), 1200)
				return
			}

			this.schemas = result
			this.loading = false
		},

		/**
		 * Read this register's schemas, treating any failed read as "none yet".
		 *
		 * @return {Promise<Array<{id: string, name: string}>>}
		 */
		async readRegisterSchemasOrEmpty() {
			try {
				return await this.readRegisterSchemas()
			} catch (e) {
				return []
			}
		},

		/**
		 * The register's schemas as `{id, name}` rows sorted by name; ids the
		 * schemas list does not know are dropped.
		 *
		 * @return {Promise<Array<{id: string, name: string}>>}
		 */
		async readRegisterSchemas() {
			const schemaIds = await this.readRegisterSchemaIds()
			if (schemaIds.length === 0) return []

			const titles = await readSchemaTitles()
			return schemaIds
				.map((id) => (titles.has(id) ? { id, name: titles.get(id) } : null))
				.filter(Boolean)
				.sort((a, b) => String(a.name).localeCompare(String(b.name)))
		},

		/**
		 * Find this register in OpenRegister's registers list and return its
		 * schema ids as strings.
		 *
		 * @return {Promise<Array<string>>}
		 */
		async readRegisterSchemaIds() {
			const registersUrl = generateUrl('/apps/openregister/api/registers')
			const { data } = await axios.get(registersUrl, {
				params: { _limit: 1000 },
				headers: { 'OCS-APIREQUEST': 'true' },
			})
			const register = resultsOf(data).find(
				(r) => r.slug === this.registerSlug,
			)
			return register && Array.isArray(register.schemas)
				? register.schemas.map(String)
				: []
		},
	},
}
</script>

<style lang="scss" scoped>
.ob-register-widget {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 16px;
	border: 1px solid var(--color-border, #ddd);
	border-radius: var(--border-radius-large, 8px);
	background: var(--color-main-background, #fff);
}

.ob-register-widget__title {
	margin: 0;
	font-size: 16px;
	font-weight: 600;
}

.ob-register-widget__slug {
	margin: 4px 0 0 0;
	font-size: 13px;
	color: var(--color-text-maxcontrast, #666);
}

.ob-register-widget__schemas-head {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 6px;
}

.ob-register-widget__schemas-label {
	font-size: 12px;
	font-weight: 600;
	color: var(--color-text-maxcontrast, #666);
	text-transform: uppercase;
	letter-spacing: 0.03em;
}

.ob-register-widget__schemas-count {
	font-size: 12px;
	padding: 1px 8px;
	border-radius: 10px;
	background: var(--color-background-dark, #f0f0f0);
	color: var(--color-text-maxcontrast, #666);
}

.ob-register-widget__loading {
	padding: 8px 0;
}

.ob-register-widget__empty {
	margin: 0;
	font-size: 13px;
	color: var(--color-text-maxcontrast, #666);
}

.ob-register-widget__schema-list {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
}

.ob-register-widget__schema {
	font-size: 13px;
	padding: 2px 10px;
	border-radius: 12px;
	background: var(--color-background-hover, #f5f5f5);
	border: 1px solid var(--color-border, #ddd);
}

.ob-register-widget__schema--more {
	background: transparent;
	border-style: dashed;
	color: var(--color-text-maxcontrast, #666);
}

.ob-register-widget__footer {
	display: flex;
	justify-content: flex-end;
}
</style>
