<!-- SPDX-License-Identifier: EUPL-1.2 -->
<template>
	<!-- The shared admin settings shell in the board look with two tabs
	     (admin-settings-tabs, hydra fleet change row 15): General holds the
	     version card and the Configuration section, Starter templates the
	     install action. Only the open tab is mounted, and the open tab is the
	     URL fragment (`#templates`). -->
	<CnAdminSettingsShell
		appId="buildiq"
		appName="Buildiq"
		:versionTitle="versionTitle"
		look="board"
		:tabs="tabs"
		tabsVariant="underline"
		tabInFragment
		lazyTabs
		@reimported="onReimported">
		<Settings v-if="storesReady" :key="settingsKey" />
		<template #tab-templates>
			<!-- Seeding the starter templates is an admin action, never a setup
			     wizard step (wizard-dataset-card-load). Same `seed-templates`
			     action the wizard ran. -->
			<CnAdminActionCard
				appId="buildiq"
				action="seed-templates"
				:title="t('buildiq', 'Install starter templates')"
				:description="
					t(
						'buildiq',
						'Fills the Marketplace with the starter templates. Run it after you enable OpenRegister, or to repair a partial install. Templates that are already there stay as they are.',
					)
				"
				:buttonLabel="t('buildiq', 'Install templates')" />
		</template>
	</CnAdminSettingsShell>
</template>

<script>
import { CnAdminActionCard, CnAdminSettingsShell } from '@conduction/nextcloud-vue'
import Settings from './Settings.vue'
import { initializeStores } from '../../store/store.js'

export default {
	name: 'AdminRoot',
	components: {
		CnAdminActionCard,
		CnAdminSettingsShell,
		Settings,
	},

	data() {
		return {
			storesReady: false,
			// Bumped after a re-import so the Settings section is re-created and
			// re-reads the refreshed store state in its `created` hook.
			settingsKey: 0,
		}
	},

	computed: {
		/**
		 * The version card's title in the board's words (BqBeheerInstellingen
		 * "Versie-informatie"). The shell's own default is translated when its
		 * props are first read, which can be before the library's catalogue is
		 * registered, so on this page it stayed English.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-30-admin-general-board-cards/tasks.md#task-2.2
		 */
		versionTitle() {
			return this.t('buildiq', 'Version information')
		},

		/**
		 * The tab strip: General (version card, Configuration) and Starter
		 * templates. General's panel is the shell's default slot. The ids are
		 * the address (`#templates`); keep them once shipped.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-1.1
		 */
		tabs() {
			return [
				{ id: 'general', label: this.t('buildiq', 'General') },
				{ id: 'templates', label: this.t('buildiq', 'Starter templates') },
			]
		},
	},

	/**
	 * Observed behaviour of `created` (retrofit annotation).
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-frontend-foundation/tasks.md#task-4
	 */
	async created() {
		await initializeStores()
		this.storesReady = true
	},

	methods: {
		/**
		 * Re-load the app stores after the shell's Re-import action so the
		 * Configuration section reflects the freshly imported settings.
		 */
		async onReimported() {
			await initializeStores()
			this.settingsKey += 1
		},
	},
}
</script>
