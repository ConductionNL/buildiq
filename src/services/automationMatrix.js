// SPDX-License-Identifier: EUPL-1.2
/**
 * automationMatrix — the single shared v1 compilation matrix constant
 * (design.md Decision 2 of the automation-designer change, extended by
 * design.md Decision 1 of automation-approval-steps and design.md Decision 2
 * of automation-document-action): which ACTION types are expressible for a
 * given TRIGGER type, and whether a CONDITION may be attached. Consumed by
 * `AutomationEditDialog` (inline validation + disabling unsupported
 * combinations), the Automations list (badge text) and
 * `AutomationCompilerService`'s PHP-side enforcement — the two must be
 * kept in sync by hand (no cross-language codegen exists), so this file's
 * shape is the canonical reference the PHP docblock cites back to.
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.3
 * @spec openspec/specs/automation-designer/spec.md#req-autd-003
 *
 * DEVIATION FROM design.md (documented, mirrored from the backend — see
 * `lib/Service/AutomationCompilerService.php` class docblock): design.md's
 * Decision 2 table marks `manual` + `run-synchronization` as a ✅ "rules
 * backend" cell. No primitive to invoke an OpenConnector synchronization on
 * demand exists anywhere in buildiq; the compiler blocks that cell
 * fail-closed pending a verified OpenConnector "run now" API, so the matrix
 * here matches the compiler's ACTUAL enforced behaviour, not the
 * originally-proposed table.
 *
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#5.4
 * @spec openspec/specs/automation-designer/spec.md#req-autd-003
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.2
 * @spec openspec/specs/automation-designer/spec.md#req-autd-003
 */

/** Every trigger type the v1 designer supports. */
export const TRIGGER_TYPES = Object.freeze([
	'object-created',
	'object-updated',
	'object-deleted',
	'lifecycle-transition',
	'schedule',
	'manual',
	'email-received',
	'webhook-called',
])

/** Every action type the v1 designer supports. */
export const ACTION_TYPES = Object.freeze([
	'send-notification',
	'run-flow',
	'run-synchronization',
	'object-op',
	'webhook',
	'approval',
	'generateDocument',
	'rule-decision',
	'ai-step',
	'run-automation',
	'script-step',
])

/**
 * Trigger type → allowed action types (mirrors
 * `AutomationCompilerService::MATRIX` exactly). `approval` (automation-
 * approval-steps) is expressible only on the event/lifecycle-transition
 * triggers — an approval step binds to a concrete object instance, which
 * only those triggers carry (design.md Decision 1). `generateDocument`
 * (automation-document-action) is expressible on the SAME four triggers for
 * the identical reason — Docudesk generates a document FOR a concrete
 * object instance, which a `schedule`/`manual` trigger does not carry.
 *
 * logic-automation-actions-that-run (D1, D3): the flow actions `object-op`,
 * `webhook` and `rule-decision` compile to one OpenRegister flow, which the
 * compiler builds for an object event or a manual trigger before it consults
 * its own matrix, so they are offered there too.
 *
 * logic-shared-flows-and-automations (D4): "Run another automation" compiles
 * to a sub-flow step of the same flow, so it is offered wherever a flow runs.
 *
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
 */
export const MATRIX = Object.freeze({
	'object-created': Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'rule-decision',
		'approval',
		'generateDocument',
		'ai-step',
		'run-automation',
	]),
	'object-updated': Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'rule-decision',
		'approval',
		'generateDocument',
		'ai-step',
		'run-automation',
	]),
	'object-deleted': Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'rule-decision',
		'approval',
		'generateDocument',
		'run-automation',
	]),
	'lifecycle-transition': Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'approval',
		'generateDocument',
	]),
	// schedules-editor-flow-migration: a schedule runs a flow; the classic
	// synchronization stays for automations that already use it (ADR-092).
	schedule: Object.freeze(['run-flow', 'run-synchronization']),
	// logic-script-step D1: a script step runs where a flow runs from a
	// manual, mail or webhook trigger (AutomationCompilerService::MATRIX).
	manual: Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'rule-decision',
		'ai-step',
		'run-automation',
		'script-step',
	]),
	// logic-email-and-webhook-triggers D1: started by integriq, flow steps only.
	'email-received': Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'rule-decision',
		'run-automation',
		'script-step',
	]),
	'webhook-called': Object.freeze([
		'send-notification',
		'object-op',
		'webhook',
		'rule-decision',
		'run-automation',
		'script-step',
	]),
})

/** Trigger types on which a condition is v1-supported. */
export const CONDITION_ALLOWED_TRIGGERS = Object.freeze(['manual'])

/**
 * Whether a trigger/action combination is expressible in v1.
 *
 * @param {string} triggerType - the automation's trigger type.
 * @param {string} actionType - the candidate action type.
 * @return {boolean}
 */
export function isActionAllowed(triggerType, actionType) {
	const allowed = MATRIX[triggerType]
	if (!allowed) {
		return false
	}
	return allowed.includes(actionType)
}

/**
 * Whether a condition may be attached to the given trigger type in v1.
 *
 * @param {string} triggerType - the automation's trigger type.
 * @return {boolean}
 */
export function isConditionAllowed(triggerType) {
	return CONDITION_ALLOWED_TRIGGERS.includes(triggerType)
}

/**
 * Human-readable reason a combination is blocked, or empty string when
 * allowed. Mirrors the message shape `AutomationCompilerService` throws
 * (REQ-AUTD-003 — "not yet expressible declaratively").
 *
 * @param {string} triggerType - the automation's trigger type.
 * @param {string} actionType - the candidate action type.
 * @return {string}
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.2
 */
export function blockedActionReason(triggerType, actionType) {
	if (isActionAllowed(triggerType, actionType)) {
		return ''
	}
	if (actionType === 'approval') {
		return t(
			'buildiq',
			'Approval actions are only supported on object-event and lifecycle-transition triggers in v1.',
		)
	}
	if (actionType === 'generateDocument') {
		return t(
			'buildiq',
			'Document-generation actions are only supported on object-event and lifecycle-transition triggers in v1.',
		)
	}
	return t(
		'buildiq',
		'Trigger "{trigger}" + action "{action}" is not yet expressible declaratively.',
		{ trigger: triggerType, action: actionType },
	)
}

/**
 * Human-readable reason a condition is blocked on the given trigger, or
 * empty string when allowed.
 *
 * @param {string} triggerType - the automation's trigger type.
 * @return {string}
 *
 * @spec openspec/specs/automation-designer/spec.md
 */
export function blockedConditionReason(triggerType) {
	if (isConditionAllowed(triggerType)) {
		return ''
	}
	return t(
		'buildiq',
		'A condition is only supported on the "manual" trigger in v1.',
	)
}
