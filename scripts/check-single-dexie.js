#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// check-single-dexie.js: the Dexie singleton guard.
//
// WHY THIS EXISTS
//
//   Dexie refuses to initialise twice in one page: a second copy at a
//   different version throws "Two different versions of Dexie loaded in the
//   same app" at module init, before the SPA mounts. Buildiq never has a page
//   to itself. Hermiq's companion panel and agent leaf load beside
//   buildiq-main.js on every Buildiq page, openregister's integration script
//   loads on every page of the instance, and a Buildiq-built app runs the
//   same runtime bundle. So the version Buildiq ships has to be the version
//   the rest of the instance ships.
//
//   That is measured, not hypothetical. On 2026-09-18 hermiq was deployed
//   carrying dexie 4.4.6 while Buildiq shipped 4.4.5. The Buildiq apps list,
//   Hello World, dossiq and every Buildiq-built app rendered blank: empty
//   body, nothing in the Nextcloud log, one console throw. Buildiq was the
//   victim that time rather than the cause, and this guard is what keeps it
//   from being the cause next time: `dexie` was declared `^4.0.8` here, a
//   range wide enough for any `npm install` to walk the fleet apart.
//
//   Since 2026-09-27 every app is on @conduction/nextcloud-vue 2.57.1, which
//   imports Dexie on first use of the offline database. No app's main or
//   every-page bundle carries Dexie any more, so a version difference between
//   apps only matters on a page that really opens the offline database. The
//   fleet-version check this guard used to make (FLEET_DEXIE) is gone with
//   the exact pin; what remains is that THIS app never ships two copies.
//
// WHAT IT CHECKS
//
//   1. every built chunk that embeds a Dexie copy embeds the SAME version;
//   2. that version is the one package-lock.json resolves, so a stale chunk
//      from an earlier build cannot ship unnoticed.
//
// HOW IT DETECTS A COPY
//
//   Dexie's own duplicate check ships in every copy of the library, so a
//   built chunk embeds Dexie exactly when it contains the error string
//   "Two different versions of Dexie". Inside such a chunk the version
//   literal survives minification as `semVer:"x.y.z"` (Dexie.semVer), or,
//   since dexie 4.4.7 dropped its pre-minified production build, as
//   `semVer:bn` with the literal bound once as `bn="x.y.z"`.
//
// WHEN IT RUNS
//
//   As `postbuild`, so it runs wherever `npm run build` runs: locally, in
//   code quality CI, and in the release build that packages js/ into the App
//   Store tarball. Standalone via `npm run check:dexie`. When js/ does not
//   exist yet it skips loudly instead of failing.
//
// Exit codes:
//   0: zero or one Dexie version across js/, matching the lockfile
//   1: two or more versions, or a version the lockfile disagrees with

const fs = require('fs')
const path = require('path')

const repoRoot = path.join(__dirname, '..')
const jsDir = path.join(repoRoot, 'js')

const SENTINEL = 'Two different versions of Dexie'
const SEMVER_RE = /semVer\s*[:=]\s*["']([0-9][0-9A-Za-z.+-]*)["']/g
const SEMVER_REF_RE = /semVer\s*:\s*([A-Za-z_$][\w$]*)(?![\w$.(])/g

/**
 * Escape a string for literal use inside a RegExp.
 *
 * @param {string} value The text to escape.
 * @return {string} The escaped text.
 */
function escapeRegExp(value) {
	return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/**
 * The Dexie versions a built chunk embeds.
 *
 * Reads `semVer:"x.y.z"` literals, and `semVer:id` references whose
 * identifier is bound to a version literal (`id="x.y.z"`) in the same chunk.
 *
 * @spec openspec/specs/installable-offline-apps/spec.md
 * @param {string} text The chunk source.
 * @return {Set<string>} The versions found, empty when none is recognisable.
 */
function dexieVersionsIn(text) {
	const versions = new Set()
	for (const m of text.matchAll(SEMVER_RE)) {
		versions.add(m[1])
	}
	for (const m of text.matchAll(SEMVER_REF_RE)) {
		const binding = new RegExp(
			`(?:^|[^\\w$.])${escapeRegExp(m[1])}\\s*=\\s*["']([0-9][0-9A-Za-z.+-]*)["']`,
			'g',
		)
		for (const b of text.matchAll(binding)) {
			versions.add(b[1])
		}
	}
	return versions
}

/**
 * The Dexie version package-lock.json resolves, or null when unreadable.
 *
 * @spec openspec/specs/installable-offline-apps/spec.md
 * @return {string|null} The locked version.
 */
function lockedDexieVersion() {
	try {
		const lock = JSON.parse(
			fs.readFileSync(path.join(repoRoot, 'package-lock.json'), 'utf8'),
		)
		return (
			(lock.packages
				&& lock.packages['node_modules/dexie']
				&& lock.packages['node_modules/dexie'].version)
			|| null
		)
	} catch (e) {
		console.log(
			`i dexie singleton: could not read package-lock.json (${e.message}); checking chunk agreement only`,
		)
		return null
	}
}

/**
 * Every Dexie copy the built chunks under js/ embed, one entry per version per chunk.
 *
 * Exits 1 when a chunk embeds Dexie without a recognisable version: the
 * marker contract changed, and a guard that cannot see must say so rather
 * than pass.
 *
 * @spec openspec/specs/installable-offline-apps/spec.md
 * @return {Array<{file: string, version: string}>} The copies found.
 */
function builtDexieCopies() {
	const findings = []
	for (const name of fs.readdirSync(jsDir).sort()) {
		if (!name.endsWith('.js')) {
			continue
		}
		const text = fs.readFileSync(path.join(jsDir, name), 'utf8')
		if (!text.includes(SENTINEL)) {
			continue
		}
		const versions = dexieVersionsIn(text)
		if (versions.size === 0) {
			console.error(
				`x dexie singleton: js/${name} embeds Dexie (sentinel found) but no semVer literal matched; update SEMVER_RE in ${path.basename(__filename)}`,
			)
			process.exit(1)
		}
		for (const v of versions) {
			findings.push({ file: name, version: v })
		}
	}
	return findings
}

/**
 * Check every built chunk under js/ and exit with the guard's verdict.
 *
 * @spec openspec/specs/installable-offline-apps/spec.md
 * @return {void}
 */
function main() {
	if (!fs.existsSync(jsDir)) {
		console.log(
			'i dexie singleton: js/ not built yet, skipping (run npm run build first)',
		)
		process.exit(0)
	}

	const expected = lockedDexieVersion()
	const findings = builtDexieCopies()

	if (findings.length === 0) {
		console.log('+ dexie singleton: no built chunk embeds Dexie')
		process.exit(0)
	}

	const distinct = [...new Set(findings.map((f) => f.version))].sort()

	for (const f of findings) {
		console.log(`  js/${f.file}: dexie ${f.version}`)
	}

	if (distinct.length > 1) {
		console.error(
			`x dexie singleton: ${distinct.length} different Dexie versions in one chunk set (${distinct.join(', ')}). Loading any two of these chunks in one page throws at module init and the SPA never mounts. Rebuild from a clean js/ with a single resolved dexie.`,
		)
		process.exit(1)
	}

	if (expected && distinct[0] !== expected) {
		console.error(
			`x dexie singleton: built chunks carry dexie ${distinct[0]} but package-lock.json resolves ${expected}. A chunk is stale, or a dependency vendors its own copy. Rebuild from a clean js/.`,
		)
		process.exit(1)
	}

	console.log(
		`+ dexie singleton: one Dexie version (${distinct[0]}) across ${findings.length} chunk(s), matching the lockfile`,
	)
}

module.exports = { dexieVersionsIn }

if (require.main === module) {
	main()
}
