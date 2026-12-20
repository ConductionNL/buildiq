<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - AutomationTestPanelModal — dry-run sandbox for one automation (spec
  - automation-designer REQ-AUTD-007), modelled on RuleSetTestSandboxModal.
  - Accepts a sample JSON payload and calls
  - `POST /api/automations/{uuid}/dry-run`, which compiles the automation
  - in-memory to its rules-backend representation and evaluates it with
  - `dryRun: true` — no side effect is ever dispatched and no compiled
  - artifact is mutated (design.md Decision 9).
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Test automation')"
		:subtitle="automation.name || automation.slug"
		size="normal"
		@closing="$emit('close')">
		<div class="automation-test-panel">
			<NcTextArea
				v-model="payloadText"
				:label="t('buildiq', 'Sample payload (JSON)')"
				data-testid="dry-run-payload" />

			<NcButton
				variant="primary"
				:disabled="running"
				data-testid="dry-run-button"
				@click="run">
				{{ running ? t('buildiq', 'Running…') : t('buildiq', 'Run') }}
			</NcButton>

			<div
				v-if="result"
				class="automation-test-panel__result"
				data-testid="dry-run-result">
				<p
					v-if="result.conditionMatched"
					class="automation-test-panel__matched">
					{{ t('buildiq', 'Condition matched. Would-be actions:') }}
				</p>
				<p
					v-else
					class="automation-test-panel__unmatched"
					data-testid="dry-run-no-match">
					{{
						t(
							'buildiq',
							'Condition did not match. No actions would run.',
						)
					}}
				</p>

				<ul
					v-if="result.conditionMatched"
					class="automation-test-panel__actions">
					<li
						v-for="(action, index) in result.actions"
						:key="index"
						data-testid="dry-run-action">
						{{ action }}
					</li>
				</ul>

				<p
					v-for="(line, index) in approvalFormLines"
					v-show="result.conditionMatched"
					:key="'form-' + index"
					class="automation-test-panel__approval-form"
					data-testid="dry-run-approval-form">
					{{ line }}
				</p>

				<p
					v-if="result.errors && result.errors.length > 0"
					class="automation-test-panel__errors">
					{{ result.errors.join(', ') }}
				</p>

				<p class="automation-test-panel__duration">
					{{ t('buildiq', 'Duration') }}: {{ result.durationMs }}ms
				</p>

				<p
					v-if="result.approvalState && result.approvalState !== 'none'"
					class="automation-test-panel__approval-state"
					data-testid="dry-run-approval-state">
					{{ t('buildiq', 'Approval state') }}: {{ approvalStateLabel }}
				</p>
			</div>

			<NcNoteCard v-if="errorMessage" type="error">
				{{ errorMessage }}
			</NcNoteCard>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcTextArea } from '@nextcloud/vue'
import { formFieldsOf } from '../dialogs/approvalFormFields.js'

export default {
	name: 'AutomationTestPanelModal',
	components: { NcButton, CnDialog, NcNoteCard, NcTextArea },
	props: {
		automation: {
			type: Object,
			required: true,
		},
	},

	emits: ['close'],
	data() {
		return {
			payloadText: '{}',
			running: false,
			result: null,
			errorMessage: '',
		}
	},

	computed: {
		/**
		 * One line per approval step that asks the approver for fields:
		 * "asks for 2 fields: bedrag, motivering" (logic-approval-task-form).
		 *
		 * @return {Array<string>}
		 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/design.md
		 */
		approvalFormLines() {
			const actions = Array.isArray(this.automation.actions)
				? this.automation.actions
				: []
			return actions
				.filter((action) => action && action.type === 'approval')
				.map((action) => formFieldsOf(action).map((entry) => entry.field))
				.filter((fields) => fields.length > 0)
				.map((fields) =>
					n(
						'buildiq',
						'asks for {count} field: {fields}',
						'asks for {count} fields: {fields}',
						fields.length,
						{ count: fields.length, fields: fields.join(', ') },
					),
				)
		},

		/**
		 * Human label for the automation's live approval state
		 * (spec REQ-AUTD-007 — dry-run reports the aggregate state alongside
		 * the would-be actions).
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#5.2
		 */
		approvalStateLabel() {
			const labels = {
				pending: t('buildiq', 'Pending'),
				approved: t('buildiq', 'Approved'),
				rejected: t('buildiq', 'Rejected'),
			}
			return (this.result && labels[this.result.approvalState]) || ''
		},
	},

	methods: {
		/**
		 * Run the dry-run evaluation (spec REQ-AUTD-007).
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/automation-designer/spec.md
		 */
		async run() {
			this.running = true
			this.errorMessage = ''
			this.result = null
			let payload = {}
			try {
				payload = JSON.parse(this.payloadText || '{}')
			} catch (error) {
				this.errorMessage = t(
					'buildiq',
					'The sample payload is not valid JSON.',
				)
				this.running = false
				return
			}

			try {
				const url = generateUrl(
					`/apps/buildiq/api/automations/${this.automation.id}/dry-run`,
				)
				const { data } = await axios.post(url, { payload })
				this.result = data
			} catch (error) {
				this.errorMessage = t('buildiq', 'Dry-run failed.')
			} finally {
				this.running = false
			}
		},
	},
}
</script>

<style scoped>
.automation-test-panel {
	padding: 16px;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.automation-test-panel__result {
	border-top: 1px solid var(--color-border);
	padding-top: 12px;
}

.automation-test-panel__matched {
	color: var(--color-success);
}

.automation-test-panel__unmatched {
	color: var(--color-text-maxcontrast);
}

.automation-test-panel__actions {
	margin: 0 0 8px;
	padding-left: 20px;
}

.automation-test-panel__errors {
	color: var(--color-error-text, var(--color-error));
}

.automation-test-panel__duration {
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
}

.automation-test-panel__approval-form {
	margin: 0 0 8px;
	color: var(--color-text-maxcontrast);
}

.automation-test-panel__approval-state {
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
	font-weight: bold;
}
</style>
