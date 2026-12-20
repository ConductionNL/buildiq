<?php

/**
 * Buildiq ServedManifestShape
 *
 * Checks that a manifest has what the renderer needs before it is served: a
 * string `version`, a `pages` array, a `menu` array when the manifest has a
 * menu, and on every page a unique non-empty string `id` and a string `route`,
 * `type` and `title`. It is the same kind of structural check
 * {@see AppRepoParser} applies to an imported manifest, extended to the pages,
 * because a delta merged over a base can drop or blank a page key the base had.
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
 *
 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\InvalidServedManifestException;

/**
 * The renderer's minimum for a served manifest.
 */
final class ServedManifestShape {

	/**
	 * The page keys the renderer reads as strings.
	 *
	 * @var list<string>
	 */
	private const PAGE_STRING_KEYS = ['route', 'type', 'title'];

	/**
	 * The first problem that keeps a manifest from rendering, or null when it is sound.
	 *
	 * @param array<string, mixed> $manifest The manifest about to be served.
	 *
	 * @return string|null What is wrong, naming the property path, or null.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	public function problem(array $manifest): ?string {
		if (is_string($manifest['version'] ?? null) === false) {
			return 'the manifest has no string `version`';
		}

		if (self::hasNonArrayMenu(manifest: $manifest) === true) {
			return '`menu` is not an array';
		}

		$pages = ($manifest['pages'] ?? null);
		if (self::isList(value: $pages) === false) {
			return 'the manifest has no `pages` array';
		}

		return $this->pagesProblem(pages: $pages);
	}//end problem()

	/**
	 * Whether the manifest has a menu key that is not an array.
	 *
	 * @param array<string,mixed> $manifest The manifest.
	 *
	 * @return bool
	 */
	private static function hasNonArrayMenu(array $manifest): bool {
		return array_key_exists('menu', $manifest) === true && is_array($manifest['menu']) === false;
	}//end hasNonArrayMenu()

	/**
	 * Whether the value is a list array.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 *
	 * @psalm-assert-if-true list<mixed> $value
	 */
	private static function isList(mixed $value): bool {
		return is_array($value) === true && array_is_list($value) === true;
	}//end isList()

	/**
	 * Throw when a manifest has a problem; the manifest endpoint answers it with its correlation-id error.
	 *
	 * @param array<string, mixed> $manifest The manifest about to be served.
	 *
	 * @return void
	 *
	 * @throws InvalidServedManifestException Naming the first problem.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	public function assertServable(array $manifest): void {
		$problem = $this->problem(manifest: $manifest);
		if ($problem !== null) {
			throw new InvalidServedManifestException(message: 'The merged manifest cannot be served: ' . $problem);
		}
	}//end assertServable()

	/**
	 * The first page that lacks a key the renderer needs, or repeats an id.
	 *
	 * @param list<mixed> $pages The manifest's pages.
	 *
	 * @return string|null What is wrong, or null.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	private function pagesProblem(array $pages): ?string {
		$seen = [];
		foreach ($pages as $index => $page) {
			$problem = self::pageProblem(page: $page, seen: $seen);
			if ($problem !== null) {
				return '`pages[' . $index . ']' . $problem;
			}

			$seen[$page['id']] = true;
		}

		return null;
	}//end pagesProblem()

	/**
	 * What is wrong with one page, from just after its `pages[n]` prefix, or null.
	 *
	 * @param mixed               $page The page.
	 * @param array<string, true> $seen The ids of the pages before it.
	 *
	 * @return string|null
	 */
	private static function pageProblem(mixed $page, array $seen): ?string {
		if (is_array($page) === false) {
			return '` is not an object';
		}

		return (self::idProblem(id: ($page['id'] ?? null), seen: $seen) ?? self::stringKeyProblem(page: $page));
	}//end pageProblem()

	/**
	 * What is wrong with a page id: missing, empty or a repeat; or null.
	 *
	 * @param mixed               $id   The page's id.
	 * @param array<string, true> $seen The ids of the pages before it.
	 *
	 * @return string|null
	 */
	private static function idProblem(mixed $id, array $seen): ?string {
		if (is_string($id) === false || trim($id) === '') {
			return '.id` is not a non-empty string';
		}

		if (isset($seen[$id]) === true) {
			return '.id` repeats the id "' . $id . '"';
		}

		return null;
	}//end idProblem()

	/**
	 * The first renderer key of a page that is not a string, or null.
	 *
	 * @param array<string, mixed> $page The page.
	 *
	 * @return string|null
	 */
	private static function stringKeyProblem(array $page): ?string {
		foreach (self::PAGE_STRING_KEYS as $key) {
			if (is_string($page[$key] ?? null) === false) {
				return '.' . $key . '` is not a string';
			}
		}

		return null;
	}//end stringKeyProblem()
}//end class
