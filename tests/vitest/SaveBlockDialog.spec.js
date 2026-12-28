/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest unit tests for `src/dialogs/SaveBlockDialog.vue`, buildiq's
 * configuration over the kit's CnSaveBlockDialog (hydra
 * shared-page-editor-kit 3.2). The name, description and category fields
 * and their wiring are the kit's (nextcloud-vue CnSharedPageDialogs spec);
 * this pins the capture, the summary, the problems handed back and the POST.
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosMock } = vi.hoisted(() => ({
	axiosMock: { post: vi.fn() },
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))
vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))

import SaveBlockDialog from '../../src/dialogs/SaveBlockDialog.vue'

const WIDGET = {
	id: 'w1',
	widgetKey: 'permit-list',
	config: { schema: 'my-app-permit' },
}
const FORM = {
	name: 'Permit list',
	slug: 'permit-list',
	description: 'Open permits',
	category: 'display',
}

/**
 * @param {object} props Props over the defaults.
 * @return {import('@vue/test-utils').VueWrapper}
 */
function mountDialog(props = {}) {
	return mount(SaveBlockDialog, {
		props: {
			open: true,
			application: { slug: 'my-app' },
			fragment: WIDGET,
			existingBlocks: [],
			...props,
		},
	})
}

const kit = (wrapper) => wrapper.findComponent({ name: 'CnSaveBlockDialog' })
const alerts = (wrapper) => wrapper.findAll('[role="alert"]').map((el) => el.text())

describe('SaveBlockDialog.vue', () => {
	beforeEach(() => {
		axiosMock.post.mockReset()
	})

	it('opens the kit dialog seeded from the selection, with the capture summary', () => {
		const wrapper = mountDialog()
		expect(kit(wrapper).props('initialName')).toBe('permit-list')
		expect(kit(wrapper).props('widgetCount')).toBe(1)
		expect(wrapper.find('[data-testid="save-block-summary"]').text()).toContain(
			'What will be captured',
		)
		expect(wrapper.find('[data-testid="save-block-summary"]').text()).toContain(
			'only structure',
		)
	})

	it('names the page above the title as the board does (BqSaveBlock: Pagina <name>)', () => {
		expect(kit(mountDialog({ pageName: 'Ticket' })).props('pageName')).toMatch(
			/^Page /,
		)
		expect(kit(mountDialog()).props('pageName')).toBe('')
	})

	it('counts the widgets of a section', () => {
		const wrapper = mountDialog({
			fragment: {
				id: 's',
				widgets: [
					{ id: 'a', widgetKey: 'a' },
					{ id: 'b', widgetKey: 'b' },
				],
			},
		})
		expect(kit(wrapper).props('widgetCount')).toBe(2)
	})

	it('POSTs the captured record with what was typed and emits its slug', async () => {
		const wrapper = mountDialog()
		axiosMock.post.mockResolvedValueOnce({ data: {} })
		await wrapper.vm.save(FORM)
		const [url, record] = axiosMock.post.mock.calls[0]
		expect(url).toBe('/apps/openregister/api/objects/buildiq/component-block')
		expect(record).toMatchObject({
			slug: 'permit-list',
			name: 'Permit list',
			category: 'display',
			createdBy: 'alice',
		})
		expect(wrapper.emitted('saved')[0][0]).toEqual({ slug: 'permit-list' })
		expect(wrapper.emitted('update:open').at(-1)).toEqual([false])
	})

	it('asks for a category and refuses a slug another block uses', async () => {
		const wrapper = mountDialog({ existingBlocks: [{ slug: 'permit-list' }] })
		await wrapper.vm.save({ ...FORM, category: '' })
		expect(alerts(wrapper).join(' ')).toContain('Choose a category')
		await wrapper.vm.save(FORM)
		expect(alerts(wrapper).join(' ')).toContain('already has this name')
		expect(axiosMock.post).not.toHaveBeenCalled()
	})

	it('names both schemas of a de-namespace collision and does not save', async () => {
		const colliding = {
			id: 's',
			widgets: [
				{ id: 'a', widgetKey: 'a', config: { schema: 'my-app-tasks' } },
				{ id: 'b', widgetKey: 'b', config: { schema: 'tasks' } },
			],
		}
		const wrapper = mountDialog({ fragment: colliding })
		expect(wrapper.vm.collisionError).toBe('my-app-tasks, tasks')
		expect(alerts(wrapper).join(' ')).toContain('Two schemas would collide')
		await wrapper.vm.save(FORM)
		expect(axiosMock.post).not.toHaveBeenCalled()
		await wrapper.setProps({ fragment: WIDGET })
		expect(wrapper.vm.collisionError).toBe('')
	})

	it.each([
		[{ response: { data: { detail: 'D', error: 'E' } }, message: 'M' }, 'D'],
		[{ response: { data: { error: 'E' } }, message: 'M' }, 'E'],
		[{ message: 'M' }, 'M'],
		[{}, 'Saving the block failed.'],
	])('reports a failed save as %j -> %s', async (error, expected) => {
		const wrapper = mountDialog()
		axiosMock.post.mockRejectedValueOnce(error)
		await wrapper.vm.save(FORM)
		expect(wrapper.vm.saveError).toBe(expected)
		expect(wrapper.vm.saving).toBe(false)
		expect(alerts(wrapper)).toContain(expected)
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('closes on the kit close, but not while saving, and re-opening clears the problems', async () => {
		const wrapper = mountDialog()
		wrapper.vm.saving = true
		kit(wrapper).vm.$emit('close')
		expect(wrapper.emitted('update:open')).toBeUndefined()
		wrapper.vm.saving = false
		kit(wrapper).vm.$emit('close')
		expect(wrapper.emitted('update:open')).toEqual([[false]])
		await wrapper.vm.save({ ...FORM, category: '' })
		await wrapper.setProps({ open: false })
		await wrapper.setProps({ open: true })
		expect(alerts(wrapper)).toEqual([])
	})
})
