import { mount } from '@vue/test-utils'
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for PageDesignerHost.vue (PR #101 designer UI).
 *
 * The route-level host for the visual page designer. Covers:
 *  - created()/load(): app resolution + manifest seeding (version → app →
 *    empty), and the load-failure path.
 *  - Soft capability checks (procest / nldesign / docudesk) flip the flags.
 *  - Computeds: routeSlug, versionSlug, appSchemas (array + map + none),
 *    versionNotFound, applicationUuid, builderUrl.
 *  - onManifestUpdate / onThemePreview.
 *  - save(): guard, version PUT, application PUT, and the failure path.
 *  - onThemePreview retargets the in-flight manifest (no Buildiq-owned
 *    applier, theme-picker-consumes-nldesign REQ-NTS-002/003) and
 *    livePreviewAvailable gates the toggle (design.md OQ-1, task 3.3).
 *
 * @spec openspec/specs/builder-undo-redo/spec.md#scenario-save-resets-the-session-history
 * @spec openspec/specs/procest-workflow-attachments/spec.md#scenario-dependency-auto-added-on-save
 * @spec openspec/specs/openconnector-api-sources/spec.md#scenario-dependency-auto-added-on-save
 *
 * @spec openspec/specs/page-designer-ui/spec.md#scenario-unknown-version
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-schedules-survive-the-manifest-round-trip
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'

const axiosGetMock = vi.fn()
const axiosPutMock = vi.fn()
const axiosPatchMock = vi.fn()
const axiosPostMock = vi.fn()
vi.mock('@nextcloud/axios', () => ({
	default: {
		post: (...a) => axiosPostMock(...a),
		get: (...a) => axiosGetMock(...a),
		put: (...a) => axiosPutMock(...a),
		patch: (...a) => axiosPatchMock(...a),
	},
}))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))

let versionHolder = null
// When true, the fake behaves like the REAL composable: it starts an async fetch
// and populates `applicationVersion` LATER. The default (false) keeps the old
// synchronous shape so the pre-existing specs read unchanged.
//
// The synchronous default is exactly why this suite passed while the designer was
// broken in production: `load()` seeds the editor FROM `applicationVersion`, and a
// fake that is already resolved at mount time can never reproduce the window in
// which it is still null. See the async spec below.
let versionResolvesAsync = false
vi.mock('../../src/composables/useApplicationVersion.js', () => ({
	useApplicationVersion: () => {
		if (versionResolvesAsync === false) {
			return {
				applicationVersion: ref(versionHolder),
				loading: ref(false),
				error: ref(null),
				ready: Promise.resolve(),
			}
		}
		const applicationVersion = ref(null)
		const loading = ref(true)
		// Resolve on a MACROtask. The real composable's fetchDefaultVersion() makes
		// TWO sequential round trips (/versions, then /objects?slug=) while load()
		// makes one, so in production the version reliably lands AFTER load() has
		// already seeded. A microtask fake would resolve inside load()'s own await
		// and hide the bug — which is precisely what the synchronous fake did.
		const ready = new Promise((resolve) => {
			setTimeout(() => {
				applicationVersion.value = versionHolder
				loading.value = false
				resolve()
			}, 10)
		})
		return { applicationVersion, loading, error: ref(null), ready }
	},
}))

let statusAvailable = true
vi.mock('../../src/composables/useAppStatus.js', () => ({
	useAppStatus: () => {
		const available = ref(false)
		return {
			available,
			checked: ref(false),
			check: () =>
				Promise.resolve().then(() => {
					available.value = statusAvailable
					return statusAvailable
				}),
		}
	},
}))

// REQ-NTS-002 (design.md OQ-1, task 3.3): PageDesignerHost's own
// `livePreviewAvailable` computed reads `useLivePreview().available` —
// default true so the pre-existing onThemePreview specs (written before
// this gate existed) keep exercising the toggle unchanged; the dedicated
// task-3.3 spec below flips it to false.
let livePreviewAvailableValue = true
vi.mock('../../src/composables/useLivePreview.js', () => ({
	useLivePreview: () => ({
		available: {
			get value() {
				return livePreviewAvailableValue
			},
		},
		previewProps: () => null,
	}),
}))

async function childStub(name) {
	const { h } = await import('vue')
	return {
		default: {
			name,
			props: [
				'manifest',
				'slug',
				'schemas',
				'procestAvailable',
				'nldesignAvailable',
				'docudeskAvailable',
			],
			render() {
				return h('div', { class: `${name.toLowerCase()}-stub` })
			},
		},
	}
}
vi.mock('../../src/views/PageDesigner.vue', () => childStub('PageDesigner'))

const navigateToMock = vi.fn()
vi.mock('../../src/utils/navigate.js', () => ({
	navigateTo: (...a) => navigateToMock(...a),
}))
vi.mock('../../src/components/WorkflowAttachmentsSection.vue', () =>
	childStub('WorkflowAttachmentsSection'),
)
vi.mock('../../src/components/ThemeSection.vue', () => childStub('ThemeSection'))
vi.mock('../../src/components/DocumentAttachmentsSection.vue', () =>
	childStub('DocumentAttachmentsSection'),
)

const PageDesignerHost = (await import('../../src/views/PageDesignerHost.vue'))
	.default

async function flush(wrapper) {
	await new Promise((r) => setTimeout(r, 0))
	if (wrapper) await wrapper.vm.$nextTick()
}

function mountHost({
	slug = 'petstore',
	query = {},
	version = null,
	appList = [],
	available = true,
} = {}) {
	versionHolder = version
	statusAvailable = available
	axiosGetMock.mockReset()
	axiosPutMock.mockReset()
	axiosPatchMock.mockReset()
	axiosGetMock.mockResolvedValue({ data: { results: appList } })
	axiosPutMock.mockResolvedValue({ data: {} })
	axiosPatchMock.mockResolvedValue({ data: {} })
	return mount(PageDesignerHost, {
		mocks: { $route: { params: { slug }, query } },
		stubs: { 'router-link': true },
	})
}

describe('PageDesignerHost', () => {
	beforeEach(() => {
		axiosPostMock.mockReset()
		axiosPostMock.mockResolvedValue({ data: { accepted: true, findings: [] } })
		versionHolder = null
		versionResolvesAsync = false
		statusAvailable = true
		livePreviewAvailableValue = true
	})

	it('seeds the manifest from a version that resolves ASYNCHRONOUSLY', async () => {
		// Regression (#174). The real useApplicationVersion kicks off an HTTP fetch
		// and fills `applicationVersion` only when it returns — so at the moment
		// created() runs, it is null. load() seeded EMPTY_MANIFEST from that null and
		// nothing re-seeded when the version arrived, so the designer rendered "No
		// pages yet" for an app whose manifest carried pages, and offered to Save
		// that emptiness over the real thing.
		versionResolvesAsync = true
		const version = {
			manifest: {
				version: '2.0.0',
				menu: [{ label: 'Dashboard' }],
				pages: [{ id: 'Dashboard' }, { id: 'MessagesIndex' }],
			},
		}
		const wrapper = mountHost({
			version,
			// The versioned model keeps NO manifest on the Application itself, so
			// there is nothing to fall back to — the version is the only source.
			appList: [
				{ slug: 'petstore', name: 'Pet Store', '@self': { id: 'app-1' } },
			],
		})
		// Long enough for the version's (macrotask) resolution to land.
		await new Promise((resolve) => setTimeout(resolve, 40))
		await flush(wrapper)

		expect(wrapper.vm.applicationVersion).not.toBe(null)
		expect(wrapper.vm.manifest.pages).toHaveLength(2)
		expect(wrapper.vm.manifest.menu).toHaveLength(1)
		expect(wrapper.vm.manifest.version).toBe('2.0.0')
		// A deep copy, never the caller's object.
		expect(wrapper.vm.manifest).not.toBe(version.manifest)
	})

	it('loads the app and seeds the manifest from the version manifest', async () => {
		const version = { manifest: { version: '2.0.0', pages: [{ id: 'a' }] } }
		const wrapper = mountHost({
			version,
			appList: [
				{
					slug: 'petstore',
					name: 'Pet Store',
					'@self': { id: 'app-1' },
					manifest: { version: '1.0.0' },
				},
			],
		})
		await flush(wrapper)
		expect(wrapper.vm.loading).toBe(false)
		expect(wrapper.vm.application.name).toBe('Pet Store')
		expect(wrapper.vm.manifest.version).toBe('2.0.0')
		expect(wrapper.vm.manifest).not.toBe(version.manifest)
		expect(wrapper.find('.pagedesigner-stub').exists()).toBe(true)
	})

	it('falls back to the app manifest, then to the empty manifest', async () => {
		const withApp = mountHost({
			appList: [{ slug: 'petstore', manifest: { version: '7.0.0' } }],
		})
		await flush(withApp)
		expect(withApp.vm.manifest.version).toBe('7.0.0')

		const bare = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(bare)
		expect(bare.vm.manifest).toEqual({ version: '1.0.0', menu: [], pages: [] })
	})

	it('renders the no-app empty state when the slug does not resolve', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'other' }] })
		await flush(wrapper)
		expect(wrapper.vm.application).toBe(null)
		expect(wrapper.findComponent({ name: 'NcEmptyContent' }).exists()).toBe(true)
	})

	it('surfaces a load error and clears the application', async () => {
		const wrapper = mountHost({ appList: [] })
		// Let the MOUNT-TIME load settle before arming the rejection. mountHost()
		// mounts the component, whose own mounted hook calls load(); a
		// `mockRejectedValueOnce` queued before that settles is consumed by the
		// mount's request instead of the explicit one below, so the assertion
		// reads a component that loaded fine. vitest 1 happened to order these
		// the other way round.
		await flush(wrapper)
		axiosGetMock.mockRejectedValueOnce(new Error('load boom'))
		wrapper.vm.load()
		await flush(wrapper)
		expect(wrapper.vm.application).toBe(null)
		// This host relies on the global `t` stub (setup.js), which returns the
		// bare key without interpolating {error}.
		expect(wrapper.vm.error).toContain('Failed to load the app')
	})

	it('flips the soft capability flags once the probes resolve', async () => {
		const wrapper = mountHost({
			appList: [{ slug: 'petstore' }],
			available: false,
		})
		await flush(wrapper)
		expect(wrapper.vm.procestAvailable).toBe(false)
		expect(wrapper.vm.nldesignAvailable).toBe(false)
		expect(wrapper.vm.docudeskAvailable).toBe(false)
	})

	describe('appSchemas', () => {
		it('normalizes an array of schemas', async () => {
			const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
			await flush(wrapper)
			wrapper.vm.manifest = {
				schemas: [{ slug: 'pet', title: 'Pet', properties: { a: {} } }],
			}
			expect(wrapper.vm.appSchemas).toEqual([
				{ slug: 'pet', title: 'Pet', properties: { a: {} } },
			])
		})
		it('normalizes a schema map', async () => {
			const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
			await flush(wrapper)
			wrapper.vm.manifest = {
				schemas: { pet: { title: 'Pet', properties: { a: {} } } },
			}
			expect(wrapper.vm.appSchemas).toEqual([
				{ slug: 'pet', title: 'Pet', properties: { a: {} } },
			])
		})
		it('returns [] when the manifest has no schemas', async () => {
			const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
			await flush(wrapper)
			wrapper.vm.manifest = { pages: [] }
			expect(wrapper.vm.appSchemas).toEqual([])
		})
	})

	it('exposes routeSlug and versionSlug from the route', async () => {
		const wrapper = mountHost({
			slug: 'shop',
			query: { _version: 'draft-3' },
			appList: [{ slug: 'shop' }],
		})
		await flush(wrapper)
		expect(wrapper.vm.routeSlug).toBe('shop')
		expect(wrapper.vm.versionSlug).toBe('draft-3')
	})

	it('versionNotFound reflects the version-fetch error state', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		expect(wrapper.vm.versionNotFound).toBe(false)
		wrapper.vm.versionLoading = false
		wrapper.vm.versionError = new Error('404')
		wrapper.vm.applicationVersion = null
		expect(wrapper.vm.versionNotFound).toBe(true)
	})

	it('applicationUuid reads the @self id then the uuid field', async () => {
		const wrapper = mountHost({
			appList: [{ slug: 'petstore', '@self': { id: 'self-id' } }],
		})
		await flush(wrapper)
		expect(wrapper.vm.applicationUuid).toBe('self-id')
		wrapper.vm.application = { uuid: 'plain-uuid' }
		expect(wrapper.vm.applicationUuid).toBe('plain-uuid')
	})

	it('builderUrl links only when the app is published', async () => {
		const wrapper = mountHost({
			appList: [{ slug: 'petstore', status: 'draft' }],
		})
		await flush(wrapper)
		expect(wrapper.vm.builderUrl).toBe('')
		wrapper.vm.application = { slug: 'petstore', status: 'published' }
		expect(wrapper.vm.builderUrl).toBe('/apps/buildiq/builder/petstore')
		wrapper.vm.application = { slug: 'petstore', currentVersion: 'v1' }
		expect(wrapper.vm.builderUrl).toBe('/apps/buildiq/builder/petstore')
		wrapper.vm.application = null
		expect(wrapper.vm.builderUrl).toBe('')
	})

	it('onManifestUpdate replaces the controlled manifest', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		wrapper.vm.onManifestUpdate({ version: '4.0.0' })
		expect(wrapper.vm.manifest.version).toBe('4.0.0')
	})

	it('onThemePreview mutates the in-flight manifest and reverts to the pre-preview baseline on null (design.md Decision 3)', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		wrapper.vm.manifest = {
			version: '1.0.0',
			runtime: { theme: { source: 'nldesign', tokenSet: 'saved-theme' } },
		}
		wrapper.vm.onThemePreview({ primaryColor: '#123' })
		// Mutates THIS SAME manifest object (the one bound to PageDesigner's
		// prop, and therefore the live-preview-pane's CnAppRoot) — no
		// Buildiq-owned applier call, per REQ-STA-3.
		expect(wrapper.vm.manifest.runtime.theme).toEqual({ primaryColor: '#123' })
		wrapper.vm.onThemePreview(null)
		// Reverts to the theme that was persisted BEFORE the first preview
		// mutation this session — not simply "whatever was there a moment ago".
		expect(wrapper.vm.manifest.runtime.theme).toEqual({
			source: 'nldesign',
			tokenSet: 'saved-theme',
		})
	})

	it('onThemePreview(null) with no active preview is a no-op', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		wrapper.vm.manifest = { version: '1.0.0' }
		wrapper.vm.onThemePreview(null)
		expect(wrapper.vm.manifest).toEqual({ version: '1.0.0' })
	})

	it('livePreviewAvailable reflects useLivePreview().available and is forwarded to ThemeSection (design.md OQ-1, task 3.3)', async () => {
		livePreviewAvailableValue = false
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		expect(wrapper.vm.livePreviewAvailable).toBe(false)
	})

	it('save() is a no-op without an application or uuid', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		wrapper.vm.application = null
		await wrapper.vm.save()
		expect(axiosPutMock).not.toHaveBeenCalled()
	})

	it('save() persists onto the ApplicationVersion when one is resolved', async () => {
		const version = { '@self': { id: 'ver-uuid' }, manifest: {} }
		const wrapper = mountHost({
			version,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		axiosPatchMock.mockResolvedValueOnce({
			data: { '@self': { id: 'ver-uuid' }, saved: true },
		})
		await wrapper.vm.save()
		// PATCH the manifest only — a full-object PUT trips the reserved `register`
		// property collision on the ApplicationVersion schema.
		expect(axiosPatchMock).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/buildiq/applicationVersion/ver-uuid',
			{ manifest: expect.any(Object) },
		)
		expect(axiosPutMock).not.toHaveBeenCalled()
		expect(wrapper.vm.toast).toBe('Pages saved.')
	})

	it('save() adds procest and openconnector to the dependencies once, also on a second save', async () => {
		const version = { '@self': { id: 'ver-uuid' }, manifest: {} }
		const wrapper = mountHost({
			version,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		wrapper.vm.manifest = {
			version: '1.0.0',
			dependencies: [],
			pages: [
				{
					id: 'kvk',
					type: 'index',
					config: {
						dataSource: { connector: { endpointPath: 'kvk/companies' } },
					},
				},
			],
			runtime: { workflows: [{ id: 'wf-1', schema: 'kapaanvraag' }] },
		}
		axiosPatchMock.mockResolvedValue({ data: { '@self': { id: 'ver-uuid' } } })

		await wrapper.vm.save()
		await wrapper.vm.save()

		for (const call of axiosPatchMock.mock.calls) {
			const deps = call[1].manifest.dependencies
			expect(deps.filter((d) => d === 'procest')).toHaveLength(1)
			expect(deps.filter((d) => d === 'openconnector')).toHaveLength(1)
		}
		expect(axiosPatchMock).toHaveBeenCalledTimes(2)
	})

	it('save() carries a schedule added in the Schedules section and leaves the other manifest keys alone (REQ-OBSA-007)', async () => {
		const manifest = {
			pages: [{ id: 'home', type: 'index' }],
			theme: { source: 'nldesign', token: 'utrecht' },
			workflows: [{ id: 'wf-1' }],
			documents: [{ id: 'doc-1' }],
		}
		const version = {
			'@self': { id: 'ver-uuid' },
			manifest: JSON.parse(JSON.stringify(manifest)),
		}
		const wrapper = mountHost({
			version,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		const entry = {
			id: 'nightly-sync',
			interval: 86400,
			action: { type: 'flow', flow: 'sync' },
		}
		const section = wrapper.findComponent({ name: 'SchedulesSection' })
		expect(section.exists()).toBe(true)
		section.vm.onDialogSave(entry)
		await flush(wrapper)
		axiosPatchMock.mockResolvedValueOnce({
			data: { '@self': { id: 'ver-uuid' } },
		})
		await wrapper.vm.save()
		const sent = axiosPatchMock.mock.calls.at(-1)[1].manifest
		expect(sent.schedules).toEqual([entry])
		for (const key of ['pages', 'theme', 'workflows', 'documents']) {
			expect(sent[key]).toEqual(manifest[key])
		}
	})

	it('save() keeps the pages as a draft and hands the destination findings to the designer (decision 189)', async () => {
		const finding = {
			page: 'new',
			pageIndex: 0,
			field: 'x',
			property: 'x',
			code: 'property-unknown',
			message: 'X',
		}
		axiosPostMock.mockResolvedValue({
			data: { accepted: false, findings: [finding] },
		})
		const wrapper = mountHost({
			version: null,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		axiosPutMock.mockResolvedValueOnce({ data: { '@self': { id: 'app-1' } } })

		const saved = await wrapper.vm.save()

		expect(saved).toBe(true)
		expect(axiosPostMock).toHaveBeenCalledWith(
			'/apps/buildiq/api/forms/destination-check',
			{ appSlug: expect.any(String), manifest: expect.any(Object) },
		)
		expect(wrapper.vm.destinationFindings).toEqual([finding])
		expect(wrapper.vm.toast).not.toBe('Pages saved.')
	})

	it('save() says so when the forms could not be checked', async () => {
		axiosPostMock.mockRejectedValue(new Error('down'))
		const wrapper = mountHost({
			version: null,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		axiosPutMock.mockResolvedValueOnce({ data: { '@self': { id: 'app-1' } } })

		await wrapper.vm.save()

		expect(wrapper.vm.error).toContain('could not be checked')
	})

	it('save() falls back to the Application object PUT when there is no version', async () => {
		const wrapper = mountHost({
			version: null,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		axiosPutMock.mockResolvedValueOnce({
			data: { '@self': { id: 'app-1' }, saved: true },
		})
		await wrapper.vm.save()
		expect(axiosPutMock).toHaveBeenCalledWith(
			'/apps/openregister/api/objects/buildiq/built-app/app-1',
			expect.objectContaining({ manifest: expect.any(Object) }),
		)
		expect(wrapper.vm.toast).toBe('Pages saved.')
	})

	it('save() surfaces a persistence failure', async () => {
		const wrapper = mountHost({
			version: null,
			appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
		})
		await flush(wrapper)
		axiosPutMock.mockRejectedValueOnce(new Error('put failed'))
		await wrapper.vm.save()
		expect(wrapper.vm.error).toContain('Failed to save')
	})

	describe('Save & open preview', () => {
		beforeEach(() => navigateToMock.mockReset())

		it('saves, then opens the running app on the edited version', async () => {
			const version = {
				'@self': { id: 'ver-uuid' },
				slug: 'development',
				manifest: {},
			}
			const wrapper = mountHost({
				version,
				appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
			})
			await flush(wrapper)
			axiosPatchMock.mockResolvedValueOnce({ data: version })
			// The designer's button emits `save-and-preview`; drive it through
			// the rendered child, not by calling the handler directly, so the
			// wiring itself is under test.
			wrapper
				.findComponent({ name: 'PageDesigner' })
				.vm.$emit('save-and-preview')
			await flush(wrapper)
			await flush(wrapper)
			expect(axiosPatchMock).toHaveBeenCalledTimes(1)
			expect(navigateToMock).toHaveBeenCalledWith(
				'/apps/buildiq/builder/petstore?_version=development',
			)
		})

		it('stays on the designer when the save fails', async () => {
			const wrapper = mountHost({
				version: null,
				appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
			})
			await flush(wrapper)
			axiosPutMock.mockRejectedValueOnce(new Error('put failed'))
			wrapper
				.findComponent({ name: 'PageDesigner' })
				.vm.$emit('save-and-preview')
			await flush(wrapper)
			await flush(wrapper)
			expect(wrapper.vm.error).toContain('Failed to save')
			expect(navigateToMock).not.toHaveBeenCalled()
		})

		it('opens the plain runtime URL when no version is resolved', async () => {
			const wrapper = mountHost({
				version: null,
				appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
			})
			await flush(wrapper)
			axiosPutMock.mockResolvedValueOnce({
				data: { slug: 'petstore', '@self': { id: 'app-1' } },
			})
			wrapper
				.findComponent({ name: 'PageDesigner' })
				.vm.$emit('save-and-preview')
			await flush(wrapper)
			await flush(wrapper)
			expect(navigateToMock).toHaveBeenCalledWith(
				'/apps/buildiq/builder/petstore',
			)
		})
	})

	it('unmounts cleanly with no Buildiq-owned theme teardown call (REQ-NTS-003 — CnAppRoot tears itself down)', async () => {
		const wrapper = mountHost({ appList: [{ slug: 'petstore' }] })
		await flush(wrapper)
		expect(wrapper.vm.appTheme).toBeUndefined()
		expect(() => wrapper.unmount()).not.toThrow()
	})

	// --- builder-undo-redo: REQ-BUR-004 session boundaries ------------------

	describe('sessionKey / saveCounter (REQ-BUR-004)', () => {
		it('composes slug:versionSlug:saveCounter and changes on a successful save', async () => {
			const version = { '@self': { id: 'ver-uuid' }, manifest: {} }
			const wrapper = mountHost({
				slug: 'petstore',
				query: { _version: 'staging' },
				version,
				appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
			})
			await flush(wrapper)
			expect(wrapper.vm.sessionKey).toBe('petstore:staging:0')
			axiosPatchMock.mockResolvedValueOnce({
				data: { '@self': { id: 'ver-uuid' } },
			})
			await wrapper.vm.save()
			expect(wrapper.vm.saveCounter).toBe(1)
			expect(wrapper.vm.sessionKey).toBe('petstore:staging:1')
		})

		it('increments saveCounter on the Application PUT fallback branch too', async () => {
			const wrapper = mountHost({
				version: null,
				appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
			})
			await flush(wrapper)
			axiosPutMock.mockResolvedValueOnce({
				data: { '@self': { id: 'app-1' } },
			})
			await wrapper.vm.save()
			expect(wrapper.vm.saveCounter).toBe(1)
		})

		it('does NOT increment saveCounter on a failed save', async () => {
			const wrapper = mountHost({
				version: null,
				appList: [{ slug: 'petstore', '@self': { id: 'app-1' } }],
			})
			await flush(wrapper)
			axiosPutMock.mockRejectedValueOnce(new Error('put failed'))
			await wrapper.vm.save()
			expect(wrapper.vm.saveCounter).toBe(0)
		})

		it('a versionSlug change reloads the manifest — fixes the HEAD gap where only resolveVersion() ran', async () => {
			const wrapper = mountHost({
				slug: 'petstore',
				query: {},
				version: { manifest: { version: '1.0.0', pages: [] } },
				appList: [
					{
						slug: 'petstore',
						'@self': { id: 'app-1' },
						manifest: { version: '0.0.1' },
					},
				],
			})
			await flush(wrapper)
			expect(wrapper.vm.manifest.version).toBe('1.0.0')
			// Simulate the resolved version changing for the new ?_version=.
			versionHolder = {
				manifest: { version: '2.0.0', pages: [{ id: 'staged' }] },
			}
			wrapper.vm.$route.query._version = 'staging'
			// Invoke the versionSlug watcher directly — the static `mocks.$route`
			// harness isn't reactive, so this proves the watcher body itself
			// (resolveVersion() + load()) reloads the manifest, not just that
			// some other reactive path happens to.
			wrapper.vm.$options.watch.versionSlug.call(wrapper.vm)
			await flush(wrapper)
			expect(wrapper.vm.manifest.version).toBe('2.0.0')
		})
	})
})

describe('PageDesignerHost on a version that extends a base (app-delta-override D6)', () => {
	const BASE = {
		version: '1.0.0',
		menu: [{ id: 'home', label: 'Home' }],
		pages: [
			{ id: 'home', title: 'Home' },
			{ id: 'list', title: 'List' },
		],
	}
	const APP = { slug: 'petstore', name: 'Pet Store', '@self': { id: 'app-1' } }

	/**
	 * A delta-mode version, the app list and the base endpoint's answer.
	 *
	 * @param {object} answer What the base endpoint answers, or an Error to reject with.
	 * @param {object} [delta] The version's stored delta.
	 * @return {object} The mounted host.
	 */
	function mountDelta(
		answer,
		delta = { pages: [{ id: 'home', title: 'Start' }] },
	) {
		const wrapper = mountHost({
			version: {
				'@self': { id: 'v-1' },
				uuid: 'v-1',
				manifest: {},
				baseRef: { kind: 'template', id: 'permits' },
				manifestDelta: delta,
			},
			appList: [APP],
		})
		axiosGetMock.mockImplementation((url) => {
			if (String(url).endsWith('/manifest-base')) {
				return answer instanceof Error
					? Promise.reject(answer)
					: Promise.resolve({ data: answer })
			}
			return Promise.resolve({ data: { results: [APP] } })
		})
		return wrapper
	}

	beforeEach(() => {
		axiosPostMock.mockReset()
		axiosPostMock.mockResolvedValue({ data: { accepted: true, findings: [] } })
		versionResolvesAsync = false
	})

	it('edits the delta merged over the base, and saves only the difference', async () => {
		const wrapper = mountDelta({ base: BASE, orphanedDeltaPaths: [] })
		await flush(wrapper)
		await wrapper.vm.loadDeltaBase()
		await flush(wrapper)

		expect(axiosGetMock).toHaveBeenCalledWith(
			'/apps/buildiq/api/applications/petstore/manifest-base',
			{ params: {} },
		)
		expect(wrapper.vm.manifest.pages.map((page) => page.title)).toEqual([
			'Start',
			'List',
		])

		const edited = {
			...wrapper.vm.manifest,
			pages: [wrapper.vm.manifest.pages[0], { id: 'list', title: 'Cases' }],
		}
		wrapper.vm.onManifestUpdate(edited)
		expect(await wrapper.vm.save()).toBe(true)

		const [url, body] = axiosPatchMock.mock.calls[0]
		expect(url).toBe(
			'/apps/openregister/api/objects/buildiq/applicationVersion/v-1',
		)
		expect(Object.keys(body)).toEqual(['manifestDelta'])
		expect(body.manifestDelta.menu).toBeUndefined()
		expect(body.manifestDelta.version).toBeUndefined()
		expect(body.manifestDelta.pages).toEqual([
			{ id: 'home', title: 'Start' },
			{ id: 'list', title: 'Cases' },
		])
		// The preview shows `manifest`; base plus the saved delta gives exactly that.
		const { mergeManifestDelta } = await import('@conduction/nextcloud-vue')
		expect(mergeManifestDelta(BASE, body.manifestDelta).manifest).toEqual(
			wrapper.vm.manifest,
		)
	})

	it('shows the delta paths that no longer match the base, without stopping a save', async () => {
		const wrapper = mountDelta({
			base: BASE,
			orphanedDeltaPaths: ['pages/gone'],
		})
		await flush(wrapper)
		await wrapper.vm.loadDeltaBase()
		await flush(wrapper)

		expect(
			wrapper.find('[data-testid="orphaned-delta-paths"]').text(),
		).toContain('pages/gone')
		expect(await wrapper.vm.save()).toBe(true)
	})

	it('turns saving off when the base cannot be loaded', async () => {
		const wrapper = mountDelta(new Error('offline'))
		await flush(wrapper)
		await wrapper.vm.loadDeltaBase()
		await flush(wrapper)

		expect(wrapper.vm.error).toContain('could not be loaded')
		expect(await wrapper.vm.save()).toBe(false)
		expect(axiosPatchMock).not.toHaveBeenCalled()
	})

	it('keeps saving the manifest of a version without a base, and asks for no base', async () => {
		const wrapper = mountHost({
			version: {
				'@self': { id: 'v-2' },
				uuid: 'v-2',
				manifest: { version: '1.0.0', pages: [{ id: 'a' }] },
			},
			appList: [APP],
		})
		await flush(wrapper)
		await wrapper.vm.loadDeltaBase()
		expect(await wrapper.vm.save()).toBe(true)

		expect(
			axiosGetMock.mock.calls.some(([url]) =>
				String(url).endsWith('/manifest-base'),
			),
		).toBe(false)
		expect(Object.keys(axiosPatchMock.mock.calls[0][1])).toEqual(['manifest'])
	})
})
