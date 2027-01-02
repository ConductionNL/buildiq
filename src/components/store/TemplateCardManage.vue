<!--
  - SPDX-License-Identifier: EUPL-1.2
  -
  - Edit and Delete for an organisation template card in the gallery
  - (REQ-SAT-005). Renders nothing on a seeded template or for a user who
  - is neither the template's owner nor an admin; OpenRegister still decides
  - on the write itself.
  -->
<template>
	<span v-if="canManage" class="template-card-manage">
		<NcButton
			variant="secondary"
			data-testid="template-edit"
			@click="editOpen = true">
			{{ t('buildiq', 'Edit details') }}
		</NcButton>
		<NcButton
			variant="tertiary"
			data-testid="template-delete"
			@click="deleteOpen = true">
			{{ t('buildiq', 'Delete') }}
		</NcButton>
		<TemplateMetadataDialog
			ref="editDialog"
			:open="editOpen"
			:template="template"
			:categoryOptions="categoryOptions"
			@update:open="editOpen = $event"
			@submit="onEditSubmit" />
		<DeleteTemplateDialog
			ref="deleteDialog"
			:open="deleteOpen"
			:template="template"
			@update:open="deleteOpen = $event"
			@confirm="onDeleteConfirm" />
	</span>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'
import DeleteTemplateDialog from '../../modals/DeleteTemplateDialog.vue'
import TemplateMetadataDialog from '../../modals/TemplateMetadataDialog.vue'
import {
	canManageTemplate,
	templateRecordId,
} from '../../services/templateManagement.js'

const WRITE_FAILED = {
	edit: () => t('buildiq', 'The template could not be saved. Try again.'),
	delete: () => t('buildiq', 'The template could not be deleted. Try again.'),
}

const OR_TEMPLATE =
	'/apps/openregister/api/objects/buildiq/application-template/{id}'

/**
 * A sentence for a failed write: OpenRegister's own message when it sent
 * one, else a generic line.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 * @param {Error} e The request error.
 * @param {string} fallback The generic line.
 * @return {string}
 */
function writeErrorMessage(e, fallback) {
	if (e?.response?.status === 403) {
		return t('buildiq', 'You may not change this template.')
	}
	const message = e?.response?.data?.message
	return typeof message === 'string' && message !== '' ? message : fallback
}

export default {
	name: 'TemplateCardManage',
	components: { DeleteTemplateDialog, NcButton, TemplateMetadataDialog },
	props: {
		/** The application-template record of the card. */
		template: { type: Object, required: true },
		/**
		 * The categories the edit dialog offers.
		 *
		 * @type {Array<{id: string, label: string}>}
		 */
		categoryOptions: { type: Array, default: () => [] },
	},

	emits: ['updated', 'deleted'],
	data() {
		return {
			editOpen: false,
			deleteOpen: false,
		}
	},

	computed: {
		/**
		 * Whether the current user gets Edit and Delete on this card.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#scenario-management-actions-are-rights-gated
		 * @return {boolean}
		 */
		canManage() {
			const isAdmin =
				typeof window.OC?.isUserAdmin === 'function'
				&& window.OC.isUserAdmin() === true
			return canManageTemplate(this.template, {
				uid: getCurrentUser()?.uid || '',
				isAdmin,
			})
		},

		/**
		 * The record URL of the template.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @return {string}
		 */
		recordUrl() {
			return generateUrl(OR_TEMPLATE, { id: templateRecordId(this.template) })
		},
	},

	methods: {
		/**
		 * Save the edited metadata on the template record.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {Record<string, string>} patch The edited metadata.
		 * @return {Promise<void>}
		 */
		async onEditSubmit(patch) {
			const data = await this.write('edit', () =>
				axios.patch(this.recordUrl, patch),
			)
			if (data !== undefined) {
				/**
				 * @event updated The template record after the edit.
				 * @type {object}
				 */
				this.$emit('updated', {
					...this.template,
					...patch,
					...(data || {}),
				})
			}
		},

		/**
		 * Delete the template record only; apps made from it stay.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#scenario-delete-leaves-clones-and-the-source-app-intact
		 * @return {Promise<void>}
		 */
		async onDeleteConfirm() {
			const data = await this.write('delete', () =>
				axios.delete(this.recordUrl),
			)
			if (data !== undefined) {
				/**
				 * @event deleted The id of the deleted template record.
				 * @type {string}
				 */
				this.$emit('deleted', templateRecordId(this.template))
			}
		},

		/**
		 * Run a write for a dialog: close it on success, show the error in it
		 * on failure.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {'edit'|'delete'} kind Which dialog asked.
		 * @param {function(): Promise<{data: unknown}>} request The request to run.
		 * @return {Promise<object|null|undefined>} The response body (null when empty), or undefined on failure.
		 */
		async write(kind, request) {
			try {
				const { data } = await request()
				this[kind + 'Open'] = false
				return data && typeof data === 'object' ? data : null
			} catch (e) {
				this.$refs[kind + 'Dialog']?.setError(
					writeErrorMessage(e, WRITE_FAILED[kind]()),
				)
				return undefined
			}
		},
	},
}
</script>

<style scoped>
.template-card-manage {
	display: inline-flex;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
