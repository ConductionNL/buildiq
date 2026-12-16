<!-- SPDX-License-Identifier: EUPL-1.2 -->
<template>
	<CnDialog
		:name="t('buildiq', 'Export application')"
		:noClose="submitting"
		size="normal"
		@closing="onClose">
		<form class="export-dialog" @submit.prevent="submit">
			<NcSelect
				v-model="form.version"
				class="export-dialog__select"
				:inputLabel="t('buildiq', 'Version')"
				:options="versionOptions"
				:clearable="false"
				:loading="loadingVersions"
				:disabled="submitting" />
			<NcSelect
				v-model="form.target"
				class="export-dialog__select"
				:inputLabel="t('buildiq', 'Target')"
				:options="targetOptions"
				:clearable="false"
				:disabled="submitting" />
			<NcSelect
				v-model="form.license"
				class="export-dialog__select"
				:inputLabel="t('buildiq', 'License')"
				:options="licenseOptions"
				:clearable="false"
				:disabled="submitting" />
			<NcCheckboxRadioSwitch
				v-model="form.includeSeedData"
				:disabled="submitting">
				{{ t('buildiq', 'Include seed data') }}
			</NcCheckboxRadioSwitch>

			<template v-if="dataRegisterChoices.length">
				<h4 class="export-dialog__section-title">
					{{ t('buildiq', 'Data registers') }}
				</h4>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'This app is bound to shared data registers it does not own. Their schema definitions are always included as reference material. Row data is only bundled for a register when you switch it on below.',
						)
					}}
				</p>
				<NcCheckboxRadioSwitch
					v-for="choice in dataRegisterChoices"
					:key="choice.register"
					v-model="choice.includeData"
					:disabled="submitting">
					{{
						t('buildiq', 'Include row data for {label}', {
							label: choice.label || choice.register,
						})
					}}
				</NcCheckboxRadioSwitch>
			</template>

			<template v-if="flowChoices.length">
				<h4 class="export-dialog__section-title">
					{{ t('buildiq', 'Flows') }}
				</h4>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'The flows this app is made of. Included by default: an exported app without them installs and does nothing. They arrive switched off on the importing instance, so nothing runs until somebody enables it there.',
						)
					}}
				</p>
				<!-- The data-test hook lives on a plain wrapper, not on the
				     NcCheckboxRadioSwitch: that component sets
				     `inheritAttrs: false`, so an attribute passed to it does
				     not reach the DOM and a selector for it finds nothing. -->
				<div
					v-for="choice in flowChoices"
					:key="choice.flow"
					:data-test="`export-flow-${choice.flow}`">
					<NcCheckboxRadioSwitch
						v-model="choice.include"
						:disabled="submitting">
						{{ choice.label || choice.flow }}
					</NcCheckboxRadioSwitch>
				</div>
			</template>

			<section
				v-if="isServerTarget"
				class="export-dialog__server"
				data-test="export-server-section">
				<h4 class="export-dialog__section-title">
					{{ t('buildiq', 'Run on its own server') }}
				</h4>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'The app becomes a Nextcloud app of its own that runs without buildiq, on a server of the municipality or of a supplier.',
						)
					}}
				</p>
				<table class="export-dialog__requirements">
					<caption class="export-dialog__caption">
						{{
							t('buildiq', 'What the server needs')
						}}
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{{ t('buildiq', 'Part') }}
							</th>
							<th scope="col">
								{{ t('buildiq', 'Version') }}
							</th>
							<th scope="col">
								{{ t('buildiq', 'Why') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in requirementRows" :key="row.key">
							<th scope="row">
								{{ row.part }}
							</th>
							<td>{{ row.version }}</td>
							<td>{{ row.why }}</td>
						</tr>
					</tbody>
				</table>
				<h4 class="export-dialog__section-title">
					{{ t('buildiq', 'In the package') }}
				</h4>
				<NcCheckboxRadioSwitch :modelValue="true" disabled>
					{{ t('buildiq', 'App package') }}
				</NcCheckboxRadioSwitch>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							"The app's source with its pages, schemas and the records you chose.",
						)
					}}
				</p>
				<div data-test="export-server-compose">
					<NcCheckboxRadioSwitch
						v-model="form.includeServerBundle"
						:disabled="submitting">
						{{ t('buildiq', 'Docker Compose file') }}
					</NcCheckboxRadioSwitch>
				</div>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'Builds the app and starts it with Nextcloud and OpenRegister, for a trial or a small environment.',
						)
					}}
				</p>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'After the export you no longer change the standalone app from buildiq. Make new versions here and export again.',
						)
					}}
				</p>
			</section>

			<div data-test="export-mobile-project">
				<NcCheckboxRadioSwitch
					v-model="form.includeMobileProject"
					:disabled="submitting">
					{{ t('buildiq', 'Mobile app project') }}
				</NcCheckboxRadioSwitch>
				<p class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'Adds a project your organisation turns into iOS and Android apps that open this app. Buildiq does not build, sign or publish them.',
						)
					}}
				</p>
				<NcTextField
					v-if="form.includeMobileProject"
					v-model="form.mobileBundleId"
					data-test="export-mobile-bundle-id"
					:label="t('buildiq', 'Bundle id')"
					:placeholder="defaultBundleId"
					:helperText="
						t(
							'buildiq',
							'Leave empty for {bundleId}. The stores do not let you change it after the first release.',
							{ bundleId: defaultBundleId },
						)
					"
					:disabled="submitting" />
			</div>

			<template v-if="form.target && form.target.value === 'github'">
				<NcTextField
					v-model="form.githubOrg"
					:label="t('buildiq', 'GitHub organisation')"
					:disabled="submitting" />
				<NcTextField
					v-model="form.githubRepo"
					:label="t('buildiq', 'Repository name')"
					:disabled="submitting" />
				<NcSelect
					v-model="form.githubVisibility"
					:inputLabel="t('buildiq', 'Visibility')"
					:options="visibilityOptions"
					:disabled="submitting" />
				<NcSelect
					v-model="form.githubCredential"
					:inputLabel="t('buildiq', 'GitHub credential')"
					:options="githubCredentials"
					:loading="loadingCredentials"
					:disabled="submitting"
					:placeholder="t('buildiq', 'Select a credential')" />
				<p
					v-if="!loadingCredentials && !githubCredentials.length"
					class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'You have no GitHub credential yet. Add one under Personal settings → Additional settings, then reopen this dialog. Buildiq never sees the token itself: it asks the credential broker to make each GitHub call on your behalf.',
						)
					}}
				</p>
				<p v-else class="export-dialog__scope-hint">
					{{
						t(
							'buildiq',
							'The token stays in your credential vault. Buildiq sends only the request it wants made, and the broker injects the token and refuses anything outside the allowed GitHub calls.',
						)
					}}
				</p>
			</template>

			<p v-if="errorMessage" class="export-dialog__error">
				{{ errorMessage }}
			</p>
		</form>

		<template #actions>
			<NcButton :disabled="submitting" @click="onClose">
				{{ t('buildiq', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="submitting" @click="submit">
				{{
					isServerTarget
						? t('buildiq', 'Make package')
						: t('buildiq', 'Start export')
				}}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'

export default {
	name: 'ExportDialog',
	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		CnDialog,
		NcSelect,
		NcTextField,
	},

	props: {
		applicationSlug: {
			type: String,
			required: true,
		},

		availableVersions: {
			type: Array,
			default: () => [{ label: '0.1.0', value: '0.1.0' }],
		},

		// The source Application's declared `dataRegisters` bindings
		// (data-registers-runtime design.md Decision 5). One toggle is
		// rendered per binding, unchecked by default (schema-defs-only).
		dataRegisters: {
			type: Array,
			default: () => [],
		},

		// The source Application's declared `flows` bindings. Each entry is
		// `{ label, flow }` where `flow` is the OpenRegister flow's UUID —
		// the `Flow` entity has no slug, so there is nothing more readable to
		// bind by, which is why `label` carries the weight in this picker.
		//
		// There is deliberately no `agents` prop: agents carry
		// `applicationSlug` and are collected from the application itself, so
		// there is nothing for an operator to choose.
		flows: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['close', 'queued'],
	data() {
		return {
			submitting: false,
			errorMessage: '',
			// The user's `github` broker credentials, as NcSelect options.
			// Buildiq only ever learns their UUIDs — never the tokens behind them.
			githubCredentials: [],
			loadingCredentials: false,
			// The application's own versions, loaded from the versions API.
			// Until they arrive (or when the call fails) the prop is used.
			loadedVersions: [],
			loadingVersions: false,
			// What a server needs to run the app on its own, from the server.
			serverRequirements: null,
			form: {
				version: this.availableVersions[0] || {
					label: '0.1.0',
					value: '0.1.0',
				},

				target: { label: this.t('buildiq', 'ZIP download'), value: 'zip' },
				license: { label: 'EUPL-1.2', value: 'EUPL-1.2' },
				includeSeedData: false,
				includeServerBundle: true,
				includeMobileProject: false,
				mobileBundleId: '',
				githubOrg: '',
				githubRepo: '',
				githubVisibility: {
					label: this.t('buildiq', 'Private'),
					value: 'private',
				},

				githubCredential: null,
			},

			// Per-binding includeData choice, unchecked by default. Built
			// once from the dataRegisters prop — mirrors `form`'s own
			// once-at-creation pattern above.
			dataRegisterChoices: this.dataRegisters.map((binding) => ({
				register: binding.register,
				label: binding.label,
				includeData: false,
			})),

			// Per-flow include choice, checked by DEFAULT — unlike row data.
			// A flow is what makes an exported app do anything, so the useful
			// default is "ship what this app is made of"; row data is somebody
			// else's content and defaults off for that reason.
			flowChoices: this.flows.map((binding) => ({
				flow: binding.flow,
				label: binding.label,
				include: true,
			})),
		}
	},

	computed: {
		/**
		 * Observed behaviour of `versionOptions` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-exporter-ui/tasks.md#task-1
		 */
		versionOptions() {
			return this.loadedVersions.length
				? this.loadedVersions
				: this.availableVersions
		},

		/**
		 * Observed behaviour of `targetOptions` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-exporter-ui/tasks.md#task-1
		 */
		targetOptions() {
			return [
				{ label: this.t('buildiq', 'ZIP download'), value: 'zip' },
				{ label: this.t('buildiq', 'Own server'), value: 'server' },
				{ label: this.t('buildiq', 'Push to GitHub'), value: 'github' },
			]
		},

		/**
		 * Whether the export runs the app on its own server.
		 *
		 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/specs/standalone-server-bundle/spec.md#requirement-the-export-offers-its-own-server-as-a-target-req-bqsd-001
		 * @return {boolean} True for the Own server target.
		 */
		/**
		 * The bundle id the server uses when none is given: nl.<instance-host>.<slug>,
		 * in the characters a bundle id may hold (MobileProjectWriter::defaultBundleId).
		 *
		 * @return {string} The default bundle id.
		 *
		 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
		 */
		defaultBundleId() {
			const part = (raw, fallback) => {
				const reduced = String(raw || '')
					.toLowerCase()
					.replace(/[^a-z0-9]+/g, '')
				if (reduced === '') {
					return fallback
				}
				return /^[a-z]/.test(reduced) ? reduced : 'a' + reduced
			}
			return (
				'nl.'
				+ part(window.location.hostname, 'instance')
				+ '.'
				+ part(this.applicationSlug, 'app')
			)
		},

		isServerTarget() {
			return this.form.target?.value === 'server'
		},

		/**
		 * The server's needs as table rows; a version the server did not
		 * report reads as unknown.
		 *
		 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/specs/standalone-server-bundle/spec.md#requirement-the-export-offers-its-own-server-as-a-target-req-bqsd-001
		 * @return {Array<{key: string, part: string, version: string, why: string}>} Rows.
		 */
		requirementRows() {
			const needs = this.serverRequirements || {}
			const orNewer = (version) =>
				version
					? this.t('buildiq', '{version} or newer', { version })
					: this.t('buildiq', 'Unknown')
			return [
				{
					key: 'nextcloud',
					part: 'Nextcloud',
					version: orNewer(needs.nextcloud),
					why: this.t('buildiq', 'the app runs as a Nextcloud app'),
				},
				{
					key: 'openregister',
					part: 'OpenRegister',
					version: orNewer(needs.openregister),
					why: this.t('buildiq', "holds the app's schemas and records"),
				},
				{
					key: 'php',
					part: 'PHP',
					version: orNewer(needs.php),
					why: this.t('buildiq', 'Nextcloud and the app run on it'),
				},
				{
					key: 'database',
					part: this.t('buildiq', 'Database'),
					version: needs.database || this.t('buildiq', 'Unknown'),
					why: this.t('buildiq', 'Nextcloud keeps its data in it'),
				},
			]
		},

		/**
		 * Observed behaviour of `licenseOptions` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-exporter-ui/tasks.md#task-1
		 */
		licenseOptions() {
			return [
				{ label: 'EUPL-1.2', value: 'EUPL-1.2' },
				{ label: 'AGPL-3.0', value: 'AGPL-3.0' },
				{ label: 'MIT', value: 'MIT' },
			]
		},

		/**
		 * Observed behaviour of `visibilityOptions` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-exporter-ui/tasks.md#task-1
		 */
		visibilityOptions() {
			return [
				{ label: this.t('buildiq', 'Private'), value: 'private' },
				{ label: this.t('buildiq', 'Public'), value: 'public' },
			]
		},
	},

	/**
	 * Load the GitHub credentials and the application's versions.
	 *
	 * @spec openspec/specs/exporter-ui/spec.md
	 * @return {void}
	 */
	mounted() {
		this.fetchGithubCredentials()
		this.fetchVersions()
		this.fetchServerRequirements()
	},

	methods: {
		/**
		 * Load the user's `github` credentials from OpenRegister's broker.
		 *
		 * We deliberately ask for the whole personal wallet and filter client-side:
		 * the endpoint already scopes to the caller's own credentials, and the
		 * response carries no secrets — only names, providers and UUIDs.
		 *
		 * A failure here is not fatal. It leaves the list empty, which the template
		 * renders as "you have no GitHub credential yet", and submit() still refuses
		 * to queue a GitHub export without one.
		 *
		 * @spec openspec/changes/archive/2026-11-24-export-github-broker/tasks.md#task-4-credential-picker-in-the-export-dialog
		 */
		async fetchGithubCredentials() {
			this.loadingCredentials = true
			try {
				const url = generateUrl('/apps/openregister/api/credentials')
				const response = await axios.get(url)
				const results = response.data.results || []
				this.githubCredentials = results
					.filter((cred) => cred.provider === 'github')
					.map((cred) => ({ label: cred.name || cred.id, value: cred.id }))
				if (this.githubCredentials.length === 1) {
					this.form.githubCredential = this.githubCredentials[0]
				}
			} catch (error) {
				this.githubCredentials = []
			} finally {
				this.loadingCredentials = false
			}
		},

		/**
		 * Load the application's versions so the user picks a real one.
		 *
		 * Development and production often share a semver, so each option
		 * carries the version slug too. The live draft (development) is the
		 * default, as the export tutorial describes.
		 *
		 * @spec openspec/specs/exporter-ui/spec.md
		 * @return {Promise<void>}
		 */
		async fetchVersions() {
			this.loadingVersions = true
			try {
				const url = generateUrl(
					`/apps/buildiq/api/applications/${encodeURIComponent(this.applicationSlug)}/versions`,
				)
				const response = await axios.get(url)
				const rows = Array.isArray(response?.data) ? response.data : []
				this.loadedVersions = rows
					.filter((row) => row && row.slug && row.semver)
					.map((row) => ({
						label: this.t('buildiq', '{name} ({semver})', {
							name: row.name || row.slug,
							semver: row.semver,
						}),
						value: row.semver,
						slug: row.slug,
					}))
				if (this.loadedVersions.length) {
					this.form.version =
						this.loadedVersions.find(
							(option) => option.slug === 'development',
						) || this.loadedVersions[0]
				}
			} catch {
				this.loadedVersions = []
			} finally {
				this.loadingVersions = false
			}
		},

		/**
		 * Load what a server needs to run the app on its own. A failure
		 * leaves the versions unknown; the export itself still works.
		 *
		 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/specs/standalone-server-bundle/spec.md#requirement-the-export-offers-its-own-server-as-a-target-req-bqsd-001
		 * @return {Promise<void>}
		 */
		async fetchServerRequirements() {
			try {
				const url = generateUrl(
					'/apps/buildiq/api/exports/server-requirements',
				)
				const response = await axios.get(url)
				this.serverRequirements = response?.data || null
			} catch {
				this.serverRequirements = null
			}
		},

		/**
		 * Start the queued export right away instead of waiting for cron.
		 *
		 * Not awaited: the export runs in that request, and the exports list
		 * follows its status. If it fails to start, cron still picks the job up.
		 *
		 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-export-is-asynchronous-via-nextcloud-s-ijob
		 * @param {string} uuid The queued job's UUID.
		 * @return {void}
		 */
		startNow(uuid) {
			if (!uuid) {
				return
			}
			const url = generateUrl(
				`/apps/buildiq/api/exports/${encodeURIComponent(uuid)}/run`,
			)
			Promise.resolve(axios.post(url)).catch(() => {})
		},

		/**
		 * Observed behaviour of `onClose` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-exporter-ui/tasks.md#task-1
		 */
		onClose() {
			if (this.submitting) {
				return
			}
			this.$emit('close')
		},

		/**
		 * Observed behaviour of `submit` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-exporter-ui/tasks.md#task-1
		 */
		async submit() {
			this.submitting = true
			this.errorMessage = ''
			try {
				const payload = this.exportPayload()
				if (!this.addGithubTarget(payload)) {
					return
				}
				await this.queueExport(payload)
			} catch (err) {
				this.errorMessage = this.exportFailureMessage(err)
			} finally {
				this.submitting = false
			}
		},

		/**
		 * The export request for every target: the version, target, license and
		 * data choices, plus the server bundle flag for the own-server target.
		 *
		 * @return {object} The payload.
		 *
		 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
		 */
		exportPayload() {
			const payload = {
				applicationVersion: this.form.version.value,
				// Which version row: the semver alone is shared by draft and production.
				...(this.form.version.slug
					? { applicationVersionSlug: this.form.version.slug }
					: {}),

				target: this.form.target.value,
				license: this.form.license.value,
				includeSeedData: this.form.includeSeedData,
				dataRegisters: this.dataRegisterPayload(),
				flows: this.flowPayload(),
			}
			if (this.isServerTarget) {
				payload.includeServerBundle = this.form.includeServerBundle
			}
			if (this.form.includeMobileProject) {
				payload.includeMobileProject = true
				payload.mobileBundleId = this.form.mobileBundleId.trim()
			}
			return payload
		},

		/**
		 * Mirrors the source Application's dataRegisters bindings 1:1, each
		 * carrying the resolved includeData flag (data-registers-runtime
		 * design.md Decision 5).
		 *
		 * @return {Array<{register: string, includeData: boolean}>}
		 */
		dataRegisterPayload() {
			return this.dataRegisterChoices.map((choice) => ({
				register: choice.register,
				includeData: choice.includeData,
			}))
		},

		/**
		 * Only the chosen flows, and only their UUIDs — `label` is a picker
		 * convenience, and the exporter writes the flow's own name into the
		 * bundle rather than trusting this one.
		 *
		 * @return {Array<{flow: string}>}
		 */
		flowPayload() {
			return this.flowChoices
				.filter((choice) => choice.include)
				.map((choice) => ({ flow: choice.flow }))
		},

		/**
		 * Refuse to queue a GitHub export that has no credential to push with.
		 *
		 * @return {void}
		 */
		refuseWithoutCredential() {
			this.errorMessage = this.t(
				'buildiq',
				'Pick a GitHub credential to push with.',
			)
			this.submitting = false
		},

		/**
		 * Add the GitHub repository and credential to a GitHub export's
		 * payload; refuse a GitHub export that has no credential.
		 *
		 * @param {object} payload The export request.
		 * @return {boolean} false when the export is refused.
		 */
		addGithubTarget(payload) {
			if (this.form.target.value !== 'github') {
				return true
			}
			if (!this.form.githubCredential) {
				this.refuseWithoutCredential()
				return false
			}
			payload.githubOrg = this.form.githubOrg
			payload.githubRepo = this.form.githubRepo
			payload.githubVisibility = this.form.githubVisibility.value
			// A broker credential UUID, not a token. The secret never leaves the vault.
			payload.githubCredentialId = this.form.githubCredential.value
			return true
		},

		/**
		 * POST the export, start it right away and close.
		 *
		 * @param {object} payload The export request.
		 * @return {Promise<void>}
		 */
		async queueExport(payload) {
			const url = generateUrl(
				`/apps/buildiq/api/applications/${encodeURIComponent(this.applicationSlug)}/exports`,
			)
			const response = await axios.post(url, payload)
			this.startNow(response.data.uuid)
			this.$emit('queued', response.data.uuid)
			this.$emit('close')
		},

		/**
		 * What to say when queueing the export failed.
		 *
		 * @param {Error|object} err The failure.
		 * @return {string}
		 */
		exportFailureMessage(err) {
			return (
				err?.response?.data?.error
				|| this.t(
					'buildiq',
					'GitHub authentication failed. Please check the token scope and try again.',
				)
			)
		},
	},
}
</script>

<style scoped>
.export-dialog {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline, 8px);
	padding: var(--default-grid-baseline, 8px) 0;
}

.export-dialog__select {
	width: 100%;
	min-width: 0;
}

/* Keep a selected value on one line. Without this a narrow select breaks
   "ZIP download" in the middle of a word. */
.export-dialog__select :deep(.vs__selected) {
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	overflow-wrap: normal;
	word-break: normal;
}

.export-dialog__scope-hint {
	color: var(--color-text-maxcontrast);
	font-size: 0.85rem;
	margin: 0;
}

.export-dialog__section-title {
	margin: 8px 0 0;
	font-size: 0.95rem;
	font-weight: 600;
}

.export-dialog__requirements {
	width: 100%;
	border-collapse: collapse;
	font-size: 0.9rem;
}

.export-dialog__requirements th,
.export-dialog__requirements td {
	text-align: start;
	padding: 4px 8px 4px 0;
	border-bottom: 1px solid var(--color-border);
}

.export-dialog__requirements thead th {
	color: var(--color-text-maxcontrast);
	font-weight: 600;
}

.export-dialog__caption {
	text-align: start;
	font-weight: 600;
	padding-bottom: 4px;
}

.export-dialog__error {
	color: var(--color-error-text, var(--color-error));
	margin: 0;
}
</style>
