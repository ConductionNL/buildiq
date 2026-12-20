// SPDX-License-Identifier: EUPL-1.2
/**
 * scheduleTargets — what a manifest schedule can run, in one place.
 *
 * A schedule runs an OpenRegister flow (`openregister:flow` + `arguments.flowId`).
 * The classic synchronization (`openconnector:synchronization` +
 * `arguments.synchronizationId`) is the dialect ADR-092 retires: it stays
 * valid so stored schedules keep running, but the editor only offers it for an
 * entry that already uses it. OpenRegister's ScheduleActionNodes holds the
 * same map on the server; a rename touches this file and that one.
 *
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { fetchConnectorSynchronizations } from './connectorSynchronizations.js'

/** A schedule that runs an OpenRegister flow. */
export const SCHEDULE_ACTION_FLOW = 'openregister:flow'

/** A schedule that runs a classic synchronization (retired by ADR-092). */
export const SCHEDULE_ACTION_SYNCHRONIZATION = 'openconnector:synchronization'

/** The argument each action reads its target from. */
export const SCHEDULE_ACTION_ARGUMENTS = Object.freeze({
	[SCHEDULE_ACTION_FLOW]: 'flowId',
	[SCHEDULE_ACTION_SYNCHRONIZATION]: 'synchronizationId',
})

/**
 * The target id a schedule entry names, or '' when it names none.
 *
 * @param {object} entry - the schedule entry.
 * @return {string} the id.
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
 */
export function scheduleTargetId(entry) {
	const key = entry ? SCHEDULE_ACTION_ARGUMENTS[entry.action] : undefined
	const value = key && entry.arguments ? entry.arguments[key] : undefined
	return typeof value === 'string' ? value : ''
}

/**
 * Every OpenRegister flow, as picker options.
 *
 * @return {Promise<Array<{id: string, label: string}>>} the options.
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
 */
export async function fetchScheduleFlows() {
	const { data } = await axios.get(generateUrl('/apps/openregister/api/flows'))
	const list = Array.isArray(data)
		? data
		: Array.isArray(data && data.results)
			? data.results
			: []
	return list
		.map((flow) => ({
			id: String((flow && (flow.uuid || flow.id)) || ''),
			label:
				(flow && (flow.name || flow.title))
				|| String((flow && (flow.uuid || flow.id)) || ''),
		}))
		.filter((option) => option.id !== '')
}

/**
 * The picker options for an action's targets.
 *
 * @param {string} action - the schedule action.
 * @return {Promise<Array<{id: string, label: string}>>} the options.
 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
 */
export function fetchScheduleTargets(action) {
	return action === SCHEDULE_ACTION_SYNCHRONIZATION
		? fetchConnectorSynchronizations()
		: fetchScheduleFlows()
}
