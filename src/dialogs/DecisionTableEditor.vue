<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - DecisionTableEditor — grid editor for a DMN decision table (spec
  - business-rules-engine REQ-BRE-002 / REQ-BRE-012). Per ADR-004 modal
  - isolation it is a standalone CnDialog under src/dialogs/, imported by
  - RuleSetsPage, never inlined. Owns a staged copy of the table; emits `saved`
  - after persisting via OpenRegister REST, and `close` on cancel.
  -
  - The cell editor validates FEEL-subset cell conditions on the fly by calling
  - the same operator grammar the backend uses; a syntax error shows a red badge.
  - A live-preview payload box shows which rule a sample payload would match.
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Decision table editor')"
		size="large"
		@closing="$emit('close')">
		<div class="decision-table-editor">
			<NcTextField
				v-model="staged.name"
				:label="t('buildiq', 'Rule set name')"
				data-testid="rule-set-name" />

			<NcSelect
				v-model="staged.hitPolicy"
				:inputLabel="t('buildiq', 'Hit policy')"
				:options="hitPolicies"
				data-testid="hit-policy" />

			<h4>{{ t('buildiq', 'Input columns') }}</h4>
			<div
				v-for="(col, index) in staged.inputColumns"
				:key="'in-' + index"
				class="decision-table-editor__col">
				<NcTextField v-model="col.name" :label="t('buildiq', 'Name')" />
				<NcTextField
					v-model="col.expressionPath"
					:label="t('buildiq', 'Payload path')" />
				<NcButton variant="tertiary" @click="removeInput(index)">
					{{ t('buildiq', 'Remove') }}
				</NcButton>
			</div>
			<NcButton variant="secondary" @click="addInput">
				{{ t('buildiq', 'Add input column') }}
			</NcButton>

			<h4>{{ t('buildiq', 'Rules') }}</h4>
			<table class="decision-table-editor__grid">
				<thead>
					<tr>
						<th
							v-for="(col, index) in staged.inputColumns"
							:key="'h-' + index"
							scope="col">
							{{ col.name }}
						</th>
						<th scope="col">
							{{ t('buildiq', 'Decision') }}
						</th>
						<th scope="col">
							<span class="hidden-visually">{{
								t('buildiq', 'Ask AI')
							}}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="(rule, rIndex) in staged.rules"
						:key="'r-' + rIndex"
						:class="{
							'decision-table-editor__row--unreachable':
								shadowedBy(rIndex) > 0,
						}"
						data-testid="decision-rule-row">
						<td
							v-for="(col, cIndex) in staged.inputColumns"
							:key="'c-' + cIndex">
							<input
								v-model="rule.conditions[col.name]"
								class="decision-table-editor__cell"
								:class="{
									'decision-table-editor__cell--invalid':
										!isCellValid(rule.conditions[col.name]),
								}"
								:aria-label="col.name"
								@input="markDirty" />
						</td>
						<td>
							<input
								v-model="rule.values.decision"
								class="decision-table-editor__cell"
								:aria-label="t('buildiq', 'Decision')" />
						</td>
						<td>
							<span
								v-if="shadowedBy(rIndex) > 0"
								class="decision-table-editor__unreachable"
								data-testid="decision-rule-unreachable">
								{{
									t(
										'buildiq',
										'This rule is unreachable (shadowed by rule {rule})',
										{ rule: shadowedBy(rIndex) },
									)
								}}
							</span>
							<CopilotAssistButton
								target="decision-rule"
								:appSlug="ruleSet.ownerApp || ''"
								:current="assistRow(rule)"
								:context="assistContext"
								@accept="replaceRule(rIndex, $event)" />
						</td>
					</tr>
				</tbody>
			</table>
			<div class="decision-table-editor__add-rule">
				<NcButton variant="secondary" @click="addRule">
					{{ t('buildiq', 'Add rule') }}
				</NcButton>
				<CopilotAssistButton
					target="decision-rule"
					:appSlug="ruleSet.ownerApp || ''"
					:context="assistContext"
					data-testid="decision-table-propose-rule"
					@accept="appendRule($event)" />
			</div>

			<div v-if="warnings.length" class="decision-table-editor__warnings">
				<NcNoteCard
					v-for="(warning, wIndex) in warnings"
					:key="'w-' + wIndex"
					type="warning">
					{{ warning }}
				</NcNoteCard>
			</div>

			<section
				class="decision-table-editor__preview"
				data-testid="decision-table-preview">
				<h4>{{ t('buildiq', 'Preview') }}</h4>
				<p class="decision-table-editor__hint">
					{{
						t(
							'buildiq',
							'Enter sample values to see which rule would match. Nothing is saved.',
						)
					}}
				</p>
				<div class="decision-table-editor__col">
					<NcTextField
						v-for="col in namedInputColumns"
						:key="'s-' + col.name"
						v-model="samples[col.name]"
						:label="col.name"
						data-testid="decision-table-preview-input" />
					<NcButton
						variant="secondary"
						:disabled="previewing || namedInputColumns.length === 0"
						data-testid="decision-table-preview-run"
						@click="runPreview">
						{{ t('buildiq', 'Preview') }}
					</NcButton>
				</div>
				<NcNoteCard
					v-if="previewText"
					:type="previewFailed ? 'error' : 'info'"
					data-testid="decision-table-preview-result">
					{{ previewText }}
				</NcNoteCard>
			</section>

			<NcNoteCard
				v-if="cellError"
				type="error"
				data-testid="decision-cell-error">
				{{ cellError }}
			</NcNoteCard>

			<NcNoteCard v-if="errorMessage" type="error">
				{{ errorMessage }}
			</NcNoteCard>
		</div>

		<template #actions>
			<SaveCancelActions
				:saving="saving"
				@cancel="$emit('close')"
				@save="save" />
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSelect, NcTextField } from '@nextcloud/vue'
import CopilotAssistButton from '../components/copilot/CopilotAssistButton.vue'
import SaveCancelActions from '../components/SaveCancelActions.vue'
import { cellConditionError, isCellConditionValid } from '../utils/feelCell.js'
import { describeOverlap, overlappingRules } from '../utils/ruleOverlap.js'
import { matchedRuleNumbers, samplePayload } from '../utils/samplePayload.js'
import {
	ruleSetRecordUrl,
	saveRuleSetRecord,
	slugFromName,
} from './ruleSetRecords.js'

/**
 * The warning for one overlapping pair of rules (REQ-BRE-012).
 *
 * @param {{a: number, b: number, ranges: Array<{column: string, range: string}>}} overlap The pair.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
function overlapWarning({ a, b, ranges }) {
	if (ranges.length === 0) {
		return t('buildiq', 'Rules {a} and {b} overlap for every input', { a, b })
	}
	const where = describeOverlap(ranges, t('buildiq', 'with'))
	return t('buildiq', 'Rules {a} and {b} overlap for {ranges}', {
		a,
		b,
		ranges: where,
	})
}

/**
 * The hit policies the editor offers.
 */
const HIT_POLICIES = ['unique', 'first', 'priority', 'any', 'collect', 'rule-order']

/**
 * The non-empty output values of a preview, joined.
 *
 * @param {object} outputs The winning output values.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function outputText(outputs) {
	return Object.values(outputs)
		.filter((value) => value !== null && value !== undefined && value !== '')
		.join(', ')
}

/**
 * The sentence for exactly one matched rule; under first and priority it is
 * the rule that won.
 *
 * @param {number} rule The 1-based rule number.
 * @param {string} hitPolicy The table's hit policy.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function singleRuleSentence(rule, hitPolicy) {
	return ['first', 'priority'].includes(hitPolicy)
		? t('buildiq', 'Rule {rule} matches (highest priority)', { rule })
		: t('buildiq', 'Rule {rule} matches', { rule })
}

/**
 * The sentence for a preview no rule matched: the defaults decide.
 *
 * @param {string} output The joined default output values.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function noMatchSentence(output) {
	return t('buildiq', 'No rule matches. Output: {output}', {
		output: output || t('buildiq', 'none'),
	})
}

/**
 * One preview answer in words (REQ-BRE-012, 'Hit-policy preview shows overlaps').
 *
 * @param {{matches?: Array<number>, outputColumns?: object}} outcome The server's outcome.
 * @param {string} hitPolicy The table's hit policy.
 * @return {string}
 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
 */
function previewSentence(outcome, hitPolicy) {
	const numbers = matchedRuleNumbers(outcome)
	const output = outputText(outcome.outputColumns || {})
	if (numbers.length === 0) {
		return noMatchSentence(output)
	}
	if (numbers.length > 1) {
		return t('buildiq', 'Rules {rules} match. Output: {output}', {
			rules: numbers.join(', '),
			output,
		})
	}
	const sentence = singleRuleSentence(numbers[0], hitPolicy)
	return t('buildiq', '{sentence}. Output: {output}', { sentence, output })
}

export default {
	name: 'DecisionTableEditor',
	components: {
		CopilotAssistButton,
		NcButton,
		CnDialog,
		NcNoteCard,
		NcSelect,
		NcTextField,
		SaveCancelActions,
	},

	props: {
		ruleSet: {
			type: Object,
			required: true,
		},
	},

	emits: ['close', 'saved'],
	data() {
		return {
			staged: {
				slug: this.ruleSet.slug || '',
				name: this.ruleSet.name || '',
				ruleType: 'decision-table',
				hitPolicy: this.ruleSet.hitPolicy || 'first',
				inputColumns: this.ruleSet.inputColumns
					? JSON.parse(JSON.stringify(this.ruleSet.inputColumns))
					: [],

				rules: this.ruleSet.rules
					? JSON.parse(JSON.stringify(this.ruleSet.rules))
					: [],
			},

			hitPolicies: HIT_POLICIES,

			saving: false,
			errorMessage: '',
			samples: {},
			previewing: false,
			previewOutcome: null,
			previewFailed: false,
		}
	},

	computed: {
		/**
		 * The input columns that have a name: the ones a sample value can fill.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
		 */
		namedInputColumns() {
			return this.staged.inputColumns.filter((col) => (col.name || '').trim())
		},

		/**
		 * The preview's answer in words: which rule matched and what it decides.
		 *
		 * @return {string}
		 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
		 */
		previewText() {
			if (this.previewFailed) {
				return t('buildiq', 'Could not preview the decision table.')
			}
			if (this.previewOutcome === null) {
				return ''
			}
			return previewSentence(this.previewOutcome, this.staged.hitPolicy)
		},

		/**
		 * The syntax error to show while a cell condition cannot be read, or ''.
		 * Save stays refused until it is gone (REQ-BRE-002).
		 *
		 * @return {string}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-002-decisiontable-schema-for-dmn-based-multi-condition-rules
		 */
		cellError() {
			const errors = []
			for (const rule of this.staged.rules) {
				for (const col of this.staged.inputColumns) {
					errors.push(
						cellConditionError((rule.conditions || {})[col.name]),
					)
				}
			}
			if (errors.includes('lone-equals')) {
				return t(
					'buildiq',
					'Syntax error: unknown operator "=", expected "=="',
				)
			}
			if (errors.includes('invalid')) {
				return t(
					'buildiq',
					'Syntax error in a marked condition. Fix it to save.',
				)
			}
			return ''
		},

		/**
		 * The names the Ask AI help may see: input column names and payload paths, never values.
		 *
		 * @return {{columns: Array<string>, paths: Array<string>}}
		 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-expression-editors-offer-an-ask-ai-button-req-bqch-001
		 */
		assistContext() {
			const columns = this.staged.inputColumns
				.map((col) => (col.name || '').trim())
				.filter(Boolean)
			const paths = this.staged.inputColumns
				.map((col) => (col.expressionPath || '').trim())
				.filter(Boolean)
			return { columns, paths }
		},

		/**
		 * Editor feedback: flag a catch-all rule that makes later rules
		 * unreachable and, under the unique hit policy, every pair of rules
		 * that can match the same input.
		 *
		 * @return {Array<string>}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
		 */
		warnings() {
			const issues = []
			const catchAllIndex = this.staged.rules.findIndex(
				(r) => Object.keys(r.conditions || {}).length === 0,
			)
			if (
				catchAllIndex !== -1
				&& catchAllIndex < this.staged.rules.length - 1
			) {
				issues.push(
					t(
						'buildiq',
						'A catch-all rule appears before other rules. Later rules are unreachable.',
					),
				)
			}
			return issues.concat(this.overlapWarnings)
		},

		/**
		 * Under `unique` no two rules may match one input: name each pair that can.
		 *
		 * @return {Array<string>}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
		 */
		overlapWarnings() {
			if (this.staged.hitPolicy !== 'unique') {
				return []
			}
			const columns = this.staged.inputColumns
				.map((col) => (col.name || '').trim())
				.filter(Boolean)
			return overlappingRules(this.staged.rules, columns).map(overlapWarning)
		},
	},

	mounted() {
		this.loadStoredTable()
	},

	methods: {
		/**
		 * Evaluate the table as it stands, unsaved, against the sample values
		 * (POST /api/rules/preview; nothing is stored).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
		 */
		async runPreview() {
			this.previewing = true
			this.previewFailed = false
			try {
				const url = generateUrl('/apps/buildiq/api/rules/preview')
				const { data } = await axios.post(url, this.previewRequest())
				this.showPreview((data && data.outcome) || null)
			} catch {
				this.showPreview(null)
			} finally {
				this.previewing = false
			}
		},

		/**
		 * The preview request: the table as it stands and the sample payload.
		 *
		 * @return {{table: object, payload: object}}
		 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
		 */
		previewRequest() {
			return {
				table: {
					hitPolicy: this.staged.hitPolicy,
					inputColumns: this.staged.inputColumns,
					outputColumns: [{ name: 'decision', type: 'string' }],
					rules: this.staged.rules,
				},

				payload: samplePayload(this.staged.inputColumns, this.samples),
			}
		},

		/**
		 * Show a preview outcome; no outcome is a failed preview.
		 *
		 * @param {object|null} outcome The server's outcome, or null.
		 * @return {void}
		 * @spec openspec/specs/business-rules-engine/spec.md#scenario-hit-policy-preview-shows-overlaps
		 */
		showPreview(outcome) {
			this.previewOutcome = outcome
			this.previewFailed = outcome === null
		},

		/**
		 * Stage the table a stored rule set already has.
		 *
		 * The rule set row the page lists carries no table: since decision 196
		 * the table lives in OpenRegister's decision-tables register, and the
		 * export bundle is the one read that returns it in the authoring shape.
		 * Without this, Edit opened an empty grid and Save overwrote the stored
		 * table with nothing.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-002-decisiontable-schema-for-dmn-based-multi-condition-rules
		 */
		async loadStoredTable() {
			if (!this.staged.slug || this.ruleSet.inputColumns) {
				return
			}
			try {
				const url = generateUrl('/apps/buildiq/api/rules/{slug}/export', {
					slug: this.staged.slug,
				})
				const { data } = await axios.get(url)
				const table =
					data && Array.isArray(data.decisionTables)
						? data.decisionTables[0]
						: null
				if (!table) {
					return
				}
				this.staged.hitPolicy = table.hitPolicy || this.staged.hitPolicy
				this.staged.inputColumns = Array.isArray(table.inputColumns)
					? table.inputColumns
					: []
				this.staged.rules = (
					Array.isArray(table.rules) ? table.rules : []
				).map((rule) => ({
					...rule,
					// PHP sends an empty condition map as [], which v-model cannot key into.
					conditions: Array.isArray(rule.conditions)
						? {}
						: { ...(rule.conditions || {}) },
					values: Array.isArray(rule.values)
						? { decision: '' }
						: { ...(rule.values || {}) },
				}))
			} catch {
				this.errorMessage = t(
					'buildiq',
					'Could not load the decision table.',
				)
			}
		},

		/**
		 * The 1-based number of the catch-all rule that shadows a rule, or 0
		 * when the rule can be reached (REQ-BRE-012).
		 *
		 * @param {number} index - the rule's index.
		 * @return {number}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
		 */
		shadowedBy(index) {
			const catchAll = this.staged.rules.findIndex(
				(r) => Object.keys(r.conditions || {}).length === 0,
			)
			return catchAll !== -1 && catchAll < index ? catchAll + 1 : 0
		},

		isCellValid(value) {
			return isCellConditionValid(value)
		},

		markDirty() {},
		/**
		 * Append an empty input column to the staged table.
		 *
		 * @return {void}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-002-decisiontable-schema-for-dmn-based-multi-condition-rules
		 */
		addInput() {
			this.staged.inputColumns.push({
				name: '',
				type: 'string',
				expressionPath: '',
			})
		},

		/**
		 * Remove one input column from the staged table.
		 *
		 * @param {number} index - position of the column to drop.
		 * @return {void}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-002-decisiontable-schema-for-dmn-based-multi-condition-rules
		 */
		removeInput(index) {
			this.staged.inputColumns.splice(index, 1)
		},

		/**
		 * Append an empty rule row to the staged table.
		 *
		 * @return {void}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-002-decisiontable-schema-for-dmn-based-multi-condition-rules
		 */
		addRule() {
			this.staged.rules.push({
				conditions: {},
				values: { decision: '' },
				label: '',
			})
		},

		/**
		 * One row as the Ask AI help reads it: its cells and its decision.
		 *
		 * @param {object} rule - a staged rule row.
		 * @return {{conditions: object, decision: string}}
		 *
		 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-expression-editors-offer-an-ask-ai-button-req-bqch-001
		 */
		assistRow(rule) {
			return {
				conditions: { ...(rule.conditions || {}) },
				decision: (rule.values && rule.values.decision) || '',
			}
		},

		/**
		 * A staged row from an accepted proposal `{conditions, decision}`.
		 *
		 * @param {{conditions: object, decision: string}} proposal - the accepted value.
		 * @param {string} [label] - the row's label to keep.
		 * @return {object}
		 *
		 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
		 */
		ruleFromProposal(proposal, label = '') {
			return {
				conditions: { ...((proposal && proposal.conditions) || {}) },
				values: { decision: (proposal && proposal.decision) || '' },
				label,
			}
		},

		/**
		 * Stage an accepted proposal as a new row; only Save persists it.
		 *
		 * @param {{conditions: object, decision: string}} proposal - the accepted value.
		 * @return {void}
		 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
		 */
		appendRule(proposal) {
			this.staged.rules.push(this.ruleFromProposal(proposal))
		},

		/**
		 * Stage an accepted proposal in place of one row; only Save persists it.
		 *
		 * @param {number} index - the row to replace.
		 * @param {{conditions: object, decision: string}} proposal - the accepted value.
		 * @return {void}
		 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
		 */
		replaceRule(index, proposal) {
			const previous = this.staged.rules[index] || {}
			this.staged.rules.splice(
				index,
				1,
				this.ruleFromProposal(proposal, previous.label || ''),
			)
		},

		/**
		 * Persist the RuleSet via OpenRegister and its decision table through buildiq,
		 * which stores it in OpenRegister's decision-tables register.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-002-decisiontable-schema-for-dmn-based-multi-condition-rules
		 * @spec openspec/changes/decision-tables-live-in-openregister/specs/business-rules-engine/spec.md
		 */
		async save() {
			if (this.cellError) {
				return
			}
			// A new rule set has no slug yet: it gets one from its name, as
			// OpenRegister refuses an empty slug and the rules routes need one.
			if (!this.staged.slug) {
				this.staged.slug = slugFromName(this.staged.name)
			}
			if (!this.staged.slug) {
				this.errorMessage = t('buildiq', 'Give the rule set a name.')
				return
			}
			this.saving = true
			this.errorMessage = ''
			try {
				// A stored rule set is updated in place; only a new one is
				// created. Posting the stored one again made a second rule set
				// with the same slug on every save.
				const recordUrl = ruleSetRecordUrl(this.ruleSet)
				if (recordUrl === null) {
					await saveRuleSetRecord({
						slug: this.staged.slug,
						name: this.staged.name,
						ruleType: 'decision-table',
						status: this.ruleSet.status || 'draft',
					})
				} else {
					await axios.patch(recordUrl, { name: this.staged.name })
				}
				// The table is stored in OpenRegister's decision-tables
				// register (decision 196). buildiq maps the authoring shape
				// onto the stored one, so the editor sends it to buildiq.
				const tableUrl = generateUrl(
					'/apps/buildiq/api/rules/{slug}/decision-table',
					{ slug: this.staged.slug },
				)
				await axios.put(tableUrl, {
					hitPolicy: this.staged.hitPolicy,
					inputColumns: this.staged.inputColumns,
					rules: this.staged.rules,
				})
				this.$emit('saved')
			} catch (error) {
				this.errorMessage = t(
					'buildiq',
					'Could not save the decision table.',
				)
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.decision-table-editor__col {
	display: flex;
	gap: 8px;
	align-items: flex-end;
	margin-bottom: 8px;
}

.decision-table-editor__grid {
	width: 100%;
	border-collapse: collapse;
	margin: 8px 0;
}

.decision-table-editor__grid th,
.decision-table-editor__grid td {
	border: 1px solid var(--color-border);
	padding: 4px;
}

.decision-table-editor__cell {
	width: 100%;
	border: none;
	background: transparent;
}

.decision-table-editor__cell--invalid {
	outline: 2px solid var(--color-element-error, var(--color-error));
}

.decision-table-editor__row--unreachable td {
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.decision-table-editor__unreachable {
	font-size: 0.85em;
}

.decision-table-editor__preview {
	margin-top: calc(var(--default-grid-baseline) * 4);
}

.decision-table-editor__hint {
	color: var(--color-text-maxcontrast);
}

.decision-table-editor__add-rule {
	display: flex;
	align-items: center;
	gap: var(--default-grid-baseline);
}
</style>
