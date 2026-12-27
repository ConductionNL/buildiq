<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->
<!--
  - ApprovalHoldEditor — "Hold the change until it is approved" on an approval
  - action (automation-approval-holds-the-change, design D4, REQ-BQHC-001): a
  - switch, and while it is on the fields the hold guards. On a trigger whose
  - write cannot be held the switch is disabled and says why.
  -->
<template>
	<div class="approval-hold" data-testid="approval-hold">
		<NcCheckboxRadioSwitch
			type="switch"
			:modelValue="hold.enabled"
			:disabled="!holdable"
			data-testid="approval-hold-switch"
			@update:modelValue="setEnabled">
			{{ t('buildiq', 'Hold the change until it is approved') }}
		</NcCheckboxRadioSwitch>
		<p
			v-if="!holdable"
			class="approval-hold__hint"
			data-testid="approval-hold-unavailable">
			{{
				t(
					'buildiq',
					'Only a new or a changed record can be held for approval.',
				)
			}}
		</p>
		<NcSelect
			v-if="holdable && hold.enabled"
			:modelValue="selected"
			:inputLabel="t('buildiq', 'Fields the hold guards')"
			:options="options"
			:multiple="true"
			label="label"
			data-testid="approval-hold-fields"
			@update:modelValue="setFields" />
	</div>
</template>

<script>
import { NcCheckboxRadioSwitch, NcSelect } from '@nextcloud/vue'
import { holdOf } from '../dialogs/approvalHold.js'

export default {
	name: 'ApprovalHoldEditor',
	components: { NcCheckboxRadioSwitch, NcSelect },

	props: {
		/** The hold: `{enabled, properties}`. */
		modelValue: {
			type: Object,
			default: () => ({ enabled: false, properties: [] }),
		},

		/** The trigger schema's properties as `{value, label}` options. */
		options: { type: Array, default: () => [] },
		/** Whether the automation's trigger can hold its write. */
		holdable: { type: Boolean, default: false },
	},

	emits: ['update:modelValue'],

	computed: {
		/**
		 * The hold, off and empty for a missing one.
		 *
		 * @return {{enabled: boolean, properties: string[]}}
		 */
		hold() {
			return holdOf({ holdChange: this.modelValue })
		},

		/**
		 * The chosen fields as options, a field without an option by its name.
		 *
		 * @return {Array<{value: string, label: string}>}
		 */
		selected() {
			return this.hold.properties.map(
				(name) =>
					this.options.find((o) => o.value === name) || {
						value: name,
						label: name,
					},
			)
		},
	},

	methods: {
		/**
		 * Turn the hold on or off, keeping the chosen fields.
		 *
		 * @param {boolean} enabled - the switch.
		 * @return {void}
		 */
		setEnabled(enabled) {
			this.$emit('update:modelValue', {
				...this.hold,
				enabled: enabled === true,
			})
		},

		/**
		 * Replace the held fields.
		 *
		 * @param {Array<{value: string}>|null} options - the picked options.
		 * @return {void}
		 */
		setFields(options) {
			const properties = (Array.isArray(options) ? options : [])
				.map((option) => option.value)
				.filter(Boolean)
			this.$emit('update:modelValue', { ...this.hold, properties })
		},
	},
}
</script>

<style scoped>
.approval-hold {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.approval-hold__hint {
	color: var(--color-text-maxcontrast);
}
</style>
