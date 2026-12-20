// SPDX-License-Identifier: EUPL-1.2
/**
 * copilot — thin fetch wrapper around the three AI-copilot endpoints
 * (spec `ai-copilot`, REQ-OBAIC-001/002/004). No state lives here — the
 * `useCopilot` composable owns the state machine; this module only talks
 * to the network and normalises every failure into `{error, message}`.
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { refusalData, refusalStatus } from './requestRefusal.js'

/**
 * Normalise an axios rejection into `{status, error, message, providerMessage}`.
 *
 * `providerMessage` carries what the AI provider itself said (e.g. "Chat
 * provider is not configured"), so the panel can show the cause under the
 * message instead of leaving the user guessing at their own wording.
 *
 * @param {Error} err - the axios error.
 * @return {{status: number, error: string, message: string, providerMessage: string}}
 * @spec openspec/specs/ai-copilot/spec.md
 */
function normaliseError(err) {
	const data = refusalData(err)
	return {
		status: refusalStatus(err),
		error: data.error || 'network_error',
		message: data.message || err.message || 'Request failed.',
		providerMessage: data.providerMessage || '',
	}
}

/**
 * GET /api/copilot/health — probe AI copilot availability.
 *
 * `knowledgeRetrieval` says whether an agent's knowledge is searched for the
 * passages that match a request instead of read whole under the budget
 * (ai-agents-knowledge-and-run-trace T08); it is on both answers.
 *
 * @return {Promise<{available: boolean, reason?: string, knowledgeRetrieval: boolean}>} Never rejects —
 *   a network/503 failure resolves to `{available: false, reason}`.
 * @spec openspec/specs/ai-copilot/spec.md
 */
export async function fetchCopilotHealth() {
	try {
		const response = await axios.get(
			generateUrl('/apps/buildiq/api/copilot/health'),
		)
		const data = (response && response.data) || {}
		return {
			available: true,
			knowledgeRetrieval: data.knowledgeRetrieval === true,
		}
	} catch (err) {
		// The health envelope carries its machine-readable code under `reason`
		// (`unsupported_server` | `no_provider`), not `error` like the plan/
		// execute envelopes — read it directly rather than via normaliseError().
		const data = (err && err.response && err.response.data) || {}
		return {
			available: false,
			reason: data.reason || 'unsupported_server',
			knowledgeRetrieval: data.knowledgeRetrieval === true,
		}
	}
}

/**
 * POST /api/copilot/plan — turn a brief into a validated, reviewable plan.
 *
 * @param {object} params - request params.
 * @param {string} params.brief - natural-language brief (1-2000 chars).
 * @param {string} [params.appSlug] - optional existing target app slug. Ignored
 *   server-side (overridden by the resolved agent's applicationSlug) when
 *   `agentId` is given.
 * @param {string} [params.agentId] - optional Agent id narrowing the effective
 *   tool allow-list and prefixing its instructions onto the system prompt
 *   (spec `agent-workspace`).
 * @param {string} [params.versionSlug] - the version the caller is editing; every
 *   step that omits `versionSlug` is settled on it server-side.
 * @param {number} [params.documentFileId] - Files id of a requirements document the
 *   server reads as the caller; with one, the brief may be empty.
 * @return {Promise<{summary: string, steps: Array, manifests: object}>}
 * @throws {{status: number, error: string, message: string}} Normalised error envelope.
 * @spec openspec/specs/ai-copilot/spec.md
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
 */
export async function requestPlan({
	brief,
	appSlug,
	agentId,
	versionSlug,
	documentFileId,
} = {}) {
	try {
		const url = generateUrl('/apps/buildiq/api/copilot/plan')
		const { data } = await axios.post(url, {
			brief,
			appSlug,
			agentId,
			versionSlug,
			documentFileId,
		})
		return data
	} catch (err) {
		throw normaliseError(err)
	}
}

/**
 * POST /api/copilot/execute — execute a reviewed plan atomically.
 *
 * @param {{summary: string, steps: Array}} plan - the reviewed plan, echoed back verbatim.
 * @param {object} [options] - agent-scoping options.
 * @param {string} [options.agentId] - optional Agent id this plan was planned with.
 * @param {string} [options.prompt] - the original brief for this turn, needed to write
 *   a complete AgentRun record. Ignored server-side when `agentId` is omitted.
 * @return {Promise<{results: Array}>}
 * @throws {{status: number, error: string, message: string}} Normalised error envelope.
 * @spec openspec/specs/ai-copilot/spec.md
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
 */
export async function executePlan(plan, { agentId, prompt } = {}) {
	try {
		const url = generateUrl('/apps/buildiq/api/copilot/execute')
		const { data } = await axios.post(url, { ...plan, agentId, prompt })
		return data
	} catch (err) {
		throw normaliseError(err)
	}
}

/**
 * POST /api/copilot/discard — log a discarded agent-chat proposal.
 *
 * Only ever called for the agent-scoped chat surface — the bare copilot
 * panel discards without sending any request (unchanged from before this
 * change).
 *
 * @param {object} params - request params.
 * @param {string} params.agentId - the Agent id this turn belongs to.
 * @param {string} params.prompt - the user's brief for this turn.
 * @param {{summary: string, steps: Array}} params.plan - the reviewed-then-discarded plan.
 * @return {Promise<void>} Resolves even on failure — a lost audit-log write must
 *   never block the user's discard action.
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
 */
export async function discardRun({ agentId, prompt, plan } = {}) {
	try {
		const url = generateUrl('/apps/buildiq/api/copilot/discard')
		await axios.post(url, { agentId, prompt, ...plan })
	} catch (err) {
		// Best-effort: a failed audit-log write must not surface as a user-facing error.
	}
}

/**
 * POST /api/copilot/assist — propose or explain one builder expression.
 *
 * @param {object} params - request params.
 * @param {string} params.target - `feel-condition` | `decision-rule` | `field-mapping` | `payload-template`.
 * @param {string} params.mode - `write` (turn `request` into a value) or `explain` (describe `current`).
 * @param {string} [params.request] - the maker's plain request (write mode).
 * @param {string} [params.current] - the editor's current value.
 * @param {string} params.appSlug - the app being edited; the caller must be an owner or editor.
 * @param {object} [params.context] - names only: `columns`, `paths`, `register`, `targetSchema`, `triggerSchema`.
 * @return {Promise<{mode: string, value?: (string|object), explanation: string}>} The server-checked answer.
 * @throws {{status: number, error: string, message: string}} Normalised error envelope.
 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
 */
export async function assist({
	target,
	mode,
	request = '',
	current = '',
	appSlug,
	context = {},
} = {}) {
	try {
		const url = generateUrl('/apps/buildiq/api/copilot/assist')
		const { data } = await axios.post(url, {
			target,
			mode,
			request,
			current,
			appSlug,
			context,
		})
		return data
	} catch (err) {
		throw normaliseError(err)
	}
}
