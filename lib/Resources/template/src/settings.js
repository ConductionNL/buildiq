// SPDX-License-Identifier: EUPL-1.2
import {
	loadTranslations,
	translatePlural as n,
	translate as t,
} from "@nextcloud/l10n";
import { createApp } from "vue";
import pinia from "./pinia.js";
import AdminRoot from "./views/settings/AdminRoot.vue";

// Library CSS — must be explicit import (webpack tree-shakes side-effect imports from aliased packages).
import "@conduction/nextcloud-vue/css/index.css";

/**
 * Mount the admin settings page.
 *
 * @return {void}
 */
function mountSettings() {
	const app = createApp(AdminRoot);
	app.mixin({ methods: { t, n } });
	app.use(pinia);
	app.mount("#app-template-settings");
}

loadTranslations("app-template")
	.catch((error) => {
		console.warn("[app-template] translations could not be loaded", error);
	})
	.finally(mountSettings);
