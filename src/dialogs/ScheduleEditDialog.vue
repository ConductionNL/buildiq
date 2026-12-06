<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - ScheduleEditDialog — standalone dialog (modal-isolation rule) to author a
  - single manifest `schedules[]` entry (REQ-OBSA-002..004, REQ-OBSA-006).
  -
  - Cadence: an NcSelect preset (Hourly/Daily/Weekly/Monthly → `interval`
  - seconds; Custom cron → validated 5-field `cron`; Custom interval → a raw
  - seconds number, the reverse-mapping escape hatch). The saved entry carries
  - EITHER `interval` OR `cron`, never both — the one-of invariant is enforced
  - at write time, not only at validate time.
  -
  - Action: an NcSelect (`:input-label`). "Run a flow" maps to
  - `action: "openregister:flow"` + `arguments.flowId`, with a picker fed by
  - OpenRegister's flows. "Run a synchronization" (the classic dialect ADR-092
  - retires) is offered only when the entry being edited already uses it. The
  - picker degrades to a free-text id field when the list can't load (mirrors
  - ConnectorSourcePicker).
  -
  - Enabled: an NcCheckboxRadioSwitch (default true). Id: a stable kebab-case
  - slug derived from a human label (or typed), unique within the manifest.
  - Emits the assembled entry on save.
  -->
<template>
	<NcModal
		v-if="open"
		:name="
			editing
				? t('buildiq', 'Edit scheduled task')
				: t('buildiq', 'Add scheduled task')
		"
		@close="onClose">
		<div class="ob-schedule-edit">
			<h2 class="ob-schedule-edit__title">
				{{
					editing
						? t('buildiq', 'Edit scheduled task')
						: t('buildiq', 'Add scheduled task')
				}}
			</h2>

			<NcTextField
				:modelValue="label"
				:label="t('buildiq', 'Label')"
				:placeholder="t('buildiq', 'e.g. Nightly BRP sync')"
				@update:modelValue="onLabelInput" />
			<p class="ob-schedule-edit__hint">
				{{ t('buildiq', 'Identifier') }}:
				<code>{{ derivedId || '—' }}</code>
			</p>

			<NcSelect
				v-model="cadenceOption"
				:inputLabel="t('buildiq', 'Cadence')"
				:options="cadenceOptions"
				:clearable="false"
				label="label" />

			<NcTextField
				v-if="isCustomCron"
				:modelValue="cron"
				:label="t('buildiq', 'Cron expression (5 fields)')"
				:placeholder="t('buildiq', 'e.g. 0 3 * * 1')"
				:error="cron !== '' && !cronValid"
				:helperText="
					cron !== '' && !cronValid
						? t('buildiq', 'Enter a valid 5-field cron expression.')
						: ''
				"
				@update:modelValue="cron = $event" />

			<NcTextField
				v-if="isCustomInterval"
				:modelValue="String(intervalSeconds)"
				type="number"
				:label="t('buildiq', 'Interval (seconds)')"
				:placeholder="t('buildiq', 'e.g. 43200')"
				@update:modelValue="intervalSeconds = $event" />

			<NcSelect
				:modelValue="actionOption"
				:inputLabel="t('buildiq', 'Action')"
				:options="actionOptions"
				:clearable="false"
				label="label"
				@update:modelValue="onActionSelect" />

			<div v-if="actionOption" class="ob-schedule-edit__sync">
				<NcSelect
					v-if="targetPickerAvailable"
					v-model="targetOption"
					:inputLabel="isSyncAction ? t('buildiq', 'Synchronization') : t('buildiq', 'Flow')"
					:options="targetOptions"
					:loading="targetLoading"
					label="label"
					@update:modelValue="onTargetSelect" />
				<div v-else class="ob-schedule-edit__sync-manual">
					<p
						class="ob-schedule-edit__hint ob-schedule-edit__hint--warning">
						{{
							isSyncAction
								? t(
									'buildiq',
									'The synchronization list could not be loaded. Enter a synchronization id manually.',
								)
								: t(
									'buildiq',
									'The flow list could not be loaded. Enter a flow id manually.',
								)
						}}
					</p>
					<NcTextField
						:modelValue="targetId"
						:label="isSyncAction ? t('buildiq', 'Synchronization id') : t('buildiq', 'Flow id')"
						placeholder="00000000-0000-0000-0000-000000000000"
						@update:modelValue="targetId = $event" />
				</div>
			</div>

			<NcCheckboxRadioSwitch
				:modelValue="enabled"
				type="switch"
				@update:modelValue="enabled = $event">
				{{ t('buildiq', 'Enabled') }}
			</NcCheckboxRadioSwitch>

			<p
				v-if="showValidation && !valid"
				class="ob-schedule-edit__error"
				role="alert">
				{{
					t('buildiq', 'Please complete the scheduled task before saving.')
				}}
			</p>

			<div class="ob-schedule-edit__actions">
				<NcButton @click="onClose">
					{{ t('buildiq', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="!valid" @click="onSave">
					{{ t('buildiq', 'Save') }}
				</NcButton>
			</div>
		</div>
	</NcModal>
</template>

<script>
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcModal,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
import {
	isValidCron,
	validateScheduleEntry,
} from '../services/manifestValidation/schedules.js'
import {
	fetchScheduleTargets,
	SCHEDULE_ACTION_ARGUMENTS,
	SCHEDULE_ACTION_FLOW,
	SCHEDULE_ACTION_SYNCHRONIZATION,
	scheduleTargetId,
} from '../services/scheduleTargets.js'
import { slugify } from '../utils/slugify.js'
import {
	cadenceById,
	cadenceOptions,
	presetById,
	presetForInterval,
} from './scheduleCadence.js'

/**
 * Suffix `-2`, `-3`, … until the slug is unique against `taken`.
 *
 * @param {string} base - the candidate slug.
 * @param {string[]} taken - ids already used by other entries.
 * @return {string}
 */
function uniqueSlug(base, taken) {
	if (!base) {
		return base
	}
	if (!taken.includes(base)) {
		return base
	}
	let n = 2
	while (taken.includes(`${base}-${n}`)) {
		n++
	}
	return `${base}-${n}`
}

export default {
	name: 'ScheduleEditDialog',
	components: { NcModal, NcButton, NcSelect, NcTextField, NcCheckboxRadioSwitch },
	props: {
		// Whether the dialog is open.
		open: {
			type: Boolean,
			default: false,
		},

		// Existing entry when editing (null when adding).
		entry: {
			type: Object,
			default: null,
		},

		// Ids used by OTHER entries in manifest.schedules[] (for uniqueness).
		existingIds: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['update:open', 'save'],
	data() {
		return {
			label: '',
			manualId: '',
			cadenceOption: null,
			cron: '',
			intervalSeconds: '',
			actionOption: null,
			targetOptions: [],
			targetOption: null,
			targetId: '',
			targetLoading: false,
			targetFetchFailed: false,
			enabled: true,
			showValidation: false,
		}
	},

	computed: {
		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-005 */
		editing() {
			return !!this.entry
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-002 */
		cadenceOptions() {
			return cadenceOptions()
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003 */
		actionOptions() {
			const options = [
				{ value: SCHEDULE_ACTION_FLOW, label: t('buildiq', 'Run a flow') },
			]
			if (this.entry && this.entry.action === SCHEDULE_ACTION_SYNCHRONIZATION) {
				options.push({
					value: SCHEDULE_ACTION_SYNCHRONIZATION,
					label: t('buildiq', 'Run a synchronization'),
				})
			}
			return options
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-002 */
		isCustomCron() {
			return this.cadenceOption && this.cadenceOption.id === 'custom-cron'
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-002 */
		isCustomInterval() {
			return this.cadenceOption && this.cadenceOption.id === 'custom-interval'
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-002 */
		cronValid() {
			return isValidCron(this.cron)
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003 */
		isSyncAction() {
			return (
				!!this.actionOption
				&& this.actionOption.value === SCHEDULE_ACTION_SYNCHRONIZATION
			)
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003 */
		targetPickerAvailable() {
			return !this.targetFetchFailed && this.targetOptions.length > 0
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-004 */
		derivedId() {
			if (this.editing) {
				return this.entry.id
			}
			const base = this.manualId ? slugify(this.manualId) : slugify(this.label)
			return uniqueSlug(base, this.existingIds)
		},

		/**
		 * Assemble the candidate entry from the form state, enforcing the
		 * one-of `interval`|`cron` invariant.
		 *
		 * @return {object}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-002
		 */
		candidateEntry() {
			const entry = {
				id: this.derivedId,
				enabled: this.enabled,
			}
			const cadenceId = this.cadenceOption ? this.cadenceOption.id : null
			const preset = presetById(cadenceId)
			if (preset) {
				entry.interval = preset.interval
			} else if (cadenceId === 'custom-cron') {
				entry.cron = this.cron.trim()
			} else if (cadenceId === 'custom-interval') {
				entry.interval = Number(this.intervalSeconds)
			}
			if (this.actionOption) {
				entry.action = this.actionOption.value
				entry.arguments = {
					[SCHEDULE_ACTION_ARGUMENTS[entry.action]]: this.targetId.trim(),
				}
			}
			return entry
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-006 */
		valid() {
			if (validateScheduleEntry(this.candidateEntry).length > 0) {
				return false
			}
			// dialog-side uniqueness against the other entries
			return !this.existingIds.includes(this.candidateEntry.id)
		},
	},

	watch: {
		/**
		 * @param {boolean} isOpen - The dialog's new `open` state. Opening re-seeds the
		 *   form from the schedule entry being edited and refetches the selectable
		 *   targets. Closing is not acted on, so the form is only ever reset
		 *   on the way in.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-001
		 */
		open(isOpen) {
			if (isOpen) {
				this.hydrate()
				this.fetchTargets()
			}
		},
	},

	methods: {
		/**
		 * Seed the form from an existing entry when editing, reverse-mapping
		 * its cadence to a preset / custom-cron / custom-interval.
		 *
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-002
		 */
		hydrate() {
			this.showValidation = false
			this.targetFetchFailed = false
			this.targetOptions = []
			this.targetOption = null
			const e = this.entry
			if (!e) {
				this.label = ''
				this.manualId = ''
				this.cadenceOption = null
				this.cron = ''
				this.intervalSeconds = ''
				this.actionOption = this.actionOptions[0]
				this.targetId = ''
				this.enabled = true
				return
			}
			this.label = e.id || ''
			this.manualId = ''
			this.cron = typeof e.cron === 'string' ? e.cron : ''
			this.intervalSeconds = ''
			if (typeof e.cron === 'string') {
				this.cadenceOption = cadenceById(this.cadenceOptions, 'custom-cron')
			} else {
				const preset = presetForInterval(e.interval)
				if (preset) {
					this.cadenceOption = cadenceById(this.cadenceOptions, preset.id)
				} else {
					this.cadenceOption = cadenceById(
						this.cadenceOptions,
						'custom-interval',
					)
					this.intervalSeconds =
						e.interval !== undefined ? String(e.interval) : ''
				}
			}
			this.actionOption =
				this.actionOptions.find((o) => o.value === e.action)
				|| this.actionOptions[0]
			this.targetId = scheduleTargetId(e)
			this.enabled = e.enabled !== false
		},

		/**
		 * Keep the label field and the auto-slug in sync.
		 *
		 * @param {string} value - the typed label.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-004
		 */
		onLabelInput(value) {
			this.label = value
		},

		/**
		 * Load the chosen action's targets (flows, or the classic
		 * synchronizations) as `{ id, label }`. On any failure the picker
		 * degrades to a free-text id field (mirrors ConnectorSourcePicker),
		 * preserving any stored id.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
		 */
		async fetchTargets() {
			const action = this.actionOption ? this.actionOption.value : SCHEDULE_ACTION_FLOW
			this.targetLoading = true
			this.targetFetchFailed = false
			this.targetOption = null
			try {
				this.targetOptions = await fetchScheduleTargets(action)
				if (this.targetOptions.length === 0) {
					this.targetFetchFailed = true
				} else {
					this.targetOption =
						this.targetOptions.find((o) => o.id === this.targetId) || null
				}
			} catch {
				this.targetFetchFailed = true
				this.targetOptions = []
			} finally {
				this.targetLoading = false
			}
		},

		/**
		 * Choose an action: its targets differ, so drop the id and reload them.
		 *
		 * @param {?object} option - the selected action option.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
		 */
		onActionSelect(option) {
			const changed = !this.actionOption || !option || option.value !== this.actionOption.value
			this.actionOption = option
			if (changed) {
				this.targetId = ''
				this.fetchTargets()
			}
		},

		/**
		 * Handle a target selection from the live picker.
		 *
		 * @param {?object} option - the selected NcSelect option.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
		 */
		onTargetSelect(option) {
			this.targetId = option && option.id ? option.id : ''
		},

		/**
		 * Assemble + emit the schedule entry (only when valid).
		 *
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-005
		 */
		onSave() {
			this.showValidation = true
			if (!this.valid) {
				return
			}
			this.$emit('save', this.candidateEntry)
			this.$emit('update:open', false)
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-001 */
		onClose() {
			this.$emit('update:open', false)
		},
	},
}
</script>

<style scoped>
.ob-schedule-edit {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 20px;
	min-width: 320px;
}

.ob-schedule-edit__title {
	margin: 0;
}

.ob-schedule-edit__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
	font-size: 0.9em;
}

.ob-schedule-edit__hint--warning {
	color: var(--color-warning-text, var(--color-warning));
}

.ob-schedule-edit__sync {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.ob-schedule-edit__error {
	color: var(--color-error);
	margin: 0;
}

.ob-schedule-edit__actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
	margin-top: 8px;
}
</style>
