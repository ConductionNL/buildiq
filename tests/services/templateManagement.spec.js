/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Who may manage an organisation template, and what an edit may change
 * (REQ-SAT-005).
 *
 * @spec openspec/specs/save-as-template/spec.md#scenario-management-actions-are-rights-gated
 * @spec openspec/specs/save-as-template/spec.md#scenario-seeded-cards-remain-read-only
 */

import { describe, expect, it } from 'vitest'
import {
	canManageTemplate,
	isSavableMetadata,
	templateMetadata,
	templateMetadataPatch,
	templateRecordId,
} from '../../src/services/templateManagement.js'

const orgTemplate = {
	id: 'o1',
	isSeeded: false,
	'@self': { id: 'u-1', owner: 'anna' },
}

describe('canManageTemplate', () => {
	it('gives the owner of an organisation template Edit and Delete', () => {
		expect(canManageTemplate(orgTemplate, { uid: 'anna', isAdmin: false })).toBe(
			true,
		)
	})

	it('gives another user without admin rights nothing', () => {
		expect(canManageTemplate(orgTemplate, { uid: 'bert', isAdmin: false })).toBe(
			false,
		)
	})

	it('gives an admin the actions on any organisation template', () => {
		expect(canManageTemplate(orgTemplate, { uid: 'bert', isAdmin: true })).toBe(
			true,
		)
	})

	it('keeps a seeded template read-only, also for its owner and an admin', () => {
		const seeded = { ...orgTemplate, isSeeded: true }
		expect(canManageTemplate(seeded, { uid: 'anna', isAdmin: false })).toBe(
			false,
		)
		expect(canManageTemplate(seeded, { uid: 'anna', isAdmin: true })).toBe(false)
	})

	it('treats a record without isSeeded as seeded', () => {
		expect(
			canManageTemplate(
				{ '@self': { owner: 'anna' } },
				{ uid: 'anna', isAdmin: true },
			),
		).toBe(false)
	})

	it('reads a top-level owner and never matches an empty one', () => {
		expect(
			canManageTemplate(
				{ isSeeded: false, owner: 'anna' },
				{ uid: 'anna', isAdmin: false },
			),
		).toBe(true)
		expect(
			canManageTemplate({ isSeeded: false }, { uid: '', isAdmin: false }),
		).toBe(false)
	})
})

describe('templateRecordId', () => {
	it('prefers the @self id, then id, then uuid', () => {
		expect(templateRecordId(orgTemplate)).toBe('u-1')
		expect(templateRecordId({ id: 7 })).toBe('7')
		expect(templateRecordId({ uuid: 'x' })).toBe('x')
		expect(templateRecordId(null)).toBe('')
	})
})

describe('template metadata', () => {
	it('fills the form from the record, blanks for what is missing', () => {
		expect(
			templateMetadata({ title: 'T', manifest: {}, category: 'field-work' }),
		).toEqual({
			title: 'T',
			description: '',
			useCase: '',
			category: 'field-work',
			sourceUrl: '',
		})
	})

	it('sends only the editable fields, trimmed, never the manifest', () => {
		const patch = templateMetadataPatch({
			title: ' Permits ',
			description: 'D',
			useCase: 'U',
			category: 'field-work',
			sourceUrl: '',
			manifest: { pages: [] },
			companions: [],
		})
		expect(patch).toEqual({
			title: 'Permits',
			description: 'D',
			useCase: 'U',
			category: 'field-work',
			sourceUrl: '',
		})
	})

	it('refuses to save while a required field is blank', () => {
		const full = {
			title: 'T',
			description: 'D',
			useCase: 'U',
			category: 'field-work',
		}
		expect(isSavableMetadata(full)).toBe(true)
		expect(isSavableMetadata({ ...full, useCase: '  ' })).toBe(false)
		expect(isSavableMetadata({ ...full, category: '' })).toBe(false)
	})
})
