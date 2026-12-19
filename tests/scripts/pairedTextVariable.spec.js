// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V.

/**
 * Scan of every style block under src/: a rule that paints its background
 * with a brand or status colour must set its text with that colour's paired
 * `-text` variable, never with another pair's or a literal white.
 *
 * @spec openspec/specs/frontend-foundation/spec.md#text-on-brand-colored-surfaces-uses-the-paired-text-variable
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
		/(?:^|[;\s])background(?:-color)?\s*:\s*var\((--[\w-]+)\s*\)/,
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
