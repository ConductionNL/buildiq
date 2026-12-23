<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - Edit the metadata of an organisation template from the gallery
  - (REQ-SAT-005): title, description, use case, category and source link.
  - The manifest and companions are not editable here; they change only by
  - capturing the app again. Isolated in its own SFC per ADR-004 and
  - hydra-gate-13 (modal isolation).
  -->
<template>
	<CnDialog
		:name="t('buildiq', 'Edit template details')"
		:open="open"
		size="normal"
		@update:open="onOpenUpdate">
		<div class="buildiq-template-metadata-dialog">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
			<NcTextField
				:modelValue="form.title"
				:label="t('buildiq', 'Title')"
				:required="true"
				@update:modelValue="form.title = $event" />
			<NcTextField
				:modelValue="form.useCase"
				:label="t('buildiq', 'Use case')"
				:required="true"
				@update:modelValue="form.useCase = $event" />
			<NcTextArea
				:modelValue="form.description"
				:label="t('buildiq', 'Description')"
				:required="true"
				@update:modelValue="form.description = $event" />
			<NcSelect
				:modelValue="selectedCategory"
				:inputLabel="t('buildiq', 'Category')"
				:options="categoryOptions"
				:clearable="false"
				@update:modelValue="form.category = $event ? $event.id : ''" />
			<NcTextField
				:modelValue="form.sourceUrl"
				:label="t('buildiq', 'Source link (optional)')"
				@update:modelValue="form.sourceUrl = $event" />
			<p class="buildiq-template-metadata-dialog__hint">
				{{
					t(
						'buildiq',
						'The pages and data of the template stay as they are. Save the app as a template again to change them.',
					)
				}}
			</p>
		</div>
		<template #actions>
			<NcButton @click="onOpenUpdate(false)">
				{{ t('buildiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="!savable || saving"
				data-testid="template-metadata-save"
				@click="onSave">
				{{ t('buildiq', 'Save') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcNoteCard,
	NcSelect,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import {
	isSavableMetadata,
	templateMetadata,
	templateMetadataPatch,
} from '../services/templateManagement.js'

export default {
	name: 'TemplateMetadataDialog',
	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	props: {
		/** Whether the dialog is shown. */
		open: { type: Boolean, default: false },
		/** The organisation template being edited. */
		template: { type: Object, default: null },
		/**
		 * The categories to pick from.
		 *
		 * @type {Array<{id: string, label: string}>}
		 */
		categoryOptions: { type: Array, default: () => [] },
	},

	emits: ['submit', 'update:open'],
	data() {
		return {
			form: templateMetadata(null),
			error: '',
			saving: false,
		}
	},

	computed: {
		/**
		 * Whether every required field is filled in.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @return {boolean}
		 */
		savable() {
			return isSavableMetadata(this.form)
		},

		/**
		 * The category option matching the form value.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @return {object|null}
		 */
		selectedCategory() {
			return (
				this.categoryOptions.find(
					(option) => option.id === this.form.category,
				) || null
			)
		},
	},

	watch: {
		/**
		 * Load the template's values each time the dialog opens.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {boolean} value Open state.
		 * @return {void}
		 */
		open: {
			immediate: true,
			/**
			 * Fill the form from the template when the dialog opens.
			 *
			 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
			 * @param {boolean} value Open state.
			 * @return {void}
			 */
			handler(value) {
				if (value) {
					this.form = templateMetadata(this.template)
					this.error = ''
					this.saving = false
				}
			},
		},
	},

	methods: {
		/**
		 * Emit the changed metadata; the gallery saves it.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @return {void}
		 */
		onSave() {
			if (!this.savable) {
				return
			}
			this.saving = true
			this.error = ''
			/**
			 * @event submit The edited metadata, editable fields only.
			 * @type {Record<string, string>}
			 */
			this.$emit('submit', templateMetadataPatch(this.form))
		},

		/**
		 * Show a failed save in the dialog.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {string} message What went wrong.
		 * @return {void}
		 */
		setError(message) {
			this.error = message
			this.saving = false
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

<style scoped>
.buildiq-template-metadata-dialog {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.buildiq-template-metadata-dialog__hint {
	color: var(--color-text-maxcontrast);
}
</style>
