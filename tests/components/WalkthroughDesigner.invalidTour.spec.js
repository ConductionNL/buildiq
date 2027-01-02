// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2027 Conduction B.V.

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import WalkthroughDesigner from '../../src/components/walkthrough-editor/WalkthroughDesigner.vue'

/**
 * Spec: openbuild-walkthrough-editor. A tour with a step whose `advanceOn.type`
 * the v2 manifest schema does not know cannot be saved: the designer checks the
 * manifest with the library's real validator, lists the error and keeps
 * Save & preview disabled, so nothing is handed on to be persisted.
 *
 * The suite-wide stub of `@conduction/nextcloud-vue` always validates, so this
 * spec routes `validateManifest` to the library's own implementation.
 *
 * @spec openspec/specs/openbuild-walkthrough-editor/spec.md#invalid-tour-is-blocked
 */
vi.mock('@conduction/nextcloud-vue', async (importOriginal) => {
	const real = await import('@conduction/nextcloud-vue/src/utils/validateManifest.js')
	return { ...(await importOriginal()), validateManifest: real.validateManifest }
})

const NcButton = {
	name: 'NcButton',
	props: ['disabled'],
	template: '<button :disabled="disabled"><slot name="icon" /><slot /></button>',
}
const NcNoteCard = {
	name: 'NcNoteCard',
	template: '<div class="note"><slot /></div>',
}
const CnTabs = {
	name: 'CnTabs',
	template: '<div><slot name="nav-end" /><slot /></div>',
}
const CnTab = {
	name: 'CnTab',
	props: ['title', 'active'],
	template: '<section><slot /></section>',
}

/** A v2 manifest with one tour whose single step advances on `type`. */
function manifestWithAdvance(type) {
	return {
		$schema: 'https://raw.githubusercontent.com/ConductionNL/nextcloud-vue/main/src/schemas/app-manifest-v2.schema.json',
		version: '1.0.0',
		menu: [],
		pages: [],
		walkthrough: {
			enabled: true,
			tours: [{
				id: 'intro',
				title: 'Intro',
				trigger: 'manual',
				steps: [{
					id: 'first',
					title: 'First',
					body: 'Start here',
					target: { kind: 'nav-item', ref: 'home' },
					advanceOn: { type },
				}],
			}],
		},
	}
}

function factory(manifest) {
	return mount(WalkthroughDesigner, {
		props: { manifest },
		global: {
			stubs: {
				NcButton,
				NcNoteCard,
				CnTabs,
				CnTab,
				NcTextField: true,
				NcSelect: true,
				NcCheckboxRadioSwitch: true,
				StepHeadRow: true,
				WalkthroughRecorder: true,
				Plus: true,
				Delete: true,
				RecordCircleOutline: true,
			},
		},
	})
}

function saveButton(w) {
	return w.findAll('button').find((b) => b.text() === 'Save & preview')
}

describe('WalkthroughDesigner — an invalid tour is blocked', () => {
	it('an unknown advanceOn type is listed as an error and Save & preview stays disabled', async () => {
		const w = factory(manifestWithAdvance('teleport'))

		expect(w.find('.note').exists()).toBe(true)
		expect(w.find('.note').text()).toContain('advanceOn/type')
		expect(saveButton(w).attributes('disabled')).toBeDefined()

		await saveButton(w).trigger('click')
		expect(w.emitted('save-and-preview')).toBeUndefined()
	})

	it('the same tour with a known advanceOn type can be saved', async () => {
		const w = factory(manifestWithAdvance('manual'))

		expect(w.find('.note').exists()).toBe(false)
		expect(saveButton(w).attributes('disabled')).toBeUndefined()

		await saveButton(w).trigger('click')
		expect(w.emitted('save-and-preview')).toHaveLength(1)
	})
})
