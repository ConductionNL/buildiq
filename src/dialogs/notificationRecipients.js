// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.
/**
 * Who a notification step tells, as the composer edits it.
 *
 * A notification's `recipients` are records: `{kind: 'user', id}`,
 * `{kind: 'group', id}`, or `{kind: 'object-acl', permission: 'manage'}`
 * ("the people who can manage the record"), or a bare id string, which the
 * compiler passes on unchanged. The schema dialect resolves all
 * three; OpenRegister's flow node only reaches users and groups, so an
 * automation that runs as a flow needs at least one user or group
 * (automation-notification-flow-step 3.1; the compiler refuses the same step
 * in `AutomationFlowBuilder::notificationRecipients`).
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-the-composer-lets-a-maker-pick-users-and-groups-to-tell-req-bqnf-003
 */

/** The record kind for "the people who can manage the record". */
export const ACCESS_LIST = 'object-acl'

/** Triggers that always run as an OpenRegister flow (`AutomationFlowBuilder::wantsFlow`). */
const FLOW_TRIGGERS = Object.freeze(['manual', 'email-received', 'webhook-called'])

/** Actions that make an automation run as one flow (`AutomationFlowBuilder::FLOW_ACTIONS`). */
const FLOW_ACTIONS = Object.freeze([
	'object-op',
	'webhook',
	'rule-decision',
	'ai-step',
	'run-automation',
])

/**
 * The recipients of a new notification step: the access list, as before.
 *
 * @return {Array<object>} The default recipients.
 */
export function defaultRecipients() {
	return [{ kind: ACCESS_LIST, permission: 'manage' }]
}

/**
 * The picker value of one recipient record, or null for one it cannot show.
 *
 * @param {object|string} recipient The stored recipient.
 * @return {?string} `user:<id>`, `group:<id>`, `id:<id>` (a bare id) or `object-acl`.
 */
export function recipientValue(recipient) {
	if (typeof recipient === 'string') {
		return recipient.trim() === '' ? null : `id:${recipient.trim()}`
	}
	if (recipient === null || typeof recipient !== 'object') {
		return null
	}
	if (recipient.kind === ACCESS_LIST) {
		return ACCESS_LIST
	}
	if (
		(recipient.kind === 'user' || recipient.kind === 'group')
		&& String(recipient.id || '').trim() !== ''
	) {
		return `${recipient.kind}:${String(recipient.id).trim()}`
	}
	return null
}

/**
 * The record a picker value stands for.
 *
 * @param {string} value `user:<id>`, `group:<id>`, `id:<id>` or `object-acl`.
 * @return {?(object|string)} The recipient record, or the bare id it was stored as.
 */
export function recipientFromValue(value) {
	if (value === ACCESS_LIST) {
		return { kind: ACCESS_LIST, permission: 'manage' }
	}
	const match = /^(user|group|id):(.+)$/.exec(String(value || ''))
	if (!match) {
		return null
	}
	return match[1] === 'id' ? match[2] : { kind: match[1], id: match[2] }
}

/**
 * The picker option of one recipient record.
 *
 * @param {object|string} recipient The stored recipient.
 * @param {Array<object>} known Options already loaded (groups, users found), to reuse their labels.
 * @return {?object} `{value, label}`.
 */
export function recipientOption(recipient, known = []) {
	const value = recipientValue(recipient)
	if (value === null) {
		return null
	}
	const found = known.find((option) => option.value === value)
	if (found) {
		return found
	}
	return {
		value,
		label: recipientLabel(value, value.slice(value.indexOf(':') + 1)),
	}
}

/**
 * The label of a recipient option.
 *
 * @param {string} value The picker value.
 * @param {string} name The user's display name or the group id.
 * @return {string} The label.
 */
export function recipientLabel(value, name) {
	if (value === ACCESS_LIST) {
		return t('buildiq', 'People who can manage the record')
	}
	if (value.startsWith('group:')) {
		return t('buildiq', 'Group: {name}', { name })
	}
	if (value.startsWith('id:')) {
		return name
	}
	return t('buildiq', 'User: {name}', { name })
}

/**
 * The picker options for a list of group ids.
 *
 * @param {Array<string>} groupIds The group ids.
 * @return {Array<object>} `{value, label}` per group.
 */
export function groupRecipientOptions(groupIds) {
	return groupIds.map((id) => ({
		value: `group:${id}`,
		label: recipientLabel(`group:${id}`, id),
	}))
}

/**
 * The picker options for Nextcloud's user autocomplete answer.
 *
 * @param {Array<object>} entries `{id, label}` per user (`/core/autocomplete/get`).
 * @return {Array<object>} `{value, label}` per user.
 */
export function userRecipientOptions(entries) {
	return (Array.isArray(entries) ? entries : [])
		.filter((entry) => entry && String(entry.id || '').trim() !== '')
		.map((entry) => ({
			value: `user:${entry.id}`,
			label: recipientLabel(
				`user:${entry.id}`,
				String(entry.label || entry.id),
			),
		}))
}

/**
 * Whether an automation runs as one OpenRegister flow, where the access
 * list cannot be reached.
 *
 * @param {string} triggerType The trigger.
 * @param {Array<object>} actions The working actions.
 * @return {boolean} True when it compiles to a flow.
 */
export function runsAsFlow(triggerType, actions) {
	if (FLOW_TRIGGERS.includes(triggerType)) {
		return true
	}
	return (actions || []).some(
		(action) => action && FLOW_ACTIONS.includes(action.type),
	)
}

/**
 * The refusal of a notification step nobody it names can be told, or ''.
 *
 * @param {object} action The working action.
 * @param {boolean} asFlow Whether the automation runs as a flow.
 * @return {string} The refusal.
 */
export function notificationRecipientsIncomplete(action, asFlow) {
	if (!action || action.type !== 'send-notification') {
		return ''
	}
	const values = (Array.isArray(action.recipients) ? action.recipients : [])
		.map(recipientValue)
		.filter((value) => value !== null)
	if (values.length === 0) {
		return t('buildiq', 'Pick who this notification tells.')
	}
	if (asFlow && !values.some((value) => value !== ACCESS_LIST)) {
		return t(
			'buildiq',
			'This automation runs as a flow, which cannot reach the people who can manage the record. Pick users or groups to tell.',
		)
	}
	return ''
}
