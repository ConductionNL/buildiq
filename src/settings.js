import {
	loadTranslations,
	translatePlural as n,
	translate as t,
} from '@nextcloud/l10n'
// SPDX-License-Identifier: EUPL-1.2
import { createApp } from 'vue'
import AdminRoot from './views/settings/AdminRoot.vue'
import pinia from './pinia.js'
import { registerDirectives } from './registerDirectives.js'

/**
 * Mount the admin settings app. Vue 3 has no global Vue constructor, so
 * t/n, pinia and the global directives are installed on this entry's own
 * app instance.
 */
function mountSettings() {
	const app = createApp(AdminRoot)
	app.mixin({ methods: { t, n } })
	app.use(pinia)
	registerDirectives(app)
	app.mount('#buildiq-settings')
}

// @nextcloud/l10n 4 removed the callback of loadTranslations(): it returns a
// promise. Mount whether the catalogue loads or not, as the callback did.
loadTranslations('buildiq').then(mountSettings, mountSettings)
