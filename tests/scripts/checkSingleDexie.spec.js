// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

import { createRequire } from 'node:module'
import { describe, expect, it } from 'vitest'

const require = createRequire(import.meta.url)
const { dexieVersionsIn } = require('../../scripts/check-single-dexie.js')

describe('check-single-dexie dexieVersionsIn', () => {
	it('reads a semVer literal', () => {
		expect([...dexieVersionsIn('x={semVer:"4.4.6",version:1}')]).toEqual([
			'4.4.6',
		])
	})

	it('resolves a semVer identifier bound to a version literal', () => {
		const chunk =
			'var bn="4.4.7",gn=String.fromCharCode(65535);o={semVer:bn,version:bn.split(".")}'
		expect([...dexieVersionsIn(chunk)]).toEqual(['4.4.7'])
	})

	it('finds nothing when the identifier has no literal binding', () => {
		expect(dexieVersionsIn('o={semVer:bn};bn=getVersion()').size).toBe(0)
	})

	it('ignores a property access that only ends in the identifier name', () => {
		expect(dexieVersionsIn('o={semVer:bn};x.bn="9.9.9"').size).toBe(0)
	})

	it('reports two different versions', () => {
		const chunk = 'a={semVer:"4.4.6"};var bn="4.4.7";b={semVer:bn}'
		expect([...dexieVersionsIn(chunk)].sort()).toEqual(['4.4.6', '4.4.7'])
	})
})
