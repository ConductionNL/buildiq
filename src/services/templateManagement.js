/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Managing organisation templates from the gallery (REQ-SAT-005): who may
 * edit or delete a template card, and which metadata an edit may change.
 * A template's manifest and companions are never edited here: they change
 * only by capturing the app again (REQ-SAT-004).
 */

/**
 * The metadata fields an edit may change, in form order.
 *
 * @type {ReadonlyArray<string>}
 */
export const EDITABLE_TEMPLATE_FIELDS = Object.freeze([
	'title',
	'description',
	'useCase',
	'category',
	'sourceUrl',
])

/**
 * The record id of a template, as OpenRegister answers it.
 *
 * @param {object} template The application-template record.
 * @return {string} The id, or '' when the record carries none.
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 */
export function templateRecordId(template) {
	const id = template?.['@self']?.id ?? template?.id ?? template?.uuid
	return typeof id === 'string' || typeof id === 'number' ? String(id) : ''
}

/**
 * The owner of a template record.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 * @param {object} template The application-template record.
 * @return {string} The owner's user id, or ''.
 */
function ownerOf(template) {
	const owner = template?.['@self']?.owner ?? template?.owner
	return typeof owner === 'string' ? owner : ''
}

/**
 * Whether the caller gets Edit and Delete on a template card: only an
 * organisation template (`isSeeded: false`), and only for its owner or a
 * Nextcloud admin. OpenRegister still decides on the write itself.
 *
 * @param {object} template The application-template record.
 * @param {{uid: string, isAdmin: boolean}} caller The current user.
 * @return {boolean}
 * @spec openspec/specs/save-as-template/spec.md#scenario-management-actions-are-rights-gated
 * @spec openspec/specs/save-as-template/spec.md#scenario-seeded-cards-remain-read-only
 */
export function canManageTemplate(template, caller) {
	if (!template || template.isSeeded !== false) {
		return false
	}
	if (caller?.isAdmin === true) {
		return true
	}
	const owner = ownerOf(template)
	return owner !== '' && owner === caller?.uid
}

/**
 * The editable metadata of a template, as form values.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 * @param {object} template The application-template record.
 * @return {Record<string, string>}
 */
export function templateMetadata(template) {
	const form = {}
	for (const field of EDITABLE_TEMPLATE_FIELDS) {
		const value = template?.[field]
		form[field] = typeof value === 'string' ? value : ''
	}
	return form
}

/**
 * The PATCH body for an edit: the editable fields only, trimmed. Any other
 * key in the form (a manifest, companions) is dropped.
 *
 * @param {Record<string, unknown>} form The dialog's values.
 * @return {Record<string, string>}
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 */
export function templateMetadataPatch(form) {
	const patch = {}
	for (const field of EDITABLE_TEMPLATE_FIELDS) {
		const value = form?.[field]
		patch[field] = typeof value === 'string' ? value.trim() : ''
	}
	return patch
}

/**
 * The fields the ApplicationTemplate schema requires, so an edit may not
 * clear them.
 *
 * @type {ReadonlyArray<string>}
 */
export const REQUIRED_TEMPLATE_FIELDS = Object.freeze([
	'title',
	'description',
	'useCase',
	'category',
])

/**
 * Whether an edit can be saved: every required field filled in.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 * @param {Record<string, unknown>} form The dialog's values.
 * @return {boolean}
 */
export function isSavableMetadata(form) {
	const patch = templateMetadataPatch(form)
	return REQUIRED_TEMPLATE_FIELDS.every((field) => patch[field] !== '')
}

/**
 * The categories an organisation template can be filed under, as edit
 * dialog options.
 *
 * @spec openspec/specs/save-as-template/spec.md#requirement-req-sat-005-org-local-templates-are-manageable-in-the-gallery-seeded-read-only-contract-preserved
 * @return {Array<{id: string, label: string}>}
 */
export function templateCategoryOptions() {
	return [
		{ id: 'government-services', label: t('buildiq', 'Government services') },
		{ id: 'internal-operations', label: t('buildiq', 'Internal operations') },
		{ id: 'citizen-engagement', label: t('buildiq', 'Citizen engagement') },
		{ id: 'field-work', label: t('buildiq', 'Field work') },
	]
}
