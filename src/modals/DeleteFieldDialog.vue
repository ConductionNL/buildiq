<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - Confirm-before-destructive dialog for removing a property from a
  - schema (REQ-OBSD-008). Isolated in its own SFC per ADR-004 hard
  - rule + hydra-gate-13 (modal isolation).
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Delete property')"
		:open="open"
		size="small"
		@update:open="onOpenUpdate">
		<p class="buildiq-delete-field-dialog__warning">
			{{
				t(
					'buildiq',
					'You are about to remove the property {name} from this schema. Existing objects of this schema may have data in this property that will become unreachable after Save.',
					{ name: fieldName },
				)
			}}
		</p>
		<template #actions>
			<NcButton @click="onCancel">
				{{ t('buildiq', 'Cancel') }}
			</NcButton>
			<NcButton variant="error" @click="onConfirm">
				{{ t('buildiq', 'Delete property') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton } from '@nextcloud/vue'

export default {
	name: 'DeleteFieldDialog',
	components: { NcButton, CnDialog },
	props: {
		open: { type: Boolean, default: false },
		fieldName: { type: String, default: '' },
	},

	emits: ['confirm', 'cancel', 'update:open'],
	methods: {
		/**
		 * Confirm field removal.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-2
		 * @return {void}
		 */
		onConfirm() {
			this.$emit('confirm')
		},

		/**
		 * Cancel field removal.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-2
		 * @return {void}
		 */
		onCancel() {
			this.$emit('cancel')
		},

		/**
		 * Sync modal open state and emit cancel when closed.
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-schema-designer-ui/tasks.md#task-2
		 * @param {boolean} value Open state.
		 * @return {void}
		 */
		onOpenUpdate(value) {
			this.$emit('update:open', value)
			if (!value) {
				this.$emit('cancel')
			}
		},
	},
}
</script>

<style scoped>
.buildiq-delete-field-dialog__warning {
	margin: 0;
	line-height: 1.5;
	color: var(--color-text-maxcontrast);
}
</style>
