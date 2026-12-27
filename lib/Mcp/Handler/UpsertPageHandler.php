<?php

/**
 * Handler for the buildiq.upsertPage MCP tool.
 *
 * Creates or updates a page entry in the draft manifest of an ApplicationVersion.
 * The lookup uses case-insensitive page id matching so the LLM does not need to
 * remember exact casing.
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
use OCA\Buildiq\Support\ManifestPageShape;
use OCA\Buildiq\Support\ManifestRoute;

/**
 * Handles the buildiq.upsertPage tool invocation.
 */
class UpsertPageHandler extends AbstractToolHandler {

	private const PAGE_TYPES = ['dashboard', 'index', 'detail', 'form'];

	/**
	 * Execute the upsertPage tool.
	 *
	 * @param array<string, mixed> $args Tool arguments (appSlug, versionSlug, pageId, title, type, route, config).
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function handle(array $args): array {
		$validation = $this->validateArgs(args: $args);
		if (isset($validation['error']) === true) {
			return $this->errorResult(error: 'invalid_arguments', message: $validation['error']);
		}

		$rbacError = $this->requireWriteRole(appSlug: $validation['appSlug']);
		if ($rbacError !== null) {
			return $rbacError;
		}

		return $this->upsertPageLogged(validation: $validation);
	}//end handle()

	/**
	 * Run the upsert; a failure is logged and answered as upsert_failed.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private function upsertPageLogged(array $validation): array {
		try {
			return $this->upsertPage(validation: $validation);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq MCP: upsertPage failed',
				['appSlug' => $validation['appSlug'], 'pageId' => $validation['pageId'], 'exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]
			);
			return $this->errorResult(error: 'upsert_failed', message: 'Failed to upsert page. See server logs for details.');
		}//end try
	}//end upsertPageLogged()

	/**
	 * Insert or replace the page and save the version manifest.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private function upsertPage(array $validation): array {
		$loaded = $this->loadManifestForEdit(appSlug: $validation['appSlug'], versionSlug: $validation['versionSlug']);
		if (isset($loaded['isError']) === true) {
			return $loaded;
		}

		$written = $this->manifestWithPage(manifest: $loaded['manifest'], validation: $validation);

		// H4: enforce pages-per-manifest (100) and total manifest size (256 KB).
		// Cap is applied after upsert so updates to existing pages always pass.
		$capError = $this->appendCapError(manifest: $written['manifest'], replaced: $written['replaced']);
		if ($capError !== null) {
			return $capError;
		}

		$written['saved'] = $this->saveVersionManifest(
			objectService: $this->objectService,
			version: $loaded['version'],
			manifest: $written['manifest']
		);

		return $this->upsertResult(validation: $validation, written: $written);
	}//end upsertPage()

	/**
	 * The manifest with the validated page inserted or replaced.
	 *
	 * @param array<string, mixed> $manifest   The version manifest.
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array{manifest: array<string, mixed>, page: array<string, mixed>, replaced: bool}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestPageShape is a pure shape rule.
	 */
	private function manifestWithPage(array $manifest, array $validation): array {
		// Shared with CopilotService::applyUpsertPage() so the page reviewed
		// and the page stored are the same one. See ManifestPageShape for
		// the per-type fields the canonical validator insists on.
		$newPage = ManifestPageShape::normalise(page: [
			'id' => $validation['pageId'],
			'route' => $validation['route'],
			'type' => $validation['type'],
			'title' => $validation['title'],
			'config' => $validation['config'],
		]);

		[$pages, $replaced] = $this->upsertPageInList(pages: (array)($manifest['pages'] ?? []), newPage: $newPage);
		$manifest['pages'] = array_values($pages);

		return ['manifest' => $manifest, 'page' => $newPage, 'replaced' => $replaced];
	}//end manifestWithPage()

	/**
	 * The tool result for a saved upsert.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 * @param array<string, mixed> $written    The manifest, page, replaced flag and saved version.
	 *
	 * @return array<string, mixed>
	 */
	private function upsertResult(array $validation, array $written): array {
		$outcome = $this->upsertOutcome(replaced: $written['replaced']);
		if ($validation['codeNotice'] !== null) {
			$outcome['notice'] = $validation['codeNotice'];
		}

		return $outcome + [
			'page' => $written['page'],
			'pageCount' => count($written['manifest']['pages']),
			'version' => $this->versionSummary(saved: $written['saved'], versionSlug: $validation['versionSlug']),
		];
	}//end upsertResult()

	/**
	 * Validate and extract typed arguments for upsertPage.
	 *
	 * @param array<string, mixed> $args Raw tool arguments.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute is a pure rule with
	 * no collaborators and no state.
	 */
	private function validateArgs(array $args): array {
		$page    = self::pageArgs(args: $args);
		$refusal = $this->firstArgumentRefusal(appSlug: $page['appSlug'], required: ['pageId' => $page['pageId'], 'title' => $page['title']])
			?? self::typeRefusal(type: $page['type'])
			?? self::routeRefusal(route: $page['route']);
		if ($refusal !== null) {
			return ['error' => $refusal];
		}

		[$config, $codeNotice] = $this->withoutCodeArg(config: ($args['config'] ?? []));
		return ['codeNotice' => $codeNotice] + $page + ['config' => $config];

	}//end validateArgs()

	/**
	 * The text arguments of upsertPage, with their defaults.
	 *
	 * A route written as a bare page id is rooted rather than refused;
	 * see ManifestRoute for the shapes that stay refused.
	 *
	 * @param array<string, mixed> $args Raw tool arguments.
	 *
	 * @return array{appSlug:string,versionSlug:string,pageId:string,title:string,type:string,route:string}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute is a pure route shape.
	 */
	private static function pageArgs(array $args): array {
		return [
			'appSlug' => (string)($args['appSlug'] ?? ''),
			'versionSlug' => (string)($args['versionSlug'] ?? 'development'),
			'pageId' => (string)($args['pageId'] ?? ''),
			'title' => (string)($args['title'] ?? ''),
			'type' => (string)($args['type'] ?? ''),
			'route' => ManifestRoute::normalise(route: (string)($args['route'] ?? '')),
		];
	}//end pageArgs()

	/**
	 * Why the page type is refused; null for a known type.
	 *
	 * @param string $type The page type.
	 *
	 * @return string|null
	 */
	private static function typeRefusal(string $type): ?string {
		if (in_array(needle: $type, haystack: self::PAGE_TYPES, strict: true) === true) {
			return null;
		}

		return "Invalid page type '{$type}'.";
	}//end typeRefusal()

	/**
	 * The refusal for a missing or unsafe page route, or null when the route is usable.
	 *
	 * @param string $route The normalised route.
	 *
	 * @return string|null The refusal.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestRoute is a pure rule with
	 * no collaborators and no state.
	 */
	private static function routeRefusal(string $route): ?string {
		if ($route === '') {
			return 'route is required.';
		}

		// Validate route to a safe path pattern: must start with '/' and contain
		// only path-safe characters (issue #167 — route injection guard).
		if (ManifestRoute::isValid(route: $route) === false) {
			return "Invalid route '{$route}'. "
				. "Routes must start with '/' and contain only safe path characters.";
		}

		return null;
	}//end routeRefusal()

	/**
	 * Upsert a page into the pages list using case-insensitive id matching ({@see ManifestEntryList}).
	 *
	 * Returns the updated pages array and a boolean indicating whether an existing
	 * page was replaced (true) or a new page was appended (false).
	 *
	 * @param array<int, mixed> $pages Existing pages list from the manifest.
	 * @param array<string, mixed> $newPage The page definition to insert or replace with.
	 *
	 * @return array{0: array, 1: bool}
	 */
	private function upsertPageInList(array $pages, array $newPage): array {
		$list = new ManifestEntryList(entries: $pages);
		$replaced = $list->upsert(entry: $newPage);

		return [$list->entries(), $replaced];
	}//end upsertPageInList()
}//end class
