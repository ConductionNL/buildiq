/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Who a notification step tells, as the composer edits it
 * (automation-notification-flow-step 3.1).
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
	ACCESS_LIST,
	defaultRecipients,
	groupRecipientOptions,
	notificationRecipientsIncomplete,
	recipientFromValue,
	recipientOption,
	recipientValue,
	runsAsFlow,
	userRecipientOptions,
} from '../../src/dialogs/notificationRecipients.js'

// The shared stub returns the key; these labels carry a name, so substitute it.
function tWithVars(_app, key, vars = {}) {
	return key.replace(/\{(\w+)\}/g, (_, name) => vars[name] ?? '')
}

describe('notificationRecipients', () => {
	beforeEach(() => vi.stubGlobal('t', tWithVars))
	afterEach(() => vi.unstubAllGlobals())

	it('round-trips users, groups, the access list and bare ids', () => {
		const stored = [
			{ kind: 'user', id: 'fenna' },
			{ kind: 'group', id: 'beheerders' },
			{ kind: ACCESS_LIST, permission: 'manage' },
			'admins',
		]
		const values = stored.map(recipientValue)
		expect(values).toEqual([
			'user:fenna',
			'group:beheerders',
			ACCESS_LIST,
			'id:admins',
		])
		expect(values.map(recipientFromValue)).toEqual(stored)
	})

	it('drops recipients it cannot show', () => {
		expect(recipientValue('')).toBeNull()
		expect(recipientValue({ kind: 'user' })).toBeNull()
		expect(recipientValue({ kind: 'role', id: 'x' })).toBeNull()
		expect(recipientValue(null)).toBeNull()
		expect(recipientFromValue('nonsense')).toBeNull()
	})

	it('labels options and reuses a loaded label', () => {
		expect(groupRecipientOptions(['beheerders'])).toEqual([
			{ value: 'group:beheerders', label: 'Group: beheerders' },
		])
		expect(
			userRecipientOptions([
				{ id: 'fenna', label: 'Fenna de Vries' },
				{ id: '' },
				null,
			]),
		).toEqual([{ value: 'user:fenna', label: 'User: Fenna de Vries' }])
		expect(
			recipientOption({ kind: 'user', id: 'fenna' }, [
				{ value: 'user:fenna', label: 'User: Fenna de Vries' },
			]).label,
		).toBe('User: Fenna de Vries')
		expect(recipientOption({ kind: 'user', id: 'fenna' }).label).toBe(
			'User: fenna',
		)
		expect(recipientOption({ kind: ACCESS_LIST }).label).toBe(
			'People who can manage the record',
		)
	})

	it('knows when an automation runs as a flow, as the compiler does', () => {
		expect(runsAsFlow('manual', [])).toBe(true)
		expect(runsAsFlow('email-received', [])).toBe(true)
		expect(runsAsFlow('webhook-called', [])).toBe(true)
		expect(runsAsFlow('object-created', [{ type: 'send-notification' }])).toBe(
			false,
		)
		expect(
			runsAsFlow('object-created', [
				{ type: 'send-notification' },
				{ type: 'webhook' },
			]),
		).toBe(true)
	})

	it('refuses a notification nobody it names can be told', () => {
		const step = (recipients) => ({ type: 'send-notification', recipients })
		expect(notificationRecipientsIncomplete(step([]), false)).toBe(
			'Pick who this notification tells.',
		)
		expect(
			notificationRecipientsIncomplete(step(defaultRecipients()), false),
		).toBe('')
		expect(
			notificationRecipientsIncomplete(step(defaultRecipients()), true),
		).toContain('Pick users or groups')
		expect(
			notificationRecipientsIncomplete(
				step([...defaultRecipients(), { kind: 'group', id: 'beheerders' }]),
				true,
			),
		).toBe('')
		expect(notificationRecipientsIncomplete(step(['admins']), true)).toBe('')
		expect(notificationRecipientsIncomplete({ type: 'webhook' }, true)).toBe('')
	})
})
