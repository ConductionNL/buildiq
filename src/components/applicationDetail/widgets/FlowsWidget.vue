<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->
<!--
	FlowsWidget — list the OpenRegister flows bound to this app, one row each.

	The fourth of the four structure tables on the app detail page, beside
	PagesWidget / MenuWidget / SchemasWidget. Business logic is the fourth part
	of an app (navigation, pages, data, logic), so it belongs on this page for
	the same reason the other three do: the app should be buildable from here
	without opening the running app.

	Flows live in OpenRegister, not in the manifest, so rows deep-link into
	OpenRegister rather than into a Buildiq designer.
-->
<template>
	<div class="ob-flows-widget">
		<header class="ob-flows-widget__header">
			<h3 class="ob-flows-widget__title">
				{{ t('buildiq', 'Flows') }}
			</h3>
		</header>
		<ul v-if="flows && flows.length > 0" class="ob-flows-widget__list">
			<li v-for="flow in flows" :key="flowKey(flow)">
				<a
					class="ob-flows-widget__row"
					:href="flowUrl(flow)"
					target="_blank"
					rel="noopener noreferrer">
					<span class="ob-flows-widget__row-name">{{
						flowName(flow)
					}}</span>
					<span class="ob-flows-widget__row-trigger">{{
						flow.trigger || '—'
					}}</span>
					<span class="ob-flows-widget__row-state">{{
						flowState(flow)
					}}</span>
				</a>
				<ul
					v-if="runOnLines(flow).length > 0"
					class="ob-flows-widget__run-on"
					:aria-label="t('buildiq', 'Run on')">
					<li v-for="line in runOnLines(flow)" :key="line">
						{{ line }}
					</li>
				</ul>
				<p v-if="lastRunText(flow)" class="ob-flows-widget__last-run">
					{{ lastRunText(flow) }}
				</p>
			</li>
		</ul>
		<p v-else class="ob-flows-widget__empty">
			{{ t('buildiq', 'No flows bound to this app yet.') }}
		</p>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export default {
	name: 'FlowsWidget',

	props: {
		// No appSlug: a flow row deep-links into OpenRegister, which owns the
		// flow, so nothing here is scoped by the Buildiq app slug.
		flows: { type: Array, default: () => [] },
	},

	data() {
		return {
			/** The last run per flow uuid: `{ status, created }`, or null when it never ran. */
			lastRuns: {},
		}
	},

	watch: {
		flows: {
			immediate: true,
			/**
			 * Reload the last runs whenever the bound flows change.
			 *
			 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-the-app-shows-where-its-flows-run-req-bqsf-005
			 */
			handler() {
				this.loadLastRuns()
			},
		},
	},

	methods: {
		/**
		 * The uuid of the flow a row stands for: a binding's `flow`, or a flow
		 * record's own uuid or id.
		 *
		 * @param {object} flow The binding or flow record.
		 *
		 * @return {string} The uuid, '' when there is none.
		 *
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md
		 */
		flowUuid(flow) {
			if (!flow) {
				return ''
			}
			const ref = typeof flow.flow === 'string' ? flow.flow : ''
			return String(ref || flow.uuid || flow.id || '')
		},

		/**
		 * Where a bound flow runs, one line per `runOn` entry (REQ-BQSF-005).
		 *
		 * @param {object} flow The binding.
		 *
		 * @return {string[]} The lines.
		 *
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md
		 */
		runOnLines(flow) {
			const entries = flow && Array.isArray(flow.runOn) ? flow.runOn : []
			const events = {
				'object.created': this.t('buildiq', 'when a {schema} is created'),
				'object.updated': this.t('buildiq', 'when a {schema} is updated'),
				'object.deleted': this.t('buildiq', 'when a {schema} is deleted'),
			}
			return entries
				.filter(
					(entry) =>
						entry
						&& typeof entry.schema === 'string'
						&& entry.schema !== '',
				)
				.map((entry) => {
					const template =
						entry.mode === 'from-record'
							? this.t('buildiq', 'from a {schema} record')
							: events[entry.event]
					return template ? template.replace('{schema}', entry.schema) : ''
				})
				.filter((line) => line !== '')
		},

		/**
		 * The status and time of a flow's last run, or that it has not run yet.
		 *
		 * @param {object} flow The binding.
		 *
		 * @return {string}
		 *
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md
		 */
		lastRunText(flow) {
			const uuid = this.flowUuid(flow)
			if (!Object.hasOwn(this.lastRuns, uuid)) {
				return ''
			}
			const run = this.lastRuns[uuid]
			if (!run) {
				return this.t('buildiq', 'Not run yet')
			}
			const when = run.created ? new Date(run.created) : null
			const time =
				when && !Number.isNaN(when.getTime()) ? when.toLocaleString() : ''
			return this.t('buildiq', 'Last run: {status} {time}')
				.replace('{status}', String(run.status || ''))
				.replace('{time}', time)
				.trim()
		},

		/**
		 * Read the last run of every bound flow from OpenRegister's flow runs.
		 * A flow whose runs cannot be read shows no last-run line rather than a guess.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md
		 */
		async loadLastRuns() {
			const uuids = [
				...new Set(
					(this.flows || [])
						.map((flow) => this.flowUuid(flow))
						.filter(Boolean),
				),
			]
			const runs = {}
			await Promise.all(
				uuids.map(async (uuid) => {
					try {
						const { data } = await axios.get(
							generateUrl('/apps/openregister/api/flow-runs'),
							{ params: { flowId: uuid, limit: 1 } },
						)
						const first = Array.isArray(data?.results)
							? data.results[0]
							: undefined
						runs[uuid] = first
							? { status: first.status, created: first.created }
							: null
					} catch {
						// Unreadable runs: the row shows no last-run line.
					}
				}),
			)
			this.lastRuns = runs
		},

		/**
		 * A stable list key for a flow.
		 *
		 * Flows come from OpenRegister, where the uuid is the identity and the
		 * name is user-editable, so the uuid is preferred.
		 *
		 * @param {object} flow The flow record.
		 *
		 * @return {string}
		 *
		 * @spec exclude presentational key helper on a display-only widget
		 */
		flowKey(flow) {
			return this.flowUuid(flow) || String((flow && flow.name) || '')
		},

		/**
		 * The label to show for a flow.
		 *
		 * @param {object} flow The flow record.
		 *
		 * @return {string}
		 *
		 * @spec exclude presentational label helper on a display-only widget
		 */
		flowName(flow) {
			return String(
				(flow && (flow.label || flow.name || this.flowUuid(flow))) || '—',
			)
		},

		/**
		 * Whether the flow is currently enabled, as a readable word.
		 *
		 * `enabled` is absent on older records. Absent is NOT the same as
		 * disabled, so an unknown state says so rather than defaulting to the
		 * innocent-looking answer.
		 *
		 * @param {object} flow The flow record.
		 *
		 * @return {string}
		 *
		 * @spec exclude presentational state helper on a display-only widget
		 */
		flowState(flow) {
			if (!flow || flow.enabled === undefined || flow.enabled === null) {
				return this.t('buildiq', 'Unknown')
			}

			return flow.enabled
				? this.t('buildiq', 'Enabled')
				: this.t('buildiq', 'Disabled')
		},

		/**
		 * A flow's URL in OpenRegister.
		 *
		 * Flows are OpenRegister objects, so editing them belongs there. This
		 * widget lists them and hands off; it does not wrap OpenRegister's own
		 * editor (ADR-022). Returns null for a flow with no id, so the row
		 * renders an anchor without an href: inert, not a broken link.
		 *
		 * @param {object} flow The flow record.
		 *
		 * @return {string|null} The URL, or null when the flow has no id.
		 *
		 * @spec exclude deep-link hand-off to OpenRegister, no app-local behaviour
		 */
		flowUrl(flow) {
			const uuid = this.flowUuid(flow)
			if (!uuid) {
				return null
			}

			return generateUrl('/apps/openregister/flows/{uuid}', {
				uuid: String(uuid),
			})
		},
	},
}
</script>

<style scoped>
.ob-flows-widget {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px 16px;
}

.ob-flows-widget__header {
	display: flex;
	align-items: baseline;
	justify-content: space-between;
	margin-bottom: 8px;
}

.ob-flows-widget__title {
	font-size: 15px;
	font-weight: 600;
	margin: 0;
}

.ob-flows-widget__list {
	display: flex;
	flex-direction: column;
	gap: 2px;
	list-style: none;
	margin: 0;
	padding: 0;
}

.ob-flows-widget__row {
	display: grid;
	grid-template-columns: 2fr 1fr auto;
	gap: 8px;
	align-items: center;
	padding: 6px 4px;
	border-radius: var(--border-radius);
	color: inherit;
	text-decoration: none;
}

.ob-flows-widget__row:hover,
.ob-flows-widget__row:focus-visible {
	background: var(--color-background-hover);
}

.ob-flows-widget__row-name {
	font-weight: 500;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.ob-flows-widget__row-trigger,
.ob-flows-widget__row-state {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.ob-flows-widget__run-on,
.ob-flows-widget__last-run {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	margin: 0 4px 4px;
	padding: 0;
	list-style: none;
}

.ob-flows-widget__empty {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	margin: 0;
}
</style>
