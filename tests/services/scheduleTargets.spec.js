/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What a schedule can run (schedules-editor-flow-migration).
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@nextcloud/axios', () => ({ default: { get: (...a) => get(...a) } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (u) => `/index.php${u}` }))
const syncs = vi.fn()
vi.mock('../../src/services/connectorSynchronizations.js', () => ({
	fetchConnectorSynchronizations: () => syncs(),
}))

const { fetchScheduleFlows, fetchScheduleTargets, scheduleTargetId } =
	await import('../../src/services/scheduleTargets.js')

describe('scheduleTargets', () => {
	beforeEach(() => {
		get.mockReset()
		syncs.mockReset()
	})

	it('lists OpenRegister flows by uuid and name', async () => {
		get.mockResolvedValue({
			data: {
				results: [
					{ id: 4, uuid: 'f-1', name: 'Import TenderNed' },
					{ name: 'no id' },
				],
			},
		})
		expect(await fetchScheduleFlows()).toEqual([
			{ id: 'f-1', label: 'Import TenderNed' },
		])
		expect(get).toHaveBeenCalledWith('/index.php/apps/openregister/api/flows')
	})

	it('loads flows for a flow schedule and synchronizations only for the classic one', async () => {
		get.mockResolvedValue({ data: [] })
		syncs.mockResolvedValue([{ id: 's-1', label: 'Sync' }])
		expect(await fetchScheduleTargets('openregister:flow')).toEqual([])
		expect(await fetchScheduleTargets('openconnector:synchronization')).toEqual([
			{ id: 's-1', label: 'Sync' },
		])
	})

	it('reads the id from the argument the action names', () => {
		expect(
			scheduleTargetId({
				action: 'openregister:flow',
				arguments: { flowId: 'f-1' },
			}),
		).toBe('f-1')
		expect(
			scheduleTargetId({
				action: 'openconnector:synchronization',
				arguments: { synchronizationId: 's-1' },
			}),
		).toBe('s-1')
		expect(
			scheduleTargetId({
				action: 'openregister:flow',
				arguments: { synchronizationId: 's-1' },
			}),
		).toBe('')
		expect(scheduleTargetId(null)).toBe('')
	})
})
