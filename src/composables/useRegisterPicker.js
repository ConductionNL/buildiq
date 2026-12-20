import { getRequestToken } from '@nextcloud/auth'
// SPDX-License-Identifier: EUPL-1.2
/**
 * useRegisterPicker — composable that fetches registers + schemas for
 * the page-editor's register / schema dropdowns.
 *
 * Hybrid register model (per design.md + locked decision 3):
 *  - The page editor consumes Application records from the SHARED
 *    `buildiq` register (one record per virtual app).
 *  - The manifest each Application produces references schemas living
 *    in the PER-APP register `buildiq-{slug}`. So when the user picks
 *    a schema for a page binding, this composable shows the registers
 *    available to that per-app namespace — i.e. `buildiq-{slug}` plus
 *    any other registers the user explicitly references.
 *
 * Why a composable and not raw axios in each sub-editor:
 *  - Centralises the OR REST URL shape (single edit-point for path changes).
 *  - Honours the ADR-004 hard rule "Do not use custom stores; use Options
 *    API with createObjectStore". Register / schema metadata is loaded
 *    via @nextcloud/router + buildHeaders so request-token + CSRF are
 *    consistent across pickers; no direct axios import in the consumers.
 */
import { generateUrl } from '@nextcloud/router'

/**
 * The registers the pages editor can bind a page to: the app's own register,
 * plus any register an existing page already points at, plus any declared
 * `dataRegisters` binding.
 *
 * Passed to `fetchDataSources()` so it fans schema requests out over a handful of
 * registers instead of every register on the instance. Shared by both hosts
 * (builder.js and BuilderHost.vue) so the two cannot drift apart again.
 *
 * Take `perAppRegister` from `registerSlugForApp(slug, versionSlug)` — the app's
 * register is per-VERSION (`buildiq-{slug}-{version}`), so the bare
 * `buildiq-{slug}` is usually not a register at all.
 *
 * @param {string} perAppRegister - the app's own (per-version) register slug.
 * @param {?object} manifest - the resolved manifest (its pages' `config.register`).
 * @param {Array<{register: string}>} [dataRegisters] - declared shared-register bindings.
 * @return {string[]} - deduped register slugs.
 */
export function registerScope(perAppRegister, manifest, dataRegisters = []) {
	const scope = new Set()
	if (perAppRegister) scope.add(perAppRegister)

	const pages = manifest && Array.isArray(manifest.pages) ? manifest.pages : []
	pages.forEach((p) => {
		const register = p && p.config && p.config.register
		if (register) scope.add(register)
	})

	;(Array.isArray(dataRegisters) ? dataRegisters : []).forEach((b) => {
		if (b && b.register) scope.add(b.register)
	})

	return [...scope]
}

/**
 *
 */
function PICKER_HEADERS() {
	return {
		'Content-Type': 'application/json',
		Accept: 'application/json',
		requesttoken: getRequestToken(),
	}
}

/**
 * GET a picker list endpoint: its `results`, or the bare body.
 *
 * @param {string} url - the endpoint URL.
 * @return {Promise<unknown>} - the list, or null when the response is not ok.
 */
async function fetchList(url) {
	const response = await fetch(url, { headers: PICKER_HEADERS() })
	if (!response.ok) {
		return null
	}
	const data = await response.json()
	return (data && (data.results || data)) || []
}

/**
 * Fetch the schemas in a given register.
 *
 * @param {string} register - register slug or id.
 * @return {Promise<Array>} - schemas list.
 */
async function fetchSchemas(register) {
	if (!register) {
		return []
	}
	try {
		const list = await fetchList(
			generateUrl(`/apps/openregister/api/registers/${register}/schemas`),
		)
		return Array.isArray(list) ? list : []
	} catch {
		return []
	}
}

/**
 * Fetch the JSON-schema `properties` map for a register / schema pair.
 *
 * Resolved from the register's schema LIST, not from a per-schema request.
 *
 * This used to GET `/api/registers/{register}/schemas/{schema}`, which does
 * not exist: OpenRegister routes `/api/registers/{id}/schemas` (list) and
 * `/api/schemas/{id}` (flat), and the only nested per-schema route is
 * `.../import-template`. Verified against the running instance — that URL
 * 404s for slugs AND for numeric ids. Because the failure was swallowed by
 * `if (!response.ok) return {}`, every field-mapping dropdown backed by this
 * function (WikiPageEditor content/title/sidebar fields, IndexPageEditor,
 * LogsPageEditor, MapPageEditor lat/lng) silently rendered with nothing but
 * its placeholder option. The Vitest suites all stub this composable, so
 * none of them could see it.
 *
 * The list endpoint already returns each schema's `properties` inline (see
 * OpenRegister `Schema::jsonSerialize`, and the same assumption
 * `buildDataSources` below already relies on), so resolving there is both
 * correct and one request instead of two. Matching within the register also
 * disambiguates schema slugs, which are NOT globally unique — this instance
 * carries several registers holding a `hello-world-production-hello-message`.
 *
 * @param {string} register - register slug or id.
 * @param {string} schema - schema slug or id.
 * @return {Promise<object>} - properties map (empty object on failure).
 */
async function fetchSchemaProperties(register, schema) {
	if (!register || !schema) {
		return {}
	}
	const schemas = await fetchSchemas(register)
	const match = schemas.find((entry) => isSchemaNamed(entry, schema))
	return (match && match.properties) || {}
}

/**
 * Whether a schema entry is the schema named by slug or id.
 *
 * @param {?object} entry - a schema from the register's list.
 * @param {string} schema - schema slug or id.
 * @return {boolean}
 */
function isSchemaNamed(entry, schema) {
	return (
		Boolean(entry)
		&& (String(entry.slug) === String(schema)
			|| String(entry.id) === String(schema))
	)
}

/**
 * The key a register entry is known by: its slug, else its id.
 *
 * @param {?object} entry - a register entry.
 * @return {(string|number|undefined)}
 */
function registerKey(entry) {
	return entry && (entry.slug || entry.id)
}

/**
 * Order the register list for the picker. Without bindings only the per-app
 * register is hoisted (byte-identical to the pre-existing behaviour); with
 * bindings the list is tiered and the bound entries labelled.
 *
 * @param {Array<object>} list - the registers, in OR's order.
 * @param {{perApp: string, bindings: Array<object>}} hoist - the per-app register and the dataRegisters bindings.
 * @return {Array<object>}
 */
function orderRegisters(list, hoist) {
	if (hoist.bindings.length === 0) {
		return hoist.perApp ? perAppFirst(list, hoist.perApp) : list
	}
	return tieredRegisters(list, hoist)
}

/**
 * The list with the per-app register moved to the front.
 *
 * @param {Array<object>} list - the registers.
 * @param {string} perApp - the per-app register.
 * @return {Array<object>} - a sorted copy.
 */
function perAppFirst(list, perApp) {
	return [...list].sort((a, b) => {
		if ((a.slug || a.id) === perApp) return -1
		if ((b.slug || b.id) === perApp) return 1
		return 0
	})
}

/**
 * Tier 0: per-app register. Tier 1: dataRegisters bindings, in declaration
 * order, labelled with `binding.label ?? binding.register`. Tier 2: everything
 * else, in OR's order.
 *
 * @param {Array<object>} list - the registers.
 * @param {{perApp: string, bindings: Array<object>}} hoist - the per-app register and the dataRegisters bindings.
 * @return {Array<object>}
 */
function tieredRegisters(list, hoist) {
	const labels = bindingLabels(hoist.bindings)
	const tiers = {
		perApp: hoist.perApp,
		declarationOrder: bindingOrder(hoist.bindings),
	}
	const indexed = list.map((entry, originalIndex) => ({
		entry: labelledEntry(entry, labels),
		originalIndex,
	}))
	indexed.sort(tieredComparator(tiers))
	return indexed.map((i) => i.entry)
}

/**
 * Map<registerSlug, label> — label ?? register per design.md.
 *
 * @param {Array<object>} bindings - the dataRegisters bindings.
 * @return {Map<string, string>}
 */
function bindingLabels(bindings) {
	const labelByRegister = new Map()
	bindings.forEach((binding) => {
		if (binding && binding.register) {
			labelByRegister.set(binding.register, binding.label ?? binding.register)
		}
	})
	return labelByRegister
}

/**
 * Declaration order of each binding, for the "matching entries, in the order
 * the Application declared them" tier.
 *
 * @param {Array<object>} bindings - the dataRegisters bindings.
 * @return {Map<string, number>}
 */
function bindingOrder(bindings) {
	const declarationOrder = new Map()
	bindings.forEach((binding, index) => {
		if (binding && binding.register && !declarationOrder.has(binding.register)) {
			declarationOrder.set(binding.register, index)
		}
	})
	return declarationOrder
}

/**
 * The entry with its binding label, when a binding names it.
 *
 * @param {object} entry - a register entry.
 * @param {Map<string, string>} labels - the binding labels.
 * @return {object}
 */
function labelledEntry(entry, labels) {
	const key = registerKey(entry)
	if (key && labels.has(key)) {
		return { ...entry, label: labels.get(key) }
	}
	return entry
}

/**
 * The tier of a register entry: 0 per-app, 1 bound, 2 other.
 *
 * @param {object} entry - a register entry.
 * @param {{perApp: string, declarationOrder: Map<string, number>}} tiers - the tier inputs.
 * @return {number}
 */
function registerTier(entry, tiers) {
	const key = registerKey(entry)
	if (tiers.perApp && key === tiers.perApp) {
		return 0
	}
	if (key && tiers.declarationOrder.has(key)) {
		return 1
	}
	return 2
}

/**
 * Compare indexed entries by tier; bound entries by declaration order, the
 * others keep their original relative order.
 *
 * @param {{perApp: string, declarationOrder: Map<string, number>}} tiers - the tier inputs.
 * @return {function({entry: object, originalIndex: number}, {entry: object, originalIndex: number}): number}
 */
function tieredComparator(tiers) {
	return (a, b) => {
		const tierA = registerTier(a.entry, tiers)
		const tierB = registerTier(b.entry, tiers)
		if (tierA !== tierB) {
			return tierA - tierB
		}
		if (tierA === 1) {
			return (
				declarationIndex(a.entry, tiers) - declarationIndex(b.entry, tiers)
			)
		}
		// Tiers 0 (singleton) and 2 keep the original relative order.
		return a.originalIndex - b.originalIndex
	}
}

/**
 * The declaration index of a bound register entry.
 *
 * @param {object} entry - a bound register entry.
 * @param {{declarationOrder: Map<string, number>}} tiers - the tier inputs.
 * @return {number}
 */
function declarationIndex(entry, tiers) {
	return tiers.declarationOrder.get(entry.slug || entry.id)
}

/**
 * The register slugs to fan schema requests out over: the non-empty scope
 * entries, or every register when no scope is given.
 *
 * @param {Array<object>} registers - the registers.
 * @param {?string[]} scope - register slugs, from registerScope().
 * @return {Array<object>}
 */
function registersInScope(registers, scope) {
	const wanted =
		Array.isArray(scope) && scope.length ? scope.filter(Boolean) : null
	return wanted
		? registers.filter((r) => wanted.includes(r.slug || r.id))
		: registers
}

/**
 * One register as a data source: its schemas as options with their columns.
 *
 * @param {object} register - a register entry.
 * @return {Promise<{value: string, label: string, schemas: Array<object>}>}
 */
async function dataSourceOf(register) {
	const registerSlug = register.slug || register.id
	const schemas = await fetchSchemas(registerSlug)
	return {
		value: registerSlug,
		label: register.title || registerSlug,
		schemas: (Array.isArray(schemas) ? schemas : []).map(schemaOption),
	}
}

/**
 * A schema as a data-source option.
 *
 * @param {object} s - a schema from the register's list.
 * @return {{value: string, label: string, columns: string[]}}
 */
function schemaOption(s) {
	return {
		value: s.slug || s.id,
		label: s.title || s.slug || s.id,
		columns: schemaColumns(s),
	}
}

/**
 * The property names of a schema, as column names.
 *
 * @param {?object} s - a schema.
 * @return {string[]}
 */
function schemaColumns(s) {
	return Object.keys((s && s.properties) || {})
}

/**
 * Fetch helpers for the register / schema pickers used by IndexPageEditor
 * and DetailPageEditor. The composable returns four async functions; the
 * caller stores the results in component data (Options API) so this stays
 * a pure data-flow helper with no Vue state-binding magic.
 *
 * @param {object} [opts] - Options.
 * @param {string} [opts.appSlug] - Current Application slug.
 * @param {string|(function(): string)} [opts.appRegister] - The app's own register, as
 *   read off its ApplicationVersion (`services/appRegister.js`), or a getter
 *   returning it (it usually resolves after the picker is built). Hoisted to
 *   the top of the register list. Never rebuilt from the slug: the bare
 *   `openbuild-{slug}` register does not exist for wizard-made apps.
 * @param {Array<{register: string, label?: string}>} [opts.dataRegisters] -
 *   The Application's declared shared data-register bindings
 *   (`Application.dataRegisters`, data-registers-schema-declaration). When
 *   set, `fetchRegisters()` labels matching entries with
 *   `binding.label ?? binding.register` and hoists them after the per-app
 *   register. Absent/empty is a no-op — `fetchRegisters()` then returns
 *   output byte-identical to the pre-existing (perApp-only) behaviour.
 * @return {object} - { fetchRegisters, fetchSchemas, fetchSchemaProperties,
 *   resolveAppRegister }.
 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-frontend-foundation/tasks.md#task-1
 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-1.1
 */
export function useRegisterPicker(opts = {}) {
	const appRegister = opts.appRegister || ''
	const dataRegisters = Array.isArray(opts.dataRegisters) ? opts.dataRegisters : []

	/**
	 * The app's own register, as handed in by the caller.
	 *
	 * @return {string} - the register slug, or '' while it is unknown.
	 */
	function resolveAppRegister() {
		const value = typeof appRegister === 'function' ? appRegister() : appRegister
		return typeof value === 'string' ? value : ''
	}

	/**
	 * Fetch the list of registers available to the page editor. When the
	 * current Application has a slug, the per-app register is hoisted to
	 * the top so picker UX defaults to the right namespace. When the
	 * Application declares `dataRegisters` bindings (design.md Decision 1),
	 * matching entries are labelled with `binding.label ?? binding.register`
	 * and hoisted immediately after the per-app register, in declaration
	 * order; every other entry keeps OR's original relative order.
	 *
	 * @return {Promise<Array>} - registers list.
	 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-1.1
	 */
	async function fetchRegisters() {
		try {
			const list = await fetchList(
				generateUrl('/apps/openregister/api/registers'),
			)
			if (!Array.isArray(list)) {
				return []
			}
			return orderRegisters(list, {
				perApp: resolveAppRegister(),
				bindings: dataRegisters,
			})
		} catch {
			return []
		}
	}

	/**
	 * Build the `dataSources` object consumed by the library's page-config /
	 * edit-pages modals (CnAppRoot's `dataSourcesLoader`). Its presence flips the
	 * Register / Schema / Columns fields from free-text slug inputs to searchable
	 * NcSelect dropdowns.
	 *
	 * The schemas endpoint returns each schema's `properties` inline (see
	 * OpenRegister `Schema::jsonSerialize`), so column names come for free from
	 * the property keys — no extra per-schema request.
	 *
	 * @param {string[]} [scope] - Register slugs to fan schema requests out over,
	 *   from `registerScope(...)`. Without it EVERY register on the instance is
	 *   queried, one schema request each — dozens on a populated instance. The
	 *   pages editor only ever needs a handful, so its hosts pass an explicit scope.
	 * @return {Promise<{registers: Array<{value: string, label: string,
	 *   schemas: Array<{value: string, label: string, columns: string[]}>}>}>}
	 *   - the data-sources map (empty `registers` on failure).
	 */
	async function fetchDataSources(scope = null) {
		const registers = await fetchRegisters()
		if (!Array.isArray(registers) || registers.length === 0) {
			return { registers: [] }
		}
		const mapped = await Promise.all(
			registersInScope(registers, scope).map((register) =>
				dataSourceOf(register),
			),
		)
		return { registers: mapped }
	}

	return {
		fetchRegisters,
		fetchSchemas,
		fetchSchemaProperties,
		fetchDataSources,
		resolveAppRegister,
	}
}
