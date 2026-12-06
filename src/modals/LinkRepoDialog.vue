<!--
  - SPDX-License-Identifier: EUPL-1.2
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  -
  - LinkRepoDialog — owner affordance to link (or re-link) an Application to a
  - GitHub repository that ALREADY exists. Collects owner + name and POSTs to
  - the GitHub sync link endpoint, which records the linkage and resolves the
  - default branch; it creates nothing. Creating a repository is the publish
  - dialog's job, because the push endpoint is the seam that creates, tags and
  - links in one call. Kept in its own file per ADR-004
  - gate-modal-isolation. Opened from GitHubSyncModal.
  -->
<template>
	<CnDialog
		v-if="open"
		:name="t('buildiq', 'Link a GitHub repository')"
		size="small"
		@closing="onClose">
		<div class="link-repo">
			<p class="link-repo__summary">
				{{
					t(
						'buildiq',
						'Point this app at a repository that already exists, so you can publish and pull versions. To make a new one, publish instead: it creates the repository for you.',
					)
				}}
			</p>
			<NcTextField
				:modelValue="owner"
				:label="t('buildiq', 'Repository owner (user or org)')"
				:placeholder="t('buildiq', 'conduction')"
				@update:modelValue="owner = $event" />
			<NcTextField
				:modelValue="name"
				:label="t('buildiq', 'Repository name')"
				:placeholder="t('buildiq', 'my-app')"
				@update:modelValue="name = $event" />
			<p v-if="error" class="link-repo__error" role="alert">
				{{ error }}
			</p>
		</div>

		<template #actions>
			<NcButton @click="onClose">
				{{ t('buildiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="!canSubmit || submitting"
				@click="submit">
				{{
					submitting
						? t('buildiq', 'Linking…')
						: t('buildiq', 'Link repository')
				}}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcTextField } from '@nextcloud/vue'

/**
 * What to say when linking failed: the server's detail or error, the request's
 * message, or a generic line.
 *
 * @param {Error|object|null} e The failure.
 * @return {string} The message.
 */
function linkFailureMessage(e) {
	const data = e?.response?.data
	return (
		data?.detail
		|| data?.error
		|| e?.message
		|| t('buildiq', 'Could not link the repository.')
	)
}

export default {
	name: 'LinkRepoDialog',
	components: { NcButton, CnDialog, NcTextField },
	props: {
		/** Whether the modal is shown. */
		open: { type: Boolean, default: false },
		/** The Application slug whose repo is being linked. */
		slug: { type: String, default: '' },
	},

	emits: ['close', 'linked'],
	data() {
		return {
			owner: '',
			name: '',
			submitting: false,
			error: '',
		}
	},

	computed: {
		/**
		 * Whether the owner + name pass the safe GitHub identity pattern.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/github-app-sync/specs/application-detail-ui/spec.md
		 */
		canSubmit() {
			const ok = /^[A-Za-z0-9][A-Za-z0-9-]*$/
			return ok.test(this.owner.trim()) && ok.test(this.name.trim())
		},
	},

	watch: {
		open(value) {
			if (value) {
				this.owner = ''
				this.name = ''
				this.error = ''
				this.submitting = false
			}
		},
	},

	methods: {
		/**
		 * Close the dialog unless a request is in flight.
		 *
		 * @return {void}
		 */
		onClose() {
			if (this.submitting) {
				return
			}
			this.$emit('close')
		},

		/**
		 * POST the linkage to the GitHub sync link endpoint and emit `linked`.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/github-app-sync/specs/application-detail-ui/spec.md
		 */
		async submit() {
			if (!this.canSubmit || this.submitting) {
				return
			}
			this.submitting = true
			this.error = ''
			try {
				await this.postLink()
			} catch (e) {
				this.error = linkFailureMessage(e)
				this.submitting = false
			}
		},

		/**
		 * POST the trimmed owner and name, then report the link and close.
		 *
		 * @return {Promise<void>}
		 */
		async postLink() {
			const url = generateUrl(
				'/apps/buildiq/api/applications/{slug}/github/link',
				{ slug: this.slug },
			)
			const body = { owner: this.owner.trim(), name: this.name.trim() }
			const { data } = await axios.post(url, body)
			this.$emit('linked', data)
			this.$emit('close')
		},
	},
}
</script>

<style scoped>
.link-repo {
	padding: 24px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	min-width: 320px;
}

.link-repo__summary {
	color: var(--color-text-maxcontrast);
	margin: 0 0 8px 0;
}

.link-repo__error {
	color: var(--color-error);
	margin: 4px 0 0 0;
}

.link-repo__actions {
	display: flex;
	gap: 8px;
	justify-content: flex-end;
	margin-top: 12px;
}
</style>
