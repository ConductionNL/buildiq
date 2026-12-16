/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */
const nextcloud = require('@nextcloud/stylelint-config')

// stylelint 18 resolves `extends` entries as ES modules, which do not fall
// back to a directory's index.js. @nextcloud/stylelint-config 3.2.2 still
// extends the bare directory `stylelint-config-recommended-vue/scss`, so the
// entry is pointed at its file until upstream supports stylelint 18.
// Likewise the preset's plugins are resolved from the preset's own folder.
const resolvable = (entry) =>
	entry === 'stylelint-config-recommended-vue/scss'
		? 'stylelint-config-recommended-vue/scss/index.js'
		: entry

module.exports = {
	...nextcloud,
	extends: [].concat(nextcloud.extends).map(resolvable),
	plugins: [].concat(nextcloud.plugins ?? []).map((plugin) =>
		require.resolve(plugin, {
			paths: [require.resolve('@nextcloud/stylelint-config')],
		}),
	),
	rules: {
		...nextcloud.rules,
		'selector-pseudo-element-no-unknown': [
			true,
			{
				ignorePseudoElements: ['v-deep'],
			},
		],
	},
}
