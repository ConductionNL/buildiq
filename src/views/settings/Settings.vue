<!-- SPDX-License-Identifier: EUPL-1.2 -->
<template>
	<!-- The General tab's cards as the board BqBeheerInstellingen draws them
	     (admin-general-board-cards, decision 29 Nov 2026 option a): Register,
	     Template registry and Features each save on their own; Health and
	     Language model only read. -->
	<div class="bq-admin-general">
		<CnSettingsSection
			:name="t('buildiq', 'Register')"
			:description="t('buildiq', 'The OpenRegister register where buildiq keeps apps, versions and exports.')">
			<form @submit.prevent="saveRegister">
				<div class="form-group">
					<label for="register">{{ t('buildiq', 'Register') }}</label>
					<input
						id="register"
						v-model="form.register"
						type="text"
						:placeholder="t('buildiq', 'OpenRegister register ID')" />
				</div>
				<div class="bq-admin-general__actions">
					<span v-if="savedSection === 'register'" class="success-message" role="status">
						{{ t('buildiq', 'Settings saved successfully') }}
					</span>
					<NcButton variant="primary" type="submit" :disabled="saving !== ''">
						{{ saving === 'register' ? t('buildiq', 'Saving…') : t('buildiq', 'Save') }}
					</NcButton>
				</div>
			</form>
		</CnSettingsSection>

		<!-- `section-store` is the anchor lib/Settings/connections.json links the
			Template store row to (adopt-connection-registry). Keep the id stable. -->
		<CnSettingsSection
			id="section-store"
			:name="t('buildiq', 'Template registry')"
				:description="t('buildiq', 'Connect a remote registry to browse and install shared templates from a marketplace.')">
				<form @submit.prevent="saveRegistry">
					<div class="form-group">
						<label for="registry_url">{{ t('buildiq', 'Registry URL') }}</label>
						<input
							id="registry_url"
							v-model="form.registry_url"
							type="text"
							:placeholder="t('buildiq', 'https://store.example.com')" />
					</div>

					<div class="form-group">
						<label for="registry_register">{{ t('buildiq', 'Registry register') }}</label>
						<input
							id="registry_register"
							v-model="form.registry_register"
							type="text"
							:placeholder="t('buildiq', 'buildiq')" />
					</div>

					<div class="form-group">
						<label for="registry_token">{{ t('buildiq', 'Registry token') }}</label>
						<input
							id="registry_token"
							v-model="form.registry_token"
							type="password"
							autocomplete="new-password"
							:placeholder="tokenPlaceholder" />
						<span v-if="tokenIsSet" class="settings-help">
							{{ t('buildiq', 'A token is set. Leave blank to keep the current token.') }}
						</span>
					</div>
					<div class="bq-admin-general__actions">
						<span v-if="savedSection === 'registry'" class="success-message" role="status">
							{{ t('buildiq', 'Settings saved successfully') }}
						</span>
						<NcButton variant="primary" type="submit" :disabled="saving !== ''">
							{{ saving === 'registry' ? t('buildiq', 'Saving…') : t('buildiq', 'Save') }}
						</NcButton>
					</div>
				</form>
		</CnSettingsSection>

		<CnSettingsSection
			id="section-features"
			:name="t('buildiq', 'Features')"
			:description="t('buildiq', 'What app owners may do in buildiq. Every switch is off by default.')">
			<form @submit.prevent="saveFeatures">
				<div class="form-group">
					<NcCheckboxRadioSwitch v-model="form.allow_offline_apps" type="switch">
						{{ t('buildiq', 'Let apps work offline') }}
					</NcCheckboxRadioSwitch>
					<p class="settings-help">
						{{ t('buildiq', 'When this is on, an app whose maker chose records or forms to take along keeps them on the device and syncs forms filled in offline. Off by default.') }}
					</p>
				</div>
				<div class="form-group">
					<NcCheckboxRadioSwitch v-model="form.allow_script_steps" type="switch">
						{{ t('buildiq', 'Allow script steps in automations') }}
					</NcCheckboxRadioSwitch>
					<p class="settings-help">
						{{ t('buildiq', 'App owners may then add a script step to an automation. The script runs only in the OpenRegister code runner. Turning this off disables every automation that holds a script step. Off by default.') }}
					</p>
				</div>
				<!-- "Allow code on pages" (pages-custom-code, REQ-BQCC-005): off by
					default. The server reads it on every manifest save. -->
				<div id="section-page-code" class="form-group">
					<NcCheckboxRadioSwitch v-model="allowPageCode" type="switch">
						{{ t('buildiq', 'Allow code on pages') }}
					</NcCheckboxRadioSwitch>
					<p class="settings-help">
						{{ t('buildiq', 'Lets app owners write their own HTML, CSS and JavaScript on a page, and computed columns and fields. The code runs in a sandbox with no network access. When off, code shows a placeholder and computed values stay empty.') }}
					</p>
				</div>
				<div class="bq-admin-general__actions">
					<span v-if="savedSection === 'features'" class="success-message" role="status">
						{{ t('buildiq', 'Settings saved successfully') }}
					</span>
					<NcButton variant="primary" type="submit" :disabled="saving !== ''">
						{{ saving === 'features' ? t('buildiq', 'Saving…') : t('buildiq', 'Save') }}
					</NcButton>
				</div>
			</form>
		</CnSettingsSection>

		<CnSettingsSection
			:name="t('buildiq', 'Health')"
			:description="t('buildiq', 'What buildiq needs.')">
			<ul class="bq-admin-general__health">
				<li v-for="item in healthItems" :key="item.id" class="bq-admin-general__health-item">
					<span class="bq-admin-general__health-text">
						<strong>{{ item.title }}</strong>
						<span class="settings-help">{{ item.meta }}</span>
					</span>
					<span
						class="bq-admin-general__badge"
						:class="{ 'bq-admin-general__badge--missing': !item.ok }">
						{{ item.ok ? t('buildiq', 'OK') : item.problem }}
					</span>
				</li>
			</ul>
		</CnSettingsSection>

		<CnSettingsSection
			:name="t('buildiq', 'Language model')"
			:description="t('buildiq', 'The model behind every AI feature of buildiq.')">
			<p class="bq-admin-general__para">
				{{ t('buildiq', 'Every AI feature of buildiq (copilot, generate with AI, agents) uses the model Nextcloud Task Processing provides. Self-hosted or cloud is the administrator\'s choice in Nextcloud; buildiq keeps no key.') }}
			</p>
			<p class="settings-help" role="status">
				{{ languageModelStatus }}
			</p>
		</CnSettingsSection>
	</div>
</template>

<script>
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import { NcButton, NcCheckboxRadioSwitch } from '@nextcloud/vue'
import { fetchCopilotHealth } from '../../services/copilot.js'
import { useSettingsStore } from '../../store/modules/settings.js'

/** Background jobs that last ran longer ago than this read as late (seconds). */
const CRON_LATE_AFTER = 3600

export default {
	name: 'Settings',
	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		CnSettingsSection,
	},

	data() {
		return {
			form: {
				register: '',
				registry_url: '',
				registry_register: 'buildiq',
				registry_token: '',
				allow_offline_apps: false,
				allow_script_steps: false,
			},

			tokenIsSet: false,
			allowPageCode: false,
			openRegister: false,
			lastCron: 0,
			// null while the copilot health probe runs.
			aiHealth: null,
			// The card that is saving, or ''. One save at a time.
			saving: '',
			// The card whose last save succeeded, or ''.
			savedSection: '',
		}
	},

	computed: {
		/**
		 * Placeholder for the registry token field. Hides whether a token is
		 * already configured (the token value is never returned by the backend).
		 *
		 * @return {string} The translated placeholder.
		 * @spec openspec/specs/openbuild-remote-template-store/spec.md
		 */
		tokenPlaceholder() {
			return this.tokenIsSet
				? t('buildiq', 'Leave blank to keep the current token')
				: t('buildiq', 'Bearer token (optional)')
		},

		/**
		 * The Health card's rows: OpenRegister and Nextcloud's background jobs.
		 *
		 * @return {Array<{id: string, title: string, meta: string, ok: boolean, problem: string}>}
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.3
		 */
		healthItems() {
			return [
				{
					id: 'openregister',
					title: 'OpenRegister',
					meta: this.openRegister
						? t('buildiq', 'installed and reachable')
						: t('buildiq', 'not installed or not enabled'),

					ok: this.openRegister,
					problem: t('buildiq', 'Missing'),
				},
				{
					id: 'cron',
					title: t('buildiq', 'Background jobs'),
					meta: this.cronMeta(),
					ok: this.cronAge() !== null && this.cronAge() <= CRON_LATE_AFTER,
					problem: this.lastCron > 0 ? t('buildiq', 'Late') : t('buildiq', 'Missing'),
				},
			]
		},

		/**
		 * The Language model card's status line from the copilot health probe.
		 *
		 * @return {string}
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.4
		 */
		languageModelStatus() {
			if (this.aiHealth === null) {
				return t('buildiq', 'Checking Task Processing…')
			}
			if (this.aiHealth.available === true) {
				return t('buildiq', 'A text model answers through Task Processing.')
			}
			if (this.aiHealth.reason === 'no_provider') {
				return t('buildiq', 'No text model is set up in Nextcloud Task Processing. The AI features stay off until an administrator adds one.')
			}
			return t('buildiq', 'This Nextcloud has no Task Processing. The AI features stay off.')
		},
	},

	/**
	 * Read the stored settings into the cards and probe the language model.
	 *
	 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.1
	 */
	created() {
		const settingsStore = useSettingsStore()
		const settings = settingsStore.settings || {}
		this.form.register = settings.register || ''
		this.form.registry_url = settings.registry_url || ''
		this.form.registry_register = settings.registry_register || 'buildiq'
		this.tokenIsSet = !!settings.registry_token_set
		this.allowPageCode = settings.allow_page_code === true
		this.form.allow_offline_apps = settings.allow_offline_apps === true
		this.form.allow_script_steps = settings.allow_script_steps === true
		this.openRegister = settings.openregisters === true
		this.lastCron = Number.isInteger(settings.last_cron) ? settings.last_cron : 0
		this.probeLanguageModel()
	},

	methods: {
		/**
		 * Ask the copilot health endpoint whether a text model answers. Never rejects.
		 *
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.4
		 */
		async probeLanguageModel() {
			this.aiHealth = await fetchCopilotHealth()
		},

		/**
		 * Seconds since the background jobs last ran, or null when they never did.
		 *
		 * @return {number|null}
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.3
		 */
		cronAge() {
			if (this.lastCron <= 0) {
				return null
			}
			return Math.max(0, Math.floor(Date.now() / 1000) - this.lastCron)
		},

		/**
		 * The background-jobs row's line: when they last ran.
		 *
		 * @return {string}
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.3
		 */
		cronMeta() {
			const age = this.cronAge()
			if (age === null) {
				return t('buildiq', 'never ran')
			}
			const minutes = Math.floor(age / 60)
			if (minutes < 1) {
				return t('buildiq', 'last run less than a minute ago')
			}
			if (minutes < 120) {
				return n('buildiq', 'last run %n minute ago', 'last run %n minutes ago', minutes)
			}
			return n('buildiq', 'last run %n hour ago', 'last run %n hours ago', Math.floor(minutes / 60))
		},

		/**
		 * Save the Register card: only the register.
		 *
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.1
		 */
		async saveRegister() {
			await this.persist('register', { register: this.form.register })
		},

		/**
		 * Save the Template registry card. A blank token is left out, which the
		 * server reads as "keep the stored token".
		 *
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.1
		 */
		async saveRegistry() {
			const payload = {
				registry_url: this.form.registry_url,
				registry_register: this.form.registry_register,
			}
			if (this.form.registry_token.trim().length > 0) {
				payload.registry_token = this.form.registry_token
			}
			const result = await this.persist('registry', payload)
			if (result) {
				this.tokenIsSet = !!result.registry_token_set
					|| (this.tokenIsSet && this.form.registry_token.trim().length === 0)
				this.form.registry_token = ''
			}
		},

		/**
		 * Save the Features card: the three switches.
		 *
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.1
		 */
		async saveFeatures() {
			const result = await this.persist('features', {
				allow_offline_apps: this.form.allow_offline_apps === true,
				allow_script_steps: this.form.allow_script_steps === true,
				allow_page_code: this.allowPageCode === true,
			})
			if (result) {
				this.allowPageCode = result.allow_page_code === true
			}
		},

		/**
		 * Send one card's keys; the server writes only the keys it is sent.
		 *
		 * @param {string} section The card that saves: register, registry or features.
		 * @param {object} payload The card's keys.
		 * @return {Promise<object|null>} What the server stored, or null when the save failed.
		 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.1
		 */
		async persist(section, payload) {
			this.saving = section
			this.savedSection = ''
			const result = await useSettingsStore().saveSettings(payload)
			if (result) {
				this.savedSection = section
			}
			this.saving = ''
			return result
		},
	},
}
</script>

<style scoped>
.bq-admin-general {
	display: contents;
}

.form-group {
	margin-bottom: 12px;
}

.form-group label {
	display: block;
	margin-bottom: 4px;
	font-weight: 600;
}

.bq-admin-general__actions {
	display: flex;
	align-items: center;
	justify-content: flex-end;
	gap: 12px;
}

.success-message {
	color: var(--color-success-text, var(--color-success));
}

.settings-help {
	color: var(--color-text-maxcontrast);
	margin: 0 0 12px 0;
	font-size: 0.9rem;
}

.bq-admin-general__health {
	list-style: none;
	margin: 0;
	padding: 0;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.bq-admin-general__health-item {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 10px 14px;
}

.bq-admin-general__health-item + .bq-admin-general__health-item {
	border-top: 1px solid var(--color-border);
}

.bq-admin-general__health-text {
	flex: 1 1 auto;
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.bq-admin-general__health-text .settings-help {
	margin: 0;
}

.bq-admin-general__badge {
	flex: none;
	padding: 2px 8px;
	border-radius: 10px;
	background: var(--color-background-dark);
	font-weight: 600;
	font-size: 0.85rem;
}

.bq-admin-general__badge--missing {
	background: var(--color-warning);
	color: var(--color-warning-text, var(--color-main-text));
}

.bq-admin-general__para {
	margin: 0 0 8px 0;
}
</style>
