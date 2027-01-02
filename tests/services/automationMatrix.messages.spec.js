/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for the messages the automation editor shows when a trigger and
 * action combination is blocked, and for the combinations it accepts.
 *
 * @spec openspec/specs/automation-designer/spec.md#scenario-unsupported-action-for-an-event-trigger-is-blocked-in-the-editor
 * @spec openspec/specs/automation-designer/spec.md#scenario-approval-action-on-a-schedule-trigger-is-blocked
 * @spec openspec/specs/automation-designer/spec.md#scenario-approval-action-on-an-event-trigger-is-accepted
 * @spec openspec/specs/automation-designer/spec.md#scenario-generatedocument-action-on-a-schedule-trigger-is-blocked
 */

import { describe, expect, it } from 'vitest'
import {
	blockedActionReason,
	isActionAllowed,
} from '../../src/services/automationMatrix.js'

describe('blocked trigger and action combinations', () => {
	it('blocks run-synchronization on an object-created trigger with the not-expressible message', () => {
		expect(isActionAllowed('object-created', 'run-synchronization')).toBe(false)
		const reason = blockedActionReason('object-created', 'run-synchronization')
		expect(reason).toContain('not yet expressible declaratively')
	})

	it('blocks an approval on a schedule trigger and names the supported triggers', () => {
		expect(isActionAllowed('schedule', 'approval')).toBe(false)
		expect(blockedActionReason('schedule', 'approval')).toBe(
			'Approval actions are only supported on object-event and lifecycle-transition triggers in v1.',
		)
	})

	it('accepts an approval on an object-created trigger with no reason given', () => {
		expect(isActionAllowed('object-created', 'approval')).toBe(true)
		expect(blockedActionReason('object-created', 'approval')).toBe('')
	})

	it('blocks generateDocument on a schedule trigger and names the supported triggers', () => {
		expect(isActionAllowed('schedule', 'generateDocument')).toBe(false)
		expect(blockedActionReason('schedule', 'generateDocument')).toBe(
			'Document-generation actions are only supported on object-event and lifecycle-transition triggers in v1.',
		)
	})
})
