/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The settings of a detail page code widget live in `content`, where
 * nextcloud-vue's CnCodeWidget reads them; old top-level settings are read
 * and moved there on the next change.
 *
 * @spec openspec/specs/page-codes/spec.md#requirement-detail-pages-can-show-a-code-req-bqqr-003
 */

import { describe, expect, it } from 'vitest'
import {
	codeSettings,
	keepsSettingsInContent,
	withCodeChange,
} from '../../src/services/codeWidgetContent.js'

describe('codeWidgetContent', () => {
	it('reads content, with the old top-level keys filling what it lacks', () => {
		expect(
			codeSettings({
				type: 'code',
				content: { format: 'qr', source: 'address' },
			}),
		).toEqual({ format: 'qr', source: 'address' })
		expect(
			codeSettings({
				type: 'code',
				format: 'ean13',
				source: 'field',
				field: 'ean',
			}),
		).toEqual({ format: 'ean13', source: 'field', field: 'ean' })
		expect(
			codeSettings({
				type: 'code',
				format: 'ean13',
				content: { format: 'qr' },
			}),
		).toEqual({ format: 'qr' })
		expect(codeSettings({ type: 'code' })).toEqual({})
	})

	it('tells whether a widget keeps its settings in content', () => {
		expect(keepsSettingsInContent({ type: 'code', content: {} })).toBe(true)
		expect(keepsSettingsInContent({ type: 'code', format: 'qr' })).toBe(false)
		expect(keepsSettingsInContent(null)).toBe(false)
	})

	it('puts code settings into content, keeps title and id on the widget, drops the old keys', () => {
		const next = withCodeChange(
			{ id: 'c', type: 'code', format: 'qr', source: 'field', field: 'x' },
			{ title: 'Label', format: 'code128' },
		)
		expect(next).toEqual({
			id: 'c',
			type: 'code',
			title: 'Label',
			content: { format: 'code128', source: 'field', field: 'x' },
		})
	})

	it('drops the field when the source is not field, and keeps other content keys', () => {
		const next = withCodeChange(
			{
				id: 'c',
				type: 'code',
				content: { format: 'qr', source: 'field', field: 'x', size: 160 },
			},
			{ source: 'address' },
		)
		expect(next).toEqual({
			id: 'c',
			type: 'code',
			content: { format: 'qr', source: 'address', size: 160 },
		})
	})
})
