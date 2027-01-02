import { validateManifest } from '@conduction/nextcloud-vue'
// SPDX-License-Identifier: EUPL-1.2
/**
 * useCopilot — Vue 2.7 composable owning the copilot state machine
 * (`idle -> planning -> review -> executing -> done | error`), a
 * session-cached health probe, and the client-side canonical manifest v2
 * validator gate (design.md Decision 3, layer 4): `canApprove` stays false
 * while any predicted manifest fails `validateManifest`
 * (`@conduction/nextcloud-vue`, ADR-024) — a failed layer means nothing can
 * be applied, matching the server-side layers enforced in CopilotService.
 *
 * @spec openspec/specs/ai-copilot/spec.md
 */
import { computed, ref } from 'vue'
import {
	discardRun,
	executePlan,
	fetchCopilotHealth,
	requestPlan,
} from '../services/copilot.js'

/** @type {{available: boolean, reason?: string}|null} */
let healthCache = null

/**
 * Test helper — clear the module-level health cache.
 *
 * @return {void}
 * @spec openspec/specs/ai-copilot/spec.md
 */
export function clearCopilotHealthCache() {
	healthCache = null
}

/**
 * The plan request body for a brief and the options that narrow it.
 *
 * @param {string} brief - natural-language brief.
 * @param {object} options - `{ appSlug, agentId, versionSlug, documentFileId }`, each optional.
 * @return {object} The request body.
 * @spec openspec/specs/ai-copilot/spec.md
 */
function planRequest(brief, options) {
	const { appSlug, agentId, versionSlug, documentFileId } = options
	return { brief, appSlug, agentId, versionSlug, documentFileId }
}

/**
 * Validate every predicted manifest in a plan response with the canonical
 * manifest v2 validator.
 *
 * @param {object} manifests - `{ versionKey: { current, predicted } }` from the plan response.
 * @return {Map<string, Array<string>>} versionKey -> validation error list (empty when valid).
 * @spec openspec/specs/ai-copilot/spec.md
 */
function validatePredictedManifests(manifests) {
	const result = new Map()
	if (!manifests || typeof manifests !== 'object') {
		return result
	}
	for (const [versionKey, pair] of Object.entries(manifests)) {
		const predicted = pair && pair.predicted
		if (!predicted) {
			continue
		}
		try {
			const outcome = validateManifest
				? validateManifest(predicted)
				: { valid: true, errors: [] }
			result.set(versionKey, outcome.valid ? [] : outcome.errors || [])
		} catch (e) {
			result.set(versionKey, [
				`validator threw: ${e && e.message ? e.message : e}`,
			])
		}
	}
	return result
}

/**
 * The validator messages of a plan's predicted manifests, flattened in
 * first-seen order and de-duplicated; only non-empty strings are kept.
 *
 * @param {Map<string, Array<string>|null>} errorsByManifest - the messages per predicted manifest.
 * @return {Array<string>} the messages.
 */
export function uniqueValidatorMessages(errorsByManifest) {
	const seen = new Set()
	for (const errors of errorsByManifest.values()) {
		for (const line of errors || []) {
			if (typeof line === 'string' && line.length > 0) {
				seen.add(line)
			}
		}
	}
	return [...seen]
}

/**
 * Own the copilot plan/review/approve/execute state machine.
 *
 * @return {object} Reactive copilot state + actions.
 * @spec openspec/specs/ai-copilot/spec.md
 */
export function useCopilot() {
	const state = ref('idle')
	const health = ref(healthCache)
	const plan = ref(null)
	const manifestErrors = ref(new Map())
	const errorMessage = ref('')
	// What the AI provider itself said about a failure, shown as a detail line
	// under `errorMessage` so "no provider configured" never reads as "your
	// wording was wrong".
	const errorDetail = ref('')
	const executeResult = ref(null)
	// The brief that produced the current/last plan — carried through to
	// execute()/discard() so an agent-scoped AgentRun record captures the
	// original prompt (spec `agent-workspace`).
	const lastPrompt = ref('')
	// Every plan request carries a turn number. `discard()` bumps it, so the
	// answer to a turn the user has already walked away from is dropped instead
	// of re-opening a proposal over whatever they are doing now.
	let turn = 0

	const isAvailable = computed(() => !!(health.value && health.value.available))

	/**
	 * `canApprove` is false while the plan is missing, while any predicted
	 * manifest fails the canonical validator, or while not in the review state.
	 *
	 * @return {boolean}
	 */
	const canApprove = computed(() => {
		if (state.value !== 'review' || !plan.value) {
			return false
		}
		for (const errors of manifestErrors.value.values()) {
			if (errors.length > 0) {
				return false
			}
		}
		return true
	})

	/**
	 * Probe (and cache for the session) copilot availability.
	 *
	 * @return {Promise<{available: boolean, reason?: string}>}
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	async function checkHealth() {
		if (healthCache) {
			health.value = healthCache
			return healthCache
		}
		const result = await fetchCopilotHealth()
		healthCache = result
		health.value = result
		return result
	}

	/**
	 * Request a plan for a brief, moving to the `review` state on success.
	 *
	 * @param {string} brief - natural-language brief.
	 * @param {object} [options] - what narrows the plan.
	 * @param {string} [options.appSlug] - existing target app slug. Ignored
	 *   server-side when `agentId` is given.
	 * @param {string} [options.agentId] - Agent id narrowing the effective tool
	 *   allow-list and prefixing its instructions onto the system prompt
	 *   (spec `agent-workspace`).
	 * @param {string} [options.versionSlug] - the version the caller is editing; steps that
	 *   omit a version are settled on it server-side.
	 * @param {number} [options.documentFileId] - Files id of a requirements document read server-side.
	 * @return {Promise<void>}
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
	 */
	async function generatePlan(brief, options = {}) {
		const thisTurn = ++turn
		startPlanning(brief)
		try {
			const result = await requestPlan(planRequest(brief, options))
			if (thisTurn !== turn) {
				return
			}
			plan.value = result
			manifestErrors.value = validatePredictedManifests(result?.manifests)
			state.value = 'review'
		} catch (err) {
			if (thisTurn !== turn) {
				return
			}
			showError(err, 'Failed to generate a plan.')
		}
	}

	/**
	 * Clear the previous turn and enter the `planning` state for a new brief.
	 *
	 * @param {string} brief - natural-language brief.
	 * @return {void}
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	function startPlanning(brief) {
		state.value = 'planning'
		errorMessage.value = ''
		errorDetail.value = ''
		plan.value = null
		manifestErrors.value = new Map()
		lastPrompt.value = brief
	}

	/**
	 * Enter the `error` state with a request's message and the provider's detail.
	 *
	 * @param {Error|null} err - what the request threw.
	 * @param {string} fallback - the message when the error carries none.
	 * @return {void}
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	function showError(err, fallback) {
		errorMessage.value = (err && err.message) || fallback
		errorDetail.value = (err && err.providerMessage) || ''
		state.value = 'error'
	}

	/**
	 * Approve the reviewed plan — sends the execute request. No-op unless
	 * `canApprove` is true (guards against a stale/invalid plan being applied).
	 *
	 * @param {string} [agentId] - optional Agent id this plan was planned with
	 *   (spec `agent-workspace`) — threaded through so the resulting AgentRun
	 *   record captures the full turn.
	 * @return {Promise<void>}
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
	 */
	async function approve(agentId) {
		if (!canApprove.value || !plan.value) {
			return
		}
		state.value = 'executing'
		errorMessage.value = ''
		errorDetail.value = ''
		try {
			const result = await executePlan(
				// traceId: the run keeps this plan's model steps (REQ-BQAG-004).
				{
					summary: plan.value.summary,
					steps: plan.value.steps,
					traceId: plan.value.traceId,
				},
				{ agentId, prompt: lastPrompt.value },
			)
			executeResult.value = result
			state.value = 'done'
		} catch (err) {
			showError(err, 'Failed to execute the plan.')
		}
	}

	/**
	 * Discard the current proposal — resets to `idle`. Sends no request for
	 * the bare copilot path (`agentId` omitted, unchanged from before this
	 * change); for an agent-scoped chat, best-effort logs the discarded turn
	 * as an AgentRun (spec `agent-workspace` "A discarded proposal is still
	 * logged").
	 *
	 * @param {string} [agentId] - optional Agent id this plan was planned with.
	 * @return {void}
	 * @spec openspec/specs/ai-copilot/spec.md
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	function discard(agentId) {
		turn += 1
		if (agentId && plan.value) {
			discardRun({
				agentId,
				prompt: lastPrompt.value,
				plan: {
					summary: plan.value.summary,
					steps: plan.value.steps,
					traceId: plan.value.traceId,
				},
			})
		}
		state.value = 'idle'
		plan.value = null
		manifestErrors.value = new Map()
		errorMessage.value = ''
		errorDetail.value = ''
		executeResult.value = null
	}

	const status = { state, health, isAvailable, plan, manifestErrors, canApprove }
	const results = { errorMessage, errorDetail, executeResult }
	const actions = { checkHealth, generatePlan, approve, discard }
	return { ...status, ...results, ...actions }
}
