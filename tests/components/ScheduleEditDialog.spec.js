import { mount } from '@vue/test-utils'
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for ScheduleEditDialog.vue.
 *
 * Spec: schedules-editor / buildiq-schedules-authoring
 * (REQ-OBSA-002, REQ-OBSA-003, REQ-OBSA-004, REQ-OBSA-006).
 *
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-selecting-a-non-custom-preset-writes-interval
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-custom-writes-a-validated-cron-and-clears-interval
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-switching-cadence-enforces-the-one-of-invariant
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-choosing-a-flow-writes-both-fields
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-a-stored-synchronization-schedule-stays-and-can-move-to-a-flow
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-target-picker-degrades-to-free-text-when-the-list-cant-load
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-enabled-defaults-on-and-toggles-off
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#scenario-id-is-a-unique-slug
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (p) => p,
}))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))

import axios from '@nextcloud/axios'
import ScheduleEditDialog from '../../src/dialogs/ScheduleEditDialog.vue'

const NcSelectStub = {
	name: 'NcSelect',
	props: ['value', 'options', 'loading', 'inputLabel', 'label', 'clearable'],
	template: '<div class="ncselect-stub" :data-label="inputLabel" />',
}
const NcTextFieldStub = {
	name: 'NcTextField',
	props: ['value', 'label', 'placeholder', 'type', 'error', 'helperText'],
	template:
		'<input class="nctextfield-stub" :data-label="label" :value="value" @input="$emit(\'update:value\', $event.target.value)">',
}
const NcCheckboxRadioSwitchStub = {
	name: 'NcCheckboxRadioSwitch',
	props: ['checked', 'type'],
	template: '<label class="ncswitch-stub"><slot /></label>',
}
const NcButtonStub = {
	name: 'NcButton',
	props: ['type', 'disabled'],
	template:
		'<button :disabled="disabled || false" @click="$emit(\'click\')"><slot /></button>',
}
const NcModalStub = {
	name: 'NcModal',
	props: ['name'],
	template: '<div class="ncmodal-stub"><slot /></div>',
}

const stubs = {
	NcModal: NcModalStub,
	NcSelect: NcSelectStub,
	NcTextField: NcTextFieldStub,
	NcCheckboxRadioSwitch: NcCheckboxRadioSwitchStub,
	NcButton: NcButtonStub,
}

const flush = () => new Promise((r) => setTimeout(r, 0))

function factory(propsData = {}) {
	return mount(ScheduleEditDialog, {
		propsData: { open: false, ...propsData },
		stubs,
	})
}

/** Open the dialog (fires the watcher → hydrate + fetch). */
async function openDialog(wrapper) {
	await wrapper.setProps({ open: true })
	await flush()
	await flush()
}

const cadence = (wrapper, id) => wrapper.vm.cadenceOptions.find((o) => o.id === id)

describe('ScheduleEditDialog', () => {
	beforeEach(() => {
		axios.get.mockReset()
		axios.get.mockResolvedValue({ data: { results: [] } })
	})

	it('a non-custom preset writes an interval and no cron', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		wrapper.vm.label = 'Nightly BRP sync'
		wrapper.vm.cadenceOption = cadence(wrapper, 'daily')
		wrapper.vm.targetId = '00000000-0000-0000-0000-000000000000'
		const entry = wrapper.vm.candidateEntry
		expect(entry.interval).toBe(86400)
		expect(entry.cron).toBeUndefined()
		expect(entry.id).toBe('nightly-brp-sync')
	})

	it('custom cron writes a validated cron and no interval', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		wrapper.vm.label = 'Weekly report'
		wrapper.vm.cadenceOption = cadence(wrapper, 'custom-cron')
		wrapper.vm.cron = '0 3 * * 1'
		wrapper.vm.targetId = 'abc'
		const entry = wrapper.vm.candidateEntry
		expect(entry.cron).toBe('0 3 * * 1')
		expect(entry.interval).toBeUndefined()
		expect(wrapper.vm.valid).toBe(true)
	})

	it('a malformed cron blocks saving', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		wrapper.vm.label = 'Bad'
		wrapper.vm.cadenceOption = cadence(wrapper, 'custom-cron')
		wrapper.vm.cron = '0 2 * *'
		wrapper.vm.targetId = 'abc'
		expect(wrapper.vm.valid).toBe(false)
	})

	it('a new schedule runs a flow: action + arguments.flowId', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		wrapper.vm.label = 'Flow it'
		wrapper.vm.cadenceOption = cadence(wrapper, 'hourly')
		wrapper.vm.targetId = 'flow-123'
		const entry = wrapper.vm.candidateEntry
		expect(entry.action).toBe('openregister:flow')
		expect(entry.arguments).toEqual({ flowId: 'flow-123' })
		expect(wrapper.vm.actionOptions.map((o) => o.value)).toEqual([
			'openregister:flow',
		])
	})

	it('an entry on the classic synchronization keeps it and may move to a flow', async () => {
		const entry = {
			id: 'legacy',
			enabled: true,
			interval: 3600,
			action: 'openconnector:synchronization',
			arguments: { synchronizationId: 'sync-123' },
		}
		const wrapper = factory({ entry })
		await openDialog(wrapper)
		expect(wrapper.vm.candidateEntry.action).toBe(
			'openconnector:synchronization',
		)
		expect(wrapper.vm.candidateEntry.arguments).toEqual({
			synchronizationId: 'sync-123',
		})
		expect(axios.get.mock.calls[0][0]).toContain('/synchronization')

		axios.get.mockResolvedValueOnce({
			data: { results: [{ uuid: 'f1', name: 'Import' }] },
		})
		wrapper.vm.onActionSelect(wrapper.vm.actionOptions[0])
		await flush()
		expect(wrapper.vm.targetId).toBe('')
		expect(wrapper.vm.targetOptions).toEqual([{ id: 'f1', label: 'Import' }])
		wrapper.vm.onTargetSelect({ id: 'f1' })
		expect(wrapper.vm.candidateEntry.action).toBe('openregister:flow')
		expect(wrapper.vm.candidateEntry.arguments).toEqual({ flowId: 'f1' })
	})

	it('enabled defaults on and toggles off', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		expect(wrapper.vm.enabled).toBe(true)
		wrapper.vm.enabled = false
		wrapper.vm.label = 'Off one'
		wrapper.vm.cadenceOption = cadence(wrapper, 'daily')
		wrapper.vm.targetId = 'abc'
		expect(wrapper.vm.candidateEntry.enabled).toBe(false)
	})

	it('save is gated on validity — invalid entries do not emit', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		// no cadence, no sync id
		wrapper.vm.label = 'Incomplete'
		expect(wrapper.vm.valid).toBe(false)
		wrapper.vm.onSave()
		expect(wrapper.emitted().save).toBeFalsy()
	})

	it('a valid entry emits save and closes', async () => {
		const wrapper = factory()
		await openDialog(wrapper)
		wrapper.vm.label = 'Nightly'
		wrapper.vm.cadenceOption = cadence(wrapper, 'daily')
		wrapper.vm.targetId = 'abc'
		wrapper.vm.onSave()
		const emitted = wrapper.emitted().save[0][0]
		expect(emitted.id).toBe('nightly')
		expect(emitted.interval).toBe(86400)
		expect(wrapper.emitted()['update:open'].pop()).toEqual([false])
	})

	it('degrades to a free-text flow id field when the list cannot load', async () => {
		axios.get.mockRejectedValueOnce(new Error('network'))
		const wrapper = factory()
		await openDialog(wrapper)
		expect(wrapper.vm.targetFetchFailed).toBe(true)
		expect(wrapper.vm.targetPickerAvailable).toBe(false)
		expect(wrapper.find('.ob-schedule-edit__sync-manual').exists()).toBe(true)
	})

	it('lists OpenRegister flows for the picker', async () => {
		axios.get.mockResolvedValueOnce({
			data: { results: [{ id: 7, uuid: 'f1', name: 'BRP import' }] },
		})
		const wrapper = factory()
		await openDialog(wrapper)
		expect(axios.get.mock.calls[0][0]).toBe('/apps/openregister/api/flows')
		expect(wrapper.vm.targetPickerAvailable).toBe(true)
		expect(wrapper.vm.targetOptions).toEqual([{ id: 'f1', label: 'BRP import' }])
	})

	it('enforces id uniqueness against other entries', async () => {
		const wrapper = factory({ existingIds: ['nightly'] })
		await openDialog(wrapper)
		wrapper.vm.label = 'Nightly'
		wrapper.vm.cadenceOption = cadence(wrapper, 'daily')
		wrapper.vm.targetId = 'abc'
		// slug auto-suffixes to nightly-2, which is unique → valid
		expect(wrapper.vm.derivedId).toBe('nightly-2')
		expect(wrapper.vm.valid).toBe(true)
	})

	it('reverse-maps an existing entry: preset interval selects its preset', async () => {
		const entry = {
			id: 'weekly-one',
			enabled: true,
			interval: 604800,
			action: 'openconnector:synchronization',
			arguments: { synchronizationId: 'abc' },
		}
		const wrapper = factory({ entry })
		await openDialog(wrapper)
		expect(wrapper.vm.cadenceOption.id).toBe('weekly')
		expect(wrapper.vm.candidateEntry.id).toBe('weekly-one')
	})

	it('reverse-maps a non-preset interval to the custom-interval escape hatch', async () => {
		const entry = {
			id: 'odd-one',
			enabled: true,
			interval: 43200,
			action: 'openconnector:synchronization',
			arguments: { synchronizationId: 'abc' },
		}
		const wrapper = factory({ entry })
		await openDialog(wrapper)
		expect(wrapper.vm.cadenceOption.id).toBe('custom-interval')
		expect(wrapper.vm.intervalSeconds).toBe('43200')
		expect(wrapper.vm.candidateEntry.interval).toBe(43200)
	})

	it('switching a cron entry to Weekly writes the interval and drops the cron', async () => {
		const wrapper = factory({
			entry: {
				id: 'cron-one',
				enabled: true,
				cron: '0 3 * * 1',
				action: 'openconnector:synchronization',
				arguments: { synchronizationId: 'abc' },
			},
		})
		await openDialog(wrapper)
		expect(wrapper.vm.candidateEntry.cron).toBe('0 3 * * 1')

		wrapper.vm.cadenceOption = cadence(wrapper, 'weekly')
		const entry = wrapper.vm.candidateEntry

		expect(entry.interval).toBe(604800)
		expect('cron' in entry).toBe(false)
	})

	it('reverse-maps a cron entry to custom-cron', async () => {
		const entry = {
			id: 'cron-one',
			enabled: false,
			cron: '0 3 * * 1',
			action: 'openconnector:synchronization',
			arguments: { synchronizationId: 'abc' },
		}
		const wrapper = factory({ entry })
		await openDialog(wrapper)
		expect(wrapper.vm.cadenceOption.id).toBe('custom-cron')
		expect(wrapper.vm.cron).toBe('0 3 * * 1')
		expect(wrapper.vm.enabled).toBe(false)
	})
})
