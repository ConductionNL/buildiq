<?php

/**
 * Handler for the buildiq.upsertMenuItem MCP tool.
 *
 * Creates or updates a top-level menu item in the draft manifest of an
 * ApplicationVersion. If an item with the given id already exists it is
 * replaced in-place; otherwise the new item is appended.
 *
 * @category Service
 * @package  OCA\Buildiq\Mcp\Handler
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Mcp\Handler;

use OCA\Buildiq\Support\ManifestEntryList;
use OCA\Buildiq\Support\ManifestRoute;

/**
 * Handles the buildiq.upsertMenuItem tool invocation.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-42
 */
class UpsertMenuItemHandler extends AbstractToolHandler {
	/**
	 * Execute the upsertMenuItem tool.
	 *
	 * @param array<string, mixed> $args Tool arguments (appSlug, versionSlug, id, label, icon, route, order).
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function handle(array $args): array {
		$validation = $this->validateArgs(args: $args);
		if (isset($validation['error']) === true) {
			return $this->errorResult(error: 'invalid_arguments', message: $validation['error']);
		}

		$appSlug = $validation['appSlug'];
		$id = $validation['id'];

		$rbacError = $this->requireWriteRole(appSlug: $appSlug);
		if ($rbacError !== null) {
			return $rbacError;
		}

		try {
			return $this->upsertMenuItem(validation: $validation);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq MCP: upsertMenuItem failed',
				['appSlug' => $appSlug, 'id' => $id, 'exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]
			);
			return $this->errorResult(error: 'upsert_failed', message: 'Failed to upsert menu item. See server logs for details.');
		}//end try

	}//end handle()

	/**
	 * Insert or replace the menu item and save the version manifest.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private function upsertMenuItem(array $validation): array {
		$appSlug = $validation['appSlug'];
		$versionSlug = $validation['versionSlug'];

		$loaded = $this->loadManifestForEdit(appSlug: $appSlug, versionSlug: $versionSlug);
		if (isset($loaded['isError']) === true) {
			return $loaded;
		}

		$manifest = $loaded['manifest'];
		$menu = (array)($manifest['menu'] ?? []);

		$newItem = $this->menuItemOf(validation: $validation);

		[$menu, $replaced] = $this->upsertMenuItemInList(menu: $menu, newItem: $newItem);

		$manifest['menu'] = array_values($menu);

		// H4: enforce menu-per-manifest (30) and total manifest size (256 KB).
		// Cap is applied after upsert so updates to existing items always pass.
		$capError = $this->appendCapError(manifest: $manifest, replaced: $replaced);
		if ($capError !== null) {
			return $capError;
		}

		$saved = $this->saveVersionManifest(objectService: $this->objectService, version: $loaded['version'], manifest: $manifest);

		return $this->upsertOutcome(replaced: $replaced) + [
			'menuItem' => $newItem,
			'menuCount' => count($menu),
			'version' => $this->versionSummary(saved: $saved, versionSlug: $versionSlug),
		];
	}//end upsertMenuItem()

	/**
	 * The menu item described by the validated arguments.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private function menuItemOf(array $validation): array {
		return [
			'id' => $validation['id'],
			'label' => $validation['label'],
			'icon' => $validation['icon'],
			'route' => $validation['route'],
			'order' => $validation['order'],
		];
	}//end menuItemOf()

	/**
	 * Validate and extract typed arguments for upsertMenuItem.
	 *
	 * @param array<string, mixed> $args Raw tool arguments.
	 *
	 * @return array{appSlug?: string, versionSlug?: string, id?: string, label?: string, icon?: string, route?: string, order?: int, error?: string}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute is a pure rule with
	 * no collaborators and no state.
	 */
	private function validateArgs(array $args): array {
		$item    = self::itemArgs(args: $args);
		$required = ['id' => $item['id'], 'label' => $item['label'], 'route' => $item['route']];
		$refusal  = $this->firstArgumentRefusal(appSlug: $item['appSlug'], required: $required)
			?? self::routeRefusal(route: $item['route']);
		if ($refusal !== null) {
			return ['error' => $refusal];
		}

		return $item;

	}//end validateArgs()

	/**
	 * The menu item arguments with their defaults: version development, order 100.
	 *
	 * @param array<string, mixed> $args Raw tool arguments.
	 *
	 * @return array{appSlug:string,versionSlug:string,id:string,label:string,icon:string,route:string,order:int}
	 */
	private static function itemArgs(array $args): array {
		return [
			'appSlug' => (string)($args['appSlug'] ?? ''),
			'versionSlug' => (string)($args['versionSlug'] ?? 'development'),
			'id' => (string)($args['id'] ?? ''),
			'label' => (string)($args['label'] ?? ''),
			'icon' => (string)($args['icon'] ?? ''),
			'route' => trim((string)($args['route'] ?? '')),
			'order' => (int)($args['order'] ?? 100),
		];
	}//end itemArgs()

	/**
	 * Why a menu route is refused; null when it is a valid menu target.
	 *
	 * A menu item targets a route by NAME, and the runtime names every route
	 * after its page id, so a bare page id is the canonical value here and a
	 * path is accepted too. Only a scheme or a host is refused, which is what
	 * the injection guard in issue #167 was actually for.
	 *
	 * @param string $route The trimmed route.
	 *
	 * @return string|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute is a pure route check.
	 */
	private static function routeRefusal(string $route): ?string {
		if (ManifestRoute::isValidMenuTarget(route: $route) === true) {
			return null;
		}

		return "Invalid route '{$route}'. "
			. 'A menu route is a page id, or a path starting with \'/\', '
			. 'and may contain only safe path characters.';
	}//end routeRefusal()

	/**
	 * Upsert a menu item in the menu list using case-insensitive id matching ({@see ManifestEntryList}).
	 *
	 * Uses the same case-insensitive strategy as UpsertPageHandler so that an
	 * LLM can reliably target an existing item regardless of case variations
	 * (issue #166 — earlier code used strict equality which diverged from pages).
	 *
	 * Returns the updated menu array and a boolean indicating whether an existing
	 * item was replaced (true) or a new item was appended (false).
	 *
	 * @param array<int, mixed> $menu Existing menu list from the manifest.
	 * @param array<string, mixed> $newItem The menu item definition to insert or replace with.
	 *
	 * @return array{0: array, 1: bool}
	 */
	private function upsertMenuItemInList(array $menu, array $newItem): array {
		$list = new ManifestEntryList(entries: $menu);
		$replaced = $list->upsert(entry: $newItem);

		return [$list->entries(), $replaced];
	}//end upsertMenuItemInList()
}//end class
