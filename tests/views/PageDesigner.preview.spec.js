/*!
 * SPDX-FileCopyrightText: 2026 Buildiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for the PageDesigner live-preview pane (REQ-OBPD-008,
 * change page-designer-live-preview-pane).
 *
 * Covers:
 *  - available branch: when useLivePreview reports available:true and
 *    previewProps() returns a prop bag, the PreviewSandbox mounts with the
 *    expected appId / manifest / key props and the fallback
 *    ("Save & open preview") is NOT shown.
 *  - unavailable branch: when available:false, the fallback panel + button
 *    render and no PreviewSandbox is mounted (regression pin for the
 *    pre-chain-spec-2 degraded path).
 *  - no-write invariant: the sandbox mount never issues a manifest PUT/save
 *    (the preview surface has no save wiring; asserting no update:manifest
 *    is emitted by merely rendering the preview).
 *
 * @spec openspec/specs/openbuild-page-designer/spec.md#scenario-preview-pane-renders-the-in-flight-manifest
 * @spec openspec/specs/openbuild-page-designer/spec.md#scenario-fallback-when-in-memory-loader-is-unavailable
 * @spec openspec/specs/openbuild-page-designer/spec.md#scenario-preview-pane-is-not-left-blank-when-the-loader-is-detected
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, ref } from 'vue'

const axiosGetMock = vi.fn()
vi.mock('@nextcloud/axios', () => ({
	default: { get: (...args) => axiosGetMock(...args) },
}))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))
// Partial mock: only `translate` is pinned to the raw key. `@nextcloud/vue`
// (Vue 3) additionally imports `getLanguage`/`register` from this module at
// import time, so a total mock makes the whole suite fail to collect.
vi.mock('@nextcloud/l10n', async (importOriginal) => ({
	...(await importOriginal()),
	translate: (_app, key) => key,
}))

// Keep the registry import light — the preview only needs a resolvable
// map; the real registry drags the whole component graph in.
vi.mock('../../src/registry.js', async () => {
	const { h } = await import('vue')
	return {
		default: {
			SomePage: {
				kind: 'page',
				component: { name: 'SomePage', render: () => h('div') },
			},
		},
	}
})

const validatorErrorsRef = ref([])
const validatorStub = {
	errors: validatorErrorsRef,
	hasErrors: computed(() => validatorErrorsRef.value.length > 0),
	isValidating: ref(false),
	validate: vi.fn(),
	register: vi.fn(),
	unregister: vi.fn(),
	errorsByPrefix: ref(new Map()),
	DEBOUNCE_MS: 300,
}
vi.mock('../../src/composables/useManifestValidator.js', () => ({
	useManifestValidator: () => validatorStub,
}))

// Drive the available/unavailable branch from the test.
const previewAvailableRef = ref(false)
const previewPropsMock = vi.fn(() => null)
vi.mock('../../src/composables/useLivePreview.js', () => ({
	useLivePreview: () => ({
		available: previewAvailableRef,
		previewProps: (...args) => previewPropsMock(...args),
	}),
}))

// Sub-editors + tree editors stubbed so only the right-hand pane matters.
async function stub(name) {
	const { h } = await import('vue')
	return {
		default: {
			name,
			props: [
				'config',
				'pageType',
				'appSlug',
				'dataRegisters',
				'parentRoute',
				'pages',
				'selectedIndex',
				'menu',
			],
			render() {
				return h('div', { class: `${name.toLowerCase()}-stub` }, name)
			},
		},
	}
}
vi.mock('../../src/components/page-editor/IndexPageEditor.vue', () =>
	stub('IndexPageEditor'),
)
vi.mock('../../src/components/page-editor/DetailPageEditor.vue', () =>
	stub('DetailPageEditor'),
)
vi.mock('../../src/components/page-editor/DashboardPageEditor.vue', () =>
	stub('DashboardPageEditor'),
)
vi.mock('../../src/components/page-editor/FormPageEditor.vue', () =>
	stub('FormPageEditor'),
)
vi.mock('../../src/components/page-editor/LogsPageEditor.vue', () =>
	stub('LogsPageEditor'),
)
vi.mock('../../src/components/page-editor/SettingsPageEditor.vue', () =>
	stub('SettingsPageEditor'),
)
vi.mock('../../src/components/page-editor/ChatPageEditor.vue', () =>
	stub('ChatPageEditor'),
)
vi.mock('../../src/components/page-editor/FilesPageEditor.vue', () =>
	stub('FilesPageEditor'),
)
vi.mock('../../src/components/page-editor/CustomPageEditor.vue', () =>
	stub('CustomPageEditor'),
)
vi.mock('../../src/components/page-editor/StubPageEditor.vue', () =>
	stub('StubPageEditor'),
)
vi.mock('../../src/components/page-editor/PageListEditor.vue', () =>
	stub('PageListEditor'),
)
vi.mock('../../src/components/page-editor/MenuTreeEditor.vue', () =>
	stub('MenuTreeEditor'),
)

// The sandbox boots a second Vue app of its own; this spec is about the pane
// that hosts it. Its routing is covered in PreviewSandbox.spec.js.
vi.mock('../../src/components/page-editor/PreviewSandbox.vue', async () => {
	const { h } = await import('vue')
	return {
		default: {
			name: 'PreviewSandbox',
			props: [
				'appId',
				'manifest',
				'registry',
				'customComponents',
				'pageTypes',
				'translate',
				'language',
				'permissions',
			],
			render() {
				return h('div', { class: 'preview-sandbox-stub' })
			},
		},
	}
})

const PageDesigner = (await import('../../src/views/PageDesigner.vue')).default

function mountDesigner(manifest = { pages: [], menu: [] }, slug = 'hello-world') {
	return mount(PageDesigner, { propsData: { manifest, slug } })
}

describe('PageDesigner live-preview pane (REQ-OBPD-008)', () => {
	beforeEach(() => {
		validatorErrorsRef.value = []
		previewAvailableRef.value = false
		previewPropsMock.mockReset()
		previewPropsMock.mockReturnValue(null)
		axiosGetMock.mockReset()
		axiosGetMock.mockResolvedValue({
			data: { results: [{ slug: 'hello-world' }] },
		})
	})

	it('mounts the preview sandbox when preview is available', async () => {
		previewAvailableRef.value = true
		previewPropsMock.mockImplementation((slug, manifest) => ({
			appId: `openbuild-preview-${slug}`,
			manifest,
			key: 'hash-123',
		}))
		const manifest = { pages: [{ id: 'home', type: 'index' }], menu: [] }
		const wrapper = mountDesigner(manifest, 'hello-world')
		await wrapper.vm.$nextTick()

		// The preview surface renders and the fallback does NOT.
		expect(wrapper.find('.page-designer__preview').exists()).toBe(true)
		expect(wrapper.find('.page-designer__preview-fallback').exists()).toBe(false)

		const sandbox = wrapper.findComponent({ name: 'PreviewSandbox' })
		expect(sandbox.exists()).toBe(true)
		expect(sandbox.props('appId')).toBe('openbuild-preview-hello-world')
		expect(sandbox.props('manifest')).toEqual(manifest)

		// previewProps was called with the in-flight (slug, manifest).
		expect(previewPropsMock).toHaveBeenCalledWith('hello-world', manifest)
	})

	it('hands the preview registry keys to the custom page editor (REQ-OBPD-007)', async () => {
		previewAvailableRef.value = true
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.stubEditorProps('custom')).toEqual({
			componentKeys: ['SomePage'],
		})

		previewAvailableRef.value = false
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.stubEditorProps('custom')).toEqual({ componentKeys: [] })
	})

	it('keys the sandbox mount by the manifest content hash for clean re-mounts', async () => {
		previewAvailableRef.value = true
		previewPropsMock.mockImplementation((slug, manifest) => ({
			appId: `openbuild-preview-${slug}`,
			manifest,
			key: 'stable-hash',
		}))
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.livePreviewProps.key).toBe('stable-hash')
	})

	it('renders the degraded fallback when preview is unavailable', async () => {
		previewAvailableRef.value = false
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()

		expect(wrapper.find('.page-designer__preview-fallback').exists()).toBe(true)
		expect(wrapper.find('.page-designer__preview').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'PreviewSandbox' }).exists()).toBe(
			false,
		)
		// The "Save & open preview" button is the degraded escape hatch.
		expect(wrapper.find('.page-designer__preview-btn').exists()).toBe(true)
	})

	it('falls back when available but previewProps returns null', async () => {
		previewAvailableRef.value = true
		previewPropsMock.mockReturnValue(null)
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()
		expect(wrapper.find('.page-designer__preview-fallback').exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'PreviewSandbox' }).exists()).toBe(
			false,
		)
	})

	// Rendered as a plain child it would share the designer's router: no page
	// body would resolve, and a menu click would navigate the designer away.
	it('renders the preview through the sandbox, not as a plain child', async () => {
		previewAvailableRef.value = true
		previewPropsMock.mockImplementation((slug, manifest) => ({
			appId: `openbuild-preview-${slug}`,
			manifest,
			key: 'k',
		}))
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()

		const viewport = wrapper.find('.page-designer__preview-viewport')
		expect(viewport.exists()).toBe(true)
		expect(viewport.findComponent({ name: 'PreviewSandbox' }).exists()).toBe(
			true,
		)
	})

	it('rendering the preview never emits a manifest write (no PUT/save path)', async () => {
		previewAvailableRef.value = true
		previewPropsMock.mockImplementation((slug, manifest) => ({
			appId: `openbuild-preview-${slug}`,
			manifest,
			key: 'k',
		}))
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()
		// The deep manifest watcher may echo the controlled prop, but merely
		// rendering the sandbox must not push a NEW manifest state upward.
		const emissions = wrapper.emitted('update:manifest') || []
		expect(emissions).toHaveLength(0)
	})
})

// experience-multilingual-apps (REQ-BQML-004): the preview's language switch.
describe('PageDesigner preview language switch (REQ-BQML-004)', () => {
	const translated = {
		pages: [{ id: 'permits', type: 'index', title: 'Vergunningen', config: {} }],
		menu: [{ label: 'Vergunningen', route: 'permits' }],
		i18n: {
			sourceLanguage: 'nl',
			languages: ['en'],
			labels: { en: { Vergunningen: 'Permits' } },
		},
	}

	beforeEach(() => {
		validatorErrorsRef.value = []
		previewAvailableRef.value = true
		previewPropsMock.mockReset()
		previewPropsMock.mockImplementation((slug, manifest) => ({
			appId: `openbuild-preview-${slug}`,
			manifest,
			key: 'k',
		}))
		axiosGetMock.mockReset()
		axiosGetMock.mockResolvedValue({ data: { results: [] } })
	})

	it("offers the written language and the translated ones, plus the maker's own", async () => {
		const wrapper = mountDesigner(translated, 'vergunningen')
		await wrapper.vm.$nextTick()

		const options = wrapper.findAll('[data-test="preview-language"] option')
		expect(options.map((o) => o.element.value)).toEqual(['', 'nl', 'en'])
		expect(
			wrapper.findComponent({ name: 'PreviewSandbox' }).props('language'),
		).toBe('')
	})

	it('hands the picked language to the sandbox and leaves the designer alone', async () => {
		const wrapper = mountDesigner(translated, 'vergunningen')
		await wrapper.vm.$nextTick()

		await wrapper.find('[data-test="preview-language"]').setValue('en')

		expect(
			wrapper.findComponent({ name: 'PreviewSandbox' }).props('language'),
		).toBe('en')
		expect(wrapper.emitted('update:manifest') || []).toHaveLength(0)
	})

	it('shows no switch for an app offered in one language', async () => {
		const wrapper = mountDesigner({ pages: [], menu: [] }, 'hello-world')
		await wrapper.vm.$nextTick()

		expect(wrapper.find('[data-test="preview-language"]').exists()).toBe(false)
	})

	it('opens the Translations view from the toolbar and writes edits through the designer', async () => {
		const wrapper = mountDesigner(translated, 'vergunningen')
		await wrapper.vm.$nextTick()
		expect(wrapper.findComponent({ name: 'TranslationsView' }).exists()).toBe(
			false,
		)

		await wrapper.find('[data-test="open-translations"]').trigger('click')
		const view = wrapper.findComponent({ name: 'TranslationsView' })
		expect(view.exists()).toBe(true)

		const next = {
			...translated,
			i18n: { ...translated.i18n, labels: { en: {} } },
		}
		view.vm.$emit('update:manifest', next)
		expect(wrapper.emitted('update:manifest').at(-1)).toEqual([next])
	})
})
