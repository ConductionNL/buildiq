/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Open-app chevron of the application header: the primary entry opens
 * production, the chevron lists the openable versions with View and, for an
 * editor, Edit, and archived versions stay out of it.
 *
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-primary-open-app-opens-production
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-chevron-lists-versions-with-view-and-edit
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-chevron-view-opens-the-version-in-the-builder
 * @spec openspec/specs/version-lifecycle-ui/spec.md#scenario-archived-versions-are-hidden-by-default
 */

import { shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock } = vi.hoisted(() => ({
	axiosMock: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
const { roleMock } = vi.hoisted(() => ({ roleMock: vi.fn(() => 'owner') }))

vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (_, k) => params[k] ?? `{${k}}`),
}))
vi.mock('../../src/composables/useRole.js', () => ({
	useRole: roleMock,
	getCurrentUserGroups: () => ['group1'],
}))
vi.mock('../../src/composables/useRegisterPicker.js', () => ({
	useRegisterPicker: () => ({ fetchSchemas: vi.fn(async () => []) }),
}))
vi.mock('../../src/services/appRegister.js', () => ({
	fetchProductionRegister: vi.fn(async () => 'reg-prod'),
}))
vi.mock('../../src/composables/useApplicationRecord.js', () => ({
	fetchApplicationRecord: vi.fn(async () => null),
}))

import ApplicationDetailActions from '../../src/components/ApplicationDetailActions.vue'

const application = {
	uuid: 'app-uuid',
	slug: 'my-permits',
	name: 'My permits',
	status: 'published',
	productionVersion: 'ver-prod',
	manifest: { pages: [] },
	permissions: { owners: ['group1'], editors: [], viewers: [] },
	dataRegisters: [],
}

const VERSIONS = [
	{ uuid: 'ver-draft', slug: 'draft-2', name: 'Draft two', status: 'draft' },
	{ uuid: 'ver-old', slug: 'v1', name: 'Old', status: 'archived' },
	{ uuid: 'ver-prod', slug: 'production', name: 'Production', status: 'released' },
]

/**
 * Mount the actions bar for a caller role with the versions loaded.
 *
 * @param {string} role The caller role.
 * @return {import('@vue/test-utils').Wrapper}
 */
function mountWithVersions(role = 'owner') {
	roleMock.mockReturnValue(role)
	axiosMock.get.mockResolvedValue({ data: [] })
	const wrapper = shallowMount(ApplicationDetailActions, {
		propsData: { object: { ...application }, objectId: 'app-uuid' },
		mocks: { t: (app, key) => key, $router: { push: vi.fn() } },
		stubs: {
			NcButton: true,
			PermissionsModal: true,
			PermissionHistoryModal: true,
			SaveAsTemplateDialog: true,
			ExportDialog: true,
			AppSettingsModal: true,
		},
	})
	wrapper.vm.obApp = { ...application }
	wrapper.vm.versions = VERSIONS
	return wrapper
}

beforeEach(() => {
	axiosMock.get.mockReset()
})

describe('the Open-app chevron', () => {
	it('opens production at the canonical URL with no version param', () => {
		const open = mountWithVersions().vm.openAppDescriptor()

		expect(open.id).toBe('open-app')
		expect(open.variant).toBe('primary')
		expect(open.href).toBe(mountWithVersions().vm.builderUrl)
		expect(open.href).not.toContain('_version')
	})

	it('lists production first, marked, and the draft with View and Edit for an editor', () => {
		const children = mountWithVersions('editor').vm.openAppDescriptor().children

		expect(children.map((c) => c.id)).toEqual([
			'open-production',
			'edit-production',
			'open-draft-2',
			'edit-draft-2',
		])
		expect(children[0].label).toBe('Production — Production')
		expect(children[2].label).toBe('Draft two')
		expect(children[0].href).toBe('/apps/buildiq/builder/my-permits')
		expect(children[2].href).toBe(
			'/apps/buildiq/builder/my-permits?_version=draft-2',
		)
	})

	it('offers a viewer View entries only', () => {
		const children = mountWithVersions('viewer').vm.openAppDescriptor().children

		expect(children.map((c) => c.id)).toEqual([
			'open-production',
			'open-draft-2',
		])
	})

	it('opens a version in the builder with its _version param', () => {
		const wrapper = mountWithVersions()

		expect(wrapper.vm.versionUrl(VERSIONS[0])).toBe(
			'/apps/buildiq/builder/my-permits?_version=draft-2',
		)
		expect(wrapper.vm.versionUrl(VERSIONS[2])).toBe(
			'/apps/buildiq/builder/my-permits',
		)
	})

	it('does not list an archived version', () => {
		const ids = mountWithVersions()
			.vm.openAppDescriptor()
			.children.map((c) => c.id)

		expect(ids).not.toContain('open-v1')
		expect(ids).not.toContain('edit-v1')
	})
})
