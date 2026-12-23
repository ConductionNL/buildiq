<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - Confirm deleting an organisation template from the gallery (REQ-SAT-005).
  - Only the template record goes: apps made from it, and the app it was
  - saved from, stay as they are. Isolated in its own SFC per ADR-004 and
  - hydra-gate-13 (modal isolation).
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Delete template')"
		:open="open"
		size="small"
		@update:open="onOpenUpdate">
		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>
		<p>
			{{
				t('buildiq', 'Delete the template {title}?', {
					title: templateTitle,
				})
			}}
		</p>
		<p>
			{{
				t(
					'buildiq',
					'Apps you already made from this template are not affected, and neither is the app it was saved from.',
				)
			}}
		</p>
		<template #actions>
			<NcButton @click="onOpenUpdate(false)">
				{{ t('buildiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="error"
				:disabled="deleting"
				data-testid="template-delete-confirm"
				@click="onConfirm">
				{{ t('buildiq', 'Delete template') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcNoteCard } from '@nextcloud/vue'

export default {
	name: 'DeleteTemplateDialog',
	components: { CnDialog, NcButton, NcNoteCard },
	props: {
		/** Whether the dialog is shown. */
		open: { type: Boolean, default: false },
		/** The organisation template to delete. */
		template: { type: Object, default: null },
	},

	emits: ['confirm', 'update:open'],
	data() {
		return {
			error: '',
			deleting: false,
		}
	},

	computed: {
		/**
		 * The template's name for the question.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @return {string}
		 */
		templateTitle() {
			return this.template?.title || this.template?.slug || ''
		},
	},

	watch: {
		/**
		 * Reset the error each time the dialog opens.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {boolean} value Open state.
		 * @return {void}
		 */
		open(value) {
			if (value) {
				this.error = ''
				this.deleting = false
			}
		},
	},

	methods: {
		/**
		 * Confirm the delete; the gallery removes the record.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#delete-leaves-clones-and-the-source-app-intact
		 * @return {void}
		 */
		onConfirm() {
			this.deleting = true
			this.error = ''
			/**
			 * @event confirm The user confirmed deleting the template.
			 */
			this.$emit('confirm')
		},

		/**
		 * Show a failed delete in the dialog.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {string} message What went wrong.
		 * @return {void}
		 */
		setError(message) {
			this.error = message
			this.deleting = false
		},

		/**
		 * Sync the open state with the parent.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {boolean} value Open state.
		 * @return {void}
		 */
		onOpenUpdate(value) {
			this.$emit('update:open', value)
		},
	},
}
</script>
