<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - AutomationEditDialog — standalone dialog (modal-isolation rule) composing
  - TRIGGER + optional CONDITION + ACTIONS for one automation (spec
  - automation-designer REQ-AUTD-002 / REQ-AUTD-003).
  -
  - Schema, transition and synchronization pickers are populated from
  - OpenRegister REST and degrade to free-text ids when a list cannot load
  - (mirrors ConnectorSourcePicker / ScheduleEditDialog). Matrix-invalid
  - combinations (design.md Decision 2 / src/services/automationMatrix.js)
  - are blocked inline with an explanatory message — the automation cannot
  - be saved in an unsupported shape.
  -->
<template>
	<CnDialog
		v-if="open"
		size="large"
		:name="
			editing
				? t('buildiq', 'Edit automation')
				: t('buildiq', 'New automation')
		"
		@closing="onClose">
		<div class="automation-edit">
			<NcTextField
				:modelValue="name"
				:label="t('buildiq', 'Name')"
				@update:modelValue="onNameInput" />
			<p class="automation-edit__hint">
				{{ t('buildiq', 'Identifier') }}:
				<code>{{ derivedSlug || '—' }}</code>
			</p>
			<NcTextField
				:modelValue="description"
				:label="t('buildiq', 'Description (optional)')"
				@update:modelValue="description = $event" />

			<!-- Trigger -->
			<section class="automation-edit__section">
				<h3>{{ t('buildiq', 'Trigger') }}</h3>
				<NcSelect
					v-model="triggerOption"
					:inputLabel="t('buildiq', 'When')"
					:options="triggerOptions"
					:selectable="(option) => !option.disabled"
					:clearable="false"
					label="label"
					@update:modelValue="onTriggerChange" />

				<!-- logic-email-and-webhook-triggers D6: why an inbound trigger cannot be used. -->
				<NcNoteCard
					v-if="inboundReason"
					type="warning"
					data-testid="inbound-trigger-blocked">
					{{ inboundReason }}
				</NcNoteCard>

				<template
					v-if="isObjectTrigger || triggerType === 'lifecycle-transition'">
					<NcSelect
						v-if="schemaPickerAvailable"
						v-model="schemaOption"
						:inputLabel="t('buildiq', 'Schema')"
						:options="schemaOptions"
						:loading="schemaLoading"
						label="label"
						@update:modelValue="onSchemaSelect" />
					<NcTextField
						v-else
						:modelValue="triggerSchema"
						:label="t('buildiq', 'Schema slug')"
						@update:modelValue="triggerSchema = $event" />
				</template>

				<template v-if="triggerType === 'lifecycle-transition'">
					<NcSelect
						v-if="transitionPickerAvailable"
						v-model="transitionOption"
						:inputLabel="t('buildiq', 'Transition')"
						:options="transitionOptions"
						:loading="transitionLoading"
						label="label" />
					<NcTextField
						v-else
						:modelValue="triggerTransition"
						:label="t('buildiq', 'Transition action name')"
						@update:modelValue="triggerTransition = $event" />
				</template>

				<template v-if="triggerType === 'schedule'">
					<NcSelect
						v-model="cadenceOption"
						:inputLabel="t('buildiq', 'Cadence')"
						:options="cadenceOptions"
						:clearable="false"
						label="label" />
					<NcTextField
						v-if="isCustomCron"
						:modelValue="triggerCron"
						:label="t('buildiq', 'Cron expression (5 fields)')"
						@update:modelValue="triggerCron = $event" />
					<NcTextField
						v-if="isCustomInterval"
						:modelValue="String(triggerInterval)"
						type="number"
						:label="t('buildiq', 'Interval (seconds)')"
						@update:modelValue="triggerInterval = Number($event)" />
				</template>

				<!-- logic-email-and-webhook-triggers D2: the mailbox and its filters. -->
				<template v-if="triggerType === 'email-received'">
					<NcSelect
						v-if="mailboxPickerAvailable"
						:modelValue="mailboxOption"
						:inputLabel="t('buildiq', 'Mailbox')"
						:options="mailboxOptions"
						:loading="mailboxesLoading"
						label="label"
						data-testid="mailbox-select"
						@update:modelValue="
							triggerSource = $event ? $event.id : ''
						" />
					<NcTextField
						v-else
						:modelValue="triggerSource"
						:label="t('buildiq', 'Mailbox source')"
						data-testid="mailbox-text"
						@update:modelValue="triggerSource = $event" />
					<NcTextField
						:modelValue="triggerFrom"
						:label="t('buildiq', 'Only mail from (optional)')"
						data-testid="mail-from"
						@update:modelValue="triggerFrom = $event" />
					<NcTextField
						:modelValue="triggerSubjectContains"
						:label="
							t('buildiq', 'Only when the subject contains (optional)')
						"
						data-testid="mail-subject"
						@update:modelValue="triggerSubjectContains = $event" />
					<p class="automation-edit__hint" data-testid="inbound-runs-as">
						{{
							t(
								'buildiq',
								'Runs started by mail act as you, with your rights.',
							)
						}}
					</p>
				</template>

				<!-- logic-email-and-webhook-triggers D3: how the caller signs in, and the address. -->
				<template v-if="triggerType === 'webhook-called'">
					<NcSelect
						:modelValue="authorizationOption"
						:inputLabel="t('buildiq', 'How the calling system signs in')"
						:options="authorizationOptions"
						:clearable="false"
						label="label"
						data-testid="webhook-authorization"
						@update:modelValue="
							triggerAuthorization = $event ? $event.id : 'api-key'
						" />
					<NcTextArea
						:modelValue="triggerBodyExample"
						:label="
							t('buildiq', 'Example request body (JSON, optional)')
						"
						:error="!bodyExampleValid"
						:helperText="
							bodyExampleValid
								? ''
								: t('buildiq', 'The example must be a JSON object.')
						"
						data-testid="webhook-body-example"
						@update:modelValue="triggerBodyExample = $event" />
					<div
						v-if="webhookUrl"
						class="automation-edit__address"
						data-testid="webhook-address">
						<span>{{ t('buildiq', 'Address') }}</span>
						<code>{{ webhookUrl }}</code>
					</div>
					<p
						v-else
						class="automation-edit__hint"
						data-testid="webhook-address-pending">
						{{
							t(
								'buildiq',
								'The address appears once the automation has a name.',
							)
						}}
					</p>
					<a
						v-if="consumerUrl"
						:href="consumerUrl"
						target="_blank"
						rel="noopener noreferrer"
						data-testid="webhook-show-key">
						{{ t('buildiq', 'Show key in Integriq') }}
					</a>
					<p class="automation-edit__hint" data-testid="inbound-runs-as">
						{{
							t(
								'buildiq',
								'Integriq issues the key and checks every call. Runs act as the account bound to that key, which is you.',
							)
						}}
					</p>
				</template>

				<p
					v-if="inboundFields.length > 0"
					class="automation-edit__hint"
					data-testid="inbound-input-fields">
					{{
						t('buildiq', 'Steps can use these input fields: {fields}', {
							fields: inboundFields.join(', '),
						})
					}}
				</p>
			</section>

			<!-- Condition -->
			<section class="automation-edit__section">
				<h3>{{ t('buildiq', 'Condition (optional)') }}</h3>
				<NcNoteCard
					v-if="conditionBlockedReason"
					type="warning"
					data-testid="condition-blocked">
					{{ conditionBlockedReason }}
				</NcNoteCard>
				<template v-else>
					<NcSelect
						v-model="conditionKindOption"
						:inputLabel="t('buildiq', 'Condition type')"
						:options="conditionKindOptions"
						label="label" />
					<NcTextField
						v-if="conditionKind === 'feel'"
						:modelValue="conditionExpression"
						:label="t('buildiq', 'FEEL expression')"
						placeholder="payload.amount > 1000"
						@update:modelValue="conditionExpression = $event" />
					<NcTextField
						v-if="conditionKind === 'rule-set'"
						:modelValue="conditionRuleSetSlug"
						:label="t('buildiq', 'Rule set slug')"
						@update:modelValue="conditionRuleSetSlug = $event" />
					<NcNoteCard
						v-if="conditionKind === 'rule-set'"
						type="info"
						data-testid="condition-rule-set-note">
						{{
							t(
								'buildiq',
								'The rule set runs first. The actions run only when its outcome is true.',
							)
						}}
					</NcNoteCard>
				</template>
			</section>

			<!-- Actions -->
			<section class="automation-edit__section">
				<div class="automation-edit__section-header">
					<h3>{{ t('buildiq', 'Actions') }}</h3>
					<NcButton @click="addAction">
						{{ t('buildiq', 'Add action') }}
					</NcButton>
				</div>

				<p v-if="actions.length === 0" class="automation-edit__hint">
					{{ t('buildiq', 'No actions yet.') }}
				</p>

				<div
					v-for="(action, index) in actions"
					:key="action._key"
					class="automation-edit__action"
					data-testid="action-row">
					<NcSelect
						:modelValue="actionTypeOption(action.type)"
						:inputLabel="t('buildiq', 'Action type')"
						:options="actionTypeOptions"
						:clearable="false"
						:selectable="(option) => !option.disabled"
						label="label"
						@update:modelValue="onActionTypeChange(index, $event)" />

					<NcNoteCard
						v-if="actionBlockedReason(action.type)"
						type="warning"
						data-testid="action-blocked">
						{{ actionBlockedReason(action.type) }}
					</NcNoteCard>

					<template v-else-if="action.type === 'send-notification'">
						<NcSelect
							:modelValue="recipientSelection(action.recipients)"
							:inputLabel="t('buildiq', 'Tell')"
							:options="recipientOptions"
							:loading="groupLoading || userSearchLoading"
							:multiple="true"
							label="label"
							data-testid="notification-recipients"
							@search="onRecipientSearch"
							@update:modelValue="onRecipientsSelect(index, $event)" />
						<NcTextField
							:modelValue="action.subjectEn"
							:label="t('buildiq', 'Subject (English)')"
							@update:modelValue="
								updateAction(index, 'subjectEn', $event)
							" />
						<NcTextField
							:modelValue="action.subjectNl"
							:label="t('buildiq', 'Subject (Dutch)')"
							@update:modelValue="
								updateAction(index, 'subjectNl', $event)
							" />
					</template>

					<template v-else-if="action.type === 'run-flow'">
						<NcSelect
							v-if="flowPickerAvailable"
							:modelValue="flowOption(action.flowId)"
							:inputLabel="t('buildiq', 'Flow')"
							:options="flowOptions"
							:loading="flowLoading"
							label="label"
							@update:modelValue="onFlowSelect(index, $event)" />
						<NcTextField
							v-else
							:modelValue="action.flowId"
							:label="t('buildiq', 'Flow id')"
							@update:modelValue="
								updateAction(index, 'flowId', $event)
							" />
					</template>

					<template v-else-if="action.type === 'run-synchronization'">
						<NcSelect
							v-if="syncPickerAvailable"
							:modelValue="syncOption(action.synchronizationId)"
							:inputLabel="t('buildiq', 'Synchronization')"
							:options="syncOptions"
							:loading="syncLoading"
							label="label"
							@update:modelValue="onSyncSelect(index, $event)" />
						<NcTextField
							v-else
							:modelValue="action.synchronizationId"
							:label="t('buildiq', 'Synchronization id')"
							@update:modelValue="
								updateAction(index, 'synchronizationId', $event)
							" />
					</template>

					<template v-else-if="action.type === 'object-op'">
						<NcSelect
							v-model="objectOpOperationOption[index]"
							:inputLabel="t('buildiq', 'Operation')"
							:options="objectOpOperationOptions"
							:clearable="false"
							label="label"
							@update:modelValue="
								updateAction(
									index,
									'operation',
									$event ? $event.value : 'create',
								)
							" />
						<NcTextField
							:modelValue="action.schema"
							:label="t('buildiq', 'Target schema')"
							@update:modelValue="
								updateAction(index, 'schema', $event)
							" />
						<div class="automation-edit__assisted">
							<NcTextArea
								:modelValue="action.fieldMappingText"
								:label="t('buildiq', 'Field mapping (JSON)')"
								@update:modelValue="
									updateAction(index, 'fieldMappingText', $event)
								" />
							<CopilotAssistButton
								target="field-mapping"
								:appSlug="assistAppSlug"
								:current="action.fieldMappingText || ''"
								:context="{
									register,
									targetSchema: action.schema || '',
									triggerSchema,
								}"
								@accept="
									updateAction(index, 'fieldMappingText', $event)
								" />
						</div>
					</template>

					<template v-else-if="action.type === 'webhook'">
						<!-- logic-automation-actions-that-run D5: a configured
						     integriq source and a path, never a bare URL. -->
						<NcNoteCard
							v-if="action.url && !action.source"
							type="warning"
							data-testid="webhook-bare-url">
							{{
								t(
									'buildiq',
									'This step still posts to {url}. Pick a source for this webhook.',
									{ url: action.url },
								)
							}}
						</NcNoteCard>
						<NcSelect
							v-if="sourcePickerAvailable"
							:modelValue="sourceOption(action.source)"
							:inputLabel="t('buildiq', 'Source')"
							:options="sourceOptions"
							:loading="sourcesLoading"
							label="label"
							data-testid="webhook-source-select"
							@update:modelValue="
								updateAction(
									index,
									'source',
									$event ? $event.id : '',
								)
							" />
						<NcTextField
							v-else
							:modelValue="action.source"
							:label="t('buildiq', 'Source')"
							data-testid="webhook-source-text"
							@update:modelValue="
								updateAction(index, 'source', $event)
							" />
						<NcTextField
							:modelValue="action.path"
							:label="t('buildiq', 'Path')"
							placeholder="/intake"
							@update:modelValue="
								updateAction(index, 'path', $event)
							" />
						<div class="automation-edit__assisted">
							<NcTextArea
								:modelValue="action.payloadTemplateText"
								:label="t('buildiq', 'Payload template (JSON)')"
								@update:modelValue="
									updateAction(
										index,
										'payloadTemplateText',
										$event,
									)
								" />
							<CopilotAssistButton
								target="payload-template"
								:appSlug="assistAppSlug"
								:current="action.payloadTemplateText || ''"
								:context="{ triggerSchema }"
								@accept="
									updateAction(
										index,
										'payloadTemplateText',
										$event,
									)
								" />
						</div>
					</template>

					<template v-else-if="action.type === 'rule-decision'">
						<!-- logic-automation-actions-that-run D7: a decision
						     table decides, and its outcome is written onto
						     the record. -->
						<NcSelect
							v-if="ruleSetPickerAvailable"
							:modelValue="ruleSetOption(action.ruleSetSlug)"
							:inputLabel="t('buildiq', 'Rule set')"
							:options="ruleSetOptions"
							:loading="ruleSetsLoading"
							label="label"
							data-testid="rule-decision-rule-set-select"
							@update:modelValue="
								updateAction(
									index,
									'ruleSetSlug',
									$event ? $event.id : '',
								)
							" />
						<NcTextField
							v-else
							:modelValue="action.ruleSetSlug"
							:label="t('buildiq', 'Rule set slug')"
							data-testid="rule-decision-rule-set-text"
							@update:modelValue="
								updateAction(index, 'ruleSetSlug', $event)
							" />
						<NcTextArea
							:modelValue="action.inputMappingText"
							:label="
								t(
									'buildiq',
									'Inputs (JSON, table column to record field)',
								)
							"
							@update:modelValue="
								updateAction(index, 'inputMappingText', $event)
							" />
						<NcTextField
							:modelValue="action.outputField"
							:label="t('buildiq', 'Write the decision to field')"
							@update:modelValue="
								updateAction(index, 'outputField', $event)
							" />
					</template>

					<template v-else-if="action.type === 'run-automation'">
						<!-- logic-shared-flows-and-automations D4: another
						     automation runs as a step, and the later steps
						     see what it returns. -->
						<NcSelect
							:modelValue="runAutomationOption(action.automation)"
							:inputLabel="t('buildiq', 'Automation to run')"
							:options="runAutomationChoices"
							:loading="runAutomations.loading"
							label="label"
							data-testid="run-automation-select"
							@update:modelValue="
								updateAction(
									index,
									'automation',
									$event ? $event.id : '',
								)
							" />
					</template>

					<template v-else-if="action.type === 'ai-step'">
						<!-- ai-llm-steps-and-computed-fields D1, D3: Hermiq
						     answers over the named fields and the answer is
						     written onto the record. -->
						<AiStepForm
							:modelValue="action"
							:fieldOptions="aiFieldOptions"
							:agentOptions="aiAgentOptions"
							:agentsLoading="aiAgentsLoading"
							@update="
								updateAction(index, $event.key, $event.value)
							" />
					</template>

					<template v-else-if="action.type === 'script-step'">
						<!-- logic-script-step D1, D5: the code runner runs this
						     script over the flow's items; buildiq never does. -->
						<ScriptStepForm
							:modelValue="action"
							:readOnly="scriptsReadOnly"
							@update="
								updateAction(index, $event.key, $event.value)
							" />
					</template>

					<template v-else-if="action.type === 'approval'">
						<NcSelect
							v-if="groupPickerAvailable"
							:modelValue="groupOption(action.assigneeGroup)"
							:inputLabel="t('buildiq', 'Assignee group')"
							:options="groupOptions"
							:loading="groupLoading"
							label="label"
							@update:modelValue="onGroupSelect(index, $event)" />
						<NcTextField
							v-else
							:modelValue="action.assigneeGroup"
							:label="t('buildiq', 'Assignee group id')"
							@update:modelValue="
								updateAction(index, 'assigneeGroup', $event)
							" />
						<ApprovalFormFieldsEditor
							:modelValue="action.formFields"
							:options="formFieldOptions"
							@update:modelValue="
								updateAction(index, 'formFields', $event)
							" />
						<ApprovalHoldEditor
							:modelValue="action.holdChange"
							:options="holdFieldOptions"
							:holdable="holdableTrigger"
							@update:modelValue="
								updateAction(index, 'holdChange', $event)
							" />

						<AutomationActionListEditor
							:modelValue="action.onApprove"
							:label="t('buildiq', 'On approve')"
							data-testid="on-approve-editor"
							@update:modelValue="
								updateAction(index, 'onApprove', $event)
							" />
						<AutomationActionListEditor
							:modelValue="action.onReject"
							:label="t('buildiq', 'On reject')"
							data-testid="on-reject-editor"
							@update:modelValue="
								updateAction(index, 'onReject', $event)
							" />
					</template>

					<template v-else-if="action.type === 'generateDocument'">
						<NcSelect
							v-if="templatePickerAvailable"
							:modelValue="templateOption(action.templateId)"
							:inputLabel="t('buildiq', 'Document template')"
							:options="docudeskTemplateOptions"
							:loading="docudeskTemplatesLoading"
							label="label"
							data-testid="generate-document-template-select"
							@update:modelValue="onTemplateSelect(index, $event)" />
						<NcTextField
							v-else
							:modelValue="action.templateId"
							:label="t('buildiq', 'Template id')"
							data-testid="generate-document-template-text"
							@update:modelValue="
								updateAction(index, 'templateId', $event)
							" />
						<NcSelect
							:modelValue="outputModeSelection(action)"
							:inputLabel="t('buildiq', 'Output')"
							:options="outputModeOptions"
							:multiple="true"
							:clearable="false"
							label="label"
							data-testid="generate-document-output-select"
							@update:modelValue="
								onOutputModesSelect(index, $event)
							" />
					</template>

					<NcButton
						variant="error"
						:aria-label="t('buildiq', 'Remove action')"
						@click="removeAction(index)">
						{{ t('buildiq', 'Remove') }}
					</NcButton>
				</div>
			</section>

			<p
				v-if="showValidation && !valid"
				class="automation-edit__error"
				role="alert">
				{{ validationMessage }}
			</p>
			<NcNoteCard v-if="errorMessage" type="error">
				{{ errorMessage }}
			</NcNoteCard>
		</div>

		<template #actions>
			<NcButton @click="onClose">
				{{ t('buildiq', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving" @click="onSave">
				{{ saving ? t('buildiq', 'Saving…') : t('buildiq', 'Save') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcNoteCard,
	NcSelect,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import { reactive } from 'vue'
import AiStepForm from '../components/AiStepForm.vue'
import ApprovalFormFieldsEditor from '../components/ApprovalFormFieldsEditor.vue'
import ApprovalHoldEditor from '../components/ApprovalHoldEditor.vue'
import AutomationActionListEditor from '../components/AutomationActionListEditor.vue'
import CopilotAssistButton from '../components/copilot/CopilotAssistButton.vue'
import ScriptStepForm from '../components/ScriptStepForm.vue'
import { useAppStatus } from '../composables/useAppStatus.js'
import {
	fetchDocudeskTemplates,
	templateToOption,
} from '../composables/useDocudeskTemplates.js'
import {
	aiStepIncomplete,
	aiStepToEditor,
	fetchAgentNodeAvailable,
	fetchToolFreeAgents,
	missingNodeReason,
} from '../services/aiSteps.js'
import {
	blockedActionReason,
	blockedConditionReason,
	isActionAllowed,
	isConditionAllowed,
} from '../services/automationMatrix.js'
import {
	fetchDecisionRuleSets,
	fetchIntegriqMailboxes,
	fetchIntegriqSources,
} from '../services/automationStepSources.js'
import { fetchConnectorSynchronizations } from '../services/connectorSynchronizations.js'
import { resolveFleetAppId } from '../services/fleetAppId.js'
import { fetchScheduleFlows } from '../services/scheduleTargets.js'
import {
	fetchCodeNodeAvailable,
	SCRIPT_STEP,
	scriptStepDisabledReason,
	scriptStepIncomplete,
	scriptStepsAllowed,
	scriptStepToEditor,
} from '../services/scriptSteps.js'
import {
	fetchAutomations,
	RUN_AUTOMATION,
	runAutomationOptions,
} from '../services/sharedAutomations.js'
import { slugify } from '../utils/slugify.js'
import { askableFieldOptions, formFieldsOf } from './approvalFormFields.js'
import { canHold, holdFieldOptions, holdOf } from './approvalHold.js'
import {
	inboundInputFields,
	inboundTriggerReason,
	isBodyExampleValid,
	isInboundTrigger,
	webhookAddress,
	withInboundSettings,
} from './automationInboundTrigger.js'
import { toPersistedAction } from './automationPersistedActions.js'
import { missingStepField } from './automationStepRequirements.js'
import {
	ACCESS_LIST,
	defaultRecipients,
	groupRecipientOptions,
	notificationRecipientsIncomplete,
	recipientFromValue,
	recipientOption,
	recipientValue,
	runsAsFlow,
	userRecipientOptions,
} from './notificationRecipients.js'
import {
	cadenceById,
	cadenceOptions,
	presetById,
	presetForInterval,
} from './scheduleCadence.js'

let keyCounter = 0
/**
 *
 */
function nextKey() {
	keyCounter += 1
	return `aut-action-${keyCounter}`
}

export default {
	name: 'AutomationEditDialog',
	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
		AutomationActionListEditor,
		AiStepForm,
		ScriptStepForm,
		CopilotAssistButton,
		ApprovalFormFieldsEditor,
		ApprovalHoldEditor,
	},

	props: {
		open: { type: Boolean, default: false },
		automation: { type: Object, default: null },
		register: { type: String, default: '' },
		// Logic-script-step REQ-BQSS-002: only app owners add or change a script.
		scriptsReadOnly: { type: Boolean, default: false },
	},

	emits: ['update:open', 'saved'],
	/**
	 * Soft capability check for Docudesk (automation-document-action,
	 * mirrors `docudesk-document-templates` REQ-DDT-005's editor-side
	 * degradation and `ConnectorSourcePicker`'s existing `setup()` usage).
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.2
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
	 */
	setup() {
		const docudeskStatus = useAppStatus('filinq')
		// A webhook step calls an integriq source (logic-automation-actions-that-run D5).
		const integriqStatus = useAppStatus('integriq')
		// Logic-script-step REQ-BQSS-001: offered while the instance allows
		// scripts and the node catalogue lists OpenRegister's code step.
		const scriptSupport = reactive({
			allowed: scriptStepsAllowed(),
			runnerAvailable: false,
		})
		return { docudeskStatus, integriqStatus, scriptSupport }
	},

	data() {
		return {
			id: null,
			slug: '',
			name: '',
			description: '',
			triggerType: 'manual',
			triggerSchema: '',
			triggerTransition: '',
			triggerInterval: 86400,
			triggerCron: '',
			triggerSource: '',
			triggerFrom: '',
			triggerSubjectContains: '',
			triggerAuthorization: 'api-key',
			triggerBodyExample: '',
			mailboxOptions: [],
			mailboxesLoading: false,
			mailboxesLoaded: false,
			mailboxesFetchFailed: false,
			cadenceOption: null,
			conditionKindOption: null,
			conditionExpression: '',
			conditionRuleSetSlug: '',
			actions: [],
			objectOpOperationOption: [],
			schemaOptions: [],
			schemaOption: null,
			schemaLoading: false,
			schemaFetchFailed: false,
			transitionOptions: [],
			transitionOption: null,
			transitionLoading: false,
			transitionFetchFailed: false,
			syncOptions: [],
			syncLoading: false,
			syncFetchFailed: false,
			flowOptions: [],
			flowLoading: false,
			flowFetchFailed: false,
			groupOptions: [],
			formFieldOptions: [],
			holdFieldOptions: [],
			groupLoading: false,
			groupFetchFailed: false,
			userRecipientOptions: [],
			userSearchLoading: false,
			docudeskTemplateOptions: [],
			sourceOptions: [],
			sourcesLoading: false,
			sourcesFetchFailed: false,
			ruleSetOptions: [],
			ruleSetsLoading: false,
			ruleSetsFetchFailed: false,
			// Ai-llm-steps-and-computed-fields D6: off until the node catalogue says Hermiq's node is there.
			agentNodeAvailable: false,
			aiAgentOptions: [],
			runAutomations: { records: [], loading: false },
			aiAgentsLoading: false,
			aiFieldOptions: [],
			docudeskTemplatesLoading: false,
			docudeskTemplatesFetchFailed: false,
			saving: false,
			showValidation: false,
			errorMessage: '',
		}
	},

	computed: {
		/**
		 * The app the Ask AI help is scoped to: the automation's own app.
		 *
		 * @return {string}
		 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
		 */
		assistAppSlug() {
			return (this.automation && this.automation.applicationSlug) || ''
		},

		/**
		 * The trigger schema whose fields an approval form can ask for: set
		 * only while the automation has an approval action.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/specs/automation-approval-action/spec.md#requirement-a-maker-names-the-fields-an-approver-fills-in-req-bqtf-001
		 */
		formFieldSchema() {
			const hasApproval = this.actions.some(
				(action) => action && action.type === 'approval',
			)
			return hasApproval ? this.triggerSchema || '' : ''
		},

		editing() {
			return !!(this.automation && this.automation.slug)
		},

		derivedSlug() {
			if (this.editing) {
				return this.slug
			}
			return slugify(this.name)
		},

		/**
		 * @spec openspec/specs/automation-designer/spec.md
		 */
		triggerOptions() {
			return [
				{ value: 'object-created', label: t('buildiq', 'Object created') },
				{ value: 'object-updated', label: t('buildiq', 'Object updated') },
				{ value: 'object-deleted', label: t('buildiq', 'Object deleted') },
				{
					value: 'lifecycle-transition',
					label: t('buildiq', 'Lifecycle transition'),
				},
				{ value: 'schedule', label: t('buildiq', 'Cron schedule') },
				{ value: 'manual', label: t('buildiq', 'Manual') },
				// logic-email-and-webhook-triggers D1/D6: disabled without integriq.
				{
					value: 'email-received',
					label: t('buildiq', 'Email received'),
					disabled: !this.integriqAvailable,
				},
				{
					value: 'webhook-called',
					label: t('buildiq', 'Webhook called'),
					disabled: !this.integriqAvailable,
				},
			]
		},

		/**
		 * Why the chosen email or webhook trigger cannot be used, or ''.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-logic-email-and-webhook-triggers/specs/automation-inbound-triggers/spec.md#requirement-the-composer-offers-email-and-webhook-triggers-req-bqtr-001
		 */
		inboundReason() {
			return inboundTriggerReason({
				type: this.triggerType,
				integriqAvailable: this.integriqAvailable,
				mailboxesLoaded: this.mailboxesLoaded && !this.mailboxesFetchFailed,
				mailboxCount: this.mailboxOptions.length,
			})
		},

		/**
		 * Whether the mailbox list loaded; otherwise the source is typed.
		 *
		 * @return {boolean}
		 */
		mailboxPickerAvailable() {
			return !this.mailboxesFetchFailed && this.mailboxOptions.length > 0
		},

		mailboxOption() {
			return (
				this.mailboxOptions.find((o) => o.id === this.triggerSource) || null
			)
		},

		/**
		 * The webhook sign-in kinds integriq checks on an inbound call.
		 *
		 * @return {Array<{id: string, label: string}>}
		 */
		authorizationOptions() {
			return [{ id: 'api-key', label: t('buildiq', 'API key') }]
		},

		authorizationOption() {
			return (
				this.authorizationOptions.find(
					(o) => o.id === this.triggerAuthorization,
				) || this.authorizationOptions[0]
			)
		},

		bodyExampleValid() {
			return isBodyExampleValid(this.triggerBodyExample)
		},

		/**
		 * The address integriq serves this webhook automation at (D3).
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-logic-email-and-webhook-triggers/specs/automation-inbound-triggers/spec.md#requirement-a-webhook-starts-the-automations-flow-req-bqtr-003
		 */
		webhookUrl() {
			return webhookAddress({
				origin: window.location.origin,
				generateUrl,
				integriqId: resolveFleetAppId('integriq'),
				appSlug: (this.automation && this.automation.applicationSlug) || '',
				automationSlug: this.derivedSlug,
			})
		},

		/**
		 * Integriq's page of the consumer the last apply wrote, where the key is shown.
		 *
		 * @return {string}
		 */
		consumerUrl() {
			const inbound =
				(this.automation
					&& this.automation.provenance
					&& this.automation.provenance.inbound)
				|| {}
			if (!inbound.consumer) {
				return ''
			}
			return generateUrl(
				`/apps/${resolveFleetAppId('integriq')}/consumers/${encodeURIComponent(inbound.consumer)}`,
			)
		},

		inboundFields() {
			return inboundInputFields(this.triggerType, this.triggerBodyExample)
		},

		triggerOption: {
			get() {
				return (
					this.triggerOptions.find((o) => o.value === this.triggerType)
					|| this.triggerOptions[5]
				)
			},

			set(option) {
				this.triggerType = option ? option.value : 'manual'
			},
		},

		isObjectTrigger() {
			return ['object-created', 'object-updated', 'object-deleted'].includes(
				this.triggerType,
			)
		},

		/**
		 * Whether this trigger's write can be held for approval.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
		 */
		holdableTrigger() {
			return canHold(this.triggerType)
		},

		/**
		 * @spec openspec/specs/automation-designer/spec.md
		 */
		cadenceOptions() {
			return cadenceOptions()
		},

		isCustomCron() {
			return this.cadenceOption && this.cadenceOption.id === 'custom-cron'
		},

		isCustomInterval() {
			return this.cadenceOption && this.cadenceOption.id === 'custom-interval'
		},

		/**
		 * @spec openspec/specs/automation-designer/spec.md
		 */
		conditionKindOptions() {
			return [
				{ value: 'none', label: t('buildiq', 'None') },
				{ value: 'feel', label: t('buildiq', 'FEEL expression') },
				// A condition is offered only on a manual trigger, which compiles to
				// a flow where the rule set's outcome gates the steps (REQ-BQAR-004).
				{ value: 'rule-set', label: t('buildiq', 'Rule set decides') },
			]
		},

		conditionKind() {
			return this.conditionKindOption ? this.conditionKindOption.value : 'none'
		},

		conditionBlockedReason() {
			return blockedConditionReason(this.triggerType)
		},

		/**
		 * Action type options for the type picker on each action row.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		actionTypeOptions() {
			return [
				{
					value: 'send-notification',
					label: t('buildiq', 'Send notification'),
				},
				{ value: 'run-flow', label: t('buildiq', 'Run a flow') },
				// The classic synchronization (ADR-092) only for an automation that already runs one.
				...(this.actions.some(
					(action) => action && action.type === 'run-synchronization',
				)
					? [
							{
								value: 'run-synchronization',
								label: t('buildiq', 'Run a synchronization'),
							},
						]
					: []),
				{
					value: 'object-op',
					label: t('buildiq', 'Create/update an object'),
				},
				{ value: 'webhook', label: t('buildiq', 'Webhook') },
				{ value: 'approval', label: t('buildiq', 'Require approval') },
				{
					value: 'generateDocument',
					label: t('buildiq', 'Generate document'),
				},
				{
					value: 'rule-decision',
					label: t('buildiq', 'Decide with a rule set'),
				},
				{
					value: RUN_AUTOMATION,
					label: t('buildiq', 'Run another automation'),
				},
				this.aiStepTypeOption,
				this.scriptStepTypeOption,
			]
		},

		/**
		 * The "Run a script" kind: disabled, with its reason, while scripts are
		 * off or the code runner is missing (REQ-BQSS-001).
		 *
		 * @return {{value: string, label: string, disabled: boolean}}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
		 */
		scriptStepTypeOption() {
			const reason = scriptStepDisabledReason({
				...this.scriptSupport,
				owner: !this.scriptsReadOnly,
			})
			if (reason === '') {
				return {
					value: SCRIPT_STEP,
					label: t('buildiq', 'Run a script'),
					disabled: false,
				}
			}
			return {
				value: SCRIPT_STEP,
				label: t('buildiq', 'Run a script') + ' (' + reason + ')',
				disabled: true,
			}
		},

		/**
		 * Why a script step cannot be used here, or ''.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
		 */
		scriptStepReason() {
			return scriptStepDisabledReason(this.scriptSupport)
		},

		/**
		 * The automations a "Run another automation" step may name: the app's
		 * own, then shared ones of other apps, never this one (REQ-BQSF-004).
		 *
		 * @return {Array<{id: string, label: string, shared: boolean}>}
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
		 */
		runAutomationChoices() {
			return runAutomationOptions(this.runAutomations.records, {
				applicationSlug:
					(this.automation && this.automation.applicationSlug) || '',
				ownId: this.id || '',
			})
		},

		/**
		 * The "Ask AI" kind: disabled, with its reason, without Hermiq's node (REQ-BQLS-005).
		 *
		 * @return {{value: string, label: string, disabled: boolean}}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-ai-steps-need-the-hermiq-node-req-bqls-005
		 */
		aiStepTypeOption() {
			if (this.agentNodeAvailable) {
				return {
					value: 'ai-step',
					label: t('buildiq', 'Ask AI'),
					disabled: false,
				}
			}
			return {
				value: 'ai-step',
				label: t('buildiq', 'Ask AI') + ' (' + missingNodeReason() + ')',
				disabled: true,
			}
		},

		/**
		 * The trigger schema whose fields an AI step reads and writes: set only
		 * while the automation has an AI step.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-the-composer-offers-an-ask-ai-step-req-bqls-001
		 */
		aiFieldSchema() {
			const hasAiStep = this.actions.some(
				(action) => action && action.type === 'ai-step',
			)
			return hasAiStep ? this.triggerSchema || '' : ''
		},

		/**
		 * Whether integriq is available; assumed until the soft check says
		 * otherwise, as `docudeskAvailable` does.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-webhook-step-calls-a-configured-source-req-bqar-003
		 */
		integriqAvailable() {
			return (
				!this.integriqStatus.checked.value
				|| this.integriqStatus.available.value
			)
		},

		/**
		 * Whether the source list loaded; otherwise the source is typed.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-webhook-step-calls-a-configured-source-req-bqar-003
		 */
		sourcePickerAvailable() {
			return !this.sourcesFetchFailed && this.sourceOptions.length > 0
		},

		/**
		 * Whether the decision table list loaded; otherwise the slug is typed.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-step-decides-with-a-rule-set-req-bqar-005
		 */
		ruleSetPickerAvailable() {
			return !this.ruleSetsFetchFailed && this.ruleSetOptions.length > 0
		},

		/**
		 * The first flow step that is not complete, as its refusal, or ''.
		 * A webhook needs a source, a rule decision a rule set and an output
		 * field (REQ-BQAR-003, REQ-BQAR-005).
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-webhook-step-calls-a-configured-source-req-bqar-003
		 */
		incompleteStepMessage() {
			for (const action of this.actions) {
				if (action.type === 'ai-step' && aiStepIncomplete(action) !== '') {
					return aiStepIncomplete(action)
				}
				if (
					action.type === SCRIPT_STEP
					&& scriptStepIncomplete(action) !== ''
				) {
					return scriptStepIncomplete(action)
				}
				// A webhook, a rule decision and "Run another automation"
				// each need their fields (REQ-BQAR-003, REQ-BQAR-005, REQ-BQSF-004).
				const missing = missingStepField(action)
				if (missing !== '') {
					return missing
				}
				// A notification needs someone the automation's backend can reach
				// (automation-notification-flow-step 3.1).
				const unreachable = notificationRecipientsIncomplete(
					action,
					runsAsFlow(this.triggerType, this.actions),
				)
				if (unreachable !== '') {
					return unreachable
				}
			}
			return ''
		},

		/**
		 * The options of a notification's recipient picker: the record's access
		 * list, every group, and the users the last search found.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-the-composer-lets-a-maker-pick-users-and-groups-to-tell-req-bqnf-003
		 */
		recipientOptions() {
			return [
				recipientOption({ kind: ACCESS_LIST }),
				...groupRecipientOptions(
					this.groupOptions.map((option) => option.value),
				),
				...this.userRecipientOptions,
			]
		},

		/**
		 * Whether Docudesk is available; assume available until the async
		 * soft-check resolves so the live UI does not flash (mirrors
		 * `ConnectorSourcePicker::appAvailable`).
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.2
		 */
		docudeskAvailable() {
			return (
				!this.docudeskStatus.checked.value
				|| this.docudeskStatus.available.value
			)
		},

		/**
		 * Output-mode options for the `generateDocument` action's multi-select
		 * (design.md Decision 3 of automation-document-action).
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		outputModeOptions() {
			return [
				{ value: 'attach', label: t('buildiq', 'Attach to object') },
				{ value: 'download-link', label: t('buildiq', 'Download link') },
				{ value: 'notify', label: t('buildiq', 'Notify') },
			]
		},

		/**
		 * Whether the live Docudesk template picker is usable, or the field
		 * should degrade to a free-text template id.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		templatePickerAvailable() {
			return (
				!this.docudeskTemplatesFetchFailed
				&& this.docudeskTemplateOptions.length > 0
			)
		},

		/**
		 * @spec openspec/specs/automation-designer/spec.md
		 */
		objectOpOperationOptions() {
			return [
				{ value: 'create', label: t('buildiq', 'Create') },
				{ value: 'update', label: t('buildiq', 'Update') },
			]
		},

		schemaPickerAvailable() {
			return !this.schemaFetchFailed && this.schemaOptions.length > 0
		},

		transitionPickerAvailable() {
			return !this.transitionFetchFailed && this.transitionOptions.length > 0
		},

		syncPickerAvailable() {
			return !this.syncFetchFailed && this.syncOptions.length > 0
		},

		/** @spec openspec/specs/automation-designer/spec.md#requirement-automation-editor-composes-trigger-condition-and-actions-req-autd-002 */
		flowPickerAvailable() {
			return !this.flowFetchFailed && this.flowOptions.length > 0
		},

		/**
		 * Whether the live NC-group picker is usable (loaded successfully with
		 * at least one option), or the field should degrade to free-text.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		groupPickerAvailable() {
			return !this.groupFetchFailed && this.groupOptions.length > 0
		},

		/**
		 * Whether the current shape (trigger + condition + every action) is
		 * savable per the v1 matrix (REQ-AUTD-003), extended by the
		 * `generateDocument` availability + completeness checks
		 * (automation-document-action).
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		valid() {
			if (this.derivedSlug === '' || this.name.trim() === '') {
				return false
			}
			if (isInboundTrigger(this.triggerType)) {
				if (this.inboundReason !== '' || !this.bodyExampleValid) {
					return false
				}
				if (
					this.triggerType === 'email-received'
					&& this.triggerSource.trim() === ''
				) {
					return false
				}
			}
			if (
				this.conditionKind !== 'none'
				&& !isConditionAllowed(this.triggerType)
			) {
				return false
			}
			if (this.actions.length === 0) {
				return false
			}
			if (
				!this.actions.every((a) => isActionAllowed(this.triggerType, a.type))
			) {
				return false
			}
			if (
				!this.actions.every((a) => this.actionBlockedReason(a.type) === '')
			) {
				return false
			}
			if (this.incompleteStepMessage !== '') {
				return false
			}
			return this.actions
				.filter((a) => a.type === 'generateDocument')
				.every((a) => this.generateDocumentActionValid(a))
		},

		/**
		 * @spec openspec/specs/automation-designer/spec.md
		 */
		validationMessage() {
			if (this.derivedSlug === '' || this.name.trim() === '') {
				return t('buildiq', 'Please enter a name.')
			}
			if (this.actions.length === 0) {
				return t('buildiq', 'Add at least one action.')
			}
			if (this.incompleteStepMessage !== '') {
				return this.incompleteStepMessage
			}
			return t(
				'buildiq',
				'Please resolve the highlighted blocked combination(s) before saving.',
			)
		},
	},

	watch: {
		/**
		 * Reload the fields an approver can fill in when the trigger schema
		 * changes or an approval action appears (REQ-BQTF-001).
		 *
		 * @param {string} schema - the trigger schema while an approval action exists, else ''.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/specs/automation-approval-action/spec.md#requirement-a-maker-names-the-fields-an-approver-fills-in-req-bqtf-001
		 */
		formFieldSchema(schema) {
			this.fetchFormFieldOptions(schema)
		},

		/**
		 * Reload the fields an AI step can read and write when the trigger
		 * schema changes or an AI step appears.
		 *
		 * @param {string} schema - the trigger schema while an AI step exists, else ''.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-the-composer-offers-an-ask-ai-step-req-bqls-001
		 */
		aiFieldSchema(schema) {
			this.fetchAiFieldOptions(schema)
		},

		/**
		 * Re-hydrate and refresh every live picker's options whenever the
		 * dialog opens.
		 *
		 * @param {boolean} isOpen - the dialog's new open state.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		open(isOpen) {
			if (isOpen) {
				this.hydrate()
				this.fetchSchemas()
				this.fetchSynchronizations()
				this.fetchFlows()
				this.fetchGroups()
				this.docudeskStatus.check()
				this.fetchDocudeskTemplateOptions()
				this.fetchStepSources()
				this.fetchAiStepSupport()
				this.fetchScriptStepSupport()
				this.fetchMailboxes()
				this.fetchRunAutomationTargets()
			}
		},
	},

	methods: {
		/** @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#5.2 */
		hydrate() {
			this.showValidation = false
			this.errorMessage = ''
			const a = this.automation || {}
			this.id = a.id || a.uuid || null
			this.slug = a.slug || ''
			this.name = a.name || ''
			this.description = a.description || ''

			const trigger = a.trigger || { type: 'manual' }
			this.triggerType = trigger.type || 'manual'
			this.triggerSchema = trigger.schema || ''
			this.triggerTransition = trigger.transition || ''
			this.triggerCron = trigger.cron || ''
			this.triggerInterval = trigger.interval || 86400
			this.triggerSource = trigger.source || ''
			this.triggerFrom = trigger.from || ''
			this.triggerSubjectContains = trigger.subjectContains || ''
			this.triggerAuthorization = trigger.authorization || 'api-key'
			this.triggerBodyExample = trigger.bodyExample || ''
			const preset = presetForInterval(trigger.interval)
			if (trigger.cron) {
				this.cadenceOption = cadenceById(this.cadenceOptions, 'custom-cron')
			} else if (preset) {
				this.cadenceOption = cadenceById(this.cadenceOptions, preset.id)
			} else {
				this.cadenceOption = cadenceById(
					this.cadenceOptions,
					'custom-interval',
				)
			}

			const condition = a.condition || null
			if (!condition) {
				this.conditionKindOption = this.conditionKindOptions[0]
			} else if (condition.type === 'feel') {
				this.conditionKindOption = this.conditionKindOptions[1]
				this.conditionExpression = condition.expression || ''
			} else {
				this.conditionKindOption = this.conditionKindOptions[2]
				this.conditionRuleSetSlug = condition.ruleSetSlug || ''
			}

			this.actions = (Array.isArray(a.actions) ? a.actions : []).map(
				(action) => this.actionToEditor(action),
			)
			this.objectOpOperationOption = this.actions.map(
				(action) =>
					this.objectOpOperationOptions.find(
						(o) => o.value === action.operation,
					) || this.objectOpOperationOptions[0],
			)
		},

		/**
		 * Convert a stored action record into the editor's flat working shape.
		 *
		 * @param {object} action - the stored action record.
		 * @return {object}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		actionToEditor(action) {
			const subject = action.subject || {}
			return {
				_key: nextKey(),
				type: action.type,
				subjectEn: subject.en || '',
				subjectNl: subject.nl || '',
				channels: action.channels || ['nc-notification'],
				recipients: action.recipients || defaultRecipients(),

				synchronizationId: action.synchronizationId || '',
				flowId: action.flowId || '',
				operation: action.operation || 'create',
				schema: action.schema || '',
				fieldMappingText: JSON.stringify(action.fieldMapping || {}, null, 2),
				url: action.url || '',
				source: action.source || '',
				path: action.path || '',
				ruleSetSlug: action.ruleSetSlug || '',
				automation: action.automation || '',
				inputMappingText: JSON.stringify(action.inputMapping || {}, null, 2),
				outputField: action.outputField || '',
				payloadTemplateText: JSON.stringify(
					action.payloadTemplate || {},
					null,
					2,
				),

				assigneeGroup: action.assigneeGroup || '',
				onApprove: Array.isArray(action.onApprove) ? action.onApprove : [],
				onReject: Array.isArray(action.onReject) ? action.onReject : [],
				formFields: formFieldsOf(action),
				holdChange: holdOf(action),
				templateId: action.templateId || '',
				...aiStepToEditor(action),
				...scriptStepToEditor(action),
				output: Array.isArray(action.output)
					? action.output
					: action.output
						? [action.output]
						: [],
			}
		},

		/**
		 * Load the version register's schemas for the schema picker; degrades
		 * to free-text on failure (mirrors BuilderHost's picker).
		 *
		 * @return {Promise<void>}
		 */
		async fetchSchemas() {
			if (!this.register) {
				this.schemaFetchFailed = true
				return
			}
			this.schemaLoading = true
			this.schemaFetchFailed = false
			try {
				const url = generateUrl(
					`/apps/openregister/api/registers/${encodeURIComponent(this.register)}/schemas`,
				)
				const { data } = await axios.get(url)
				const list = Array.isArray(data)
					? data
					: data && Array.isArray(data.results)
						? data.results
						: []
				this.schemaOptions = list.map((s) => ({
					value: s.slug || s.id,
					label: s.title || s.slug || String(s.id),
				}))
				this.schemaOption =
					this.schemaOptions.find((o) => o.value === this.triggerSchema)
					|| null
				if (this.schemaOptions.length === 0) {
					this.schemaFetchFailed = true
				} else if (
					this.triggerType === 'lifecycle-transition'
					&& this.triggerSchema
				) {
					this.fetchTransitions()
				}
			} catch (error) {
				this.schemaFetchFailed = true
				this.schemaOptions = []
			} finally {
				this.schemaLoading = false
			}
		},

		/**
		 * Handle a schema selection from the live picker.
		 *
		 * @param {?object} option - the selected option.
		 * @return {void}
		 */
		onSchemaSelect(option) {
			this.triggerSchema = option ? option.value : ''
			if (this.triggerType === 'lifecycle-transition' && this.triggerSchema) {
				this.fetchTransitions()
			}
		},

		/**
		 * Load the selected schema's `x-openregister-lifecycle` transitions;
		 * degrades to free-text on failure.
		 *
		 * @return {Promise<void>}
		 */
		async fetchTransitions() {
			this.transitionLoading = true
			this.transitionFetchFailed = false
			this.transitionOptions = []
			try {
				const url = generateUrl(
					`/apps/openregister/api/schemas/${encodeURIComponent(this.triggerSchema)}`,
				)
				const { data } = await axios.get(url)
				const lifecycle = (data && data['x-openregister-lifecycle']) || {}
				const transitions = (lifecycle && lifecycle.transitions) || {}
				this.transitionOptions = Object.keys(transitions).map((name) => ({
					value: name,
					label: name,
				}))
				this.transitionOption =
					this.transitionOptions.find(
						(o) => o.value === this.triggerTransition,
					) || null
				if (this.transitionOptions.length === 0) {
					this.transitionFetchFailed = true
				}
			} catch (error) {
				this.transitionFetchFailed = true
			} finally {
				this.transitionLoading = false
			}
		},

		/**
		 * Load the trigger schema's properties an approver can fill in;
		 * no schema, or a failed read, offers none (the compiler still checks).
		 *
		 * @param {string} schema - the trigger schema slug or id.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-logic-approval-task-form/specs/automation-approval-action/spec.md#requirement-a-maker-names-the-fields-an-approver-fills-in-req-bqtf-001
		 */
		async fetchFormFieldOptions(schema) {
			if (!schema) {
				this.formFieldOptions = []
				this.holdFieldOptions = []
				return
			}
			try {
				const { data } = await axios.get(
					generateUrl(
						`/apps/openregister/api/schemas/${encodeURIComponent(schema)}`,
					),
				)
				if (schema === this.formFieldSchema) {
					this.formFieldOptions = askableFieldOptions(
						data && data.properties,
					)
					this.holdFieldOptions = holdFieldOptions(data && data.properties)
				}
			} catch {
				this.formFieldOptions = []
				this.holdFieldOptions = []
			}
		},

		/**
		 * Load the connector app's synchronizations for the run-synchronization
		 * action picker; degrades to free-text on failure.
		 *
		 * The register segment and the paging key both come from the shared
		 * loader: this list was empty on every renamed instance, because the
		 * URL named the `openconnector` register and paged with `limit`.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-automation-editor-composes-trigger-condition-and-actions-req-autd-002
		 */
		async fetchSynchronizations() {
			this.syncLoading = true
			this.syncFetchFailed = false
			try {
				this.syncOptions = await fetchConnectorSynchronizations()
				if (this.syncOptions.length === 0) {
					this.syncFetchFailed = true
				}
			} catch (error) {
				this.syncFetchFailed = true
				this.syncOptions = []
			} finally {
				this.syncLoading = false
			}
		},

		/**
		 * Resolve the selected sync option for an action row.
		 *
		 * @param {string} syncId - the stored synchronization id.
		 * @return {?object}
		 */
		syncOption(syncId) {
			return this.syncOptions.find((o) => o.id === syncId) || null
		},

		/**
		 * Load the integriq sources and the decision tables the flow steps
		 * pick from; each list degrades to a text field when it cannot load
		 * (logic-automation-actions-that-run D5, D7).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-webhook-step-calls-a-configured-source-req-bqar-003
		 */
		/**
		 * Load the automations a "Run another automation" step may name; a
		 * failed read offers none (the compiler still checks the name).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
		 */
		async fetchRunAutomationTargets() {
			// The automations a "Run another automation" step may name (REQ-BQSF-004).
			this.runAutomations.loading = true
			try {
				this.runAutomations.records = await fetchAutomations()
			} catch {
				this.runAutomations.records = []
			} finally {
				this.runAutomations.loading = false
			}
		},

		/**
		 * The picker option of a named automation; one that is not listed
		 * shows its uuid, so a stored step is never shown as empty.
		 *
		 * @param {string} uuid - the named automation.
		 * @return {object|null}
		 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
		 */
		runAutomationOption(uuid) {
			if (!uuid) {
				return null
			}
			return (
				this.runAutomationChoices.find((option) => option.id === uuid) || {
					id: uuid,
					label: uuid,
				}
			)
		},

		/**
		 * Ask the node catalogue for OpenRegister's code step; without it a
		 * script step is offered disabled (REQ-BQSS-001).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
		 */
		async fetchScriptStepSupport() {
			this.scriptSupport.runnerAvailable = await fetchCodeNodeAvailable()
		},

		/**
		 * Ask the node catalogue for Hermiq's agent node and, when it is there,
		 * load the agents an AI step can name (REQ-BQLS-001, REQ-BQLS-005).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-ai-steps-need-the-hermiq-node-req-bqls-005
		 */
		async fetchAiStepSupport() {
			this.agentNodeAvailable = await fetchAgentNodeAvailable()
			if (!this.agentNodeAvailable) {
				this.aiAgentOptions = []
				return
			}
			this.aiAgentsLoading = true
			try {
				this.aiAgentOptions = await fetchToolFreeAgents()
			} catch {
				this.aiAgentOptions = []
			} finally {
				this.aiAgentsLoading = false
			}
		},

		/**
		 * Load the trigger schema's fields for the AI step pickers; a failed
		 * read offers none (the compiler still checks every name).
		 *
		 * @param {string} schema - the trigger schema slug or id.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-ai-llm-steps-and-computed-fields/specs/automation-ai-steps/spec.md#requirement-the-composer-offers-an-ask-ai-step-req-bqls-001
		 */
		async fetchAiFieldOptions(schema) {
			if (!schema) {
				this.aiFieldOptions = []
				return
			}
			try {
				const { data } = await axios.get(
					generateUrl(
						`/apps/openregister/api/schemas/${encodeURIComponent(schema)}`,
					),
				)
				if (schema === this.aiFieldSchema) {
					this.aiFieldOptions = Object.entries(
						(data && data.properties) || {},
					).map(([name, property]) => ({
						value: name,
						label: (property && property.title) || name,
					}))
				}
			} catch {
				this.aiFieldOptions = []
			}
		},

		async fetchStepSources() {
			this.sourcesLoading = true
			this.ruleSetsLoading = true
			const available = await this.integriqStatus.check()
			const [sources, ruleSets] = await Promise.allSettled([
				available ? fetchIntegriqSources() : Promise.resolve([]),
				fetchDecisionRuleSets(),
			])
			this.sourceOptions = sources.status === 'fulfilled' ? sources.value : []
			this.sourcesFetchFailed = sources.status !== 'fulfilled'
			this.ruleSetOptions =
				ruleSets.status === 'fulfilled' ? ruleSets.value : []
			this.ruleSetsFetchFailed = ruleSets.status !== 'fulfilled'
			this.sourcesLoading = false
			this.ruleSetsLoading = false
		},

		/**
		 * The listed source a webhook step names, or a plain option for one
		 * that is not listed, so the stored reference stays visible.
		 *
		 * @param {string} reference The stored source reference.
		 * @return {?object}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-webhook-step-calls-a-configured-source-req-bqar-003
		 */
		sourceOption(reference) {
			if (!reference) {
				return null
			}
			return (
				this.sourceOptions.find((o) => o.id === reference) || {
					id: reference,
					label: reference,
				}
			)
		},

		/**
		 * The listed decision table a rule decision names, or a plain option.
		 *
		 * @param {string} slug The stored rule set slug.
		 * @return {?object}
		 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-a-step-decides-with-a-rule-set-req-bqar-005
		 */
		ruleSetOption(slug) {
			if (!slug) {
				return null
			}
			return (
				this.ruleSetOptions.find((o) => o.id === slug) || {
					id: slug,
					label: slug,
				}
			)
		},

		onSyncSelect(index, option) {
			this.updateAction(index, 'synchronizationId', option ? option.id : '')
		},

		/**
		 * Load OpenRegister's flows for the run-flow action picker; degrades to
		 * free text on failure.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-automation-editor-composes-trigger-condition-and-actions-req-autd-002
		 */
		async fetchFlows() {
			this.flowLoading = true
			this.flowFetchFailed = false
			try {
				this.flowOptions = await fetchScheduleFlows()
				this.flowFetchFailed = this.flowOptions.length === 0
			} catch {
				this.flowFetchFailed = true
				this.flowOptions = []
			} finally {
				this.flowLoading = false
			}
		},

		/**
		 * The selected flow option for an action row.
		 *
		 * @param {string} flowId - the stored flow uuid.
		 * @return {?object}
		 */
		flowOption(flowId) {
			return this.flowOptions.find((o) => o.id === flowId) || null
		},

		/**
		 * @param {number} index - the action row.
		 * @param {?object} option - the picked flow.
		 */
		onFlowSelect(index, option) {
			this.updateAction(index, 'flowId', option ? option.id : '')
		},

		/**
		 * Load Nextcloud groups for the `approval` action's assignee-group
		 * picker; degrades to free-text on failure (task 3.1). Mirrors the
		 * OCS group-listing call already used elsewhere in the fleet
		 * (e.g. openregister's EditSchema.vue).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		async fetchGroups() {
			this.groupLoading = true
			this.groupFetchFailed = false
			try {
				const response = await fetch(
					'/ocs/v1.php/cloud/groups?format=json',
					{
						headers: { 'OCS-APIRequest': 'true' },
					},
				)
				if (!response.ok) {
					throw new Error('OCS groups request failed')
				}
				const data = await response.json()
				const groups =
					(data && data.ocs && data.ocs.data && data.ocs.data.groups) || []
				this.groupOptions = groups.map((gid) => ({ value: gid, label: gid }))
				if (this.groupOptions.length === 0) {
					this.groupFetchFailed = true
				}
			} catch (error) {
				this.groupFetchFailed = true
				this.groupOptions = []
			} finally {
				this.groupLoading = false
			}
		},

		/**
		 * Resolve the selected group option for an approval action row.
		 *
		 * @param {string} groupId - the stored assignee group id.
		 * @return {?object}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		groupOption(groupId) {
			return this.groupOptions.find((o) => o.value === groupId) || null
		},

		/**
		 * Apply a group-picker selection to an approval action row.
		 *
		 * @param {number} index - the action's index in `actions`.
		 * @param {?object} option - the selected group option.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		onGroupSelect(index, option) {
			this.updateAction(index, 'assigneeGroup', option ? option.value : '')
		},

		/**
		 * The picker options of a notification's stored recipients.
		 *
		 * @param {Array<object>} recipients - the stored recipients.
		 * @return {Array<object>}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-the-composer-lets-a-maker-pick-users-and-groups-to-tell-req-bqnf-003
		 */
		recipientSelection(recipients) {
			return (Array.isArray(recipients) ? recipients : [])
				.map((recipient) =>
					recipientOption(recipient, this.recipientOptions),
				)
				.filter((option) => option !== null)
		},

		/**
		 * Store a recipient-picker selection on a notification row.
		 *
		 * @param {number} index - the action's index in `actions`.
		 * @param {Array<object>} options - the selected options.
		 * @return {void}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-the-composer-lets-a-maker-pick-users-and-groups-to-tell-req-bqnf-003
		 */
		onRecipientsSelect(index, options) {
			const records = (Array.isArray(options) ? options : [])
				.map((option) => recipientFromValue(option && option.value))
				.filter((record) => record !== null)
			const seen = new Set()
			this.updateAction(
				index,
				'recipients',
				records.filter((record) => {
					const value = recipientValue(record)
					if (seen.has(value)) {
						return false
					}
					seen.add(value)
					return true
				}),
			)
		},

		/**
		 * Find users to tell through Nextcloud's own autocomplete (users only),
		 * so a maker can pick a person without the admin-only user list.
		 *
		 * @param {string} query - what the maker typed.
		 * @return {Promise<void>}
		 * @spec openspec/specs/automation-designer/spec.md#requirement-the-composer-lets-a-maker-pick-users-and-groups-to-tell-req-bqnf-003
		 */
		async onRecipientSearch(query) {
			const search = String(query || '').trim()
			if (search === '') {
				this.userRecipientOptions = []
				return
			}
			this.userSearchLoading = true
			try {
				const params = new URLSearchParams({
					search,
					itemType: '',
					itemId: '',
					limit: '10',
					format: 'json',
				})
				params.append('shareTypes[]', '0')
				const response = await fetch(
					'/ocs/v2.php/core/autocomplete/get?' + params.toString(),
					{ headers: { 'OCS-APIRequest': 'true' } },
				)
				if (!response.ok) {
					throw new Error('OCS autocomplete request failed')
				}
				const data = await response.json()
				this.userRecipientOptions = userRecipientOptions(
					data && data.ocs && data.ocs.data,
				)
			} catch {
				this.userRecipientOptions = []
			} finally {
				this.userSearchLoading = false
			}
		},

		/**
		 * Load Docudesk's template list for the `generateDocument` action's
		 * template picker — the SAME shared fetch the Documents-section
		 * builder UI uses (`useDocudeskTemplates.js`), degrading to free-text
		 * on failure/absence.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		async fetchDocudeskTemplateOptions() {
			if (!this.docudeskAvailable) {
				this.docudeskTemplatesFetchFailed = true
				return
			}
			this.docudeskTemplatesLoading = true
			const templates = await fetchDocudeskTemplates()
			this.docudeskTemplateOptions = templates.map(templateToOption)
			this.docudeskTemplatesFetchFailed =
				this.docudeskTemplateOptions.length === 0
			this.docudeskTemplatesLoading = false
		},

		/**
		 * Resolve the selected template option for a `generateDocument`
		 * action row.
		 *
		 * @param {string} templateId - the stored template uuid.
		 * @return {?object}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		templateOption(templateId) {
			return (
				this.docudeskTemplateOptions.find((o) => o.uuid === templateId)
				|| null
			)
		},

		/**
		 * Apply a template-picker selection to a `generateDocument` action row.
		 *
		 * @param {number} index - the action's index in `actions`.
		 * @param {?object} option - the selected template option.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		onTemplateSelect(index, option) {
			this.updateAction(index, 'templateId', option ? option.uuid : '')
		},

		/**
		 * Resolve the selected output-mode options for a `generateDocument`
		 * action row's multi-select.
		 *
		 * @param {object} action - the editor-shape action row.
		 * @return {Array<object>}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		outputModeSelection(action) {
			const modes = Array.isArray(action.output) ? action.output : []
			return this.outputModeOptions.filter((o) => modes.includes(o.value))
		},

		/**
		 * Apply an output-mode multi-select change to a `generateDocument`
		 * action row.
		 *
		 * @param {number} index - the action's index in `actions`.
		 * @param {?Array<object>} options - the selected output-mode options.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		onOutputModesSelect(index, options) {
			const modes = Array.isArray(options) ? options.map((o) => o.value) : []
			this.updateAction(index, 'output', modes)
		},

		/**
		 * Mirrors `AutomationCompilerService::assertGenerateDocumentActions()`
		 * — `templateId` present, `output` non-empty, `notify` never alone —
		 * so the editor blocks an incomplete save with the SAME rule the
		 * backend compiler enforces, rather than only discovering it on a
		 * failed compile.
		 *
		 * @param {object} action - the editor-shape `generateDocument` action.
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.1
		 */
		generateDocumentActionValid(action) {
			if (!action.templateId) {
				return false
			}
			const modes = Array.isArray(action.output) ? action.output : []
			if (modes.length === 0) {
				return false
			}
			const hasNotify = modes.includes('notify')
			const hasDeliveryMode =
				modes.includes('attach') || modes.includes('download-link')
			return !hasNotify || hasDeliveryMode
		},

		onNameInput(value) {
			this.name = value
		},

		/**
		 * Load the integriq mailboxes the maker can read (D2).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-logic-email-and-webhook-triggers/specs/automation-inbound-triggers/spec.md#requirement-the-composer-offers-email-and-webhook-triggers-req-bqtr-001
		 */
		async fetchMailboxes() {
			this.mailboxesLoading = true
			this.mailboxesFetchFailed = false
			try {
				const available = await this.integriqStatus.check()
				this.mailboxOptions = available ? await fetchIntegriqMailboxes() : []
			} catch {
				this.mailboxOptions = []
				this.mailboxesFetchFailed = true
			}
			this.mailboxesLoaded = true
			this.mailboxesLoading = false
		},

		onTriggerChange() {
			if (this.triggerType === 'lifecycle-transition' && this.triggerSchema) {
				this.fetchTransitions()
			}
		},

		actionTypeOption(type) {
			return (
				this.actionTypeOptions.find((o) => o.value === type)
				|| this.actionTypeOptions[0]
			)
		},

		/**
		 * Blocked-combination reason for an action row: the matrix
		 * (trigger/action) reason, OR — for `generateDocument` specifically —
		 * the missing-Docudesk hint (mirrors `docudesk-document-templates`
		 * REQ-DDT-005's degradation posture).
		 *
		 * @param {string} type - the action's type.
		 * @return {string}
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.2
		 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#4.3
		 */
		actionBlockedReason(type) {
			const matrixReason = blockedActionReason(this.triggerType, type)
			if (matrixReason !== '') {
				return matrixReason
			}
			if (type === 'generateDocument' && !this.docudeskAvailable) {
				return t(
					'buildiq',
					'Docudesk is not installed, so document-generation actions are unavailable.',
				)
			}
			if (type === 'ai-step' && !this.agentNodeAvailable) {
				return missingNodeReason()
			}
			if (type === SCRIPT_STEP) {
				return this.scriptStepReason
			}
			if (type === 'webhook' && !this.integriqAvailable) {
				return t(
					'buildiq',
					'Integriq is not installed, so a webhook step has no source to call.',
				)
			}
			return ''
		},

		addAction() {
			this.actions.push(this.actionToEditor({ type: 'send-notification' }))
			this.objectOpOperationOption.push(null)
		},

		removeAction(index) {
			this.actions.splice(index, 1)
			this.objectOpOperationOption.splice(index, 1)
		},

		onActionTypeChange(index, option) {
			this.updateAction(
				index,
				'type',
				option ? option.value : 'send-notification',
			)
		},

		updateAction(index, key, value) {
			const next = this.actions.slice()
			next[index] = { ...next[index], [key]: value }
			this.actions = next
		},

		/**
		 * Assemble the persisted `condition` block from the working state.
		 *
		 * @return {?object}
		 */
		buildCondition() {
			if (this.conditionKind === 'feel') {
				return { type: 'feel', expression: this.conditionExpression }
			}
			if (this.conditionKind === 'rule-set') {
				return { type: 'rule-set', ruleSetSlug: this.conditionRuleSetSlug }
			}
			return null
		},

		/**
		 * Assemble the persisted `trigger` block from the working state.
		 *
		 * @return {object}
		 */
		buildTrigger() {
			const trigger = { type: this.triggerType }
			if (
				this.isObjectTrigger
				|| this.triggerType === 'lifecycle-transition'
			) {
				trigger.schema = this.triggerSchema
			}
			if (this.triggerType === 'lifecycle-transition') {
				trigger.transition = this.triggerTransition
			}
			if (this.triggerType === 'schedule') {
				if (this.isCustomCron) {
					trigger.cron = this.triggerCron
				} else if (this.isCustomInterval) {
					trigger.interval = this.triggerInterval
				} else {
					const preset = presetById(
						this.cadenceOption && this.cadenceOption.id,
					)
					trigger.interval = preset ? preset.interval : 86400
				}
			}
			// logic-email-and-webhook-triggers D2/D3: mailbox and filters, or the sign-in kind.
			return withInboundSettings(trigger, {
				source: this.triggerSource,
				from: this.triggerFrom,
				subjectContains: this.triggerSubjectContains,
				authorization: this.triggerAuthorization,
				bodyExample: this.triggerBodyExample,
			})
		},

		/**
		 * Assemble the persisted `actions[]` from the working state.
		 *
		 * @return {Array}
		 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#3.1
		 */
		buildActions() {
			return this.actions.map(toPersistedAction)
		},

		/**
		 * Persist the working automation through Buildiq's own write routes.
		 *
		 * This method is the whole reason those routes exist: it used to POST/PUT
		 * `openregister/api/objects/buildiq/automation` directly, which the
		 * `automation` schema's admin-only `create`/`update` ACL refused for every
		 * editor and owner — precisely the people REQ-AUTD-008 says may author one.
		 *
		 * @return {Promise<void>} Resolves once the save (and compile) has settled.
		 *
		 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
		 */
		async onSave() {
			this.showValidation = true
			if (!this.valid) {
				return
			}
			this.saving = true
			this.errorMessage = ''
			const payload = {
				slug: this.derivedSlug,
				name: this.name,
				description: this.description,
				applicationSlug: this.automation.applicationSlug,
				versionUuid: this.automation.versionUuid,
				enabled: this.automation.enabled !== false,
				trigger: this.buildTrigger(),
				condition: this.buildCondition(),
				actions: this.buildActions(),
			}
			try {
				// Buildiq's own endpoints, NOT OR REST directly.
				//
				// The `automation` schema is admin-only on `create`/`update` at
				// the OpenRegister layer, so this dialog used to 403 for every
				// editor and owner — the exact people REQ-AUTD-008 says may
				// author one. These routes authorise against the parent
				// Application's `permissions` block first and then write in
				// system context. See Conduction/buildiq#173.
				const base = generateUrl('/apps/buildiq/api/automations')
				let uuid = this.id
				if (this.editing && this.id) {
					await axios.put(`${base}/${this.id}`, payload)
				} else {
					const { data } = await axios.post(base, payload)
					uuid =
						data
						&& (data.id
							|| data.uuid
							|| (data['@self'] && data['@self'].id))
				}
				if (uuid) {
					await axios.post(
						generateUrl(`/apps/buildiq/api/automations/${uuid}/compile`),
						{},
					)
				}
				this.$emit('saved')
			} catch (error) {
				// A refused shape (422) says what to change, e.g. "Make categorie a
				// choice list of your labels first." (REQ-BQLS-003).
				const response = error && error.response
				const detail =
					response
					&& response.status === 422
					&& response.data
					&& response.data.detail
				this.errorMessage =
					detail || t('buildiq', 'Could not save the automation.')
			} finally {
				this.saving = false
			}
		},

		onClose() {
			this.$emit('update:open', false)
		},
	},
}
</script>

<style scoped>
.automation-edit {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 20px;
	min-width: 420px;
}

.automation-edit__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
	font-size: 0.9em;
}

.automation-edit__address {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.automation-edit__address code {
	overflow-wrap: anywhere;
	padding: 4px 8px;
	border-radius: var(--border-radius);
	background-color: var(--color-background-dark);
	color: var(--color-main-text);
}

.automation-edit__section {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	padding: 12px;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.automation-edit__section-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
}

.automation-edit__action {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding: 8px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
}

.automation-edit__error {
	color: var(--color-error-text, var(--color-error));
	margin: 0;
}

.automation-edit__assisted {
	display: flex;
	align-items: flex-start;
	gap: var(--default-grid-baseline);
}

.automation-edit__assisted > :first-child {
	flex: 1;
}
</style>
