// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
//
// What the manifest cannot say about the Templates store page by itself:
// only an administrator is pointed to the setup step that connects a shared
// template catalogue (REQ-BQRS-005, ConductionNL/buildiq#2876).

const SETUP_NOTE = Object.freeze({
	text: 'Connect a shared template catalogue in the Buildiq setup.',
	linkLabel: 'Open the setup',
	linkRoute: '/templates?setup=store',
})

/**
 * The manifest with the catalogue setup note on the Templates page's
 * `catalogue` section, for an administrator only. The setup itself stays
 * admin-only on the server. The manifest passed in is not changed.
 *
 * @param {object} manifest The effective manifest.
 * @param {boolean} isAdmin Whether the reader is a Nextcloud admin.
 * @return {object} The manifest to render.
 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-admins-without-a-catalogue-are-pointed-to-the-setup-req-bqrs-005
 */
export function withCatalogueSetupNote(manifest, isAdmin) {
	if (isAdmin !== true || !Array.isArray(manifest?.pages)) {
		return manifest
	}
	return { ...manifest, pages: manifest.pages.map(withSetupNoteOnTemplates) }
}

/**
 * The Templates page with the setup note on its catalogue section; any other
 * page unchanged.
 *
 * @param {object} page A manifest page.
 * @return {object} The page to render.
 */
function withSetupNoteOnTemplates(page) {
	if (page?.id !== 'Templates' || !Array.isArray(page.config?.sections)) {
		return page
	}
	const sections = page.config.sections.map((section) =>
		section?.id === 'catalogue'
			? { ...section, setupNote: { ...SETUP_NOTE } }
			: section,
	)
	return { ...page, config: { ...page.config, sections } }
}
