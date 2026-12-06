<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - SchedulesSection — the "Scheduled tasks" section on the page-designer
  - surface (REQ-OBSA-001). Lists the app's top-level `manifest.schedules[]`
  - entries with add / edit / remove actions, hosting the standalone
  - ScheduleEditDialog (modal-isolation rule).
  -
  - Pure controlled component: `manifest` prop in, `update:manifest` event out.
  - Every mutation emits a shallow-cloned manifest whose `schedules` array is
  - replaced; the section never calls a save API of its own — persistence rides
  - PageDesignerHost.save() (the ApplicationVersion PUT).
  -->
<template>
	<section class="ob-schedules-section">
		<header class="ob-schedules-section__header">
			<h3 class="ob-schedules-section__title">
				{{ t('buildiq', 'Scheduled tasks') }}
			</h3>
			<NcButton variant="secondary" @click="openAdd">
				{{ t('buildiq', 'Add scheduled task') }}
			</NcButton>
		</header>

		<p v-if="schedules.length === 0" class="ob-schedules-section__empty">
			{{
				t(
					'buildiq',
					'No scheduled tasks yet. Add one to run a synchronization on a schedule.',
				)
			}}
		</p>
		<ul v-else class="ob-schedules-section__list">
			<li
				v-for="schedule in schedules"
				:key="schedule.id"
				class="ob-schedules-section__item">
				<div class="ob-schedules-section__item-main">
					<strong>{{ schedule.id }}</strong>
					<span class="ob-schedules-section__item-meta">
						{{ cadenceSummary(schedule) }} ·
						{{ actionSummary(schedule) }} · {{ syncSummary(schedule) }}
					</span>
				</div>
				<div class="ob-schedules-section__item-side">
					<span
						class="ob-schedules-section__enabled"
						:class="{
							'ob-schedules-section__enabled--off':
								schedule.enabled === false,
						}">
						{{
							schedule.enabled === false
								? t('buildiq', 'Disabled')
								: t('buildiq', 'Enabled')
						}}
					</span>
					<NcButton variant="tertiary" @click="openEdit(schedule)">
						{{ t('buildiq', 'Edit') }}
					</NcButton>
					<NcButton variant="tertiary" @click="remove(schedule)">
						{{ t('buildiq', 'Remove') }}
					</NcButton>
				</div>
			</li>
		</ul>

		<ScheduleEditDialog
			v-model:open="dialogOpen"
			:entry="editingEntry"
			:existingIds="otherIds"
			@save="onDialogSave" />

		<ConfirmActionDialog
			v-model:open="confirmRemoveOpen"
			:name="t('buildiq', 'Remove scheduled task')"
			:message="t('buildiq', 'Remove this scheduled task?')"
			:confirmLabel="t('buildiq', 'Remove')"
			destructive
			@confirm="onConfirmRemove" />
	</section>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import ConfirmActionDialog from '../dialogs/ConfirmActionDialog.vue'
import ScheduleEditDialog from '../dialogs/ScheduleEditDialog.vue'
import {
	SCHEDULE_ACTION_FLOW,
	SCHEDULE_ACTION_SYNCHRONIZATION,
	scheduleTargetId,
} from '../services/scheduleTargets.js'

/** Known interval presets, seconds → i18n cadence label key. */
const INTERVAL_LABELS = Object.freeze({
	3600: 'Hourly',
	86400: 'Daily',
	604800: 'Weekly',
	2592000: 'Monthly',
})

export default {
	name: 'SchedulesSection',
	components: { NcButton, ScheduleEditDialog, ConfirmActionDialog },
	props: {
		manifest: {
			type: Object,
			default: () => ({}),
		},
	},

	emits: ['update:manifest'],
	data() {
		return {
			dialogOpen: false,
			editingEntry: null,
			confirmRemoveOpen: false,
			pendingRemoval: null,
		}
	},

	computed: {
		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-001 */
		schedules() {
			return (
				(this.manifest
					&& Array.isArray(this.manifest.schedules)
					&& this.manifest.schedules)
				|| []
			)
		},

		/**
		 * Ids used by entries OTHER than the one being edited (for the
		 * dialog's uniqueness check).
		 *
		 * @return {string[]}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-004
		 */
		otherIds() {
			const editingId = this.editingEntry && this.editingEntry.id
			return this.schedules
				.map((s) => s.id)
				.filter((id) => id && id !== editingId)
		},
	},

	methods: {
		/**
		 * Human cadence summary for a schedule row.
		 *
		 * @param {object} schedule - the schedule entry.
		 * @return {string}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-001
		 */
		cadenceSummary(schedule) {
			if (typeof schedule.cron === 'string' && schedule.cron !== '') {
				return t('buildiq', 'Cron: {expr}', { expr: schedule.cron })
			}
			if (typeof schedule.interval === 'number') {
				const label = INTERVAL_LABELS[schedule.interval]
				if (label) {
					return t('buildiq', label)
				}
				return t('buildiq', 'Every {seconds}s', {
					seconds: schedule.interval,
				})
			}
			return t('buildiq', 'No cadence')
		},

		/**
		 * Human action summary for a schedule row.
		 *
		 * @param {object} schedule - the schedule entry.
		 * @return {string}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
		 */
		actionSummary(schedule) {
			if (schedule.action === SCHEDULE_ACTION_FLOW) {
				return t('buildiq', 'Run a flow')
			}
			if (schedule.action === SCHEDULE_ACTION_SYNCHRONIZATION) {
				return t('buildiq', 'Run a synchronization')
			}
			return schedule.action || t('buildiq', 'No action')
		},

		/**
		 * The target (flow or synchronization) id for a schedule row.
		 *
		 * @param {object} schedule - the schedule entry.
		 * @return {string}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-003
		 */
		syncSummary(schedule) {
			const id = scheduleTargetId(schedule)
			if (id) {
				return id
			}
			return schedule.action === SCHEDULE_ACTION_SYNCHRONIZATION
				? t('buildiq', 'No synchronization')
				: t('buildiq', 'No flow')
		},

		/** @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-001 */
		openAdd() {
			this.editingEntry = null
			this.dialogOpen = true
		},

		/**
		 * Open the schedule dialog on an existing entry.
		 *
		 * @param {{id: string, enabled?: boolean, interval?: number, cron?: string,
		 *   action?: string, arguments?: object}} schedule - The `manifest.schedules[]`
		 *   entry the user clicked. Kept in `editingEntry` so `onDialogSave` can
		 *   replace it by `id` rather than appending a duplicate. Cadence is either
		 *   `interval` (seconds) or `cron`, never both.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-005
		 */
		openEdit(schedule) {
			this.editingEntry = schedule
			this.dialogOpen = true
		},

		/**
		 * Persist an added / edited entry into `manifest.schedules[]`.
		 *
		 * @param {object} entry - the assembled schedule entry from the dialog.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-005
		 */
		onDialogSave(entry) {
			const list = this.schedules.slice()
			const idx = this.editingEntry
				? list.findIndex((s) => s.id === this.editingEntry.id)
				: -1
			if (idx >= 0) {
				list.splice(idx, 1, entry)
			} else {
				list.push(entry)
			}
			this.$emit('update:manifest', this.withSchedules(list))
		},

		/**
		 * Remove an entry from `manifest.schedules[]`.
		 *
		 * @param {object} schedule - the entry to remove.
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-005
		 */
		remove(schedule) {
			this.pendingRemoval = schedule
			this.confirmRemoveOpen = true
		},

		/**
		 * Drop the pending entry once the user has confirmed it.
		 *
		 * The entry is held in `pendingRemoval` rather than removed
		 * optimistically, so cancelling or closing the dialog leaves the
		 * manifest untouched.
		 *
		 * @return {void}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-005
		 */
		onConfirmRemove() {
			const schedule = this.pendingRemoval
			this.confirmRemoveOpen = false
			this.pendingRemoval = null
			if (!schedule) {
				return
			}
			const list = this.schedules.filter((s) => s.id !== schedule.id)
			this.$emit('update:manifest', this.withSchedules(list))
		},

		/**
		 * Return a manifest copy with the given schedules list set (or the
		 * `schedules` key removed when empty so zero-schedule manifests
		 * serialize byte-identically).
		 *
		 * @param {Array} list - the schedules list.
		 * @return {object}
		 * @spec openspec/specs/openbuild-schedules-authoring/spec.md#req-obsa-007
		 */
		withSchedules(list) {
			const next = { ...this.manifest }
			if (list.length === 0) {
				delete next.schedules
			} else {
				next.schedules = list
			}
			return next
		},
	},
}
</script>

<style scoped>
.ob-schedules-section__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 8px;
}

.ob-schedules-section__title {
	margin: 0;
}

.ob-schedules-section__empty {
	color: var(--color-text-maxcontrast);
}

.ob-schedules-section__list {
	list-style: none;
	padding: 0;
	margin: 0;
}

.ob-schedules-section__item {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.ob-schedules-section__item-meta {
	color: var(--color-text-maxcontrast);
	margin-left: 8px;
}

.ob-schedules-section__item-side {
	display: flex;
	align-items: center;
	gap: 8px;
}

.ob-schedules-section__enabled {
	color: var(--color-success, var(--color-main-text));
	font-size: 0.9em;
}

.ob-schedules-section__enabled--off {
	color: var(--color-text-maxcontrast);
}
</style>
