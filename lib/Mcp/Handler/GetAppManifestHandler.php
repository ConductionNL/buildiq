<?php

/**
 * Handler for the buildiq.getAppManifest MCP tool.
 *
 * Resolves a published virtual-app slug to its runtime manifest blob via the
 * built-app-route schema in the buildiq OR register.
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


use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\Buildiq\Support\SlugSearch;
/**
 * Handles the buildiq.getAppManifest tool invocation.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-50
 */
class GetAppManifestHandler extends AbstractToolHandler {
	/**
	 * Execute the getAppManifest tool.
	 *
	 * @param array<string, mixed> $args Tool arguments (slug).
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function handle(array $args): array {
		$slug = $args['slug'] ?? null;
		$invalid = $this->invalidSlugResult(slug: $slug);
		if ($invalid !== null) {
			return $invalid;
		}

		if ($this->requireAuthenticatedUser() === null) {
			return $this->errorResult(error: 'forbidden', message: 'You must be signed in to read a virtual app manifest.');
		}

		try {
			return $this->manifestFor(slug: (string)$slug);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq MCP: getAppManifest failed',
				['slug' => $slug, 'exception' => $e->getMessage()]
			);
			return $this->errorResult(error: 'internal_error', message: 'Failed to resolve manifest.');
		}//end try

	}//end handle()

	/**
	 * The invalid-arguments result for a missing or malformed slug, or null when it is usable.
	 *
	 * @param mixed $slug The slug argument.
	 *
	 * @return array<string, mixed>|null
	 */
	private function invalidSlugResult(mixed $slug): array|null {
		if ($slug === null || $slug === '') {
			return $this->errorResult(error: 'invalid_arguments', message: 'Required argument slug is missing.');
		}

		if ($this->isValidSlug(candidate: (string)$slug) === false) {
			return $this->errorResult(error: 'invalid_arguments', message: "Invalid slug '{$slug}'.");
		}

		return null;
	}//end invalidSlugResult()

	/**
	 * The manifest of a virtual app the caller holds a role on, without its permissions roster.
	 *
	 * @param string $slug The app slug.
	 *
	 * @return array<string, mixed>
	 */
	private function manifestFor(string $slug): array {
		// ADR-083 rule 1 / ADR-084: use the constructor-injected contract
		// rather than reaching into the container by string name.
		$objectService = $this->objectService;
		$resolved = $this->resolveApplicationBySlug(objectService: $objectService, slug: $slug);
		if (isset($resolved['error']) === true) {
			return $this->errorResult(error: $resolved['error'], message: $resolved['message']);
		}

		$application = $resolved['application'];

		// C2 fix: per-app RBAC gate — caller must hold at least one role.
		$rbacError = $this->requireAnyRoleOnApp(app: $application);
		if ($rbacError !== null) {
			return $rbacError;
		}

		$manifest = ($application['manifest'] ?? null);
		if (is_array(value: $manifest) === false) {
			return $this->errorResult(error: 'no_manifest', message: 'Application has no manifest.');
		}

		// C2 fix: strip the permissions roster before returning to the caller.
		// The internal access-control block MUST NOT leak to MCP consumers.
		unset($manifest['permissions']);

		$name = (string)($application['name'] ?? $slug);
		return [
			'success' => true,
			'slug' => $slug,
			'name' => $name,
			'manifest' => $manifest,
			'sources' => [$this->sourceDescriptor(uuid: $this->extractUuid(item: $application), slug: $slug, label: $name)],
		];
	}//end manifestFor()

	/**
	 * Resolve a published-app slug to its underlying Application object via the built-app-route schema.
	 *
	 * @param object $objectService OpenRegister ObjectService instance used for slug lookups.
	 * @param string $slug Public route slug of the published virtual app.
	 *
	 * @return array{application?: array<string, mixed>, error?: string, message?: string}
	 */
	private function resolveApplicationBySlug(object $objectService, string $slug): array {
		$applicationUuid = $this->routedApplicationUuid(objectService: $objectService, slug: $slug);
		if (is_array($applicationUuid) === true) {
			return $applicationUuid;
		}

		$application = $objectService->find(
			id: $applicationUuid,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: 'built-app')
		);
		if ($application === null) {
			return ['error' => 'inconsistent_state', 'message' => 'Route points to an Application that does not exist.'];
		}

		return ['application' => $this->toArray(item: $application)];
	}//end resolveApplicationBySlug()

	/**
	 * The Application UUID the published-app route of a slug points at, or the
	 * error when no route exists or it names no Application.
	 *
	 * @param object $objectService OpenRegister ObjectService instance used for slug lookups.
	 * @param string $slug          Public route slug of the published virtual app.
	 *
	 * @return string|array{error: string, message: string}
	 */
	private function routedApplicationUuid(object $objectService, string $slug): string|array {
		$search = new SlugSearch(register: self::REGISTER_SLUG, schema: 'built-app-route');
		$routeResults = $search->run(objectService: $objectService, filters: ['slug' => $slug], rbac: true, multitenancy: false);
		if (is_array($routeResults) === false || $routeResults === []) {
			return ['error' => 'not_found', 'message' => "No published virtual app found for slug '{$slug}'."];
		}

		$applicationUuid = ($this->toArray(item: $routeResults[0])['applicationUuid'] ?? null);
		if ($applicationUuid === null || $applicationUuid === '') {
			return ['error' => 'inconsistent_state', 'message' => 'Route exists but has no applicationUuid.'];
		}

		return (string)$applicationUuid;
	}//end routedApplicationUuid()
}//end class
