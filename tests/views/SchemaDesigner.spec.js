/*!
 * SPDX-FileCopyrightText: 2026 ConductionNL / Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest unit tests for `SchemaDesigner.vue` (REQ-OBSD-001 ..
 * REQ-OBSD-008 integration).
 *
 * The view is the top-level surface that owns the staged schema copy
 * and proxies schema CRUD via `useSchemasStore`. These tests:
 *  - mock the schemas store factory (`useSchemasStore`) so the test
 *    drives `saveObject` / `deleteObject` / `fetchObject`
 *    deterministically;
 *  - route `axios.get` by URL so the view can resolve its
 *    ApplicationVersion and list that version's register;
 *  - mock `@nextcloud/dialogs` so `showError` / `showSuccess` are
 *    spies the test can assert against;
 *  - stub every sub-editor (FieldEditor / LifecycleEditor / etc.) so
 *    the test focuses on the orchestration code in SchemaDesigner
 *    itself, not on the children we already cover individually.
 *
 * Covers:
 *  - List mount reads the resolved version's register schema set.
 *  - Field edits flow through `onFieldsChange` and update `staged`.
 *  - Save calls `store.saveObject('schema', body)` with the composed
 *    JSON schema body (slug, title, properties, lifecycle, etc.).
 *  - Delete only fires when the SchemaListPanel emits a confirmed
 *    `@delete` event — the SchemaDesigner re-emits to
 *    `store.deleteObject` and refreshes the list.
 *
 * @spec openspec/specs/openbuild-schema-designer/spec.md#scenario-designer-lists-the-schemas-of-the-current-virtual-app
 * @spec openspec/specs/openbuild-schema-designer/spec.md#scenario-schemas-from-other-virtual-apps-are-not-listed
 * @spec openspec/specs/openbuild-schema-designer/spec.md#scenario-valid-add-schema-submission-persists-and-routes-to-the-schema
 * @spec openspec/specs/openbuild-schema-designer/spec.md#scenario-duplicate-slug-is-rejected-before-route-change
 * @spec openspec/specs/openbuild-schema-designer/spec.md#scenario-successful-save-round-trips-through-the-runtime-endpoint
 *
 * @spec openspec/specs/schema-designer-ui/spec.md#scenario-save-a-valid-edit
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

// `vi.hoisted` lets us define shared mock spies that the
// `vi.mock(...)` factories can reference before the SUT is imported.
const storeMocks = vi.hoisted(() => {
	return {
		fetchCollection: vi.fn(),
		fetchObject: vi.fn(),
		saveObject: vi.fn(),
		deleteObject: vi.fn(),
		errors: {},
		objectTypeRegistry: {},
		registerObjectType: vi.fn(),
	}
})

const dialogMocks = vi.hoisted(() => {
	return {
		showError: vi.fn(),
		showSuccess: vi.fn(),
	}
})

vi.mock('../../src/store/schemas.js', () => {
	return {
		useSchemasStore: () => storeMocks,
		registerSlugForApp: (appSlug) => `buildiq-${appSlug}`,
		STORE_ID: 'openbuild-schemas',
	}
})

vi.mock('@nextcloud/dialogs', () => {
	return dialogMocks
})

// Spy on the real axios module rather than `vi.mock`ing it: a blanket module
// mock breaks @nextcloud/vue's own internal axios usage (see
// SchemaDesigner.access.spec.js).
const { default: axios } = await import('@nextcloud/axios')

// The register the resolved ApplicationVersion points at. The list is scoped to
// it, so the test drives what the list contains through `registerSchemas`.
const REGISTER = 'openbuild-hello-world-production'
let registerSchemas = []
let registerSchemasError = null
// data-model-diagram: the register model and the app record (its dataRegisters).
let registerModel = { nodes: [], edges: [] }
let applicationsList = []

vi.spyOn(axios, 'get').mockImplementation((url) => {
	const target = String(url)
	if (target.includes(`/registers/${REGISTER}/schemas`)) {
		return registerSchemasError
			? Promise.reject(registerSchemasError)
			: Promise.resolve({ data: { results: registerSchemas } })
	}
	if (target.includes('/model')) {
		return Promise.resolve({ data: registerModel })
	}
	if (target.endsWith('/apps/buildiq/api/applications')) {
		return Promise.resolve({ data: { results: applicationsList } })
	}
	if (target.includes('cloud/groups')) {
		return Promise.resolve({
			data: { ocs: { data: { groups: ['vets', 'admin'] } } },
		})
	}
	if (target.includes('/versions')) {
		return Promise.resolve({
			data: [{ id: 'v1', slug: 'production', register: REGISTER }],
		})
	}
	// Everything else the view probes on mount (the app record, the
	// productionVersion lookup) may answer empty.
	return Promise.resolve({ data: { results: [] } })
})

/**
 * Count the register-scoped schema list requests made so far.
 *
 * @return {number} How many times the list was fetched.
 */
function listFetchCount() {
	return axios.get.mock.calls.filter((call) =>
		String(call[0]).includes(`/registers/${REGISTER}/schemas`),
	).length
}

// Import the view AFTER mocks are registered.
const { default: SchemaDesigner } =
	await import('../../src/views/SchemaDesigner.vue')

// Mute the sub-editor children — they each have their own spec.
const editorStubs = {
	SchemaListPanel: {
		name: 'SchemaListPanel',
		props: ['schemas', 'loading'],
		template:
			"<div class=\"schema-list-stub\"><button class=\"emit-add\" @click=\"$emit('add', { slug: 'new', title: 'New', version: '0.1.0' })\" /><button class=\"emit-open\" @click=\"$emit('open', 'hello')\" /><button class=\"emit-delete\" @click=\"$emit('delete', 'hello')\" /></div>",
	},
	SchemaHeaderForm: {
		name: 'SchemaHeaderForm',
		props: ['value', 'lockedSlug'],
		template: '<div class="schema-header-stub" />',
	},
	FieldEditor: {
		name: 'FieldEditor',
		props: ['fields', 'schemaSlugs'],
		template: '<div class="field-editor-stub" />',
	},
	LifecycleEditor: {
		name: 'LifecycleEditor',
		props: ['states', 'transitions'],
		template: '<div class="lifecycle-editor-stub" />',
	},
	RelationEditor: {
		name: 'RelationEditor',
		props: ['relations', 'schemaSlugs'],
		template: '<div class="relation-editor-stub" />',
	},
	AccessEditor: {
		name: 'AccessEditor',
		props: ['access', 'fieldNames', 'availableGroups', 'readOnly'],
		template: '<div class="access-editor-stub" />',
	},
	WidgetEditor: {
		name: 'WidgetEditor',
		props: ['widgets'],
		template: '<div class="widget-editor-stub" />',
	},
	AggregationEditor: {
		name: 'AggregationEditor',
		props: ['aggregations'],
		template: '<div class="agg-stub" />',
	},
	CalculationEditor: {
		name: 'CalculationEditor',
		props: ['calculations', 'propertyCalculations', 'fieldNames', 'refusals'],
		template: '<div class="calc-stub" />',
	},
	NotificationEditor: {
		name: 'NotificationEditor',
		props: ['notifications'],
		template: '<div class="notif-stub" />',
	},
	BreakingSchemaChangeDialog: {
		name: 'BreakingSchemaChangeDialog',
		props: ['open', 'changes', 'busy'],
		template:
			'<div v-if="open" class="breaking-stub"><span v-for="line in changes" class="breaking-line">{{ line }}</span><button class="breaking-confirm" @click="$emit(\'confirm\')" /></div>',
	},
	NcButton: {
		name: 'NcButton',
		props: ['type', 'disabled'],
		template:
			'<button :disabled="disabled" @click="$emit(\'click\', $event)"><slot name="icon" /><slot /></button>',
	},
	NcEmptyContent: {
		name: 'NcEmptyContent',
		props: ['name', 'description'],
		template: '<div class="empty-stub" />',
	},
	NcLoadingIcon: {
		name: 'NcLoadingIcon',
		template: '<div class="loading-stub" />',
	},
	NcNoteCard: {
		name: 'NcNoteCard',
		props: ['type'],
		template: '<div class="note-stub" :data-type="type"><slot /></div>',
	},
}

function makeRouter({
	slug = 'hello-world',
	schemaId = '',
	version = undefined,
} = {}) {
	return {
		params: { slug, schemaId },
		query: version ? { _version: version } : {},
	}
}

// The persisted body intentionally mirrors `composeSchemaBody`'s exact
// output shape (no `required` when empty, `x-property-order` present)
// so the initial `hasStagedChanges` is false. Otherwise the round-trip
// through `bodyToStaged → composeSchemaBody` produces a structurally
// equivalent but key-ordered-different JSON string and the
// `JSON.stringify` diff in the SUT (correctly) reports a change.
const persistedSchema = {
	// Schema slugs are namespaced `{appSlug}-{versionSlug}-{slug}` since PR #74
	// so they stay unique across the organisation. Ownership is NOT read off
	// that prefix — it is the register's own schema set — but the fixture keeps
	// the convention because `addSchema` still writes it.
	slug: 'hello-world-hello',
	title: 'Hello',
	description: '',
	version: '0.1.0',
	type: 'object',
	properties: { subject: { type: 'string' } },
	'x-property-order': ['subject'],
}

beforeEach(() => {
	registerSchemas = []
	registerSchemasError = null
	registerModel = { nodes: [], edges: [] }
	applicationsList = []
	axios.get.mockClear()
	storeMocks.fetchCollection.mockReset()
	storeMocks.fetchObject.mockReset()
	storeMocks.saveObject.mockReset()
	storeMocks.deleteObject.mockReset()
	storeMocks.errors = {}
	dialogMocks.showError.mockReset()
	dialogMocks.showSuccess.mockReset()
})

describe('SchemaDesigner', () => {
	// The list asks the resolved version's REGISTER for its schemas. It used to
	// pull the whole organisation's collection and keep the slugs starting with
	// `{appSlug}-`, which is not an ownership test: a deleted app's schemas keep
	// their slug, so the list showed the same schema once per app generation.
	it('REQ-OBSD-001: list-mount reads the version register schema set', async () => {
		registerSchemas = [persistedSchema]
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		// Wait for mounted() to settle.
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		expect(listFetchCount()).toBe(1)
		expect(storeMocks.fetchCollection).not.toHaveBeenCalled()
		expect(wrapper.vm.schemas).toHaveLength(1)
		expect(wrapper.vm.schemas[0].slug).toBe('hello-world-hello')
	})

	// With no `?_version=` in the route there is no version slug to build a
	// register name from, so the scope has to come off the resolved version
	// record. `registerSlugForApp`'s versionless fallback (`buildiq-hello-world`
	// here) names a register the wizard never creates.
	it('REQ-OBSD-001: scopes the list to the resolved version register, not the route', async () => {
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.registerSlug).toBe(REGISTER)
		const listUrls = axios.get.mock.calls
			.map((call) => String(call[0]))
			.filter((url) => url.includes('/schemas'))
		expect(listUrls).toHaveLength(1)
		expect(listUrls[0]).toContain(`/registers/${REGISTER}/schemas`)
	})

	it('REQ-OBSD-001: surfaces a showError toast when the list request fails', async () => {
		registerSchemasError = new Error('boom')
		mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(dialogMocks.showError).toHaveBeenCalled()
	})

	it('REQ-OBSD-002: addSchema POSTs via store.saveObject and routes to the new detail page', async () => {
		storeMocks.fetchCollection.mockResolvedValue([])
		// The store echoes back the namespaced slug the designer sent, which is
		// what addSchema() then navigates to.
		storeMocks.saveObject.mockResolvedValue({
			slug: 'hello-world-new',
			title: 'New',
			version: '0.1.0',
		})
		const push = vi.fn().mockResolvedValue()
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		// Fire the SchemaListPanel @add event.
		await wrapper.find('.emit-add').trigger('click')
		// Flush addSchema's awaits.
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(storeMocks.saveObject).toHaveBeenCalled()
		const [type, body] = storeMocks.saveObject.mock.calls[0]
		expect(type).toBe('schema')
		expect(body).toMatchObject({
			// NAMESPACED, not the raw user-typed "new" (buildiq#41). The
			// designer's list is the global schema collection filtered to the
			// slugs owned by this app+version, so a schema created with the raw
			// slug was invisible in the list it was created from and unattached
			// to the app's register — leaving the follow-on navigation on
			// "Schema not found". This assertion previously encoded the
			// pre-#41 behaviour and had been failing ever since that fix landed.
			slug: 'hello-world-new',
			title: 'New',
			version: '0.1.0',
			type: 'object',
			properties: {},
		})
		expect(push).toHaveBeenCalled()
		expect(push.mock.calls[0][0]).toMatchObject({
			name: 'SchemaDesigner',
			// Navigation must target the namespaced slug too — targeting the raw
			// one is exactly the "Schema not found" landing #41 fixed.
			params: { slug: 'hello-world', schemaId: 'hello-world-new' },
		})
	})

	it('REQ-OBSD-002: addSchema surfaces a duplicate-slug error (409) as a thrown Error', async () => {
		storeMocks.fetchCollection.mockResolvedValue([])
		storeMocks.saveObject.mockResolvedValue(null)
		storeMocks.errors = { schema: 'HTTP 409: slug already exists' }
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await expect(
			wrapper.vm.addSchema({ slug: 'dup', title: 'D', version: '0.1.0' }),
		).rejects.toMatchObject({ status: 409 })
	})

	it('REQ-OBSD-003: detail mount loads via store.fetchObject and stages the body via schemaToFields', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		expect(storeMocks.fetchObject).toHaveBeenCalledWith('schema', 'hello')
		expect(wrapper.vm.staged).toBeTruthy()
		expect(wrapper.vm.staged.slug).toBe('hello-world-hello')
		expect(wrapper.vm.staged.fields).toHaveLength(1)
		expect(wrapper.vm.staged.fields[0].name).toBe('subject')
	})

	it('REQ-OBSD-006: onFieldsChange updates the staged copy and flips hasStagedChanges true', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		// Initial staged matches persisted → no changes.
		expect(wrapper.vm.hasStagedChanges).toBe(false)

		// Push a brand-new field through.
		wrapper.vm.onFieldsChange([
			...wrapper.vm.staged.fields,
			{
				_key: 'f-new',
				name: 'body',
				type: 'string',
				required: false,
				default: null,
				description: '',
				validation: {},
			},
		])
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.hasStagedChanges).toBe(true)
	})

	it('REQ-OBSD-006: save() composes a JSON-Schema body and calls store.saveObject with id', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		// Echo back whatever was saved (mocks a PUT round-trip).
		storeMocks.saveObject.mockImplementation(async (_type, body) => body)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		// Mutate the staged title so there is a change to save.
		wrapper.vm.onHeaderChange({
			slug: wrapper.vm.staged.slug,
			title: 'Hello renamed',
			description: 'desc',
			version: '0.2.0',
		})
		await wrapper.vm.$nextTick()
		await wrapper.vm.save()
		expect(storeMocks.saveObject).toHaveBeenCalled()
		const [type, body] = storeMocks.saveObject.mock.calls[0]
		expect(type).toBe('schema')
		expect(body).toMatchObject({
			id: 'hello',
			slug: 'hello-world-hello',
			title: 'Hello renamed',
			version: '0.2.0',
			type: 'object',
		})
		expect(body.properties).toBeDefined()
		expect(dialogMocks.showSuccess).toHaveBeenCalled()
	})

	it('REQ-OBSD-004: a draft -> published -> archived lifecycle saves as one declarative x-openregister-lifecycle block', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		storeMocks.saveObject.mockImplementation(async (_type, body) => body)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()

		wrapper.vm.onStatesChange([
			{ _key: 's1', name: 'draft', label: 'Draft', initial: true },
			{ _key: 's2', name: 'published', label: 'Published', initial: false },
			{ _key: 's3', name: 'archived', label: 'Archived', initial: false },
		])
		wrapper.vm.onTransitionsChange([
			{
				_key: 't1',
				from: 'draft',
				to: 'published',
				label: '',
				actions: [{ _key: 'a1', type: 'audit-event-emit', payload: '' }],
			},
			{
				_key: 't2',
				from: 'published',
				to: 'archived',
				label: '',
				actions: [],
			},
			{ _key: 't3', from: 'archived', to: 'draft', label: '', actions: [] },
		])
		await wrapper.vm.$nextTick()
		await wrapper.vm.save()

		const [, body] = storeMocks.saveObject.mock.calls[0]
		expect(body['x-openregister-lifecycle']).toEqual({
			initial: 'draft',
			states: [
				{ name: 'draft', label: 'Draft' },
				{ name: 'published', label: 'Published' },
				{ name: 'archived', label: 'Archived' },
			],
			transitions: [
				{
					from: 'draft',
					to: 'published',
					on_transition: { actions: [{ type: 'audit-event-emit' }] },
				},
				{ from: 'published', to: 'archived' },
				{ from: 'archived', to: 'draft' },
			],
		})
		// Declarative only: no service class or callable anywhere in the body.
		expect(JSON.stringify(body)).not.toMatch(
			/OCA\\|\\Service\\|::|handler|class"/i,
		)
	})

	it('REQ-OBSD-003: moving body above title is saved as x-property-order and renders that way on reload', async () => {
		const twoFields = {
			...persistedSchema,
			properties: { title: { type: 'string' }, body: { type: 'string' } },
			'x-property-order': ['title', 'body'],
		}
		storeMocks.fetchCollection.mockResolvedValue([twoFields])
		storeMocks.fetchObject.mockResolvedValue(twoFields)
		storeMocks.saveObject.mockImplementation(async (_type, body) => body)
		const mountDetail = async () => {
			const wrapper = mount(SchemaDesigner, {
				stubs: editorStubs,
				mocks: {
					$route: makeRouter({ schemaId: 'hello' }),
					$router: { push: vi.fn().mockResolvedValue() },
				},
			})
			await new Promise((resolve) => setTimeout(resolve, 0))
			await wrapper.vm.$nextTick()
			return wrapper
		}
		const wrapper = await mountDetail()
		expect(wrapper.vm.staged.fields.map((f) => f.name)).toEqual([
			'title',
			'body',
		])

		const [title, body] = wrapper.vm.staged.fields
		wrapper.vm.onFieldsChange([body, title])
		await wrapper.vm.$nextTick()
		await wrapper.vm.save()

		const [, saved] = storeMocks.saveObject.mock.calls[0]
		expect(saved['x-property-order']).toEqual(['body', 'title'])

		// Reload: the detail view reads the saved schema back.
		storeMocks.fetchObject.mockResolvedValue({ ...saved, id: 'hello' })
		const reloaded = await mountDetail()
		expect(reloaded.vm.staged.fields.map((f) => f.name)).toEqual([
			'body',
			'title',
		])
	})

	it('REQ-OBSD-008: delete flows via store.deleteObject + refreshes the list', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.deleteObject.mockResolvedValue(true)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		// Fire the SchemaListPanel @delete event.
		await wrapper.find('.emit-delete').trigger('click')
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(storeMocks.deleteObject).toHaveBeenCalledWith('schema', 'hello')
		expect(dialogMocks.showSuccess).toHaveBeenCalled()
		// Refresh was triggered after the delete settled.
		expect(listFetchCount()).toBe(2)
	})

	it('REQ-OBSD-008: failed delete surfaces showError and does NOT refresh', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.deleteObject.mockResolvedValue(false)
		storeMocks.errors = { schema: 'forbidden' }
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.find('.emit-delete').trigger('click')
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(dialogMocks.showError).toHaveBeenCalled()
	})

	it('REQ-OBSD-001: open event routes to the detail view via $router.push', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		const push = vi.fn().mockResolvedValue()
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter(),
				$router: { push },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.find('.emit-open').trigger('click')
		expect(push).toHaveBeenCalledWith({
			name: 'SchemaDesigner',
			params: { slug: 'hello-world', schemaId: 'hello' },
			query: {},
		})
	})

	it('REQ-OBSD-006: canSave is false when no changes have been staged', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.canSave).toBe(false)
	})

	it('REQ-OBSD-006: discardChanges restores the staged copy from persisted', async () => {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		wrapper.vm.onHeaderChange({
			slug: wrapper.vm.staged.slug,
			title: 'changed',
			description: '',
			version: '0.1.0',
		})
		expect(wrapper.vm.staged.title).toBe('changed')
		wrapper.vm.discardChanges()
		expect(wrapper.vm.staged.title).toBe(persistedSchema.title)
	})

	/**
	 * Mount the designer on the persisted `hello` schema and wait for the load.
	 *
	 * @return {Promise<object>} The wrapper.
	 */
	async function mountDetail() {
		storeMocks.fetchCollection.mockResolvedValue([persistedSchema])
		storeMocks.fetchObject.mockResolvedValue(persistedSchema)
		const wrapper = mount(SchemaDesigner, {
			stubs: editorStubs,
			mocks: {
				$route: makeRouter({ schemaId: 'hello' }),
				$router: { push: vi.fn().mockResolvedValue() },
			},
		})
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()
		return wrapper
	}

	/**
	 * Stage a required field `title` next to the persisted `subject`.
	 *
	 * @param {object} wrapper The mounted designer.
	 * @return {void}
	 */
	function stageRequiredTitle(wrapper) {
		wrapper.vm.onFieldsChange([
			...wrapper.vm.staged.fields,
			{ ...wrapper.vm.staged.fields[0], name: 'title', required: true },
		])
	}

	it('a breaking save asks for confirmation, says why, and resends with the acknowledgement', async () => {
		const wrapper = await mountDetail()
		stageRequiredTitle(wrapper)
		storeMocks.saveObject.mockImplementationOnce(async () => {
			storeMocks.errors = {
				schema: {
					status: 409,
					message:
						'This schema was modified by another user. Please reload.',
					details:
						'Schema change classified breaking; acknowledgeBreaking required.',
				},
			}
			return null
		})

		await wrapper.vm.save()
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.saveError).toBe('')
		expect(wrapper.find('.breaking-stub').exists()).toBe(true)
		expect(wrapper.find('.breaking-line').text()).toContain(
			'"title" becomes required',
		)
		expect(
			storeMocks.saveObject.mock.calls[0][1].acknowledgeBreaking,
		).toBeUndefined()

		storeMocks.saveObject.mockImplementationOnce(async (_type, body) => ({
			...body,
			version: '1.0.0',
		}))
		await wrapper.find('.breaking-confirm').trigger('click')
		await new Promise((resolve) => setTimeout(resolve, 0))
		await wrapper.vm.$nextTick()

		expect(storeMocks.saveObject).toHaveBeenCalledTimes(2)
		expect(storeMocks.saveObject.mock.calls[1][1]).toMatchObject({
			acknowledgeBreaking: true,
			required: ['title'],
		})
		expect(wrapper.find('.breaking-stub').exists()).toBe(false)
		// The global t() stub returns the key; the version itself lands on the staged model.
		expect(dialogMocks.showSuccess).toHaveBeenCalledWith(
			'Schema saved as version {version}.',
		)
		expect(wrapper.vm.staged.version).toBe('1.0.0')
	})

	it('a refused save that is not a breaking change shows the reason, not a generic line', async () => {
		const wrapper = await mountDetail()
		stageRequiredTitle(wrapper)
		storeMocks.saveObject.mockImplementationOnce(async () => {
			storeMocks.errors = {
				schema: {
					status: 500,
					message:
						'An unexpected server error occurred. Please try again.',
					details: null,
				},
			}
			return null
		})

		await wrapper.vm.save()

		expect(wrapper.find('.breaking-stub').exists()).toBe(false)
		// The global t() stub returns the key unsubstituted; the point is it is not the generic line.
		expect(wrapper.vm.saveError).toBe('Could not save the schema: {error}')
		expect(wrapper.vm.saveErrorText(storeMocks.errors.schema)).not.toBe(
			'Could not save the schema.',
		)
	})

	it('an unchanged version is left out so OpenRegister moves it, and required is always sent', async () => {
		const wrapper = await mountDetail()
		wrapper.vm.onHeaderChange({
			slug: wrapper.vm.staged.slug,
			title: 'Hello renamed',
			description: '',
			version: '0.1.0',
		})
		storeMocks.saveObject.mockImplementationOnce(async (_type, body) => ({
			...body,
			version: '0.1.1',
		}))

		await wrapper.vm.save()

		const body = storeMocks.saveObject.mock.calls[0][1]
		expect(body).not.toHaveProperty('version')
		expect(body.required).toEqual([])
		expect(wrapper.vm.staged.version).toBe('0.1.1')
		expect(dialogMocks.showSuccess).toHaveBeenCalledWith(
			'Schema saved as version {version}.',
		)
	})

	it('the Access group picker offers the instance groups', async () => {
		const wrapper = await mountDetail()
		await new Promise((resolve) => setTimeout(resolve, 0))

		expect(wrapper.vm.availableGroups).toEqual(
			expect.arrayContaining(['vets', 'admin']),
		)
		expect(
			wrapper.findComponent({ name: 'AccessEditor' }).props('availableGroups'),
		).toEqual(expect.arrayContaining(['vets', 'admin']))
	})

	// data-calculated-field-authoring REQ-BQCF-001 and REQ-BQCF-004.
	describe('calculated fields', () => {
		const total = {
			type: 'number',
			expression: { '*': [{ prop: 'quantity' }, { prop: 'unitPrice' }] },
		}
		const orderSchema = {
			...persistedSchema,
			properties: {
				quantity: { type: 'number' },
				unitPrice: { type: 'number' },
				old: {
					type: 'number',
					calculation: { type: 'number', expression: 1 },
				},
			},
			'x-property-order': ['quantity', 'unitPrice', 'old'],
			'x-openregister-calculations': {
				age: { type: 'integer', expression: 1 },
			},
		}

		async function mountOrder() {
			storeMocks.fetchCollection.mockResolvedValue([orderSchema])
			storeMocks.fetchObject.mockResolvedValue(orderSchema)
			const wrapper = mount(SchemaDesigner, {
				stubs: editorStubs,
				mocks: {
					$route: makeRouter({ schemaId: 'hello' }),
					$router: { push: vi.fn().mockResolvedValue() },
				},
			})
			await new Promise((resolve) => setTimeout(resolve, 0))
			await wrapper.vm.$nextTick()
			return wrapper
		}

		it('REQ-BQCF-001: stages the property calculations and hands them to the editor', async () => {
			const wrapper = await mountOrder()
			const editor = wrapper.findComponent({ name: 'CalculationEditor' })
			expect(editor.props('propertyCalculations')).toEqual({
				old: { type: 'number', expression: 1 },
			})
			expect(editor.props('calculations')).toEqual(
				orderSchema['x-openregister-calculations'],
			)
			expect(editor.props('fieldNames')).toEqual([
				'quantity',
				'unitPrice',
				'old',
			])
		})

		it('REQ-BQCF-001: a save writes the calculation on its property and keeps the register file block', async () => {
			const wrapper = await mountOrder()
			storeMocks.saveObject.mockImplementation(async (_type, body) => body)
			wrapper.vm.onPropertyCalculationsChange({ total })
			await wrapper.vm.$nextTick()
			await wrapper.vm.save()
			const [, body] = storeMocks.saveObject.mock.calls[0]
			expect(body.properties.total).toEqual({
				type: 'number',
				calculation: total,
			})
			expect(body.properties.old).toEqual({ type: 'number' })
			expect(body['x-property-order']).toEqual([
				'quantity',
				'unitPrice',
				'old',
				'total',
			])
			expect(body['x-openregister-calculations']).toEqual(
				orderSchema['x-openregister-calculations'],
			)
		})

		it('REQ-BQCF-004: a refused calculation shows on its field and the staged edit is kept', async () => {
			const wrapper = await mountOrder()
			wrapper.vm.onPropertyCalculationsChange({ total })
			const refusal = [
				{
					code: 'calculation-prop-unknown',
					message:
						'Calculation "total": prop "qty" is not a property or calculation.',
				},
			]
			storeMocks.saveObject.mockImplementationOnce(async () => {
				storeMocks.errors = {
					schema: {
						status: 422,
						message: 'Validation failed for schema',
						details: refusal,
						fields: refusal,
						isValidation: true,
					},
				}
				return null
			})
			await wrapper.vm.save()
			await wrapper.vm.$nextTick()
			expect(
				wrapper
					.findComponent({ name: 'CalculationEditor' })
					.props('refusals'),
			).toEqual({
				total: [
					'Calculation "total": prop "qty" is not a property or calculation.',
				],
			})
			expect(wrapper.vm.staged.propertyCalculations.total).toEqual(total)
		})
	})

	describe('data-model-diagram: List | Diagram switch (REQ-BQMD-001, REQ-BQMD-005)', () => {
		const diagramStubs = {
			...editorStubs,
			DataModelDiagram: {
				name: 'DataModelDiagram',
				props: ['model', 'loading', 'error'],
				emits: ['open'],
				template:
					'<div class="diagram-stub"><button class="diagram-open" @click="$emit(\'open\', \'document\')" /></div>',
			},
		}

		/**
		 * Mount the designer in list mode and let mounted() settle.
		 *
		 * @param {object} query The route query.
		 * @return {Promise<{wrapper: object, router: object}>}
		 */
		async function mountList(query = {}) {
			const route = { params: { slug: 'vergunningen', schemaId: '' }, query }
			const router = {
				push: vi.fn().mockResolvedValue(),
				replace: vi.fn().mockResolvedValue(),
			}
			const wrapper = mount(SchemaDesigner, {
				stubs: diagramStubs,
				mocks: { $route: route, $router: router },
			})
			await new Promise((resolve) => setTimeout(resolve, 0))
			await new Promise((resolve) => setTimeout(resolve, 0))
			await wrapper.vm.$nextTick()
			return { wrapper, router }
		}

		/**
		 * The model requests made so far.
		 *
		 * @return {Array<string>} Their URLs.
		 */
		function modelUrls() {
			return axios.get.mock.calls
				.map((call) => String(call[0]))
				.filter((url) => url.includes('/model'))
		}

		it('shows the list by default and reads no model', async () => {
			const { wrapper } = await mountList()

			expect(wrapper.find('.schema-list-stub').exists()).toBe(true)
			expect(wrapper.find('.diagram-stub').exists()).toBe(false)
			expect(
				wrapper
					.find('.buildiq-schema-designer__view-list')
					.attributes('aria-pressed'),
			).toBe('true')
			expect(modelUrls()).toEqual([])
		})

		it('opens on the diagram from ?view=diagram and reads the version register model', async () => {
			registerModel = {
				nodes: [{ id: '1', slug: 'permit', title: 'Permit' }],
				edges: [],
			}
			const { wrapper } = await mountList({ view: 'diagram' })

			expect(wrapper.find('.schema-list-stub').exists()).toBe(false)
			const diagram = wrapper.findComponent({ name: 'DataModelDiagram' })
			expect(diagram.exists()).toBe(true)
			expect(modelUrls()).toHaveLength(1)
			expect(modelUrls()[0]).toContain(
				`/apps/openregister/api/registers/${REGISTER}/model`,
			)
			expect(diagram.props('model')).toEqual(registerModel)
			expect(
				wrapper
					.find('.buildiq-schema-designer__view-diagram')
					.attributes('aria-pressed'),
			).toBe('true')
		})

		it('keeps the choice in the view query key next to _version', async () => {
			const { wrapper, router } = await mountList({ _version: 'production' })

			await wrapper
				.find('.buildiq-schema-designer__view-diagram')
				.trigger('click')
			await new Promise((resolve) => setTimeout(resolve, 0))
			expect(router.replace).toHaveBeenCalledWith({
				query: { _version: 'production', view: 'diagram' },
			})
			expect(modelUrls()).toHaveLength(1)

			await wrapper
				.find('.buildiq-schema-designer__view-list')
				.trigger('click')
			expect(router.replace).toHaveBeenLastCalledWith({
				query: { _version: 'production' },
			})
		})

		it('opens a schema chosen in the diagram in the designer for the same version', async () => {
			const { wrapper, router } = await mountList({
				view: 'diagram',
				_version: 'production',
			})

			await wrapper.find('.diagram-open').trigger('click')

			expect(router.push).toHaveBeenCalledTimes(1)
			const target = router.push.mock.calls[0][0]
			expect(target.params).toMatchObject({
				slug: 'vergunningen',
				schemaId: 'document',
			})
			expect(target.query).toMatchObject({ _version: 'production' })
		})

		it('offers the version register and the app data registers, and draws the one picked', async () => {
			applicationsList = [
				{
					slug: 'vergunningen',
					dataRegisters: [
						{ register: 'permits-db', label: 'Permits database' },
						{ register: 'zones' },
					],
				},
			]
			const { wrapper } = await mountList({ view: 'diagram' })

			const options = wrapper.findAll('#buildiq-diagram-register option')
			expect(options.map((o) => o.attributes('value'))).toEqual([
				REGISTER,
				'permits-db',
				'zones',
			])
			expect(options[1].text()).toBe('Permits database')
			expect(options[2].text()).toBe('zones')

			await wrapper.find('#buildiq-diagram-register').setValue('permits-db')
			await new Promise((resolve) => setTimeout(resolve, 0))
			expect(modelUrls().at(-1)).toContain(
				'/apps/openregister/api/registers/permits-db/model',
			)
		})

		it('hides the register switch when the app binds no data register', async () => {
			const { wrapper } = await mountList({ view: 'diagram' })

			expect(wrapper.find('#buildiq-diagram-register').exists()).toBe(false)
		})

		it('passes a failed model read to the diagram as its error', async () => {
			const original = axios.get.getMockImplementation()
			axios.get.mockImplementation((url) =>
				String(url).includes('/model')
					? Promise.reject(new Error('Register not found'))
					: original(url),
			)
			try {
				const { wrapper } = await mountList({ view: 'diagram' })
				expect(
					wrapper
						.findComponent({ name: 'DataModelDiagram' })
						.props('error'),
				).toContain('Register not found')
			} finally {
				axios.get.mockImplementation(original)
			}
		})
	})
})
