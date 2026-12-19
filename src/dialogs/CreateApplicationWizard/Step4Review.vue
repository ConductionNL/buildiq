<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->

<!--
  Step 4 — Review
  Read-only summary of all wizard settings before submission.
  Displays the app name + slug + description, the version chain in arrow form,
  and a callout identifying the production version (terminal row).
  spec: buildiq-app-creation-wizard REQ-OBWIZ-002
-->
<template>
	<div class="wizard-step4">
		<h3 class="wizard-step4__heading">
			{{ t('buildiq', 'Review and create') }}
		</h3>
		<p class="wizard-step4__description">
			{{
				t(
					'buildiq',
					'Review the settings below. Clicking Create will provision your app, all version registers, and seed them with the default schema.',
				)
			}}
		</p>

		<dl class="wizard-step4__summary">
			<div class="wizard-step4__row">
				<dt>{{ t('buildiq', 'Name') }}</dt>
				<dd>{{ payload.name || '—' }}</dd>
			</div>
			<div class="wizard-step4__row">
				<dt>{{ t('buildiq', 'Slug') }}</dt>
				<dd>
					<code>{{ payload.slug || '—' }}</code>
				</dd>
			</div>
			<div v-if="payload.description" class="wizard-step4__row">
				<dt>{{ t('buildiq', 'Description') }}</dt>
				<dd>{{ payload.description }}</dd>
			</div>
		</dl>

		<div class="wizard-step4__chain-section">
			<h4 class="wizard-step4__subheading">
				{{ t('buildiq', 'Version chain') }}
			</h4>
			<p class="wizard-step4__chain">
				{{ chainDisplay }}
			</p>
			<p class="wizard-step4__production-callout">
				{{ t('buildiq', 'Production version:') }}
				<code>{{ productionSlug }}</code>
			</p>
		</div>

		<!-- The pages "Start from a database" makes (REQ-BQDB-003). -->
		<div
			v-if="databasePages.length > 0"
			class="wizard-step4__chain-section"
			data-testid="wizard-review-database">
			<h4 class="wizard-step4__subheading">
				{{
					t('buildiq', 'Pages from {database}', {
						database: payload.fromDatabase.register,
					})
				}}
			</h4>
			<ul class="wizard-step4__pages">
				<li v-for="page in databasePages" :key="page.slug">
					{{
						t(
							'buildiq',
							'{table}: a list page and a detail page, with a menu entry',
							{ table: page.title },
						)
					}}
				</li>
			</ul>
		</div>

		<!-- REQ-BQCV-030: demo records only when the maker asks for them. -->
		<div
			class="wizard-step4__chain-section"
			data-testid="wizard-review-demo-records">
			<NcCheckboxRadioSwitch
				type="switch"
				:modelValue="Boolean(payload.demoRecords)"
				@update:modelValue="
					$emit('update:payload', { demoRecords: $event })
				">
				{{ t('buildiq', 'Fill with demo records') }}
			</NcCheckboxRadioSwitch>
			<p class="wizard-step4__description">
				{{
					t(
						'buildiq',
						'Adds a few records to each schema so you can try the app. Remove them later with one action on the app page.',
					)
				}}
			</p>
		</div>

		<!-- Icon previews when a glyph was chosen -->
		<div v-if="lightIconSvg || darkIconSvg" class="wizard-step4__icons">
			<h4 class="wizard-step4__subheading">
				{{ t('buildiq', 'Icons') }}
			</h4>
			<div class="wizard-step4__icon-previews">
				<figure v-if="lightIconSvg" class="wizard-step4__icon-preview">
					<!-- eslint-disable-next-line vue/no-v-html -->
					<span class="wizard-step4__icon-img" v-html="lightIconSvg" />
					<figcaption>{{ t('buildiq', 'Light') }}</figcaption>
				</figure>
				<figure
					v-if="darkIconSvg"
					class="wizard-step4__icon-preview wizard-step4__icon-preview--dark">
					<!-- eslint-disable-next-line vue/no-v-html -->
					<span class="wizard-step4__icon-img" v-html="darkIconSvg" />
					<figcaption>{{ t('buildiq', 'Dark') }}</figcaption>
				</figure>
			</div>
		</div>
	</div>
</template>

<script>
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { resolveAppIcon } from '../../utils/iconCatalogues.js'

export default {
	name: 'Step4Review',

	components: { NcCheckboxRadioSwitch },

	props: {
		/**
		 * The current wizard payload (full, passed down from the wizard shell).
		 */
		payload: {
			type: Object,
			required: true,
		},
	},

	emits: ['update:payload'],

	computed: {
		/**
		 * Observed behaviour of `versions` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-creation-wizard-ui/tasks.md#task-4
		 */
		versions() {
			return Array.isArray(this.payload.versions) ? this.payload.versions : []
		},

		/**
		 * Observed behaviour of `chainDisplay` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-creation-wizard-ui/tasks.md#task-4
		 */
		chainDisplay() {
			if (this.versions.length === 0) return '—'
			return this.versions.map((v) => v.slug || v.name || '?').join(' → ')
		},

		/**
		 * Observed behaviour of `productionSlug` (retrofit annotation).
		 *
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-creation-wizard-ui/tasks.md#task-4
		 */
		productionSlug() {
			if (this.versions.length === 0) return '—'
			const last = this.versions[this.versions.length - 1]
			return last.slug || last.name || '—'
		},

		/**
		 * The tables "Start from a database" makes pages for, in menu order.
		 *
		 * @return {Array<{slug: string, title: string}>}
		 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
		 */
		databasePages() {
			const choice = this.payload.fromDatabase
			if (!choice || !choice.register || !Array.isArray(choice.schemas)) {
				return []
			}
			const titles = new Map(
				(choice.tables || []).map((table) => [table.slug, table.title]),
			)
			return choice.schemas.map((slug) => ({
				slug,
				title: titles.get(slug) || slug,
			}))
		},

		/**
		 * The resolved light app-icon SVG (white glyph) for the review preview.
		 *
		 * @return {string|null} SVG markup, or null when no icon was chosen.
		 */
		lightIconSvg() {
			return resolveAppIcon(this.payload.iconValue, { dark: false })
		},

		/**
		 * The resolved dark app-icon SVG (no fill), defaulting to the primary
		 * icon so it mirrors what the wizard attaches on submit.
		 *
		 * @return {string|null} SVG markup, or null when no icon was chosen.
		 */
		darkIconSvg() {
			const source = this.payload.iconDarkValue || this.payload.iconValue
			return resolveAppIcon(source, { dark: true })
		},
	},
}
</script>

<style scoped>
.wizard-step4__pages {
	margin: 0;
	padding-inline-start: 20px;
}

.wizard-step4 {
	display: flex;
	flex-direction: column;
	gap: 20px;
}

.wizard-step4__heading {
	font-size: 1.1rem;
	font-weight: 600;
	margin: 0;
}

.wizard-step4__description {
	color: var(--color-text-maxcontrast, #555);
	font-size: 0.9rem;
	margin: 0;
}

.wizard-step4__summary {
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.wizard-step4__row {
	display: flex;
	gap: 12px;
	align-items: baseline;
}

.wizard-step4__row dt {
	min-width: 100px;
	font-weight: 500;
	color: var(--color-text-maxcontrast, #555);
	font-size: 0.875rem;
}

.wizard-step4__row dd {
	margin: 0;
	color: var(--color-main-text, #222);
}

.wizard-step4__chain-section {
	padding: 12px 16px;
	background: var(--color-background-dark, #f5f5f5);
	border-radius: var(--border-radius, 4px);
}

.wizard-step4__subheading {
	font-size: 0.875rem;
	font-weight: 600;
	margin: 0 0 8px;
	color: var(--color-text-maxcontrast, #555);
	text-transform: uppercase;
	letter-spacing: 0.05em;
}

.wizard-step4__chain {
	font-family: monospace;
	font-size: 1rem;
	color: var(--color-primary, #4376fc);
	margin: 0 0 8px;
}

.wizard-step4__production-callout {
	font-size: 0.875rem;
	color: var(--color-main-text, #222);
	margin: 0;
}

.wizard-step4__icons {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.wizard-step4__icon-previews {
	display: flex;
	gap: 16px;
}

/* intentional: simulated light-glyph canvas for icon preview (dark background) — must NOT track the theme */
.wizard-step4__icon-preview {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 4px;
	padding: 12px;
	border: 1px solid var(--color-border, #ddd);
	border-radius: 8px;
	margin: 0;
	/* The light icon is a white glyph meant for the dark app header, so
	   preview it on a dark background (else it's white-on-white). */
	background: #1c1c1e;
	color: #fff;
}

/* intentional: simulated dark canvas for icon preview — must NOT track the theme */
.wizard-step4__icon-preview--dark {
	/* The dark icon is a dark glyph meant for light backgrounds, so preview
	   it on white (else it's black-on-black). */
	background: #ffffff;
	color: #1c1c1e;
}

.wizard-step4__icon-img {
	display: inline-flex;
	width: 48px;
	height: 48px;
}

.wizard-step4__icon-img :deep(svg) {
	width: 100%;
	height: 100%;
}

/* intentional: caption inside the simulated light-glyph icon-preview canvas — must NOT track the theme */
.wizard-step4__icon-preview figcaption {
	font-size: 0.75rem;
	color: #ccc;
}

/* intentional: caption inside the simulated dark icon-preview canvas — must NOT track the theme */
.wizard-step4__icon-preview--dark figcaption {
	color: var(--color-text-maxcontrast, #555);
}
</style>
