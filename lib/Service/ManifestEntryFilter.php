<?php

/**
 * Buildiq Manifest Entry Filter
 *
 * Filters the `menu[]` and `pages[]` of a served manifest by each entry's `permission`.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

/**
 * Hides menu items and pages whose `permission` the caller does not hold, and lands a caller on
 * their group dashboard.
 *
 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
 */
final class ManifestEntryFilter {
	/**
	 * Filter a manifest's `menu[]` and `pages[]` by the caller's permission strings.
	 *
	 * @param array<string, mixed> $manifest The served manifest.
	 * @param array<int, string> $callerPermissions The caller's permission strings.
	 *
	 * @return array<string, mixed> The manifest with `menu` and `pages` filtered.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 */
	public function filter(array $manifest, array $callerPermissions): array {
		if (isset($manifest['menu']) === true && is_array($manifest['menu']) === true) {
			$manifest['menu'] = $this->filterMenuEntries(entries: $manifest['menu'], callerPermissions: $callerPermissions);
		}

		if (isset($manifest['pages']) === true && is_array($manifest['pages']) === true) {
			$pages = $this->filterEntriesByPermission(entries: $manifest['pages'], callerPermissions: $callerPermissions);
			$manifest['pages'] = $this->promoteLandingDashboard(pages: $pages);
		}

		return $manifest;
	}//end filter()

	/**
	 * Filter a `menu[]` array by `permission`, recursing one level into each
	 * entry's `children[]` (mirrors `CnAppNav`'s own one-level nesting
	 * support).
	 *
	 * @param array<int, mixed> $entries The manifest `menu[]` array.
	 * @param array<int, string> $callerPermissions The caller's permission strings.
	 *
	 * @return array<int, array<string, mixed>> The filtered menu array.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 */
	private function filterMenuEntries(array $entries, array $callerPermissions): array {
		$filtered = [];
		foreach ($entries as $entry) {
			if (is_array($entry) === false) {
				continue;
			}

			if ($this->entryPasses(entry: $entry, callerPermissions: $callerPermissions) === false) {
				continue;
			}

			if (isset($entry['children']) === true && is_array($entry['children']) === true) {
				$entry['children'] = $this->filterEntriesByPermission(entries: $entry['children'], callerPermissions: $callerPermissions);
			}

			$filtered[] = $entry;
		}//end foreach

		return $filtered;
	}//end filterMenuEntries()

	/**
	 * Filter an array of entries (menu children or pages) by `permission`,
	 * without recursing further.
	 *
	 * @param array<int, mixed> $entries The entries to filter.
	 * @param array<int, string> $callerPermissions The caller's permission strings.
	 *
	 * @return array<int, array<string, mixed>> The filtered entries, reindexed.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 */
	private function filterEntriesByPermission(array $entries, array $callerPermissions): array {
		$filtered = [];
		foreach ($entries as $entry) {
			if (is_array($entry) === false) {
				continue;
			}

			if ($this->entryPasses(entry: $entry, callerPermissions: $callerPermissions) === true) {
				$filtered[] = $entry;
			}
		}

		return $filtered;
	}//end filterEntriesByPermission()

	/**
	 * Whether a single menu/page entry's `permission` (string, list, or
	 * absent) is satisfied by the caller's permission set. Multiple
	 * permissions on an item = visible if the caller holds ANY of them (OR
	 * semantics), matching `CnAppNav.passesPermission`. An absent/empty
	 * `permission` always passes (back-compat default-open).
	 *
	 * @param array<string, mixed> $entry The menu item or page entry.
	 * @param array<int, string> $callerPermissions The caller's permission strings.
	 *
	 * @return bool True when the entry is visible to the caller.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 */
	private function entryPasses(array $entry, array $callerPermissions): bool {
		$required = ($entry['permission'] ?? null);
		if ($required === null || $required === '' || $required === []) {
			return true;
		}

		$requiredList = $required;
		if (is_array($requiredList) === false) {
			$requiredList = [$requiredList];
		}

		return array_intersect($requiredList, $callerPermissions) !== [];
	}//end entryPasses()

	/**
	 * Promote the landing dashboard: the FIRST already-filtered `pages[]`
	 * entry with `type === 'dashboard'` AND a non-empty `permission` (i.e. a
	 * group-scoped dashboard the caller satisfies — it would not have
	 * survived {@see filterEntriesByPermission()} otherwise) is moved to
	 * index 0, ahead of the default dashboard. `src/builder.js`'s
	 * `routesFromManifest()` treats `pages[0]` as the app's home route, so
	 * this is what actually lands the caller on their group dashboard.
	 *
	 * A caller who does not satisfy any group-scoped dashboard's permission
	 * never has one in the filtered array, so this is a no-op for them — they
	 * keep the manifest author's original page order (default dashboard
	 * first, per REQ "falling back to the default dashboard when none
	 * match").
	 *
	 * @param array<int, array<string, mixed>> $pages The already permission-filtered pages array.
	 *
	 * @return array<int, array<string, mixed>> The pages array, reordered if needed.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-a-group-scoped-dashboard-may-be-the-landing-page-for-its-group
	 */
	private function promoteLandingDashboard(array $pages): array {
		$landingIndex = null;
		foreach ($pages as $index => $page) {
			$isDashboard = (($page['type'] ?? null) === 'dashboard');
			$permission = ($page['permission'] ?? null);
			$isScoped = ($permission !== null && $permission !== '' && $permission !== []);
			if ($isDashboard === true && $isScoped === true) {
				$landingIndex = $index;
				break;
			}
		}

		if ($landingIndex === null || $landingIndex === 0) {
			return $pages;
		}

		$landing = $pages[$landingIndex];
		unset($pages[$landingIndex]);
		array_unshift($pages, $landing);

		return array_values($pages);
	}//end promoteLandingDashboard()
}//end class
