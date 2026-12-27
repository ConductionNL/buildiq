<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - AutomationRunsModal — the run log of one automation
  - (logic-automation-run-log REQ-BQRL-003, REQ-BQRL-004). Reads
  - `GET /api/automations/{uuid}/runs`, which applies the automation's own
  - access rules. Each run expands to the "Action | Outcome" table the test
  - panel uses, with its duration under it. A notification OpenRegister sent
  - comes back as a run of its own, from OpenRegister's record; a step
  - OpenRegister executes without a record is labelled, never given a success
  - or a failure.
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Runs')"
		:subtitle="automation.name || automation.slug"
		size="large"
		@closing="$emit('close')">
		<div class="automation-runs">
			<NcNoteCard
				v-if="entirelyInOpenRegister"
				type="info"
				data-testid="runs-entirely-in-openregister">
				{{ t('buildiq', 'This automation runs entirely in OpenRegister') }}
			</NcNoteCard>

			<template v-else>
				<NcSelect
					v-model="outcomeFilter"
					class="automation-runs__filter"
					:options="outcomeOptions"
					:inputLabel="t('buildiq', 'Outcome')"
					:clearable="false"
					data-testid="runs-outcome-filter"
					@update:modelValue="load" />

				<NcLoadingIcon v-if="loading" :size="32" />

				<NcNoteCard v-else-if="errorMessage" type="error">
					{{ errorMessage }}
				</NcNoteCard>

				<p
					v-else-if="runs.length === 0"
					class="automation-runs__empty"
					data-testid="runs-empty">
					{{ t('buildiq', 'No run in the last 90 days') }}
				</p>

				<table
					v-else
					class="automation-runs__table"
					data-testid="runs-table">
					<thead>
						<tr>
							<th scope="col">{{ t('buildiq', 'Time') }}</th>
							<th scope="col">{{ t('buildiq', 'Trigger') }}</th>
							<th scope="col">{{ t('buildiq', 'Object') }}</th>
							<th scope="col">{{ t('buildiq', 'Outcome') }}</th>
							<th scope="col">{{ t('buildiq', 'Duration') }}</th>
						</tr>
					</thead>
					<tbody>
						<template v-for="run in runs" :key="run.id">
							<tr
								class="automation-runs__run"
								:class="{
									'automation-runs__run--open': openRun === run.id,
								}"
								data-testid="run-row"
								tabindex="0"
								:aria-expanded="
									openRun === run.id ? 'true' : 'false'
								"
								@click="toggle(run.id)"
								@keydown.enter="toggle(run.id)">
								<td>{{ runTime(run.startedAt) }}</td>
								<td>{{ run.trigger }}</td>
								<td>
									<a
										v-if="objectLink(run)"
										:href="objectLink(run)"
										@click.stop
										>{{ run.subject.uuid }}</a
									>
								</td>
								<td
									:class="`automation-runs__outcome--${run.outcome}`">
									{{ outcomeLabel(run.outcome) }}
								</td>
								<td>{{ durationText(run) }}</td>
							</tr>
							<tr
								v-if="openRun === run.id"
								class="automation-runs__detail"
								data-testid="run-detail">
								<td colspan="5">
									<p
										v-if="run.reason"
										class="automation-runs__reason">
										{{ run.reason }}
									</p>
									<table class="automation-runs__steps">
										<thead>
											<tr>
												<th scope="col">
													{{ t('buildiq', 'Action') }}
												</th>
												<th scope="col">
													{{ t('buildiq', 'Outcome') }}
												</th>
											</tr>
										</thead>
										<tbody>
											<tr
												v-for="(step, index) in stepsOf(run)"
												:key="index"
												data-testid="run-step">
												<td>{{ step.action }}</td>
												<td
													:class="`automation-runs__outcome--${step.outcome}`">
													{{ outcomeLabel(step.outcome)
													}}<span v-if="stepDetail(step)"
														>:
														{{ stepDetail(step) }}</span
													>
												</td>
											</tr>
										</tbody>
									</table>
									<p
										v-if="durationText(run)"
										class="automation-runs__duration">
										{{ t('buildiq', 'Duration') }}
										{{ durationText(run) }}
									</p>
								</td>
							</tr>
						</template>
					</tbody>
				</table>
			</template>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcLoadingIcon, NcNoteCard, NcSelect } from '@nextcloud/vue'
import {
	durationText,
	OPENREGISTER_SOURCE,
	openRegisterSteps,
	outcomeLabel,
	runsEntirelyInOpenRegister,
	runTime,
	stepDetail,
} from '../utils/automationRuns.js'

export default {
	name: 'AutomationRunsModal',

	components: { NcLoadingIcon, CnDialog, NcNoteCard, NcSelect },

	props: {
		/** The automation whose runs to show. */
		automation: {
			type: Object,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			runs: [],
			loading: false,
			errorMessage: '',
			openRun: null,
			outcomeFilter: null,
		}
	},

	computed: {
		/**
		 * The outcome filter's options; "All" sends no filter.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/specs/automation-designer/spec.md#scenario-filtering-on-failures
		 */
		outcomeOptions() {
			return [
				{ id: '', label: t('buildiq', 'All') },
				...['succeeded', 'failed', 'skipped', 'waiting'].map((id) => ({
					id,
					label: outcomeLabel(id),
				})),
			]
		},

		/**
		 * Whether no action of the automation runs in buildiq or leaves a record in OpenRegister, so there is no log to show.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/automation-designer/spec.md#scenario-an-automation-with-no-record-anywhere-does-not-fake-a-log
		 */
		entirelyInOpenRegister() {
			return runsEntirelyInOpenRegister(this.automation)
		},
	},

	/**
	 * Pick the default outcome filter and read the runs, unless the automation runs entirely in OpenRegister.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-the-automations-page-shows-the-last-run-and-opens-the-run-log-req-bqrl-003
	 */
	mounted() {
		this.outcomeFilter = this.outcomeOptions[0]
		if (!this.entirelyInOpenRegister) {
			this.load()
		}
	},

	methods: {
		t,
		runTime,
		outcomeLabel,
		stepDetail,
		durationText,

		/**
		 * Read the runs, newest first, with the chosen outcome filter.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-the-automations-page-shows-the-last-run-and-opens-the-run-log-req-bqrl-003
		 */
		async load() {
			this.loading = true
			this.errorMessage = ''
			try {
				const params = {}
				if (this.outcomeFilter?.id) {
					params.outcome = this.outcomeFilter.id
				}
				const url = generateUrl(
					`/apps/buildiq/api/automations/${this.automation.id}/runs`,
				)
				const { data } = await axios.get(url, { params })
				this.runs = Array.isArray(data?.results) ? data.results : []
			} catch {
				this.runs = []
				this.errorMessage = t('buildiq', 'Could not load the runs.')
			} finally {
				this.loading = false
			}
		},

		/**
		 * Open or close one run's detail.
		 *
		 * @param {string} id The run id.
		 * @return {void}
		 * @spec openspec/specs/automation-designer/spec.md#scenario-the-run-detail-reads-like-a-test-result
		 */
		toggle(id) {
			this.openRun = this.openRun === id ? null : id
		},

		/**
		 * A run's recorded steps, then the steps OpenRegister executed without a
		 * record, labelled. A run read from OpenRegister's own record shows only its step.
		 *
		 * @param {object} run The run.
		 * @return {Array<{action: string, outcome: string, message: string}>}
		 * @spec openspec/specs/automation-designer/spec.md#scenario-a-mixed-automation-labels-the-openregister-step
		 * @spec openspec/specs/automation-designer/spec.md#scenario-a-notifications-runs-come-from-openregisters-record
		 */
		stepsOf(run) {
			const recorded = Array.isArray(run?.steps) ? run.steps : []
			if (run?.source === OPENREGISTER_SOURCE) {
				return recorded
			}
			const named = new Set(recorded.map((step) => step.action))
			return [
				...recorded,
				...openRegisterSteps(this.automation).filter(
					(step) => !named.has(step.action),
				),
			]
		},

		/**
		 * The link to the run's object in OpenRegister, or '' without one.
		 *
		 * @param {object} run The run.
		 * @return {string}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-the-automations-page-shows-the-last-run-and-opens-the-run-log-req-bqrl-003
		 */
		objectLink(run) {
			const subject = run?.subject
			if (!subject?.uuid) {
				return ''
			}
			return generateUrl(
				`/apps/openregister/objects/${encodeURIComponent(subject.uuid)}`,
			)
		},
	},
}
</script>

<style scoped>
.automation-runs {
	padding: 16px;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.automation-runs__filter {
	max-width: 240px;
}

.automation-runs__table,
.automation-runs__steps {
	width: 100%;
	border-collapse: collapse;
}

.automation-runs__table th,
.automation-runs__table td,
.automation-runs__steps th,
.automation-runs__steps td {
	text-align: start;
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
}

.automation-runs__run {
	cursor: pointer;
}

.automation-runs__run:hover,
.automation-runs__run--open,
.automation-runs__run:focus-visible {
	background-color: var(--color-background-hover);
}

.automation-runs__outcome--failed {
	color: var(--color-error-text);
}

.automation-runs__outcome--succeeded {
	color: var(--color-success-text);
}

.automation-runs__outcome--in-openregister,
.automation-runs__empty,
.automation-runs__duration,
.automation-runs__reason {
	color: var(--color-text-maxcontrast);
}
</style>
