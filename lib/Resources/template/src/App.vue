<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
	Tier-4 manifest consumer per ADR-024.

	The exported app does NOT scaffold its own navigation, settings shells or
	page wiring. It mounts CnAppRoot from @conduction/nextcloud-vue with the
	bundled manifest (src/manifest.json, baked in by Buildiq at export time);
	CnAppRoot renders the menu from manifest.menu and the pages through the
	router main.js builds from manifest.pages.

	No Buildiq runtime dependency: the unzipped tree builds and installs
	standalone, and manifest changes ship via that file, not via OR records.
-->
<template>
	<CnAppRoot
		:app-id="manifest.id"
		:manifest="manifest"
		:page-types="pageTypes"
	/>
</template>

<script>
import { CnAppRoot } from "@conduction/nextcloud-vue";

export default {
	name: "App",
	components: {
		CnAppRoot,
	},
	props: {
		manifest: {
			type: Object,
			required: true,
		},
		pageTypes: {
			type: Object,
			default: () => ({}),
		},
	},
};
</script>
