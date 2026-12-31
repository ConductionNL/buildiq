<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - ConditionActionRuleEditor — form editor for a condition-action rule (spec
  - business-rules-engine REQ-BRE-003). Per ADR-004 modal isolation it is a
  - standalone CnDialog under src/dialogs/, imported by RuleSetsPage. Owns a
  - staged rule with name, priority, salience, a FEEL condition, an ordered
  - action list (set-field / send-notification / start-workflow / call-rule-set)
  - and an active toggle. Persists via OpenRegister REST and emits `saved`.
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Condition-action rule editor')"
		size="large"
		@closing="$emit('close')">
		<div class="condition-action-editor">
			<NcTextField
				v-model="staged.name"
				:label="t('buildiq', 'Rule name')"
				data-testid="rule-name" />
			<NcTextField
				v-model="staged.description"
				:label="t('buildiq', 'Description')" />

			<div class="condition-action-editor__row">
				<NcTextField
					v-model.number="staged.priority"
					type="number"
					:label="t('buildiq', 'Priority')" />
				<NcTextField
					v-model.number="staged.salience"
					type="number"
					:label="t('buildiq', 'Salience')" />
			</div>

			<div class="condition-action-editor__assisted">
				<NcTextArea
					v-model="staged.condition"
					:label="t('buildiq', 'Condition (FEEL)')"
					data-testid="rule-condition" />
				<CopilotAssistButton
					target="feel-condition"
					:appSlug="ruleSet.ownerApp || ''"
					:current="staged.condition"
					@accept="staged.condition = $event" />
			</div>

			<h4>{{ t('buildiq', 'Actions') }}</h4>
			<div
				v-for="(action, index) in staged.actions"
				:key="'a-' + index"
				class="condition-action-editor__action">
				<NcSelect
					v-model="action.type"
					:inputLabel="t('buildiq', 'Action type')"
					:options="actionTypes" />
				<NcButton variant="tertiary" @click="removeAction(index)">
					{{ t('buildiq', 'Remove') }}
				</NcButton>
			</div>
			<NcButton variant="secondary" @click="addAction">
				{{ t('buildiq', 'Add action') }}
			</NcButton>

			<NcCheckboxRadioSwitch
				v-model="staged.active"
				:aria-label="t('buildiq', 'Active')">
				{{ t('buildiq', 'Active') }}
			</NcCheckboxRadioSwitch>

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
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcNoteCard,
	NcSelect,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import CopilotAssistButton from '../components/copilot/CopilotAssistButton.vue'
import SaveCancelActions from '../components/SaveCancelActions.vue'
import {
	ruleSetRecordUrl,
	saveRuleSetRecord,
	slugFromName,
} from './ruleSetRecords.js'

export default {
	name: 'ConditionActionRuleEditor',
	components: {
		CopilotAssistButton,
		NcButton,
		NcCheckboxRadioSwitch,
		CnDialog,
		NcNoteCard,
		NcSelect,
		NcTextArea,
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
				description: this.ruleSet.description || '',
				priority: this.ruleSet.priority || 0,
				salience: this.ruleSet.salience || 0,
				condition: this.ruleSet.condition || '',
				actions: this.ruleSet.actions
					? JSON.parse(JSON.stringify(this.ruleSet.actions))
					: [],

				active: this.ruleSet.active !== false,
			},

			actionTypes: [
				'set-field',
				'send-notification',
				'start-workflow',
				'call-rule-set',
			],

			saving: false,
			errorMessage: '',
		}
	},

	methods: {
		/**
		 * Append an empty action row to the staged rule.
		 *
		 * @return {void}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-003-conditionactionrule-schema-for-sequential-workflow-decisions
		 */
		addAction() {
			this.staged.actions.push({ type: 'set-field', parameters: {} })
		},

		/**
		 * Remove one action row from the staged rule.
		 *
		 * @param {number} index - position of the action to drop.
		 * @return {void}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-003-conditionactionrule-schema-for-sequential-workflow-decisions
		 */
		removeAction(index) {
			this.staged.actions.splice(index, 1)
		},

		/**
		 * Persist the RuleSet and its ConditionActionRule via OpenRegister.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-003-conditionactionrule-schema-for-sequential-workflow-decisions
		 */
		async save() {
			this.errorMessage = ''
			// A new rule set gets its slug from its name; a stored one is
			// updated in place (posting it again made a second rule set).
			if (!this.staged.slug) {
				this.staged.slug = slugFromName(this.staged.name)
			}
			if (!this.staged.slug) {
				this.errorMessage = t('buildiq', 'Give the rule set a name.')
				return
			}
			this.saving = true
			try {
				const recordUrl = ruleSetRecordUrl(this.ruleSet)
				if (recordUrl === null) {
					await saveRuleSetRecord({
						slug: this.staged.slug,
						name: this.staged.name,
						ruleType: 'condition-action',
						status: this.ruleSet.status || 'draft',
					})
				} else {
					await axios.patch(recordUrl, { name: this.staged.name })
				}
				const ruleUrl = generateUrl(
					'/apps/openregister/api/objects/buildiq/condition-action-rule',
				)
				await axios.post(ruleUrl, {
					ruleSetId: this.staged.slug,
					name: this.staged.name,
					description: this.staged.description,
					priority: this.staged.priority,
					salience: this.staged.salience,
					condition: this.staged.condition,
					actions: this.staged.actions,
					active: this.staged.active,
				})
				this.$emit('saved')
			} catch (error) {
				this.errorMessage = t('buildiq', 'Could not save the rule.')
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.condition-action-editor__row {
	display: flex;
	gap: 8px;
}

.condition-action-editor__action {
	display: flex;
	gap: 8px;
	align-items: flex-end;
	margin-bottom: 8px;
}

.condition-action-editor__assisted {
	display: flex;
	align-items: flex-start;
	gap: var(--default-grid-baseline);
}

.condition-action-editor__assisted > :first-child {
	flex: 1;
}
</style>
