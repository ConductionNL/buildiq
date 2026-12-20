<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->
<!--
	SaveBlockDialog — buildiq's configuration over the shared
	CnSaveBlockDialog (hydra shared-page-editor-kit 3.2, board BqSaveBlock),
	opened from the page designer's widget/section selection affordance.

	Captures a selected widget (or a selected multi-widget page section)
	into a `ComponentBlock` record, de-namespaced via the same
	`deNamespaceSlug`/`rewriteSchemaRefs` machinery `save-as-template` uses
	for companion schemas (blockCapture.js), shows the dependency summary in
	the kit dialog's summary slot and writes through OR's standard object
	REST API — zero new PHP.
-->
<template>
	<CnSaveBlockDialog
		:open="open"
		:pageName="kicker"
		:widgetCount="widgetCount"
		:initialName="seedName"
		:errors="errors"
		:saving="saving"
		@save="save"
		@close="onClose">
		<template #summary>
			<section class="ob-save-block__summary" data-testid="save-block-summary">
				<h3>{{ t('buildiq', 'What will be captured') }}</h3>
				<p v-if="dependencySummary.length">
					{{
						n(
							'buildiq',
							'Bindings reference {count} schema.',
							'Bindings reference {count} schemas.',
							dependencySummary.length,
							{
								count: dependencySummary.length,
							},
						)
					}}
				</p>
				<ul v-if="dependencySummary.length" class="ob-save-block__schemas">
					<li v-for="entry in dependencySummary" :key="entry.sourceSlug">
						<code>{{ entry.slug }}</code>
						<span v-if="entry.shared" class="ob-save-block__shared-flag">
							{{ t('buildiq', '(shared schema, captured unchanged)') }}
						</span>
					</li>
				</ul>
				<p class="ob-save-block__no-rows">
					{{
						t(
							'buildiq',
							'No object data (rows) is captured, only structure.',
						)
					}}
				</p>
			</section>
		</template>
	</CnSaveBlockDialog>
</template>

<script>
import { CnSaveBlockDialog } from '@conduction/nextcloud-vue'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import {
	BLOCK_CATEGORIES,
	captureBlock,
	isSectionFragment,
} from '../services/blockCapture.js'
import { slugCollisionMessage } from '../services/templateCapture.js'
import { requestErrorMessage } from '../utils/requestErrorMessage.js'

const OR_BLOCKS = '/apps/openregister/api/objects/buildiq/component-block'

export default {
	name: 'SaveBlockDialog',
	components: { CnSaveBlockDialog },
	props: {
		open: { type: Boolean, default: false },
		// The page the widgets sit on; the kit dialog shows "Page <name>" above its title (board BqSaveBlock).
		pageName: { type: String, default: '' },
		// The source Application record (carries slug — used to de-namespace).
		application: { type: Object, default: null },
		// The widgetEntry (single-widget capture) or `{ id, widgets: [...] }`
		// section wrapper (multi-widget capture) selected in the designer.
		fragment: { type: Object, default: null },
		// Blocks already visible to the caller, for slug-collision checking.
		existingBlocks: { type: Array, default: () => [] },
	},

	emits: ['update:open', 'saved'],
	data() {
		return {
			saving: false,
			saveError: '',
			slugTaken: false,
			categoryMissing: false,
		}
	},

	computed: {
		kicker() {
			return this.pageName
				? t('buildiq', 'Page {name}', { name: this.pageName })
				: ''
		},

		/**
		 * How many widgets the selection holds; a section is more than one.
		 *
		 * @return {number}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		widgetCount() {
			return isSectionFragment(this.fragment)
				&& Array.isArray(this.fragment.widgets)
				? Math.max(1, this.fragment.widgets.length)
				: 1
		},

		/**
		 * The name the dialog starts from: the first widget's key or id.
		 *
		 * @return {string}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		seedName() {
			const first = isSectionFragment(this.fragment)
				? (this.fragment
						&& this.fragment.widgets
						&& this.fragment.widgets[0])
					|| {}
				: this.fragment || {}
			return String(first.widgetKey || first.id || '')
		},

		/**
		 * The source Application's slug (used for de-namespacing).
		 *
		 * @return {string}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		appSlug() {
			return (this.application && this.application.slug) || ''
		},

		/**
		 * The capture of the selection, for the dependency summary; null when it collides.
		 *
		 * @return {?{record: object, summary: object}}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		preview() {
			if (!this.fragment) {
				return null
			}
			try {
				return captureBlock(this.fragment, this.appSlug, {
					slug: 'preview',
					name: this.seedName,
					category: '',
				})
			} catch {
				return null
			}
		},

		/**
		 * Schema-dependency summary rendered in the summary slot.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		dependencySummary() {
			return this.preview ? this.preview.summary.schemaDependencies : []
		},

		/**
		 * The de-namespace collision, named by both schemas; '' when none.
		 *
		 * @return {string}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		collisionError() {
			if (!this.fragment) {
				return ''
			}
			return slugCollisionMessage(() =>
				captureBlock(this.fragment, this.appSlug, {
					slug: 'preview',
					name: this.seedName,
					category: '',
				}),
			)
		},

		/**
		 * The problems the kit dialog shows as alerts.
		 *
		 * @return {string[]}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		errors() {
			const errors = []
			if (this.collisionError) {
				errors.push(
					t(
						'buildiq',
						'Two schemas would collide under the same name: {schemas}. Rename one before saving.',
						{ schemas: this.collisionError },
					),
				)
			}
			if (this.categoryMissing) {
				errors.push(
					t('buildiq', 'Choose a category, for example {examples}.', {
						examples: BLOCK_CATEGORIES.join(', '),
					}),
				)
			}
			if (this.slugTaken) {
				errors.push(
					t(
						'buildiq',
						'A block in your organisation already has this name. Pick another name.',
					),
				)
			}
			if (this.saveError) {
				errors.push(this.saveError)
			}
			return errors
		},
	},

	watch: {
		/**
		 * Clear the last attempt's problems each time the dialog opens.
		 *
		 * @param {boolean} value - the new `open` prop value.
		 * @return {void}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		open(value) {
			if (value) {
				this.saving = false
				this.saveError = ''
				this.slugTaken = false
				this.categoryMissing = false
			}
		},
	},

	methods: {
		/**
		 * Close unless a save is running.
		 *
		 * @return {void}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		onClose() {
			if (this.saving) {
				return
			}
			this.$emit('update:open', false)
		},

		/**
		 * Capture the selection with the dialog's name, slug, description and
		 * category, and write it as a ComponentBlock.
		 *
		 * @param {{name: string, slug: string, description: string, category: string}} form - the kit dialog's `save` payload.
		 * @return {Promise<void>}
		 * @spec openspec/specs/component-blocks/spec.md
		 */
		async save(form) {
			if (this.saving || !this.fragment || this.collisionError) {
				return
			}
			this.saveError = ''
			this.categoryMissing = form.category === ''
			this.slugTaken = this.existingBlocks.some(
				(block) => block && block.slug === form.slug,
			)
			if (this.categoryMissing || this.slugTaken) {
				return
			}
			const user = getCurrentUser()
			let capture
			try {
				capture = captureBlock(this.fragment, this.appSlug, {
					...form,
					createdBy: (user && user.uid) || '',
				})
			} catch {
				this.saveError = t('buildiq', 'Saving the block failed.')
				return
			}
			this.saving = true
			try {
				await axios.post(generateUrl(OR_BLOCKS), capture.record)
				this.$emit('saved', { slug: capture.record.slug })
				this.$emit('update:open', false)
			} catch (e) {
				this.saveError = requestErrorMessage(
					e,
					t('buildiq', 'Saving the block failed.'),
				)
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.ob-save-block__summary {
	padding: 12px;
	border: 1px solid var(--color-border);
	background: var(--color-background-hover);
}

.ob-save-block__summary h3 {
	margin: 0 0 8px 0;
	font-size: 0.95rem;
}

.ob-save-block__schemas {
	margin: 4px 0;
	padding-left: 18px;
}

.ob-save-block__shared-flag {
	margin-left: 6px;
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

.ob-save-block__no-rows {
	margin: 4px 0 0 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.85rem;
}
</style>
