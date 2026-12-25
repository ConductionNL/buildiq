/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Shared state of a dialog whose parent performs the write: an error line
 * the parent can set, a busy flag, and the open-state sync.
 */

export default {
	emits: ['update:open'],
	data() {
		return {
			error: '',
			busy: false,
		}
	},

	methods: {
		/**
		 * Show a failed write in the dialog and allow another try.
		 *
		 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
		 * @param {string} message What went wrong.
		 * @return {void}
		 */
		setError(message) {
			this.error = message
			this.busy = false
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
