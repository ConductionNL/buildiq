/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * "Hold the change until it is approved" on an approval action
 * (automation-approval-holds-the-change, design D1 and D4): the editor's
 * shape, the stored shape, and the triggers that can hold.
 *
 * @spec openspec/changes/automation-approval-holds-the-change/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
 */

/** The triggers whose write OpenRegister can hold. */
export const HOLDABLE_TRIGGERS = Object.freeze(['object-created', 'object-updated'])

/**
 * Whether a trigger's write can be held.
 *
 * @param {string} triggerType - the automation's trigger type.
 * @return {boolean}
 * @spec openspec/changes/automation-approval-holds-the-change/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
 */
export function canHold(triggerType) {
	return HOLDABLE_TRIGGERS.includes(triggerType)
}

/**
 * The editor's hold from a stored approval action; off and empty without one.
 *
 * @param {object} action - the stored approval action.
 * @return {{enabled: boolean, properties: string[]}}
 * @spec openspec/changes/automation-approval-holds-the-change/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
 */
export function holdOf(action) {
	const hold = action && action.holdChange
	const properties = hold && Array.isArray(hold.properties)
		? hold.properties.filter((name) => typeof name === 'string' && name !== '')
		: []
	return { enabled: Boolean(hold && hold.enabled === true), properties }
}

/**
 * The stored hold, or null when it is off (nothing is stored then).
 *
 * @param {?{enabled: boolean, properties: string[]}} hold - the editor's hold.
 * @return {?{enabled: true, properties: string[]}}
 * @spec openspec/changes/automation-approval-holds-the-change/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
 */
export function storedHold(hold) {
	if (!hold || hold.enabled !== true) {
		return null
	}
	return { enabled: true, properties: [...new Set(holdOf({ holdChange: hold }).properties)] }
}

/**
 * Every property of the trigger schema as a picker option.
 *
 * @param {object} properties - the schema's properties.
 * @return {Array<{value: string, label: string}>}
 * @spec openspec/changes/automation-approval-holds-the-change/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
 */
export function holdFieldOptions(properties) {
	if (!properties || typeof properties !== 'object') {
		return []
	}
	return Object.entries(properties).map(([name, property]) => ({
		value: name,
		label: (property && property.title) || name,
	}))
}
