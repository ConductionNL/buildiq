<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->
<!--
  - ScriptStepForm — the "Run a script" step of the automation composer
  - (logic-script-step D1, D5, REQ-BQSS-001): the JavaScript the code runner
  - runs over the flow's items, how long it may run, and a note saying what
  - it does. The code is edited as text; buildiq never runs it. "Test script"
  - runs it once on sample items in OpenRegister's code runner (REQ-BQSS-004).
  -->
<template>
	<div class="script-step-form" data-testid="script-step-form">
		<p
			v-if="readOnly"
			class="script-step-form__locked"
			data-testid="script-step-locked">
			{{ t('buildiq', 'Only app owners can change a script step.') }}
		</p>
		<p class="script-step-form__hint">
			{{
				t(
					'buildiq',
					"The script is the body of a function that receives the items and returns items. It runs only in OpenRegister's code runner, with no network access, and only app owners may change it.",
				)
			}}
		</p>
		<CnJsonViewer
			:value="modelValue.code || ''"
			language="text"
			height="200px"
			:readOnly="readOnly"
			:aria-label="t('buildiq', 'Script')"
			data-testid="script-step-code"
			@update:value="emitKey('code', $event)" />
		<NcTextField
			:modelValue="String(modelValue.timeoutSeconds ?? '')"
			type="number"
			min="1"
			max="30"
			:disabled="readOnly"
			:label="t('buildiq', 'Time limit (seconds, 1 to 30)')"
			data-testid="script-step-timeout"
			@update:modelValue="emitKey('timeoutSeconds', timeoutValue($event))" />
		<NcTextField
			:modelValue="modelValue.note || ''"
			:disabled="readOnly"
			:label="t('buildiq', 'What the script does')"
			data-testid="script-step-note"
			@update:modelValue="emitKey('note', $event)" />
		<div class="script-step-form__test" data-testid="script-step-test">
			<CnJsonViewer
				:value="sampleText"
				language="json"
				height="120px"
				:aria-label="t('buildiq', 'Sample items (JSON)')"
				data-testid="script-step-sample"
				@update:value="sampleText = $event" />
			<NcButton
				:disabled="testDisabled"
				data-testid="script-step-test-button"
				@click="runTest">
				{{
					testing ? t('buildiq', 'Testing…') : t('buildiq', 'Test script')
				}}
			</NcButton>
			<p
				v-if="testError"
				class="script-step-form__error"
				role="alert"
				data-testid="script-step-test-error">
				{{ testError }}
			</p>
			<CnJsonViewer
				v-if="testItems !== null"
				:value="JSON.stringify(testItems, null, 2)"
				language="json"
				height="120px"
				:readOnly="true"
				:aria-label="t('buildiq', 'Returned items')"
				data-testid="script-step-test-result" />
			<pre
				v-if="testLogs.length > 0"
				class="script-step-form__logs"
				data-testid="script-step-test-logs"
				>{{ testLogs.join('\n') }}</pre>
		</div>
	</div>
</template>

<script>
import { CnJsonViewer } from '@conduction/nextcloud-vue'
import { NcButton, NcTextField } from '@nextcloud/vue'
import { parseSampleItems, testScriptStep } from '../services/scriptSteps.js'

export default {
	name: 'ScriptStepForm',
	components: { CnJsonViewer, NcButton, NcTextField },

	props: {
		modelValue: { type: Object, required: true },
		// REQ-BQSS-002: an editor reads the script but cannot change it.
		readOnly: { type: Boolean, default: false },
	},

	emits: ['update'],

	data() {
		return {
			sampleText: '{\n  \n}',
			testing: false,
			testItems: null,
			testLogs: [],
			testError: '',
		}
	},

	computed: {
		/**
		 * Whether "Test script" cannot be pressed: no code, or a test is running.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-a-maker-tests-a-script-on-sample-items-req-bqss-004
		 */
		testDisabled() {
			return this.testing || String(this.modelValue.code || '').trim() === ''
		},
	},

	methods: {
		/**
		 * Run the script on the sample items in OpenRegister's code runner and
		 * show what came back, or why it failed. Nothing is written.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-a-maker-tests-a-script-on-sample-items-req-bqss-004
		 */
		async runTest() {
			this.testItems = null
			this.testLogs = []
			const sample = parseSampleItems(this.sampleText)
			this.testError = sample.error
			if (sample.error !== '') {
				return
			}
			this.testing = true
			try {
				const answer = await testScriptStep(this.modelValue, sample.items)
				this.testLogs = answer.logs
				this.testError = answer.error
				this.testItems = answer.error === '' ? answer.items : null
			} finally {
				this.testing = false
			}
		},

		/**
		 * Hand one changed field to the composer.
		 *
		 * @param {string} key - the field.
		 * @param {unknown} value - its new value.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
		 */
		emitKey(key, value) {
			if (this.readOnly) {
				return
			}
			this.$emit('update', { key, value })
		},

		/**
		 * The typed time limit as a number, or '' while the field is empty.
		 *
		 * @param {string} text - what was typed.
		 * @return {number|string}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
		 */
		timeoutValue(text) {
			const trimmed = String(text ?? '').trim()
			return trimmed === '' ? '' : Number(trimmed)
		},
	},
}
</script>

<style scoped>
.script-step-form {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.script-step-form__locked {
	font-weight: bold;
	margin: 0;
}

.script-step-form__test {
	display: flex;
	flex-direction: column;
	gap: 8px;
	align-items: flex-start;
}

.script-step-form__test > * {
	align-self: stretch;
}

.script-step-form__test > button {
	align-self: flex-start;
}

.script-step-form__error {
	color: var(--color-error-text, var(--color-error));
	margin: 0;
}

.script-step-form__logs {
	background: var(--color-background-dark);
	border-radius: var(--border-radius);
	margin: 0;
	padding: 8px;
	white-space: pre-wrap;
}

.script-step-form__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
}
</style>
