// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Scan of every style block under src/: a rule that paints its background
 * with a brand or status colour must set its text with that colour's paired
 * `-text` variable, never with another pair's or a literal white.
 *
 * Also: the application-detail badges and the groups-widget role chips take
 * every colour from a Nextcloud variable, and the icon-preview canvases that
 * do use literal colours say so in a comment.
 *
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-text-on-brand-colored-surfaces-uses-the-paired-text-variable
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-badges-are-readable-in-dark-mode
 * @spec openspec/specs/frontend-foundation/spec.md#scenario-theme-simulation-canvases-are-exempt-and-documented
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const REPO_ROOT = resolve(__dirname, '../..')
const SRC = join(REPO_ROOT, 'src')

/** Background variable -> the only text variable allowed on it. */
const PAIRS = {
	'--color-primary-element': '--color-primary-element-text',
	'--color-success': '--color-success-text',
}

function walk(dir, out = []) {
	for (const name of readdirSync(dir)) {
		const full = join(dir, name)
		if (statSync(full).isDirectory()) {
			walk(full, out)
		} else if (/\.(vue|css|scss)$/.test(name)) {
			out.push(full)
		}
	}
	return out
}

/** Every innermost `{ ... }` block in the file's styles, with its line. */
export function ruleBlocks(text) {
	const blocks = []
	const re = /\{([^{}]*)\}/g
	let m
	while ((m = re.exec(text)) !== null) {
		blocks.push({ body: m[1], line: text.slice(0, m.index).split('\n').length })
	}
	return blocks
}

/** Violations in one block of declarations. */
export function violations(body) {
	const found = []
	const bg = body.match(
		/(?:^|[;\s])background(?:-color)?\s*:\s*var\((--[\w-]+)\s*[,)]/,
	)
	if (!bg || !PAIRS[bg[1]]) {
		return found
	}
	const color = body.match(/(?:^|[;\s])color\s*:\s*([^;]+)/)
	if (!color) {
		return found
	}
	const value = color[1].trim()
	if (!value.startsWith(`var(${PAIRS[bg[1]]}`)) {
		found.push(`${value} on var(${bg[1]}), expected var(${PAIRS[bg[1]]})`)
	}
	return found
}

function styleText(file) {
	const text = readFileSync(file, 'utf8')
	if (!file.endsWith('.vue')) {
		return text
	}
	// Keep line numbers: blank out everything outside <style> blocks.
	return text.replace(
		/([\s\S]*?)(<style[\s\S]*?<\/style>|$)/g,
		(all, before, style) => before.replace(/[^\n]/g, '') + style,
	)
}

describe('text on brand-coloured surfaces', () => {
	it('flags a primary text variable on a success background', () => {
		expect(
			violations(
				'background: var(--color-success);\n\tcolor: var(--color-primary-element-text);',
			),
		).toHaveLength(1)
		expect(
			violations('background-color: var(--color-success); color: #fff;'),
		).toHaveLength(1)
		expect(
			violations('background: var(--color-success, #2d7d46); color: #fff;'),
		).toHaveLength(1)
	})

	it('accepts the paired variable and ignores other backgrounds', () => {
		expect(
			violations(
				'background: var(--color-success);\n\tcolor: var(--color-success-text);',
			),
		).toEqual([])
		expect(
			violations(
				'background: var(--color-primary-element); color: var(--color-primary-element-text);',
			),
		).toEqual([])
		expect(
			violations(
				'background: var(--color-main-background); color: var(--color-main-text);',
			),
		).toEqual([])
	})

	it('every style block in src/ pairs its text with its background', () => {
		const problems = []
		for (const file of walk(SRC)) {
			for (const block of ruleBlocks(styleText(file))) {
				for (const v of violations(block.body)) {
					problems.push(`${relative(REPO_ROOT, file)}:${block.line} ${v}`)
				}
			}
		}
		expect(problems).toEqual([])
	})
})

/** Colour declarations in a block whose value is a literal, not a variable. */
export function literalColours(body) {
	const found = []
	const re = /(?:^|[;\s{])(color|background(?:-color)?)\s*:\s*([^;{}]+)/g
	let m
	while ((m = re.exec(body)) !== null) {
		const value = m[2].trim()
		if (
			/^(var\(|url\(|transparent|inherit|currentcolor|none|initial|unset)/i.test(
				value,
			)
			|| value.includes('gradient')
		) {
			continue
		}
		found.push(`${m[1]}: ${value}`)
	}
	return found
}

/** Innermost blocks with the text that leads up to them (selector and comments). */
function blocksWithLead(text) {
	const out = []
	const re = /\{([^{}]*)\}/g
	let m
	while ((m = re.exec(text)) !== null) {
		const before = text.slice(0, m.index)
		const lead = before.slice(
			Math.max(before.lastIndexOf('}'), before.lastIndexOf('{')) + 1,
		)
		out.push({ lead, body: m[1], line: before.split('\n').length })
	}
	return out
}

describe('badges in dark mode', () => {
	const BADGE_FILES = [
		'src/components/applicationDetail/ApplicationDetailHeader.vue',
		'src/components/applicationDetail/widgets/GroupsWidget.vue',
	]

	it('flags a literal badge colour and accepts a variable with a fallback', () => {
		expect(literalColours('background: #333; color: #555;')).toHaveLength(2)
		expect(
			literalColours(
				'background: var(--color-background-dark, #eee); color: var(--color-text-maxcontrast, #666);',
			),
		).toEqual([])
	})

	it('every badge and role chip colour resolves through a Nextcloud variable', () => {
		const problems = []
		for (const file of BADGE_FILES) {
			const blocks = ruleBlocks(styleText(join(REPO_ROOT, file)))
			expect(blocks.length).toBeGreaterThan(0)
			for (const block of blocks) {
				for (const v of literalColours(block.body)) {
					problems.push(`${file}:${block.line} ${v}`)
				}
			}
		}
		expect(problems).toEqual([])
	})
})

describe('theme-simulation canvases', () => {
	const PREVIEW_FILES = [
		'src/dialogs/IconUploadSection.vue',
		'src/dialogs/CreateApplicationWizard/Step1Basics.vue',
		'src/dialogs/CreateApplicationWizard/Step4Review.vue',
	]

	it('every literal colour in an icon preview carries an intentional comment', () => {
		const problems = []
		for (const file of PREVIEW_FILES) {
			let literals = 0
			for (const block of blocksWithLead(styleText(join(REPO_ROOT, file)))) {
				const found = literalColours(block.body)
				literals += found.length
				if (
					found.length > 0
					&& !/\/\*[^]*?intentional[^]*?\*\//i.test(
						block.lead + block.body,
					)
				) {
					problems.push(`${file}:${block.line} ${found.join(', ')}`)
				}
			}
			// Each preview really paints a fixed canvas: the exemption is in use.
			expect(literals, file).toBeGreaterThan(0)
		}
		expect(problems).toEqual([])
	})
})
