<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2
-->

<!--
  FieldAccessSection: who may see and change one field.

  Wraps nextcloud-vue's CnPropertyAccessEditor, the same table OpenRegister's
  own property form shows, so both editors read and write one `authorization`
  block per property (`{read: [...], update: [...]}`). The block is emitted
  as-is; null means the field has none and the save removes the key.
-->
<template>
	<fieldset class="buildiq-field-access" :data-testid="`field-access-${fieldName}`">
		<legend class="buildiq-field-access__heading">
			{{ t('buildiq', 'Who may see and change this field') }}
		</legend>
		<CnPropertyAccessEditor
			:modelValue="authorization"
			:groups="groupOptions"
			:required="required"
			:schemaAuthorization="schemaAuthorization"
			:disabled="disabled"
			@update:modelValue="$emit('update:authorization', $event)" />
	</fieldset>
</template>

<script>
import { CnPropertyAccessEditor } from '@conduction/nextcloud-vue'

export default {
	name: 'FieldAccessSection',
	components: { CnPropertyAccessEditor },

	props: {
		/** The field's name, for the test hook. */
		fieldName: { type: String, default: '' },
		/** The field's `authorization` block, or null when it has none. */
		authorization: { type: Object, default: null },
		/** The group ids the designer knows (bare ids). */
		groups: { type: Array, default: () => [] },
		/** Whether the field is required; turns on the creator warning. */
		required: { type: Boolean, default: false },
		/** The schema's own staged `authorization` block. */
		schemaAuthorization: { type: Object, default: null },
		/** Show the rules without letting them be changed. */
		disabled: { type: Boolean, default: false },
	},

	emits: ['update:authorization'],

	computed: {
		/**
		 * The groups as the editor wants them, `{ id, name }`, each id once.
		 *
		 * @spec openspec/changes/field-access-in-the-field-editor/specs/field-access/spec.md#requirement-the-field-editor-authors-who-may-see-and-change-a-field
		 * @return {Array<{id: string, name: string}>} The group options.
		 */
		groupOptions() {
			return groupOptionsOf(this.groups)
		},
	},
}

/**
 * Turn group ids (or `{ id, name }` objects) into the editor's options, each id once.
 *
 * @spec openspec/changes/field-access-in-the-field-editor/specs/field-access/spec.md#requirement-the-field-editor-authors-who-may-see-and-change-a-field
 * @param {Array<string|{id: string, name?: string}>} groups The groups.
 * @return {Array<{id: string, name: string}>} The options.
 */
export function groupOptionsOf(groups) {
	const seen = new Set()
	const out = []
	for (const group of Array.isArray(groups) ? groups : []) {
		const id = typeof group === 'string' ? group : String((group && group.id) || '')
		if (id === '' || seen.has(id)) {
			continue
		}
		seen.add(id)
		const name = typeof group === 'string' ? group : String(group.name || group.displayname || id)
		out.push({ id, name })
	}
	return out
}
</script>

<style scoped>
.buildiq-field-access {
	margin-top: calc(var(--default-grid-baseline) * 3);
	border: none;
	padding: 0;
}

.buildiq-field-access__heading {
	font-weight: bold;
	margin-bottom: calc(var(--default-grid-baseline) * 2);
}
</style>
